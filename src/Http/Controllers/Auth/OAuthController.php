<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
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
    public function redirect(Request $request, Redirector $redirector, string $provider, OAuth $oauthManager): Response
    {
        abort_if(! $definition = $oauthManager->getProviderDefinition($provider), 404);

        $isCpRequest = $request->isCpRequest();

        /**
         * Starting a sign-in abandons any unfinished connection, so its callback can't become one.
         * Its OAuth 2 `state` goes too, since an OAuth 1 provider wouldn't overwrite it, and a late callback could then pass as a sign-in.
         * Stateless sign-ins leave the connection's OAuth state alone, and their callbacks ignore it.
         */
        if (! $definition->stateless) {
            $request->session()->forget([OAuth::CONNECT_SESSION_KEY, 'state', 'code_verifier']);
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

    public function callback(Request $request, string $provider, OAuth $oauthManager, Users $users, Elements $elements): Response
    {
        abort_if(! $definition = $oauthManager->getProviderDefinition($provider), 404);

        $isCpRequest = $request->isCpRequest();

        try {
            $socialiteUser = $oauthManager->buildProvider($definition, $isCpRequest)->user();
            $identity = $oauthManager->resolveIdentity($definition, $socialiteUser);

            if ($connectRequest = $this->pullConnectRequest($request, $definition)) {
                try {
                    $user = $request->craftUser()?->asElement();

                    if ($user && ($authError = $this->auth->getMaintenanceAuthError($user, $isCpRequest))) {
                        return $this->connectFailedResponse(
                            $connectRequest,
                            $this->auth->getLoginFailureInfo($authError, $user)[1],
                        );
                    }

                    return $this->connectResponse($request, $connectRequest, $definition, $identity, $oauthManager);
                } catch (Throwable $e) {
                    return $this->connectFailedResponse($connectRequest, t('Authentication failed.'), $e);
                }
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
            if (($connectRequest = $this->pullConnectRequest($request, $definition)) !== null) {
                return $this->connectFailedResponse($connectRequest, t('Authentication failed.'), $e);
            }

            return $this->failedResponse($isCpRequest, t('Authentication failed.'), previous: $e);
        }
    }

    /**
     * @param  array{provider?: string, userId?: int, returnUrl?: string}  $connectRequest
     */
    private function connectResponse(
        Request $request,
        array $connectRequest,
        ProviderDefinition $definition,
        string $identity,
        OAuth $oauthManager,
    ): Response {
        if (($connectRequest['provider'] ?? null) !== $definition->handle) {
            return $this->connectFailedResponse($connectRequest, t('Authentication failed.'));
        }

        $user = $request->craftUser()?->asElement();

        if (! $user || $user->id !== (int) ($connectRequest['userId'] ?? 0)) {
            return $this->connectFailedResponse($connectRequest, t('Authentication failed.'));
        }

        $currentIdentity = $oauthManager->identityFor($user, $definition);

        if ($currentIdentity === $identity) {
            return $this->connectSuccessResponse($connectRequest, t('{provider} is already connected.', [
                'provider' => $definition->name,
            ]));
        }

        if ($currentIdentity !== null) {
            return $this->connectFailedResponse($connectRequest, t('Disconnect {provider} before connecting a different account.', [
                'provider' => $definition->name,
            ]));
        }

        $linkedUserId = $oauthManager->linkedUserId($definition, $identity);

        if ($linkedUserId !== null && $linkedUserId !== $user->id) {
            return $this->connectFailedResponse($connectRequest, t('{provider} is already connected to another user.', [
                'provider' => $definition->name,
            ]));
        }

        $oauthManager->linkIdentity($user, $definition, $identity);

        return $this->connectSuccessResponse($connectRequest, t('{provider} connected.', [
            'provider' => $definition->name,
        ]));
    }

    /**
     * Stateless providers can't be connected, and their provider-initiated sign-ins skip `redirect()`,
     * so their callbacks leave pending connections alone.
     *
     * @return array{provider?: string, userId?: int, returnUrl?: string}|null
     */
    private function pullConnectRequest(Request $request, ProviderDefinition $definition): ?array
    {
        if ($definition->stateless) {
            return null;
        }

        $connectRequest = $request->session()->pull(OAuth::CONNECT_SESSION_KEY);

        return is_array($connectRequest) ? $connectRequest : null;
    }

    /**
     * @param  array{returnUrl?: string}  $connectRequest
     */
    private function connectSuccessResponse(array $connectRequest, string $message): Response
    {
        Flash::success($message);

        return $this->connectReturnResponse($connectRequest);
    }

    /**
     * @param  array{returnUrl?: string}  $connectRequest
     */
    private function connectFailedResponse(
        array $connectRequest,
        string $message,
        ?Throwable $previous = null,
    ): Response {
        if ($previous) {
            Log::warning($message, [__METHOD__, 'exception' => $previous]);
        }

        Flash::error($message);

        return $this->connectReturnResponse($connectRequest);
    }

    /**
     * Connections started from the site return to the URL they stored, and
     * those started from the control panel return to My Account.
     *
     * @param  array{returnUrl?: string}  $connectRequest
     */
    private function connectReturnResponse(array $connectRequest): Response
    {
        $returnUrl = $connectRequest['returnUrl'] ?? null;

        return is_string($returnUrl)
            ? redirect($returnUrl)
            : to_action([SignInProvidersController::class, 'index']);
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
