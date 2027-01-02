<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuthServer\Http\Controllers;

use CraftCms\Cms\Auth\OAuthServer\Http\Responses\AuthorizationView;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Inertia\Support\Header;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Exceptions\OAuthServerException;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Http\Responses\SimpleViewResponse;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\craftAuth;

/** @since 6.0.0 */
class AuthorizationController extends PassportAuthorizationController
{
    public function __construct(
        AuthorizationServer $server,
        ClientRepository $clients,
        private readonly OAuthResources $resources,
    ) {
        $guard = craftAuth();

        if (! $guard instanceof StatefulGuard) {
            throw new LogicException('The configured Craft authentication guard must be stateful.');
        }

        parent::__construct(
            server: $server,
            guard: $guard,
            clients: $clients,
        );
    }

    public function __invoke(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationView $view,
    ): Response|AuthorizationViewResponse {
        $consent = $request->session()->only(['authToken', 'authRequest']);

        $response = parent::authorize(
            psrRequest: $psrRequest,
            request: $request,
            psrResponse: $psrResponse,
            // The view renders after the session is restored below, so the consent screen always gets the token the
            // session will check
            viewResponse: new SimpleViewResponse(fn (array $parameters): Response => $view([
                ...$parameters,
                'authToken' => $request->session()->get('authToken'),
            ])),
        );

        // Inertia loads the consent screen’s deferred props, such as the nav’s badge counts, with a partial reload of
        // this URL. Passport stores a new auth token for each request, but the screen’s forms still post the one they
        // were rendered with, so a partial reload keeps that token. It only does so when the session still holds the
        // same authorization request, so a consent screen for another client, such as one in another tab, can’t
        // lend this screen its token.
        if (
            $request->hasHeader(Header::PARTIAL_COMPONENT) &&
            isset($consent['authToken'], $consent['authRequest']) &&
            $request->session()->get('authRequest') === $consent['authRequest']
        ) {
            $request->session()->put('authToken', $consent['authToken']);
        }

        return $response;
    }

    /**
     * Limits the request to the resource’s own scopes, so its tokens only work with its API, and denies it when the
     * client asked for another resource or the user doesn’t have the resource’s permissions. Passport parses the
     * requested scopes once the user has signed in, before it shows the consent screen or reuses an earlier approval.
     */
    #[Override]
    protected function parseScopes(AuthorizationRequestInterface $authRequest): array
    {
        $request = request();
        $resource = $this->resources->forRequest($request);

        if (! $resource) {
            return parent::parseScopes($authRequest);
        }

        $redirectUri = $authRequest->getRedirectUri() ?? Arr::wrap($authRequest->getClient()->getRedirectUri())[0];

        if (! array_all($this->requestedResources($request), fn (mixed $url): bool => is_string($url) && $resource->isResourceUrl($url))) {
            throw $this->redirectError($authRequest, new LeagueException(
                'The requested resource is not served by this authorization endpoint.',
                0,
                'invalid_target',
                redirectUri: $redirectUri,
            ));
        }

        $user = $this->guard->user();

        if ($user instanceof CraftUser && ! $resource->allows($user)) {
            throw $this->redirectError($authRequest, LeagueException::accessDenied(
                'This user is not permitted to access this resource.',
                $redirectUri,
            ));
        }

        $authRequest->setScopes(array_values(array_filter(
            $authRequest->getScopes(),
            fn (ScopeEntityInterface $scope): bool => $resource->owns($scope->getIdentifier()),
        )));

        return parent::parseScopes($authRequest);
    }

    /**
     * Skips the consent screen when the user already approved this client and the request overlaps the access level
     * they chose then.
     */
    #[Override]
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        $granted = $this->grantedScopes($user->getAuthIdentifier(), $client);
        $resource = $this->resources->forRequest(request());

        if ($resource?->highestIn($granted) === null) {
            return parent::hasGrantedScopes($user, $client, $scopes);
        }

        return $resource->grantsCover($granted, collect($scopes)->pluck('id')->all());
    }

    /** Keeps an approval without consent within the access level the user last chose for this client. */
    #[Override]
    protected function approveRequest(AuthorizationRequestInterface $authRequest, ResponseInterface $psrResponse): Response
    {
        $client = $this->clients->find($authRequest->getClient()->getIdentifier());
        $resource = $this->resources->forRequest(request());
        $level = $client ? $resource?->highestIn($this->grantedScopes($authRequest->getUser()?->getIdentifier(), $client)) : null;

        if ($resource && $level !== null) {
            $authRequest->setScopes($resource->narrow($authRequest->getScopes(), $level));
        }

        return parent::approveRequest($authRequest, $psrResponse);
    }

    /**
     * The request’s `resource` parameters, including indexed ones such as `resource[0]`. Clients can send several, but
     * PHP’s query parsing only keeps the last one. The parsed value covers servers that don’t set `QUERY_STRING`.
     *
     * @return list<mixed>
     */
    private function requestedResources(Request $request): array
    {
        $resources = Arr::flatten(Arr::wrap($request->query('resource')));

        foreach (explode('&', (string) $request->server('QUERY_STRING')) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');

            if (preg_match('/^resource(\[[^\]]*\])*$/', urldecode($name))) {
                $resources[] = urldecode($value);
            }
        }

        return $resources;
    }

    /** An error that redirects back to the client with the request’s `state`. */
    private function redirectError(AuthorizationRequestInterface $authRequest, LeagueException $exception): OAuthServerException
    {
        $exception->setPayload([
            'state' => $authRequest->getState(),
            ...$exception->getPayload(),
        ]);

        return new OAuthServerException($exception, $authRequest->getGrantTypeId() === 'implicit');
    }

    /**
     * The scopes on the user's active tokens for the client.
     *
     * @return list<string>
     */
    private function grantedScopes(mixed $userId, Client $client): array
    {
        return $client->tokens()
            ->where([
                ['user_id', '=', $userId],
                ['revoked', '=', false],
                ['expires_at', '>', Date::now()],
            ])
            ->pluck('scopes')
            ->flatten()
            ->unique()
            ->values()
            ->all();
    }
}
