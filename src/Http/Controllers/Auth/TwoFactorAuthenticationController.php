<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Auth;

use CraftCms\Cms\Auth\AuthenticationViews;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Impersonation;
use CraftCms\Cms\Auth\Methods\AuthMethodInterface;
use CraftCms\Cms\Auth\Methods\RecoveryCodes;
use CraftCms\Cms\Auth\Methods\TOTP;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\HtmlStack;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Response as InertiaResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\site_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class TwoFactorAuthenticationController
{
    use RespondsWithFlash;

    public function __construct(
        private GeneralConfig $generalConfig,
    ) {}

    public function showForm(Request $request, AuthMethods $auth, Impersonation $impersonation, HtmlStack $HtmlStack, AuthenticationViews $views): Response|View|InertiaResponse
    {
        $user = $impersonation->getImpersonator()
            ?? User::find()->id($request->session()->get('user.id'))->first();

        if (! $user) {
            if ($request->isSiteRequest()) {
                if (! $loginPath = $this->generalConfig->routing->getLoginPath()) {
                    throw new RuntimeException('The loginPath config setting is disabled.');
                }

                return redirect($loginPath);
            }

            return cp_redirect(CpAuthPath::Login->value);
        }

        $activeMethods = $auth->getActiveMethods($user);
        $methodHandle = $request->input('method');

        if ($methodHandle) {
            abort_unless(is_string($methodHandle), 400, 'Invalid method handle.');

            /** @var AuthMethodInterface|null $method */
            $method = $activeMethods->first(
                fn (AuthMethodInterface $method): bool => $method::handle() === $methodHandle,
            );

            abort_if(! $method, 400, 'Invalid method handle: '.$methodHandle);

            $activeMethods = $activeMethods->filter(fn ($m): bool => $m !== $method)->values();
        } else {
            abort_if($activeMethods->isEmpty(), 400, 'User has no active two-step verification methods.');

            $method = $activeMethods->first();
        }

        $returnUrl = $request->input('returnUrl');

        if ($returnUrl) {
            abort_unless(is_string($returnUrl), 400, 'Invalid return URL.');

            $returnUrl = preg_replace('/[\t\r\n]/', '', trim($returnUrl));
            if (Str::startsWith(Str::lower($returnUrl), 'javascript:')) {
                $returnUrl = null;
            }
        }

        if (! $returnUrl) {
            if ($request->isCpRequest()) {
                // explicitly set the default return URL here, since checkPermission('accessCp') will be false
                $defaultReturnUrl = \CraftCms\Cms\Support\Url::cpUrl($this->generalConfig->routing->getPostCpLoginRedirect());
            } else {
                $defaultReturnUrl = \CraftCms\Cms\Support\Url::siteUrl($this->generalConfig->routing->getPostLoginRedirect());
            }

            $returnUrl = URL::returnUrl($defaultReturnUrl);
        }

        $html = TemplateMode::with(
            TemplateMode::Cp,
            fn () => $method->getAuthFormHtml($returnUrl),
        );

        $authFormData = [
            'authMethod' => $method::class,
            'otherMethods' => $activeMethods
                ->filter(fn (AuthMethodInterface $authMethod): bool => $authMethod::handle() !== $method::handle())
                ->map(function (AuthMethodInterface $method) use ($request, $returnUrl): array {
                    $params = ['method' => $method::handle(), 'returnUrl' => $returnUrl];

                    return [
                        'name' => $method::displayName(),
                        'handle' => $method::handle(),
                        'url' => $request->isCpRequest()
                            ? cp_url(CpAuthPath::TwoFactorChallenge->value, $params)
                            : site_url(CpAuthPath::TwoFactorChallenge->value, $params),
                    ];
                })->values(),
            'authForm' => $html,
            'returnUrl' => $returnUrl,
        ];

        if ($request->wantsJson()) {
            return new JsonResponse([
                ...$authFormData,
                'headHtml' => $HtmlStack->headHtml(),
                'bodyHtml' => $HtmlStack->bodyHtml(),
            ]);
        }

        return $views->render($request, 'auth/Login', templateData: [
            'authFormData' => $authFormData,
            'action' => $request->isCpRequest() ? route('craft.cp.login.attempt') : action_url('users/login'),
        ]);
    }

    public function verify(Request $request, AuthMethods $auth): Response
    {
        $request->validate([
            'code' => ['required', 'string'],
        ]);

        $code = $request->input('code');

        if (! $auth->verifyMethod(TOTP::class, $code)) {
            return $this->asFailure($auth->getAuthMethodErrorMessage());
        }

        return $this->asSuccess(t('Verification successful.'));
    }

    public function verifyRecoveryCode(Request $request, AuthMethods $auth): Response
    {
        $request->validate([
            'code' => ['required', 'string'],
        ]);

        $code = $request->input('code');

        if (! $auth->verifyMethod(RecoveryCodes::class, $code)) {
            return $this->asFailure($auth->getAuthMethodErrorMessage(t('Invalid recovery code.')));
        }

        return $this->asSuccess(t('Verification successful.'));
    }
}
