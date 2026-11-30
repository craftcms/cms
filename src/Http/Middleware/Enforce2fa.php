<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class Enforce2fa
{
    public function __construct(
        private GeneralConfig $generalConfig,
        private AuthMethods $auth,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->generalConfig->security->disable2fa) {
            return $next($request);
        }

        if (! $user = $request->craftUser()) {
            return $next($request);
        }

        /** @var User $user */
        if ($this->auth->is2faRequired($user) && ! $this->auth->hasActiveMethod($user)) {
            if ($request->expectsJson()) {
                return new JsonResponse([
                    'message' => t('Your account requires two-step verification. Please enable one of these methods before proceeding.'),
                    'twoFactorSetupRequired' => true,
                ], 403);
            }

            TemplateMode::set(TemplateMode::Cp);

            $response = response()->view('_special/setup-2fa');
            ResponseHeaders::setNoCacheHeaders($response);

            return $response;
        }

        return $next($request);
    }
}
