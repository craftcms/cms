<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use Closure;
use CraftCms\Cms\Auth\AuthenticationViews;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Concerns\PadsEnumerationSensitiveResponses;
use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Enums\LoginMethod;
use CraftCms\Cms\Auth\Events\InvalidUserToken;
use CraftCms\Cms\Auth\LoginMethods;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Events\EmailVerified;
use CraftCms\Cms\User\Events\UserEmailVerifying;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Inertia\Response as InertiaResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\craftAuth;

/**
 * @since 6.0.0
 */
abstract readonly class AuthenticationController
{
    use PadsEnumerationSensitiveResponses;
    use RespondsWithFlash;

    public function __construct(
        protected GeneralConfig $generalConfig,
        protected AuthMethods $auth,
        protected AuthenticationViews $views,
    ) {}

    protected function completeLogin(Request $request, CraftUser $user, bool $remember): Response
    {
        craftAuth()->loginUsingId($user->getAuthIdentifier(), $remember);

        return $this->handleSuccessfulLogin($request, $user);
    }

    protected function handleSuccessfulLogin(Request $request, CraftUser $user): Response
    {
        $returnUrl = URL::returnUrl();
        $userElement = $user->asElement();

        if ($request->wantsJson()) {
            return $this->asModelSuccess($userElement, modelName: 'user', data: [
                'returnUrl' => $returnUrl,
            ]);
        }

        return $this->redirectToPostedUrl($userElement, $returnUrl);
    }

    protected function finalizeLogin(
        Request $request,
        CraftUser $user,
        bool $remember,
        bool $skipTwoFactor = false,
        ?CraftUser $loginUser = null,
    ): Response {
        $loginUser ??= $user;

        if (! $skipTwoFactor && ! $this->generalConfig->security->disable2fa && $this->auth->hasActiveMethod($user)) {
            $this->auth->setUser($user, $remember, $loginUser);

            if ($request->isCpRequest()) {
                return cp_redirect(CpAuthPath::TwoFactorChallenge->value);
            }

            if (! $request->wantsJson()) {
                if (! $loginPath = $this->generalConfig->routing->getLoginPath()) {
                    $this->auth->setUser(null);
                    throw new RuntimeException('User requires two-step verification, but the loginPath config setting is disabled.');
                }

                return redirect(\CraftCms\Cms\Support\Url::siteUrl($loginPath, array_filter([
                    'verify' => 1,
                    'returnUrl' => $this->getPostedRedirectUrl($user) ?? URL::returnUrl(),
                ])));
            }

            return redirect()->action([TwoFactorAuthenticationController::class, 'showForm']);
        }

        return $this->completeLogin($request, $loginUser, $remember);
    }

    protected function handleLoginFailure(Request $request, ?AuthError $authError = null, ?CraftUser $user = null): Response
    {
        [$authError, $message] = $this->auth->getLoginFailureInfo($authError, $user);

        event(new Failed(
            guard: Cms::config()->security->getAuthGuard(),
            user: $user,
            credentials: $request->only('loginName', 'password'),
        ));

        // Pad the response time after the `Failed` listeners have run, so it doesn't reveal whether the account
        // exists, or whether this attempt locked it and sent an email
        $this->padEnumerationSensitiveResponse($request);

        return $this->asFailure($message, ['errorCode' => $authError?->value]);
    }

    /**
     * @param  array<string, mixed>|null  $inertiaProps
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $data
     */
    protected function renderViewWithFallback(string $inertiaComponent, ?array $inertiaProps = null, array|Closure $data = []): View|InertiaResponse|Response
    {
        return $this->views->render(
            request: request(),
            inertiaComponent: $inertiaComponent,
            inertiaProps: $inertiaProps,
            templateData: $data,
        );
    }

    /** @return Response|array{User, string, string} */
    protected function processTokenRequest(Request $request): Response|array
    {
        $request->validate([
            'uid' => ['required', 'string'],
            'code' => ['required', 'string'],
        ]);

        /** @var User|null $user */
        $user = User::find()
            ->uid($request->input('uid'))
            ->status(null)
            ->addSelect(['users.password'])
            ->one();

        if (! $user) {
            return $this->processInvalidToken($request);
        }

        // If someone is logged in and it’s not this person, log them out
        if ($request->craftUser() && $request->craftUser()->getCraftUserId() !== $user->id) {
            craftAuth()->logout();
        }

        event(new UserEmailVerifying($user));

        if (! $this->isValidCode($user, $request->input('code'))) {
            return $this->processInvalidToken($request, $user);
        }

        event(new EmailVerified($user));

        return [$user, $request->input('uid'), $request->input('code')];
    }

    /**
     * Returns whether a code from a token request is valid for the user.
     */
    protected function isValidCode(User $user, string $code): bool
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker(Cms::config()->security->getAuthPasswordBroker());

        return $broker->tokenExists($user, $code);
    }

    protected function processInvalidToken(Request $request, ?User $user = null): Response
    {
        event(new InvalidUserToken($user));

        if ($request->wantsJson()) {
            return $this->asFailure('InvalidVerificationCode');
        }

        // If they don't have a verification code at all, and they're already logged-in, just send them to the post-login URL
        if ($user && ! craftAuth()->guest()) {
            return redirect(URL::returnUrl());
        }

        if (! $request->isCpRequest()) {
            $path = Cms::config()->routing->getInvalidUserTokenPath() ?? Cms::config()->routing->getLoginPath();

            return redirect(\CraftCms\Cms\Support\Url::siteUrl(is_string($path) ? $path : ''));
        }

        return cp_redirect(CpAuthPath::Login->value);
    }

    protected function onAfterActivateUser(Request $request, User $user): ?Response
    {
        $this->maybeLoginUserAfterAccountActivation($user);

        if ($request->wantsJson()) {
            return $this->redirectUserToCp($user) ?? $this->redirectUserAfterAccountActivation($user);
        }

        return null;
    }

    protected function maybeLoginUserAfterAccountActivation(User $user): bool
    {
        // Activating an account doesn't count as signing in with a password when passwords aren't allowed
        if (! Cms::config()->users->autoLoginAfterAccountActivation || ! app(LoginMethods::class)->allows(LoginMethod::Password)) {
            return false;
        }

        return (bool) craftAuth()->loginUsingId($user->id);
    }

    protected function redirectUserToCp(User $user): ?Response
    {
        if (! $user->can('accessCp')) {
            return null;
        }

        $postCpLoginRedirect = Cms::config()->routing->getPostCpLoginRedirect();
        $url = \CraftCms\Cms\Support\Url::cpUrl($postCpLoginRedirect);

        return redirect($url);
    }

    protected function redirectUserAfterAccountActivation(User $user): Response
    {
        $activateAccountSuccessPath = Cms::config()->routing->getActivateAccountSuccessPath();
        $url = \CraftCms\Cms\Support\Url::siteUrl($activateAccountSuccessPath);

        return $this->redirectToPostedUrl($user, $url);
    }

    protected function redirectUserAfterEmailVerification(User $user): Response
    {
        $verifyEmailSuccessPath = Cms::config()->routing->getVerifyEmailSuccessPath();
        $url = \CraftCms\Cms\Support\Url::siteUrl($verifyEmailSuccessPath);

        return $this->redirectToPostedUrl($user, $url);
    }
}
