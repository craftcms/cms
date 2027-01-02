<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Enums\LoginMethod;
use CraftCms\Cms\Auth\Events\LoginUserRetrieved;
use CraftCms\Cms\Auth\Events\LoginUserRetrieving;
use CraftCms\Cms\Auth\Impersonation;
use CraftCms\Cms\Auth\LoginMethods;
use CraftCms\Cms\Auth\LoginRateLimiter;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;
use Tpetry\QueryExpressions\Function\String\Lower;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\site_url;

/**
 * @since 6.0.0
 */
readonly class LoginController extends AuthenticationController
{
    public function showLogin(Request $request, GeneralConfig $generalConfig, AuthMethods $authMethods, OAuth $oauth, LoginMethods $loginMethods): Response|View|\Inertia\Response
    {
        // see if they're already logged in, unless this is a preview request
        // (see https://github.com/craftcms/cms/discussions/19360)
        if (! $request->isPreview() && ($user = $request->craftUser())) {
            return $this->handleSuccessfulLogin($request, $user);
        }

        // should we be showing the 2FA form?
        if ($request->input('verify')) {
            $params = array_filter(['returnUrl' => $request->query('returnUrl')]);

            return redirect($request->isCpRequest()
                ? cp_url(CpAuthPath::TwoFactorChallenge->value, $params)
                : site_url(CpAuthPath::TwoFactorChallenge->value, $params));
        }

        $methods = array_map(fn (LoginMethod $method): string => $method->value, $loginMethods->get());
        $showOAuth = $loginMethods->allows(LoginMethod::OAuth);

        return $this->renderViewWithFallback(
            inertiaComponent: 'auth/Login',
            inertiaProps: [
                'username' => $generalConfig->security->rememberUsernameDuration ? $authMethods->getRememberedUsername() : '',
                'loginMethods' => $methods,
                'oauthLoginButtons' => fn (): array => $showOAuth ? array_map(
                    static fn (HtmlString $button): string => (string) $button,
                    $oauth->getLoginButtons(),
                ) : [],
                'action' => $request->isCpRequest() ? route('craft.cp.login.attempt') : action_url('users/login'),
                'showResetPasswordForm' => $loginMethods->allows(LoginMethod::Password) && $request->boolean('resetPassword'),
            ],
            // Closures, so only the view that renders builds the buttons.
            // HtmlString buttons print in Twig without the `raw` filter.
            data: fn (): array => [
                'action' => $request->isCpRequest() ? route('craft.cp.login.attempt') : action_url('users/login'),
                'loginMethods' => $methods,
                'oauthLoginButtons' => $showOAuth ? $oauth->getLoginButtons() : [],
            ],
        );
    }

    /**
     * Redirects the user to the default post-login URL.
     */
    public function redirect(): Response
    {
        return redirect(URL::defaultReturnUrl());
    }

    public function attemptLogin(Request $request, Impersonation $impersonation, LoginRateLimiter $loginRateLimiter, LoginMethods $loginMethods): Response
    {
        abort_unless($loginMethods->allows(LoginMethod::Password), 403, 'Password sign-in isn’t available.');

        $request->validate([
            'loginName' => [
                'required',
                'string',
                Rule::when($this->generalConfig->users->useEmailAsUsername, 'email'),
            ],
            'password' => Password::required(),
            'rememberMe' => ['nullable'],
        ]);

        /**
         * @var EloquentUserProvider $provider
         */
        $provider = craftAuth()->getProvider();

        $user = $this->retrieveLoginUser($request->input('loginName'));

        return new Timebox()->call(function () use ($request, $provider, $user, $impersonation, $loginRateLimiter): Response {
            if (! $user || $user->getAuthPassword() === null) {
                return $this->handleLoginFailure($request, AuthError::InvalidCredentials);
            }

            if (! $this->auth->authenticate($user, ['password' => $request->input('password')])) {
                return $this->handleLoginFailure($request, $this->auth->authError, $user);
            }

            $passwordVerified = $this->auth->passwordVerified;
            $loginRateLimiter->clear($request);

            if (
                config('hashing.rehash_on_login', true) &&
                $user instanceof Model &&
                (
                    $passwordVerified ||
                    // A `UserAuthenticating` listener skipped the password check, so only save a new hash for the password the user already has.
                    // Hashes from another algorithm can't be checked, and the hasher throws for them.
                    (Hash::needsRehash($user->getAuthPassword()) && rescue(fn () => Hash::check($request->input('password'), $user->asElement()->getAuthPassword()), false, false))
                )
            ) {
                $provider->rehashPasswordIfRequired($user, ['password' => $request->input('password')]);
            }

            $loginUser = $user;
            $remember = $request->boolean('rememberMe');

            if ($impersonation->isImpersonating()) {
                $loginUser = $request->craftUser() ?? $user;
                $remember = false;
            }

            return $this->finalizeLogin(
                $request,
                $user,
                $remember,
                loginUser: $loginUser,
            );
        }, 30_000);
    }

    private function retrieveLoginUser(string $loginName): ?CraftUser
    {
        event($retrieving = new LoginUserRetrieving($loginName));

        $user = $retrieving->user ?? User::query()
            ->where(function (Builder $query) use ($loginName): void {
                $loginName = mb_strtolower($loginName);

                $query->where(new Lower('username'), $loginName)
                    ->orWhere(new Lower('email'), $loginName);
            })
            ->first();

        event($retrieved = new LoginUserRetrieved($loginName, $user));

        return $retrieved->user;
    }

    public function logout(Request $request): Response
    {
        $request->session()->forget('url.intended');

        craftAuth()->logout();

        if ($request->wantsJson()) {
            return $this->asSuccess();
        }

        // Redirect to the login page if this is a control panel request
        if ($request->isCpRequest()) {
            return redirect(cp_url(CpAuthPath::Login->value));
        }

        return redirect(site_url($this->generalConfig->routing->getPostLogoutRedirect()));
    }
}
