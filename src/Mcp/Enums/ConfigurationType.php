<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Enums;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Mcp\Capabilities\CpNavigations;
use CraftCms\Cms\Mcp\Capabilities\EntryTypes;
use CraftCms\Cms\Mcp\Capabilities\Fields;
use CraftCms\Cms\Mcp\Capabilities\ImageTransforms;
use CraftCms\Cms\Mcp\Capabilities\NotificationChannels;
use CraftCms\Cms\Mcp\Capabilities\Notifications;
use CraftCms\Cms\Mcp\Capabilities\Routes;
use CraftCms\Cms\Mcp\Capabilities\Sections;
use CraftCms\Cms\Mcp\Capabilities\SiteGroups;
use CraftCms\Cms\Mcp\Capabilities\Sites;
use CraftCms\Cms\Mcp\Capabilities\UserGroups;
use CraftCms\Cms\Mcp\Capabilities\Volumes;
use CraftCms\Cms\Mcp\Capabilities\Workflows;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface;
use CraftCms\Cms\ProjectConfig\ProjectConfig;

/**
 * @since 6.0.0
 */
enum ConfigurationType: string implements ConfigurationTypeInterface
{
    case Sections = 'sections';
    case EntryTypes = 'entry-types';
    case Fields = 'fields';
    case Volumes = 'volumes';
    case Sites = 'sites';
    case SiteGroups = 'site-groups';
    case UserGroups = 'user-groups';
    case ImageTransforms = 'image-transforms';
    case Routes = 'routes';
    case Workflows = 'workflows';
    case CpNavigations = 'cp-navigations';
    case Notifications = 'notifications';
    case NotificationChannels = 'notification-channels';

    /** The Craft edition the type needs, if any. */
    public function requiredEdition(): ?Edition
    {
        return match ($this) {
            self::Workflows => Edition::Pro,
            self::CpNavigations => Edition::Team,
            default => null,
        };
    }

    /** Whether the type is available in the current Craft edition. */
    public function available(): bool
    {
        $edition = $this->requiredEdition();

        return $edition === null || Edition::isAtLeast($edition);
    }

    public function handle(): string
    {
        return $this->value;
    }

    /**
     * The operations the type supports. Notifications are registered in code, so they can’t be created or deleted.
     *
     * @return list<ConfigurationOperation>
     */
    public function operations(): array
    {
        return match ($this) {
            self::Notifications => [ConfigurationOperation::List, ConfigurationOperation::Get, ConfigurationOperation::Update],
            default => ConfigurationOperation::cases(),
        };
    }

    /** @return class-string */
    public function capability(): string
    {
        return match ($this) {
            self::Sections => Sections::class,
            self::EntryTypes => EntryTypes::class,
            self::Fields => Fields::class,
            self::Volumes => Volumes::class,
            self::Sites => Sites::class,
            self::SiteGroups => SiteGroups::class,
            self::UserGroups => UserGroups::class,
            self::ImageTransforms => ImageTransforms::class,
            self::Routes => Routes::class,
            self::Workflows => Workflows::class,
            self::CpNavigations => CpNavigations::class,
            self::Notifications => Notifications::class,
            self::NotificationChannels => NotificationChannels::class,
        };
    }

    public function itemKey(): string
    {
        return match ($this) {
            self::Sections => 'section',
            self::EntryTypes => 'entryType',
            self::Fields => 'field',
            self::Volumes => 'volume',
            self::Sites => 'site',
            self::SiteGroups, self::UserGroups => 'group',
            self::ImageTransforms => 'transform',
            self::Routes => 'route',
            self::Workflows => 'workflow',
            self::CpNavigations => 'navigation',
            self::Notifications => 'notification',
            self::NotificationChannels => 'channel',
        };
    }

    public function itemsKey(): string
    {
        return match ($this) {
            self::EntryTypes => 'entryTypes',
            self::SiteGroups, self::UserGroups => 'groups',
            self::ImageTransforms => 'transforms',
            self::CpNavigations => 'navigations',
            self::NotificationChannels => 'channels',
            default => $this->value,
        };
    }

    /**
     * The project config paths that hold a record’s complete, unredacted configuration.
     *
     * A user group’s CP navigation also depends on the default navigation it builds on.
     *
     * @param  array<string, mixed>  $item  The record as the type’s capability returns it
     * @return list<string>
     */
    public function configPaths(array $item): array
    {
        if ($this === self::CpNavigations) {
            $default = ProjectConfig::PATH_CP_NAV.'.default';

            return $item['userGroupUid'] === null ? [$default] : [$default, ProjectConfig::PATH_CP_NAV.'.groups.'.$item['userGroupUid']];
        }

        if ($this === self::Notifications) {
            return [ProjectConfig::PATH_NOTIFICATIONS.'.types.'.$item['handle']];
        }

        if ($this === self::NotificationChannels) {
            return [ProjectConfig::PATH_NOTIFICATIONS.'.channels.'.$item['handle']];
        }

        return [match ($this) {
            self::Sections => ProjectConfig::PATH_SECTIONS,
            self::EntryTypes => ProjectConfig::PATH_ENTRY_TYPES,
            self::Fields => ProjectConfig::PATH_FIELDS,
            self::Volumes => ProjectConfig::PATH_VOLUMES,
            self::Sites => ProjectConfig::PATH_SITES,
            self::SiteGroups => ProjectConfig::PATH_SITE_GROUPS,
            self::UserGroups => ProjectConfig::PATH_USER_GROUPS,
            self::ImageTransforms => ProjectConfig::PATH_IMAGE_TRANSFORMS,
            self::Routes => ProjectConfig::PATH_ROUTES,
            self::Workflows => ProjectConfig::PATH_WORKFLOWS,
        }.'.'.$item['uid']];
    }

    public function lookupParameters(ConfigurationOperation $operation): array
    {
        return match ($this) {
            self::Routes => ['uid', 'uri'],
            self::Notifications, self::NotificationChannels => [$operation === ConfigurationOperation::Update ? 'currentHandle' : 'handle'],
            self::CpNavigations => ['userGroup'],
            self::SiteGroups, self::Workflows => ['id', 'uid'],
            self::Sites => ['id', 'uid', 'handle'],
            default => ['id', 'uid', $operation === ConfigurationOperation::Update ? 'currentHandle' : 'handle'],
        };
    }

    public function scopeParameters(): array
    {
        return [];
    }

    public function acquireLock(): void
    {
        app(ProjectConfig::class)->acquireLock();
    }

    /**
     * Leaves the project config lock held, as the project config releases it once it saves the change.
     */
    public function releaseLock(): void {}

    /**
     * Returns the record’s complete, unredacted project config, from {@see configPaths()}.
     *
     * @return array<string, mixed>
     */
    public function revisionData(array $item): array
    {
        $config = [];

        foreach ($this->configPaths($item) as $path) {
            $config[$path] = app(ProjectConfig::class)->get($path);
        }

        return $config;
    }

    /** @return list<string> */
    public function notes(): array
    {
        return match ($this) {
            self::EntryTypes, self::Volumes => ['On update, an omitted fieldLayout retains the current layout; null clears it.', 'Field layout tabs and elements take userCondition and elementCondition visibility conditions. Call condition_schema with context field-layout for their rules.', 'When an update removes a field from the last layout of that element type that has it, the result’s warnings list relation field selection and custom source conditions that still refer to it, what each now does, and the tool that edits it.'],
            self::Fields => ['Creating a field requires a valid, selectable field class from component_types_list with kind: field; component_types_get describes its settings. Updates cannot change the field class. Supplied settings merge with existing settings.', 'Relation fields such as Entries, Assets, and Users take settings.selectionCondition, which replaces the saved condition as a whole rather than merging its rules. Call condition_schema with context relation-selection for its rules.'],
            self::UserGroups => ['Assign permissions separately with user_permissions_group_set, which replaces the complete permission list.'],
            self::Routes => ['Lookup accepts UID or computed URI. uriParts contains literal strings or [name, regex] tuples. A route renders its template, or calls its controller action when route is set, such as App\\Http\\Controllers\\BlogController@archive. Lists routes available to the current site.'],
            self::Workflows => ['Lookup accepts ID or UID. Workflows require Craft Pro. Assign a workflow to a section with the sections type’s `workflow` attribute, which takes the workflow’s ID or UID. component_types_list and component_types_get with kind: workflow-stage describe stage types and their settings. On update, supplied stages replace the current stages.'],
            self::Notifications => [
                'Lookup is the notification’s handle, as identifier: {"handle": "craft:mention"}. Notifications are registered by Craft and plugins, so they can’t be created or deleted.',
                'enabled turns a notification off for everyone with false. To send it in some environments only, set enabled to an environment variable reference such as $SEND_REVIEWS, and have each environment’s .env set it to true or false. It’s sent while the variable is unset.',
                'A personal notification (siteWide: false) goes to the users it concerns, such as the mentioned user, and only through the cp and email channels; its recipients can’t be set. A site-wide notification can also go to notification channels from configuration_list with type: notification-channels, and to the active users who match its recipientCondition, a user condition built from condition_schema with context notification-recipients, such as a User Group, Admin, or Permission rule. With no recipientCondition (null), it goes to the users who match its defaultRecipientCondition, which defaultRecipients describes.',
                'channels replaces the current list, and recipientCondition the current condition, so include the values and rules to keep. Some notifications send emails whose text is a system message, editable in Utilities → System Messages.',
            ],
            self::NotificationChannels => ['Lookup is the channel’s handle, as identifier: {"handle": "opsInbox"}. A channel sends site-wide notifications to one destination, such as a list of email addresses. component_types_list with kind: notification-channel lists the channel types, and component_types_get describes each type’s settings. Settings can reference environment variables, such as $OPS_WEBHOOK_URL. Route notifications to a channel with the notifications type’s channels attribute. Renaming a channel’s handle keeps the notifications that go to it.'],
            self::CpNavigations => ['Lookup is userGroup: a user group’s handle or UID, or `default` for the default navigation, which everyone without a group navigation gets. User group navigations require Craft Pro, and build on the default navigation: they start from it and save only what they change, so later changes to the default carry through to them. A group can hide custom sections and links the default adds, but not remove them. A user in several groups gets the first of their groups’ navigations, by position. Read a navigation’s tree with configuration_get and pass the whole edited tree back on update, with every node it had; it replaces the current customization. Custom sections and links can have a `userCondition` (a user condition’s config), so only users who match it see them, admins included. Hiding is cosmetic: a navigation can leave items out but never grant access to them.'],
            default => [],
        };
    }

    /** @return list<string> */
    public function deletionEffects(): array
    {
        return [match ($this) {
            self::Sections => 'Removes the section from project config and soft-deletes the section and its current canonical entries.',
            self::EntryTypes => 'Removes the entry type from project config, deletes its field layout, and soft-deletes the entry type and its current canonical entries.',
            self::Fields => 'Removes global fields from project config, soft-deletes the field record, and runs field-type deletion hooks.',
            self::Volumes => 'Deletes the volume and its associated assets while retaining their files.',
            self::Sites => 'Cannot delete the primary site. options.transferContentTo moves sections and entries that exist only on the deleted site to the target site. Without a target, those sections are deleted.',
            self::SiteGroups => 'Deletes an empty site group. Refuses to delete a group that still has sites assigned.',
            self::UserGroups => 'Removes the user group and its membership and permission assignments.',
            self::ImageTransforms => 'Removes the named image transform definition.',
            self::Routes => 'Removes the route from project config.',
            self::Workflows => 'Removes the workflow from project config. Refuses to delete a workflow that is assigned to a section.',
            self::Notifications => 'Notifications can’t be deleted.',
            self::NotificationChannels => 'Removes the channel and stops every notification going to it. A notification whose only channel it was stops being sent anywhere.',
            self::CpNavigations => 'Removes a user group’s navigation, so the group gets the default navigation unchanged. On `default`, resets the default navigation to the one Craft and plugins build.',
        }, 'No configuration undo tool is provided.'];
    }

    /** @return array{type: string, id: int|string}|null */
    public function deletionSubject(array $item): ?array
    {
        return match ($this) {
            self::Sections => ['type' => 'section', 'id' => $item['id']],
            self::EntryTypes => ['type' => 'entry-type', 'id' => $item['id']],
            self::Fields => ['type' => 'field', 'id' => $item['id']],
            self::Volumes => ['type' => 'volume', 'id' => $item['id']],
            self::Sites => ['type' => 'site', 'id' => $item['id']],
            self::SiteGroups => ['type' => 'site-group', 'id' => $item['id']],
            self::UserGroups => ['type' => 'user-group', 'id' => $item['id']],
            self::ImageTransforms => ['type' => 'image-transform', 'id' => $item['id']],
            // Routes are found by their UID, which is their key in project config
            self::Routes => ['type' => 'route', 'id' => $item['uid']],
            self::Workflows, self::Notifications, self::NotificationChannels, self::CpNavigations => null,
        };
    }

    /** @return array<string, class-string<ElementInterface>> */
    public function fieldLayoutElementTypes(): array
    {
        return match ($this) {
            self::EntryTypes => ['fieldLayout' => Entry::class],
            self::Volumes => ['fieldLayout' => Asset::class],
            default => [],
        };
    }
}
