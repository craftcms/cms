<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Support\Arrayable;

use function CraftCms\Cms\t;

/**
 * @implements Arrayable<string, mixed>
 *
 * @since 6.0.0
 */
class UserSignInProvidersViewModel implements Arrayable
{
    public bool $readOnly = false;

    /** @var array<int, array{
     *     handle: string,
     *     name: string,
     *     icon: string|null,
     *     connected: bool,
     *     canConnect: bool,
     *     canDisconnect: bool,
     *     disabledReason: string|null,
     *     disconnectWarning: string|null,
     * }>
     */
    public array $providers;

    public function __construct(User $user, OAuth $oauth)
    {
        $this->providers = array_map(fn (array $provider): array => [
            ...Arr::except($provider, ['connectUrl', 'disconnectUrl']),
            'disconnectWarning' => $provider['canDisconnect'] ? t('Are you sure you want to disconnect {provider}?', [
                'provider' => $provider['name'],
            ]) : null,
        ], $oauth->getSignInProviders($user));
    }

    public function toArray(): array
    {
        return [
            'readOnly' => $this->readOnly,
            'providers' => $this->providers,
        ];
    }
}
