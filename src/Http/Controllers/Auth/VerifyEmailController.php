<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Users;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class VerifyEmailController extends AuthenticationController
{
    public function show(Request $request): Response|View|InertiaResponse
    {
        // Without a link's uid and code, ask for the code from the email instead
        if ($this->wantsCodeForm($request)) {
            return $this->renderVerifyEmailForm($request, uid: '', code: '');
        }

        if (! is_array($info = $this->processTokenRequest($request, VerificationPurpose::VerifyEmail))) {
            return $info;
        }

        /** @var User $user */
        /** @var string $uid */
        /** @var string $code */
        [$user, $uid, $code] = $info;

        app(AuthMethods::class)->setRememberedUsername($user);

        return $this->renderVerifyEmailForm($request, $uid, $code);
    }

    private function renderVerifyEmailForm(Request $request, string $uid, string $code): Response|View|InertiaResponse
    {
        $data = [
            'uid' => $uid,
            'code' => $code,
            'loginName' => $uid === '' ? $this->codeLoginName($request, VerificationPurpose::VerifyEmail) : '',
            'useEmailAsUsername' => Cms::config()->users->useEmailAsUsername,
        ];

        return $this->renderViewWithFallback(
            inertiaComponent: 'auth/VerifyEmail',
            inertiaProps: [
                ...$data,
                'action' => $request->isCpRequest() ? action([self::class, 'store']) : action_url('users/verify-email'),
            ],
            data: $data,
        );
    }

    public function store(Request $request, Users $users): Response|View|InertiaResponse
    {
        $request->validate($this->verificationRules($request));

        $user = $this->verifySubmission($request, VerificationPurpose::VerifyEmail);
        $pending = $user->pending;

        // Do they have an unverified email?
        if ($user->unverifiedEmail) {
            try {
                $users->verifyEmailForUser($user);
            } catch (InvalidElementException) {
                return $this->renderViewWithFallback(
                    inertiaComponent: 'auth/EmailTaken',
                    data: ['email' => $user->unverifiedEmail],
                );
            }
        } elseif ($pending) {
            // No unverified email so just get on with activating their account
            $users->activateUser($user);
        } else {
            // Nothing left to verify, so the link and code have done their job
            $users->revokeVerification($user, VerificationPurpose::VerifyEmail);
        }

        if ($request->craftUser()) {
            Flash::success(t('Email verified'));
        }

        // Were they just activated?
        if ($pending && ($response = $this->onAfterActivateUser($request, $user)) !== null) {
            return $response;
        }

        return $this->redirectUserToCp($user) ?? $this->redirectUserAfterEmailVerification($user);
    }
}
