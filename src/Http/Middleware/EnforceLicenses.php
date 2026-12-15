<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Shared\Enums\LicenseKeyStatus;
use CraftCms\Cms\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Uri;
use Inertia\Inertia;

/**
 * @since 6.0.0
 */
readonly class EnforceLicenses
{
    public function __construct(
        private License $license,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        // Only full page loads get the licensing screen. Action requests pass, so
        // the screen itself can refresh the license info and set the shun cookie.
        if (! $request->craftUser() || $request->isActionRequest()) {
            return $next($request);
        }

        if (Edition::canTest()) {
            return $next($request);
        }

        $licenseIssues = $this->license->issues([
            LicenseKeyStatus::Trial->value,
            LicenseKeyStatus::Astray->value,
            'wrong_edition',
        ]);

        if (empty($licenseIssues)) {
            return $next($request);
        }

        $hash = $this->license->issuesHash($licenseIssues);
        $data = $this->license->shunCookieData($request);

        // the cookie is only valid if it's for the same set of issues we're currently seeing
        if ($data && $data['hash'] !== $hash) {
            $data = null;
        }

        // if the cookie was created earlier today, let them pass
        if ($data && $data['timestamp']->isToday()) {
            return $next($request);
        }

        $consoleUrl = rtrim(Api::craftIdEndpoint(), '/');
        $cartUrl = Uri::of("$consoleUrl/cart/new")
            ->withQuery(['items' => array_map(fn (array $issue): ?array => $issue[2], $licenseIssues)])
            ->value();

        $duration = match ($data['count'] ?? 0) {
            0 => 21,
            1 => 34,
            2 => 55,
            3 => 89,
            4 => 144,
            5 => 233,
            6 => 377,
            7 => 610,
            8 => 987,
            default => 1597,
        };

        $response = Inertia::render('licensing/Issues', [
            'issues' => array_map(fn (array $issue): string => $issue[1], $licenseIssues),
            'hash' => $hash,
            'cartUrl' => $cartUrl,
            'duration' => $duration,
        ])->toResponse($request);

        $response->setStatusCode(402);
        ResponseHeaders::setNoCacheHeaders($response);

        return $response;
    }
}
