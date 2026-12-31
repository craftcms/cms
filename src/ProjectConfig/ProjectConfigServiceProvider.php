<?php

declare(strict_types=1);

namespace CraftCms\Cms\ProjectConfig;

use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\Commands\ApplyCommand;
use CraftCms\Cms\ProjectConfig\Commands\CheckCommand;
use CraftCms\Cms\ProjectConfig\Commands\DiffCommand;
use CraftCms\Cms\ProjectConfig\Commands\ExportCommand;
use CraftCms\Cms\ProjectConfig\Commands\GetCommand;
use CraftCms\Cms\ProjectConfig\Commands\RebuildCommand;
use CraftCms\Cms\ProjectConfig\Commands\RemoveCommand;
use CraftCms\Cms\ProjectConfig\Commands\RepairCommand;
use CraftCms\Cms\ProjectConfig\Commands\SetCommand;
use CraftCms\Cms\ProjectConfig\Commands\TouchCommand;
use CraftCms\Cms\ProjectConfig\Commands\WriteCommand;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\Cms\Support\Facades\ImageTransforms;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\SiteGroups;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * @since 6.0.0
 */
class ProjectConfigServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        Event::listen(RequestHandled::class, function (): void {
            $this->flushProjectConfig();
        });

        Event::listen(CommandFinished::class, function (): void {
            $this->flushProjectConfig();
        });

        // A queue worker only finishes its command when it stops, and resets the project config before each job.
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function (JobProcessed|JobExceptionOccurred $event): void {
            if (! $event->job instanceof SyncJob) {
                $this->flushProjectConfig();
            }
        });
    }

    private function flushProjectConfig(): void
    {
        if (! Cms::isInstalled()) {
            return;
        }

        app(ProjectConfig::class)->flushChanges();
    }

    public function boot(ProjectConfig $projectConfig): void
    {
        $this->commands([
            ApplyCommand::class,
            CheckCommand::class,
            DiffCommand::class,
            ExportCommand::class,
            GetCommand::class,
            RepairCommand::class,
            SetCommand::class,
            RebuildCommand::class,
            RemoveCommand::class,
            TouchCommand::class,
            WriteCommand::class,
        ]);

        $projectConfig
            // System settings
            ->onAdd(ProjectConfig::PATH_SYSTEM, fn (ConfigEvent $event) => Cms::setDefaultTimezone($event->newValue['timeZone'] ?? config('app.timezone', 'UTC')))
            ->onUpdate(ProjectConfig::PATH_SYSTEM, fn (ConfigEvent $event) => Cms::setDefaultTimezone($event->newValue['timeZone'] ?? config('app.timezone', 'UTC')))
            ->onRemove(ProjectConfig::PATH_SYSTEM, fn () => Cms::setDefaultTimezone(config('app.timezone', 'UTC')))
            ->onAdd(ProjectConfig::PATH_SYSTEM.'.timeZone', fn (ConfigEvent $event) => Cms::setDefaultTimezone($event->newValue))
            ->onUpdate(ProjectConfig::PATH_SYSTEM.'.timeZone', fn (ConfigEvent $event) => Cms::setDefaultTimezone($event->newValue))
            ->onRemove(ProjectConfig::PATH_SYSTEM.'.timeZone', fn () => Cms::setDefaultTimezone(config('app.timezone', 'UTC')))
            // Address field layout
            ->onAdd(ProjectConfig::PATH_ADDRESS_FIELD_LAYOUTS, fn (ConfigEvent $event) => app(Addresses::class)->handleChangedAddressFieldLayout($event))
            ->onUpdate(ProjectConfig::PATH_ADDRESS_FIELD_LAYOUTS, fn (ConfigEvent $event) => app(Addresses::class)->handleChangedAddressFieldLayout($event))
            ->onRemove(ProjectConfig::PATH_ADDRESS_FIELD_LAYOUTS, fn (ConfigEvent $event) => app(Addresses::class)->handleChangedAddressFieldLayout($event))
            // Fields
            ->onAdd(ProjectConfig::PATH_FIELDS.'.{uid}', fn (ConfigEvent $event) => Fields::handleChangedField($event))
            ->onUpdate(ProjectConfig::PATH_FIELDS.'.{uid}', fn (ConfigEvent $event) => Fields::handleChangedField($event))
            ->onRemove(ProjectConfig::PATH_FIELDS.'.{uid}', fn (ConfigEvent $event) => Fields::handleDeletedField($event))
            // Volumes
            ->onAdd(ProjectConfig::PATH_VOLUMES.'.{uid}', fn (ConfigEvent $event) => Volumes::handleChangedVolume($event))
            ->onUpdate(ProjectConfig::PATH_VOLUMES.'.{uid}', fn (ConfigEvent $event) => Volumes::handleChangedVolume($event))
            ->onRemove(ProjectConfig::PATH_VOLUMES.'.{uid}', fn (ConfigEvent $event) => Volumes::handleDeletedVolume($event))
            // Transforms
            ->onAdd(ProjectConfig::PATH_IMAGE_TRANSFORMS.'.{uid}', fn (ConfigEvent $event) => ImageTransforms::handleChangedTransform($event))
            ->onUpdate(ProjectConfig::PATH_IMAGE_TRANSFORMS.'.{uid}', fn (ConfigEvent $event) => ImageTransforms::handleChangedTransform($event))
            ->onRemove(ProjectConfig::PATH_IMAGE_TRANSFORMS.'.{uid}', fn (ConfigEvent $event) => ImageTransforms::handleDeletedTransform($event))
            // Site groups
            ->onAdd(ProjectConfig::PATH_SITE_GROUPS.'.{uid}', fn (ConfigEvent $event) => SiteGroups::handleChangedGroup($event))
            ->onUpdate(ProjectConfig::PATH_SITE_GROUPS.'.{uid}', fn (ConfigEvent $event) => SiteGroups::handleChangedGroup($event))
            ->onRemove(ProjectConfig::PATH_SITE_GROUPS.'.{uid}', fn (ConfigEvent $event) => SiteGroups::handleDeletedGroup($event))
            // Sites
            ->onAdd(ProjectConfig::PATH_SITES.'.{uid}', fn (ConfigEvent $event) => Sites::handleChangedSite($event))
            ->onUpdate(ProjectConfig::PATH_SITES.'.{uid}', fn (ConfigEvent $event) => Sites::handleChangedSite($event))
            ->onRemove(ProjectConfig::PATH_SITES.'.{uid}', fn (ConfigEvent $event) => Sites::handleDeletedSite($event))
            // User group permissions
            ->onAdd(ProjectConfig::PATH_USER_GROUPS.'.{uid}.permissions', fn (ConfigEvent $event) => UserPermissions::handleChangedGroupPermissions($event))
            ->onUpdate(ProjectConfig::PATH_USER_GROUPS.'.{uid}.permissions', fn (ConfigEvent $event) => UserPermissions::handleChangedGroupPermissions($event))
            ->onRemove(ProjectConfig::PATH_USER_GROUPS.'.{uid}.permissions', fn (ConfigEvent $event) => UserPermissions::handleChangedGroupPermissions($event))
            // User groups
            ->onAdd(ProjectConfig::PATH_USER_GROUPS.'.{uid}', fn (ConfigEvent $event) => UserGroups::handleChangedUserGroup($event))
            ->onUpdate(ProjectConfig::PATH_USER_GROUPS.'.{uid}', fn (ConfigEvent $event) => UserGroups::handleChangedUserGroup($event))
            ->onRemove(ProjectConfig::PATH_USER_GROUPS.'.{uid}', fn (ConfigEvent $event) => UserGroups::handleDeletedUserGroup($event))
            // User field layout
            ->onAdd(ProjectConfig::PATH_USER_FIELD_LAYOUTS, fn (ConfigEvent $event) => Users::handleChangedUserFieldLayout($event))
            ->onUpdate(ProjectConfig::PATH_USER_FIELD_LAYOUTS, fn (ConfigEvent $event) => Users::handleChangedUserFieldLayout($event))
            ->onRemove(ProjectConfig::PATH_USER_FIELD_LAYOUTS, fn (ConfigEvent $event) => Users::handleChangedUserFieldLayout($event))
            // Sections
            ->onAdd(ProjectConfig::PATH_SECTIONS.'.{uid}', fn (ConfigEvent $event) => Sections::handleChangedSection($event))
            ->onUpdate(ProjectConfig::PATH_SECTIONS.'.{uid}', fn (ConfigEvent $event) => Sections::handleChangedSection($event))
            ->onRemove(ProjectConfig::PATH_SECTIONS.'.{uid}', fn (ConfigEvent $event) => Sections::handleDeletedSection($event))
            // Entry types
            ->onAdd(ProjectConfig::PATH_ENTRY_TYPES.'.{uid}', fn (ConfigEvent $event) => EntryTypes::handleChangedEntryType($event))
            ->onUpdate(ProjectConfig::PATH_ENTRY_TYPES.'.{uid}', fn (ConfigEvent $event) => EntryTypes::handleChangedEntryType($event))
            ->onRemove(ProjectConfig::PATH_ENTRY_TYPES.'.{uid}', fn (ConfigEvent $event) => EntryTypes::handleDeletedEntryType($event))
            // Workflows
            ->onAdd(ProjectConfig::PATH_WORKFLOWS.'.{uid}', fn (ConfigEvent $event) => app(Workflows::class)->handleChangedWorkflow($event))
            ->onUpdate(ProjectConfig::PATH_WORKFLOWS.'.{uid}', fn (ConfigEvent $event) => app(Workflows::class)->handleChangedWorkflow($event))
            ->onRemove(ProjectConfig::PATH_WORKFLOWS.'.{uid}', fn (ConfigEvent $event) => app(Workflows::class)->handleDeletedWorkflow($event))
            // GraphQL schemas
            ->onAdd(ProjectConfig::PATH_GRAPHQL_SCHEMAS.'.{uid}', fn (ConfigEvent $event) => Gql::handleChangedSchema($event))
            ->onUpdate(ProjectConfig::PATH_GRAPHQL_SCHEMAS.'.{uid}', fn (ConfigEvent $event) => Gql::handleChangedSchema($event))
            ->onRemove(ProjectConfig::PATH_GRAPHQL_SCHEMAS.'.{uid}', fn (ConfigEvent $event) => Gql::handleDeletedSchema($event))
            // GraphQL public token
            ->onAdd(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN, fn (ConfigEvent $event) => Gql::handleChangedPublicToken($event))
            ->onUpdate(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN, fn (ConfigEvent $event) => Gql::handleChangedPublicToken($event))
            // Cached sitemaps depend on the sitemap conditions
            ->onAdd(ProjectConfig::PATH_SITEMAPS, fn () => ElementCaches::invalidateAll())
            ->onUpdate(ProjectConfig::PATH_SITEMAPS, fn () => ElementCaches::invalidateAll())
            ->onRemove(ProjectConfig::PATH_SITEMAPS, fn () => ElementCaches::invalidateAll());
    }
}
