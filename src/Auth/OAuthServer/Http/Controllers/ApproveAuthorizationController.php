<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuthServer\Http\Controllers;

use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Approves an OAuth authorization request with the access level the user chose, or denies it if the user doesn’t
 * have the resource’s permissions or the request started on another route.
 *
 * It also handles Passport’s own approval route, where it denies requests for any resource’s scopes.
 *
 * @since 6.0.0
 */
class ApproveAuthorizationController extends PassportApproveAuthorizationController
{
    #[Override]
    public function approve(Request $request, ResponseInterface $psrResponse): Response
    {
        $authRequest = $this->getAuthRequestFromSession($request);
        $scopes = $authRequest->getScopes();
        $identifiers = array_map(fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes);

        $resources = app(OAuthResources::class);
        $resource = $resources->forRequest($request);
        // The request must have started on this route, which only keeps its own resource’s scopes. On Passport’s own
        // route, it can’t include any resource’s scopes. The user could also have lost the resource’s permissions
        // since they saw the consent screen.
        $approved = $resource
            ? array_all($identifiers, $resource->owns(...)) && $resource->allows($request->craftUser())
            : ! array_any($identifiers, $resources->reserves(...));

        if ($resource && $approved) {
            $choices = $resource->choices($identifiers, $request->craftUser());
            $chosen = $request->string('access')->value();

            $authRequest->setScopes($resource->narrow($scopes, in_array($chosen, $choices, true) ? $chosen : ($choices[0] ?? null)));
        }

        $authRequest->setAuthorizationApproved($approved);

        return $this->withErrorHandling(fn (): Response => $this->convertResponse(
            $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
        ), $authRequest->getGrantTypeId() === 'implicit');
    }
}
