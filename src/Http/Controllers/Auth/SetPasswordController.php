<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Events\SettingPassword;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\User\Validation\UserRules;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password as PasswordFacade;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class SetPasswordController extends AuthenticationController
{
    public function show(Request $request, AuthMethods $auth): Response|View|InertiaResponse
    {
        // Without a link's uid and code, ask for the code from the email instead
        if ($this->wantsCodeForm($request)) {
            return $this->renderSetPasswordForm($request, uid: '', code: '', newUser: false);
        }

        if (! is_array($info = $this->processTokenRequest($request, VerificationPurpose::SetPassword))) {
            return $info;
        }

        /**
         * @var User $user
         * @var string $uid
         * @var string $code
         */
        [$user, $uid, $code] = $info;

        $auth->setRememberedUsername($user);

        return $this->renderSetPasswordForm($request, $uid, $code, ! $user->password);
    }

    private function renderSetPasswordForm(Request $request, string $uid, string $code, bool $newUser): Response|View|InertiaResponse
    {
        $data = [
            'code' => $code,
            'uid' => $uid,
            'loginName' => $uid === '' ? $this->codeLoginName($request, VerificationPurpose::SetPassword) : '',
            'useEmailAsUsername' => Cms::config()->users->useEmailAsUsername,
            'newUser' => $newUser,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        return $this->renderViewWithFallback(
            inertiaComponent: 'auth/SetPassword',
            inertiaProps: [
                ...$data,
                'action' => $request->isCpRequest() ? action([self::class, 'store']) : action_url('users/set-password'),
            ],
            data: $data,
        );
    }

    /**
     * @param  Users  $users  Unused, and kept so subclasses that override this with the 6.0.0-beta.3 signature still load.
     */
    public function store(Request $request, Users $users, Elements $elements): Response|View|InertiaResponse
    {
        $request->validate([
            ...$this->verificationRules($request),
            'newPassword' => ['required', Password::default()],
        ]);

        $user = $this->verifySubmission($request, VerificationPurpose::SetPassword);
        $user->newPassword = $request->input('newPassword');
        $user->ruleset->useScenario(UserRules::SCENARIO_PASSWORD);

        // Saving the password also revokes the user’s password reset link and code
        return $this->respondToSettingPassword(
            $request,
            $user,
            $elements->saveElement($user) ? PasswordFacade::PASSWORD_RESET : 'password.save_failed',
        );
    }

    /**
     * Gives SettingPassword listeners a chance to accept the link’s token another way, such as a token from a Craft 5
     * password reset email. A rejected typed code never reaches them; they only see a typed code when the password it
     * unlocked couldn’t be saved.
     */
    protected function respondToInvalidLink(Request $request, User $user): Response
    {
        return $this->respondToSettingPassword($request, $user, PasswordFacade::INVALID_TOKEN);
    }

    private function respondToSettingPassword(Request $request, User $user, string $status): Response
    {
        event($event = new SettingPassword($user, (string) $request->input('code'), (string) $request->input('newPassword'), $status));

        $status = $event->status;

        if ($status === 'password.save_failed') {
            if ($request->wantsJson()) {
                return $this->asFailure(
                    t('Couldn’t update password.'),
                    $user->errors()->get('newPassword'),
                );
            }

            throw ValidationException::withMessages([
                'newPassword' => $user->errors()->get('newPassword') ?: [t('Couldn’t update password.')],
            ]);
        }

        if ($status !== PasswordFacade::PASSWORD_RESET) {
            return $this->processInvalidToken($request, $user);
        }

        $users = app(Users::class);

        // If they're pending, try to activate them, and maybe treat this as an activation request
        if ($user->getStatus() === User::STATUS_PENDING) {
            try {
                $users->activateUser($user);
                if ($response = $this->onAfterActivateUser($request, $user)) {
                    return $response;
                }
            } catch (InvalidElementException) {
                // NBD
            }
        }

        if ($request->wantsJson()) {
            return $this->asSuccess(data: [
                'status' => $user->getStatus(),
            ]);
        }

        if ($request->isCpRequest()) {
            // Send them to the control panel login page by default
            $url = Url::cpUrl(CpAuthPath::Login->value);
        } else {
            // Send them to the 'setPasswordSuccessPath' by default
            $setPasswordSuccessPath = Cms::config()->routing->getSetPasswordSuccessPath();
            $url = Url::siteUrl($setPasswordSuccessPath);
        }

        return $this->redirectToPostedUrl($user, $url);
    }
}
