<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Enums\LoginMethod;
use CraftCms\Cms\Auth\LoginMethods;
use CraftCms\Cms\Auth\OAuth\Data\ProviderDefinition;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Http\Controllers\Users\SignInProvidersController;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Users;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class OAuthController extends AuthenticationController
{
    private const string CP_CONTEXT_VALUE = 'cp';

    private const string CP_CONTEXT_SESSION_KEY = 'craft.oauth.cpContext';

    public function redirect(Request $request, Redirector $redirector, string $provider, OAuth $oauthManager, LoginMethods $loginMethods): Response
    {
        abort_if(! $definition = $oauthManager->getProviderDefinition($provider), 404);

        $isCpRequest = $request->isCpRequest();

        // Users can still connect a provider to their account when they can't sign in with it
        abort_if(
            ! $loginMethods->allows(LoginMethod::OAuth, $isCpRequest)
            && $request->session()->get(OAuth::CONNECT_SESSION_KEY.'.provider') !== $definition->handle,
            403,
            'OAuth sign-in isn’t available.',
        );

        $cpContexts = $this->cpContexts($request);

        if ($isCpRequest) {
            $cpContexts[$definition->handle] = true;
        } else {
            unset($cpContexts[$definition->handle]);
        }

        $request->session()->put(self::CP_CONTEXT_SESSION_KEY, $cpContexts);

        /**
         * Cancel any unfinished connection, along with its OAuth 1 and 2 state, so a late callback can't finish it.
         */
        if (! $definition->stateless && $request->session()->has(OAuth::CONNECT_SESSION_KEY)) {
            $request->session()->forget([OAuth::CONNECT_SESSION_KEY, 'state', 'code_verifier', 'oauth.temp']);
        }

        $redirector->setIntendedUrl(URL::returnUrl(
            $this->defaultReturnUrl($isCpRequest),
        ));

        /**
         * Sign-in buttons link here from control panel pages, so a click can
         * arrive as an Inertia visit, which can't follow a cross-origin redirect.
         */
        return Inertia::location($oauthManager->buildProvider($definition, $isCpRequest)->redirect());
    }

    public function callback(Request $request, string $provider, OAuth $oauthManager, Users $users, Elements $elements, LoginMethods $loginMethods): Response
    {
        abort_if(! $definition = $oauthManager->getProviderDefinition($provider), 404);

        $isCpRequest = $this->isCpRequest($request, $definition);

        /**
         * Connections start in the control panel, and stateless providers can't be connected.
         */
        $canConnect = $isCpRequest && ! $definition->stateless;

        try {
            $socialiteUser = $oauthManager->buildProvider($definition, $isCpRequest)->user();
            $identity = $oauthManager->resolveIdentity($definition, $socialiteUser);

            if ($canConnect && $connectRequest = $this->pullConnectRequest($request)) {
                try {
                    $user = $request->craftUser()?->asElement();

                    if ($user && ($authError = $this->auth->getMaintenanceAuthError($user, $isCpRequest))) {
                        return $this->connectFailedResponse(
                            $this->auth->getLoginFailureInfo($authError, $user)[1],
                        );
                    }

                    return $this->connectResponse($request, $connectRequest, $definition, $identity, $oauthManager);
                } catch (Throwable $e) {
                    return $this->connectFailedResponse(t('Authentication failed.'), $e);
                }
            }

            if (! $loginMethods->allows(LoginMethod::OAuth, $isCpRequest)) {
                return $this->failedResponse($isCpRequest, t('Authentication failed.'));
            }

            $user = $oauthManager->resolveUser($definition, $socialiteUser, $identity);
            $email = $socialiteUser->getEmail();

            if (
                ! $user &&
                ! $definition->trustsEmail &&
                is_string($email) &&
                $oauthManager->findUserByEmail($email)
            ) {
                return $this->failedResponse($isCpRequest, t('Authentication failed.'));
            }

            if (! $user && ! $oauthManager->canCreateUsers($definition)) {
                return $this->failedResponse(
                    $isCpRequest,
                    $definition->createsUsers === false
                        ? t('This OAuth provider cannot create new users.')
                        : t('Public registration is not allowed.'),
                );
            }

            $user ??= new User;
            $isNew = ! isset($user->id);

            $user = $oauthManager->populateUser($definition, $socialiteUser, $user, $identity, $isNew);

            if ($authError = $this->auth->getMaintenanceAuthError($user, $isCpRequest)) {
                return $this->failedResponse(
                    $isCpRequest,
                    $this->auth->getLoginFailureInfo($authError, $user)[1],
                    $authError,
                );
            }

            if ($isNew && $definition->controlsAccess) {
                $user->active = true;
                $user->pending = false;
            }

            if (! $elements->saveElement($user, false)) {
                throw new InvalidElementException($user);
            }

            if (
                ! $isNew &&
                $definition->controlsAccess &&
                $user->getStatus() !== User::STATUS_ACTIVE
            ) {
                $users->activateUser($user);
            }

            $authError = $this->auth->getAuthError($user, $isCpRequest);

            if (! $authError || $isNew) {
                $oauthManager->linkIdentity($user, $definition, $identity);

                if ($isNew) {
                    $groupIds = $oauthManager->resolveGroupIds($definition, $socialiteUser, $user, $identity);

                    if ($groupIds !== []) {
                        $users->assignUserToGroups($user->id, $groupIds);
                    }
                }
            }

            if ($authError) {
                return $this->failedResponse(
                    $isCpRequest,
                    $this->auth->getLoginFailureInfo($authError, $user)[1],
                    $authError,
                );
            }

            /*
             * Skipping Craft's two-step verification here is intentional, not a bypass. Craft fully trusts
             * the OAuth provider's authentication, so users who sign in through a provider aren't asked for
             * a Craft 2FA code, even when they have a 2FA method set up. MFA for these sign-ins belongs to
             * the provider, and sites that need it should only configure providers that enforce it.
             */
            return $this->finalizeLogin($request, $user, true, skipTwoFactor: true);
        } catch (InvalidElementException $e) {
            /** @var User $user */
            $user = $e->element;

            return $this->failedResponse(
                $isCpRequest,
                implode(', ', $user->errors()->all()) ?: t('Unable to save the user.'),
                previous: $e,
            );
        } catch (Throwable $e) {
            if ($canConnect && $this->pullConnectRequest($request) !== null) {
                return $this->connectFailedResponse(t('Authentication failed.'), $e);
            }

            return $this->failedResponse($isCpRequest, t('Authentication failed.'), previous: $e);
        }
    }

    /**
     * @param  array{provider?: string, userId?: int}  $connectRequest
     */
    private function connectResponse(
        Request $request,
        array $connectRequest,
        ProviderDefinition $definition,
        string $identity,
        OAuth $oauthManager,
    ): Response {
        if (($connectRequest['provider'] ?? null) !== $definition->handle) {
            return $this->connectFailedResponse(t('Authentication failed.'));
        }

        $user = $request->craftUser()?->asElement();

        if (! $user || $user->id !== (int) ($connectRequest['userId'] ?? 0)) {
            return $this->connectFailedResponse(t('Authentication failed.'));
        }

        $currentIdentity = $oauthManager->identityFor($user, $definition);

        if ($currentIdentity === $identity) {
            return $this->connectSuccessResponse(t('{provider} is already connected.', [
                'provider' => $definition->name,
            ]));
        }

        if ($currentIdentity !== null) {
            return $this->connectFailedResponse(t('Disconnect {provider} before connecting a different account.', [
                'provider' => $definition->name,
            ]));
        }

        $linkedUserId = $oauthManager->linkedUserId($definition, $identity);

        if ($linkedUserId !== null && $linkedUserId !== $user->id) {
            return $this->connectFailedResponse(t('{provider} is already connected to another user.', [
                'provider' => $definition->name,
            ]));
        }

        $oauthManager->linkIdentity($user, $definition, $identity);

        return $this->connectSuccessResponse(t('{provider} connected.', [
            'provider' => $definition->name,
        ]));
    }

    /**
     * @return array{provider?: string, userId?: int}|null
     */
    private function pullConnectRequest(Request $request): ?array
    {
        $connectRequest = $request->session()->pull(OAuth::CONNECT_SESSION_KEY);

        return is_array($connectRequest) ? $connectRequest : null;
    }

    private function connectSuccessResponse(string $message): Response
    {
        Flash::success($message);

        return to_action([SignInProvidersController::class, 'index']);
    }

    private function connectFailedResponse(
        string $message,
        ?Throwable $previous = null,
    ): Response {
        if ($previous) {
            Log::warning($message, [__METHOD__, 'exception' => $previous]);
        }

        Flash::error($message);

        return to_action([SignInProvidersController::class, 'index']);
    }

    private function failedResponse(
        bool $isCpRequest,
        string $message,
        ?AuthError $authError = null,
        ?Throwable $previous = null,
    ): Response {
        if ($previous) {
            Log::warning($message, [__METHOD__, 'exception' => $previous]);
        }

        // The login form shows its own error beside the fields.
        Flash::error($message, target: 'login');

        return redirect($this->loginUrl($isCpRequest))->with(array_filter([
            'errorCode' => $authError?->value,
        ]));
    }

    /**
     * Anyone can add `context=cp` to a callback URL, and failed control panel
     * sign-ins redirect to the control panel's login page, which would reveal
     * `cpTrigger`. So the param only counts when this session started the
     * sign-in or identity connection from the control panel. A control panel
     * sign-in already needs the session to carry over from `redirect()`, even
     * across domains: Socialite checks its state there, and the login has to
     * reach the control panel. Each provider keeps its own record, so starting
     * a sign-in with one provider doesn't affect another's.
     */
    private function isCpRequest(Request $request, ProviderDefinition $definition): bool
    {
        $cpContexts = $this->cpContexts($request);
        $startedFromCp = isset($cpContexts[$definition->handle])
            || $request->session()->get(OAuth::CONNECT_SESSION_KEY.'.provider') === $definition->handle;

        unset($cpContexts[$definition->handle]);
        $request->session()->put(self::CP_CONTEXT_SESSION_KEY, $cpContexts);

        return $startedFromCp && $request->query('context') === self::CP_CONTEXT_VALUE;
    }

    /**
     * @return array<string, true>
     */
    private function cpContexts(Request $request): array
    {
        $cpContexts = $request->session()->get(self::CP_CONTEXT_SESSION_KEY);

        return is_array($cpContexts) ? $cpContexts : [];
    }

    private function defaultReturnUrl(bool $isCpRequest): string
    {
        return $isCpRequest
            ? \CraftCms\Cms\Support\Url::cpUrl($this->generalConfig->routing->getPostCpLoginRedirect())
            : \CraftCms\Cms\Support\Url::siteUrl($this->generalConfig->routing->getPostLoginRedirect());
    }

    private function loginUrl(bool $isCpRequest): string
    {
        if ($isCpRequest) {
            return cp_url(CpAuthPath::Login->value);
        }

        // Without a login path, use the homepage, since the control panel's login URL would reveal `cpTrigger`
        return \CraftCms\Cms\Support\Url::siteUrl($this->generalConfig->routing->getLoginPath() ?: '');
    }
}
