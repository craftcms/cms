<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuth\Exceptions;

use CraftCms\Cms\Auth\OAuth\Data\ProviderDefinition;
use Throwable;

/**
 * Thrown when an OAuth provider has no client ID or client secret, such as when
 * the environment variable it references isn't set.
 *
 * @since 6.0.0
 */
class MissingProviderCredentialsException extends ProviderConfigurationException
{
    /**
     * @param  string[]  $missing  The missing settings, such as `clientId`.
     */
    public static function forProvider(ProviderDefinition $provider, array $missing, ?Throwable $previous = null): self
    {
        return new self(sprintf(
            'OAuth provider [%s] is missing [%s].',
            $provider->handle,
            implode(', ', $missing ?: ['clientId', 'clientSecret']),
        ), previous: $previous);
    }
}
