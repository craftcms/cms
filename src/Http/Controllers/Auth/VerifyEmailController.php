<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\User\Elements\User;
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
        if (! is_array($info = $this->processTokenRequest($request))) {
            return $info;
        }

        /** @var User $user */
        /** @var string $uid */
        /** @var string $code */
        [$user, $uid, $code] = $info;

        app(AuthMethods::class)->setRememberedUsername($user);
        // The page carries a one-time verification code.
        ResponseHeaders::cacheControl()->preventCaching();

        // Send them to the set verify-email template
        return $this->renderViewWithFallback(
            inertiaComponent: 'auth/VerifyEmail',
            inertiaProps: [
                'uid' => $uid,
                'code' => $code,
                'action' => $request->isCpRequest() ? route('craft.cp.verify-email.store') : action_url('users/verify-email'),
            ],
            data: [
                'uid' => $uid,
                'code' => $code,
            ],
        );
    }

    public function store(Request $request, Users $users): Response|View|InertiaResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            'uid' => ['required', 'string'],
        ]);

        $user = $users->getUserByUid($request->input('uid'));

        abort_if(! $user, 400, 'Invalid user UUID: '.$request->input('uid'));

        if (! $this->isValidCode($user, $request->input('code'))) {
            return $this->processInvalidToken($request, $user);
        }

        // Suspended users stay suspended until someone lifts the suspension, so don't activate them
        $pending = $user->pending && ! $user->suspended;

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

    protected function isValidCode(User $user, string $code): bool
    {
        return app(Users::class)->isEmailVerificationCodeValid($user, $code);
    }
}
