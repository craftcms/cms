<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthenticationViews;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Events\InvalidUserToken;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Enums\VerificationResult;
use CraftCms\Cms\User\Events\EmailVerified;
use CraftCms\Cms\User\Events\UserEmailVerifying;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\User\VerificationCodes;
use Illuminate\Auth\Events\Failed;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Response as InertiaResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
abstract readonly class AuthenticationController
{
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

            if (! $request->isCpRequest() && ! $request->wantsJson()) {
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

        return $this->asFailure($message, ['errorCode' => $authError?->value]);
    }

    /**
     * @param  array<string, mixed>|null  $inertiaProps
     * @param  array<string, mixed>  $data
     */
    protected function renderViewWithFallback(string $inertiaComponent, ?array $inertiaProps = null, array $data = []): View|InertiaResponse|Response
    {
        return $this->views->render(
            request: request(),
            inertiaComponent: $inertiaComponent,
            inertiaProps: $inertiaProps,
            templateData: $data,
        );
    }

    /**
     * Checks the `uid` and token from an emailed link.
     *
     * @param  VerificationPurpose  $purpose  What the link was sent for, which decides where its token is stored. It
     *                                        defaults to password resets, which is all this checked before 6.0.0-beta.4.
     * @return Response|array{User, string, string}
     */
    protected function processTokenRequest(Request $request, VerificationPurpose $purpose = VerificationPurpose::SetPassword): Response|array
    {
        $request->validate([
            'uid' => ['required'],
            'code' => ['required'],
        ]);

        $user = $this->findUserByUid($request->input('uid'));

        if (! $user) {
            return $this->processInvalidToken($request);
        }

        // If someone is logged in and it’s not this person, log them out
        if ($request->craftUser() && $request->craftUser()->getCraftUserId() !== $user->id) {
            craftAuth()->logout();
        }

        event(new UserEmailVerifying($user));

        if (! app(Users::class)->isVerificationTokenValid($user, $purpose, $request->input('code'))) {
            return $this->processInvalidToken($request, $user);
        }

        event(new EmailVerified($user));

        return [$user, $request->input('uid'), $request->input('code')];
    }

    private function findUserByUid(string $uid): ?User
    {
        /** @var User|null */
        return User::find()
            ->uid($uid)
            ->status(null)
            ->addSelect(['users.password'])
            ->one();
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

        // If the invalidUserTokenPath config setting is set, send them there
        if (! $request->isCpRequest()) {
            $url = Cms::config()->routing->getInvalidUserTokenPath() ?? Cms::config()->routing->getLoginPath();

            return redirect(\CraftCms\Cms\Support\Url::siteUrl($url));
        }

        return cp_redirect(CpAuthPath::Login->value);
    }

    /**
     * Returns whether a set-password or verify-email page request has no link token, so the page should ask for the
     * code from the email instead.
     */
    protected function wantsCodeForm(Request $request): bool
    {
        return ! $request->has('uid') && ! $request->has('code') && ! $request->wantsJson();
    }

    /**
     * Returns the login name to prefill on a code-entry form: the one in the query string, or the signed-in user’s
     * address the code was sent to.
     */
    protected function codeLoginName(Request $request, VerificationPurpose $purpose): string
    {
        $loginName = $request->query('loginName');

        if (is_string($loginName)) {
            return $loginName;
        }

        $user = $request->craftUser()?->asElement();

        if ($purpose === VerificationPurpose::VerifyEmail && $user?->unverifiedEmail) {
            return $user->unverifiedEmail;
        }

        return (string) $user?->email;
    }

    /**
     * Returns the validation rules for what verifySubmission() checks: a link’s `uid` and token, or a typed code with
     * the username or email it was sent for. A signed-in user can leave the username or email out.
     *
     * @return array<string, array<mixed>>
     */
    protected function verificationRules(Request $request): array
    {
        $signedIn = $request->craftUser() !== null;

        return [
            'code' => ['required', 'string'],
            'uid' => [Rule::requiredIf(! $signedIn && ! $request->filled('loginName')), 'nullable', 'string'],
            'loginName' => [Rule::requiredIf(! $signedIn && ! $request->filled('uid')), 'nullable', 'string'],
        ];
    }

    /**
     * Returns the user a set-password or verify-email submission verifies, after checking its link token or typed
     * code. Validate the request with verificationRules() first.
     *
     * A typed code that checks out fires the same email verification events as following a link. It stays valid
     * until whatever it unlocked is done, so a failed save doesn’t use it up.
     *
     * @throws HttpResponseException when the submission isn’t accepted, with respondToInvalidLink()’s or
     *                               rejectEmailedCode()’s response
     */
    protected function verifySubmission(Request $request, VerificationPurpose $purpose): User
    {
        if ($request->filled('uid')) {
            $user = $this->findUserByUid($request->input('uid'));
            abort_if(! $user, 400, 'Invalid user UUID: '.$request->input('uid'));

            if (! app(Users::class)->isVerificationTokenValid($user, $purpose, $request->input('code'))) {
                throw new HttpResponseException($this->respondToInvalidLink($request, $user));
            }

            return $user;
        }

        $codes = app(VerificationCodes::class);
        $signedInUser = $request->filled('loginName') ? null : $request->craftUser()?->asElement();
        $result = $signedInUser
            ? $codes->attemptForUser($signedInUser, $purpose, $request->input('code'))
            : $codes->attempt((string) $request->input('loginName'), $purpose, $request->input('code'));

        if (! $result instanceof User) {
            throw new HttpResponseException($this->rejectEmailedCode($result, $signedInUser));
        }

        event(new UserEmailVerifying($result));
        event(new EmailVerified($result));

        return $result;
    }

    /**
     * Responds to a submitted link whose token isn’t valid. An override may still accept the submission another way and
     * return a success response.
     */
    protected function respondToInvalidLink(Request $request, User $user): Response
    {
        return $this->processInvalidToken($request, $user);
    }

    /**
     * Responds to a typed-in verification code that wasn’t accepted, on the form it was typed into.
     */
    protected function rejectEmailedCode(VerificationResult $result, ?User $user = null): Response
    {
        event(new InvalidUserToken($user));

        [$message, $errorCode] = match ($result) {
            VerificationResult::TooManyAttempts => [t('Too many attempts. Try again later.'), 'TooManyAttempts'],
            VerificationResult::Invalid => [t('That code isn’t valid. Check it, or request a new one.'), 'InvalidVerificationCode'],
        };

        return $this->asFailure($message, [
            'errors' => ['code' => [$message]],
            'errorCode' => $errorCode,
        ]);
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
        if (! Cms::config()->users->autoLoginAfterAccountActivation) {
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
