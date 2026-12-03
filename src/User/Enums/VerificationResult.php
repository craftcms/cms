<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Enums;

/**
 * Why an emailed verification code wasn’t accepted.
 *
 * Wrong, expired and missing codes and unknown users share one result, so the response doesn’t say which.
 *
 * @since 6.0.0
 */
enum VerificationResult
{
    case Invalid;

    case TooManyAttempts;
}
