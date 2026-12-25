<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update;

use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Support\Facades\Event;

/**
 * Turns the system’s maintenance mode on and off, as the General settings do.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class Maintenance
{
    /**
     * The payload key that marks maintenance mode as turned on by an update.
     */
    private const string UPDATE_KEY = 'craftUpdate';

    /**
     * The payload key that marks maintenance mode as turned on by a migration run.
     */
    private const string MIGRATE_KEY = 'craftMigrate';

    public function __construct(
        private MaintenanceMode $maintenanceMode,
        private ProjectConfig $projectConfig,
    ) {}

    public function isEnabled(): bool
    {
        return $this->maintenanceMode->active();
    }

    /**
     * The number of seconds clients are told to wait before retrying, from the General settings.
     */
    public function retryDuration(): ?int
    {
        $retryDuration = $this->projectConfig->get('system.retryDuration');

        return $retryDuration === null ? null : (int) $retryDuration;
    }

    /**
     * Turns maintenance mode on or off. Turning it on while it’s already on only updates the retry duration.
     */
    public function set(bool $enabled, ?int $retryDuration): void
    {
        $active = $this->maintenanceMode->active();

        if ($enabled) {
            $currentPayload = $active ? $this->maintenanceMode->data() : [];
            $payload = $currentPayload;
            // Turning it on here keeps it on after a running update or migration finishes
            unset($payload[self::UPDATE_KEY], $payload[self::MIGRATE_KEY]);

            if ($retryDuration === null) {
                unset($payload['retry']);
            } else {
                $payload['retry'] = $retryDuration;
            }

            if ($active && $payload === $currentPayload) {
                return;
            }

            $this->maintenanceMode->activate($payload);

            if (! $active) {
                Event::dispatch(new MaintenanceModeEnabled);
            }

            return;
        }

        if (! $active) {
            return;
        }

        $this->maintenanceMode->deactivate();
        Event::dispatch(new MaintenanceModeDisabled);
    }

    /**
     * Turns maintenance mode on for an update. If it’s already on, it stays as it is.
     */
    public function startUpdate(): void
    {
        if (! $this->maintenanceMode->active()) {
            $this->maintenanceMode->activate([self::UPDATE_KEY => true]);
        }
    }

    /**
     * Turns maintenance mode off if an update turned it on. Maintenance mode an admin turned on
     * stays on.
     */
    public function finishUpdate(): void
    {
        if ($this->maintenanceMode->active() && ($this->maintenanceMode->data()[self::UPDATE_KEY] ?? false)) {
            $this->maintenanceMode->deactivate();
        }
    }

    /**
     * Whether maintenance mode was turned on by a migration run, rather than by an admin or an update.
     */
    public function isDownForMigrations(): bool
    {
        return $this->maintenanceMode->active() && ($this->maintenanceMode->data()[self::MIGRATE_KEY] ?? false);
    }

    /**
     * Marks maintenance mode as turned on by a migration run, so a later successful run can turn it
     * back off if this run fails before it gets the chance.
     */
    public function markDownForMigrations(): void
    {
        if ($this->maintenanceMode->active()) {
            $this->maintenanceMode->activate([...$this->maintenanceMode->data(), self::MIGRATE_KEY => true]);
        }
    }
}
