<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Health\Checks\CriticalUpdatesCheck;
use CraftCms\Cms\Health\Checks\DebugModeCheck;
use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/**
 * Registers health checks, which Craft runs on each check’s schedule and displays in the Health utility.
 *
 * ```php
 * public function boot(HealthCheckTypes $healthCheckTypes): void
 * {
 *     $healthCheckTypes->register(QueueRunningCheck::class);
 * }
 * ```
 *
 * @extends TypeRegistry<HealthCheckInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class HealthCheckTypes extends TypeRegistry
{
    protected const string CONTRACT = HealthCheckInterface::class;

    protected const array DEFAULT_TYPES = [
        CriticalUpdatesCheck::class,
        DebugModeCheck::class,
    ];

    /**
     * @return Collection<string, class-string<HealthCheckInterface>>
     */
    public function typesByHandle(): Collection
    {
        return $this->typesByIdentity();
    }

    /**
     * @return class-string<HealthCheckInterface>|null
     */
    public function getTypeByHandle(string $handle): ?string
    {
        return $this->typeByIdentity($handle);
    }

    /** @param class-string<HealthCheckInterface> $type */
    #[\Override]
    protected function identity(string $type): string
    {
        return $type::handle();
    }
}
