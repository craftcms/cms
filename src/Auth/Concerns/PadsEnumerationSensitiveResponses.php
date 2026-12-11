<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\Concerns;

use CraftCms\Cms\Cms;
use Illuminate\Http\Request;
use Illuminate\Support\Sleep;

/**
 * @internal
 *
 * @since 6.0.0
 */
trait PadsEnumerationSensitiveResponses
{
    /**
     * Delays the response until a random total time of 1 to 2 seconds since the request started, if
     * `preventUserEnumeration` is enabled, so the time spent on the request (such as sending an email) doesn’t
     * reveal whether an account exists.
     */
    protected function padEnumerationSensitiveResponse(Request $request): void
    {
        if (! Cms::config()->security->preventUserEnumeration) {
            return;
        }

        $start = (float) ($request->server('REQUEST_TIME_FLOAT') ?? microtime(true));
        $remaining = $start + random_int(1_000_000, 2_000_000) / 1_000_000 - microtime(true);

        if ($remaining > 0) {
            Sleep::usleep((int) ($remaining * 1_000_000));
        }
    }
}
