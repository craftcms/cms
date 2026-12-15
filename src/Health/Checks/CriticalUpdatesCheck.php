<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Checks;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Health\Notifications\CriticalUpdatesNotificationType;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Update\Data\Update;
use CraftCms\Cms\Update\Data\UpdateRelease;
use CraftCms\Cms\Update\Updates;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * Fails when Craft’s updates API marks a Craft or plugin release as critical.
 *
 * @since 6.0.0
 */
class CriticalUpdatesCheck extends HealthCheck
{
    public function __construct(
        private readonly Updates $updates,
        private readonly Plugins $plugins,
    ) {}

    public static function handle(): string
    {
        return 'craft:criticalUpdates';
    }

    public static function label(): string
    {
        return t('Critical updates');
    }

    public static function description(): ?string
    {
        return t('Checks whether Craft or a plugin has a critical update, such as a security fix.');
    }

    public static function notificationType(): ?string
    {
        return CriticalUpdatesNotificationType::class;
    }

    public function run(): HealthCheckResult
    {
        $updates = $this->updates->getUpdates(refresh: true);

        // Updates::getUpdates() returns empty data when the request fails, which doesn’t mean the updates were installed
        if ($updates->dateFetched === null) {
            throw new RuntimeException(t('Craft’s updates API couldn’t be reached.'));
        }

        $packages = [];

        foreach (['craft' => $updates->cms, ...$updates->plugins] as $handle => $update) {
            $versions = array_map(
                static fn (UpdateRelease $release): string => $release->version,
                array_values(array_filter($update->releases, static fn (UpdateRelease $release): bool => $release->isCritical($update))),
            );

            if ($versions !== []) {
                $packages[] = sprintf('%s %s', $this->name((string) $handle, $update), implode(', ', $versions));
            }
        }

        if ($packages === []) {
            return HealthCheckResult::passed(t('No critical updates are available.'));
        }

        return HealthCheckResult::failed(
            t('Install these critical updates as soon as possible:')."\n\n".implode("\n", array_map(static fn (string $package): string => "- {$package}", $packages)),
            [new ActionItem()->label(t('View updates'))->href(Url::cpUrl('utilities/updates'))],
        );
    }

    private function name(string $handle, Update $update): string
    {
        if ($handle === 'craft') {
            return 'Craft CMS';
        }

        return $this->plugins->getPlugin($handle)->name ?? ($update->packageName ?: $handle);
    }
}
