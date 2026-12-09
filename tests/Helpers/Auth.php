<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Support\Sleep;

/**
 * Fakes sleeping, and records when a padded response would have been sent.
 *
 * @return object{respondedAt: float|null}
 */
function fakeResponsePadding(): object
{
    $padding = new class
    {
        public ?float $respondedAt = null;
    };

    Sleep::fake();
    Sleep::whenFakingSleep(function (CarbonInterval $duration) use ($padding): void {
        $padding->respondedAt = max($padding->respondedAt ?? 0, microtime(true) + $duration->totalMicroseconds / 1_000_000);
    });

    return $padding;
}
