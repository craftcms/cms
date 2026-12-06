<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;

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
        // Action requests pass through, so the setup screen can reach the
        // endpoints it needs to set up a method.
        if ($this->generalConfig->security->disable2fa || $request->isActionRequest()) {
            return $next($request);
        }

        if (! $user = $request->craftUser()) {
            return $next($request);
        }

        /** @var User $user */
        if ($this->auth->is2faRequired($user) && ! $this->auth->hasActiveMethod($user)) {
            TemplateMode::set(TemplateMode::Cp);

            $response = response()->view('_special/setup-2fa');
            ResponseHeaders::setNoCacheHeaders($response);

            return $response;
        }

        return $next($request);
    }
}
