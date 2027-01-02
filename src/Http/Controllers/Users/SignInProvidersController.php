<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Users;

use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Auth\Impersonation;
use CraftCms\Cms\Auth\OAuth\Data\ProviderDefinition;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\UserSignInProvidersViewModel;
use CraftCms\Cms\User\EditUserScreens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class SignInProvidersController
{
    use ConfirmsPasswords;
    use EditUserTrait;
    use RespondsWithFlash;

    public function __construct(
        private OAuth $oauth,
        private Impersonation $impersonation,
    ) {}

    public function index(Request $request): CpScreenResponse
    {
        abort_if($this->oauth->getProviderDefinitions()->isEmpty(), 404);

        if (! $currentUser = $request->craftUser()) {
            abort(401);
        }

        $user = $currentUser->asElement();

        return $this->asEditUserScreen($user, EditUserScreens::SIGN_IN_PROVIDERS)
            ->inertiaPage('users/SignInProviders', new UserSignInProvidersViewModel($user, $this->oauth));
    }

    public function connect(Request $request, string $provider): JsonResponse
    {
        $this->requireConfirmedPassword(t('An elevated session is required to connect a sign-in provider.'));

        return new JsonResponse([
            'url' => $this->startConnection($request, $provider, null),
        ]);
    }

    /**
     * Connects a sign-in provider from the site, for the handle in the `provider` param.
     */
    public function connectFromSite(Request $request): Response
    {
        if (! $this->isPasswordConfirmed()) {
            return $this->elevatedSessionRequired($request, t('An elevated session is required to connect a sign-in provider.'));
        }

        $url = $this->startConnection(
            $request,
            $this->postedProvider($request),
            // The site's own URL, since My Account's would reveal `cpTrigger`
            $this->getPostedRedirectUrl() ?? url()->previous(),
        );

        return $request->expectsJson() ? new JsonResponse(['url' => $url]) : redirect()->away($url);
    }

    public function destroy(Request $request, string $provider): Response
    {
        $this->requireConfirmedPassword(t('An elevated session is required to disconnect a sign-in provider.'));

        return $this->disconnect($request, $provider, action([self::class, 'index']));
    }

    /**
     * Disconnects a sign-in provider from the site, for the handle in the `provider` param.
     */
    public function disconnectFromSite(Request $request): Response
    {
        if (! $this->isPasswordConfirmed()) {
            return $this->elevatedSessionRequired($request, t('An elevated session is required to disconnect a sign-in provider.'));
        }

        return $this->disconnect($request, $this->postedProvider($request), null);
    }

    /**
     * Records the connection request for `OAuthController::callback()`, and returns the provider’s authorization URL.
     *
     * @param  string|null  $returnUrl  Where the site callback should go, or `null` for a control panel connection, which returns to My Account.
     */
    private function startConnection(Request $request, string $handle, ?string $returnUrl): string
    {
        // An impersonator mustn't connect an account they could use to sign in as the user later
        abort_if($this->impersonation->hasImpersonationSession(), 403, 'Sign-in providers can’t be connected while impersonating another user.');

        if (! $currentUser = $request->craftUser()) {
            abort(401);
        }

        $definition = $this->providerDefinition($handle);

        if ($definition->stateless) {
            abort(422, t('This OAuth provider cannot be connected to an account.'));
        }

        $isCpRequest = $returnUrl === null;
        $connectRequest = [
            'provider' => $definition->handle,
            'userId' => $currentUser->getCraftUserId(),
        ];

        if ($returnUrl !== null) {
            $connectRequest['returnUrl'] = $returnUrl;
        }

        $request->session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);

        return $this->oauth->buildProvider($definition, $isCpRequest)->redirect()->getTargetUrl();
    }

    /**
     * @param  string|null  $redirect  Where to go, unless a `redirect` param was posted.
     */
    private function disconnect(Request $request, string $handle, ?string $redirect): Response
    {
        if (! $currentUser = $request->craftUser()) {
            abort(401);
        }

        $definition = $this->providerDefinition($handle);
        $user = $currentUser->asElement();

        if (! $this->oauth->canUnlinkIdentity($user, $definition)) {
            return $this->asFailure(t('You can’t disconnect {provider} because it’s the only way to sign in to your account.', [
                'provider' => $definition->name,
            ]));
        }

        $this->oauth->unlinkIdentity($user, $definition);

        return $this->asSuccess(t('{provider} disconnected.', [
            'provider' => $definition->name,
        ]), redirect: $redirect);
    }

    private function providerDefinition(string $handle): ProviderDefinition
    {
        abort_if(! $definition = $this->oauth->getProviderDefinition($handle), 404);

        return $definition;
    }

    private function postedProvider(Request $request): string
    {
        return $request->validate(['provider' => ['required', 'string']])['provider'];
    }

    /**
     * JSON clients get a 423 response, which prompts them to start an
     * elevated session. Forms go back with an error, so the template can
     * ask the user to sign in again.
     */
    private function elevatedSessionRequired(Request $request, string $message): Response
    {
        abort_if($request->expectsJson(), 423, $message);

        return $this->asFailure($message);
    }
}
