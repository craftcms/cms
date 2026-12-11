<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

use function CraftCms\Cms\t;

/**
 * Rejects 2FA challenge requests if the pending session is older than {@see TTL} seconds.
 *
 * Applied to the two-factor challenge form and both verification action routes.
 *
 * @since 6.0.0
 */
readonly class EnsureTwoFactorChallengeIsRecent
{
    /** Maximum number of seconds a pending 2FA session may remain open. */
    private const int TTL = 300;

    public function __construct(
        private GeneralConfig $generalConfig,
        private AuthMethods $auth,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $pendingAt = Session::get('user.pending_2fa_at');

        if ($pendingAt && now()->timestamp - $pendingAt <= self::TTL) {
            return $next($request);
        }

        $this->auth->setUser(null);

        $message = t('Your verification session has expired. Please sign in again.');

        if ($request->wantsJson()) {
            return new JsonResponse(['message' => $message], 419);
        }

        if ($request->isCpRequest()) {
            return redirect(Url::cpUrl(CpAuthPath::Login->value));
        }

        // Without a login path, there's nowhere on the site to send them, and the control panel's login URL would reveal `cpTrigger`
        if (! $loginPath = $this->generalConfig->routing->getLoginPath()) {
            abort(419, $message);
        }

        return redirect($loginPath);
    }
}
