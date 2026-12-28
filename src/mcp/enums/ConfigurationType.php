<?php

declare(strict_types=1);

namespace craft\mcp\enums;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\mcp\capabilities\EntryTypes;
use craft\mcp\capabilities\Fields;
use craft\mcp\capabilities\ImageTransforms;
use craft\mcp\capabilities\Routes;
use craft\mcp\capabilities\Sections;
use craft\mcp\capabilities\SiteGroups;
use craft\mcp\capabilities\Sites;
use craft\mcp\capabilities\UserGroups;
use craft\mcp\capabilities\Volumes;
use craft\mcp\configuration\ConfigurationTypeInterface;
use craft\services\ProjectConfig;

/**
 * @since 5.12.0
 */
enum ConfigurationType : string implements ConfigurationTypeInterface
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

    /** @since 5.13.0 */
    public function handle(): string
    {
        return $this->value;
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
        };
    }

    public function itemsKey(): string
    {
        return match ($this) {
            self::EntryTypes => 'entryTypes',
            self::SiteGroups, self::UserGroups => 'groups',
            self::ImageTransforms => 'transforms',
            default => $this->value,
        };
    }

    /**
     * The project config path that holds a record’s complete, unredacted configuration.
     *
     * @param array<string, mixed> $item The record as the type’s capability returns it
     */
    public function configPath(array $item): string
    {
        return match ($this) {
            self::Sections => ProjectConfig::PATH_SECTIONS,
            self::EntryTypes => ProjectConfig::PATH_ENTRY_TYPES,
            self::Fields => ProjectConfig::PATH_FIELDS,
            self::Volumes => ProjectConfig::PATH_VOLUMES,
            self::Sites => ProjectConfig::PATH_SITES,
            self::SiteGroups => ProjectConfig::PATH_SITE_GROUPS,
            self::UserGroups => ProjectConfig::PATH_USER_GROUPS,
            self::ImageTransforms => ProjectConfig::PATH_IMAGE_TRANSFORMS,
            self::Routes => ProjectConfig::PATH_ROUTES,
        }
        . '.' . $item['uid'];
    }

    /** @since 5.13.0 */
    public function lookupParameters(ConfigurationOperation $operation): array
    {
        return match ($this) {
            self::Routes => ['uid', 'uri'],
            self::SiteGroups => ['id', 'uid'],
            self::Sites => ['id', 'uid', 'handle'],
            default => ['id', 'uid', $operation === ConfigurationOperation::Update ? 'currentHandle' : 'handle'],
        };
    }

    /** @since 5.13.0 */
    public function scopeParameters(): array
    {
        return [];
    }

    /** @since 5.13.0 */
    public function acquireLock(): void
    {
        Craft::$app->getProjectConfig()->acquireLock();
    }

    /**
     * Leaves the project config lock held, as the project config releases it once it saves the change.
     *
     * @since 5.13.0
     */
    public function releaseLock(): void
    {
    }

    /** @since 5.13.0 */
    public function revisionData(array $item): mixed
    {
        $path = $this->configPath($item);

        return [$path => Craft::$app->getProjectConfig()->get($path)];
    }

    /** @return list<string> */
    public function notes(): array
    {
        return match ($this) {
            self::EntryTypes, self::Volumes => ['On update, an omitted fieldLayout retains the current layout; null clears it.', 'Field layout tabs and elements take userCondition and elementCondition visibility conditions. Call condition_schema with context field-layout for their rules.', 'When an update removes a field from the last layout of that element type that has it, the result’s warnings list relation field selection and custom source conditions that still refer to it, what each now does, and the tool that edits it.'],
            self::Fields => ['Creating a field requires a valid, selectable field class. Updates cannot change the field class. Supplied settings merge with existing settings.', 'Relation fields such as Entries, Assets, and Users take settings.selectionCondition, which replaces the saved condition as a whole rather than merging its rules. Call condition_schema with context relation-selection for its rules.'],
            self::UserGroups => ['Assign permissions separately with user_permissions_group_set, which replaces the complete permission list.'],
            self::Routes => ['Lookup accepts UID or computed URI. uriParts contains literal strings or [name, regex] tuples. Lists routes available to the current site.'],
            default => [],
        };
    }

    /** @return list<string> */
    public function deletionEffects(): array
    {
        return [ match ($this) {
            self::Sections => 'Removes the section from project config and soft-deletes the section and its current canonical entries.',
            self::EntryTypes => 'Removes the entry type from project config, deletes its field layout, and soft-deletes the entry type and its current canonical entries.',
            self::Fields => 'Removes global fields from project config, soft-deletes the field record, and runs field-type deletion hooks.',
            self::Volumes => 'Deletes the volume and its associated assets while retaining their files.',
            self::Sites => 'Cannot delete the primary site. options.transferContentTo moves sections and entries that exist only on the deleted site to the target site. Without a target, those sections are deleted.',
            self::SiteGroups => 'Deletes an empty site group. Refuses to delete a group that still has sites assigned.',
            self::UserGroups => 'Removes the user group and its membership and permission assignments.',
            self::ImageTransforms => 'Removes the named image transform definition.',
            self::Routes => 'Removes the route from project config.',
        }, 'No configuration undo tool is provided.'];
    }

    /** @since 5.13.0 */
    public function deletionSubject(array $item): array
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
        };
    }

    /** @since 5.13.0 */
    public function fieldLayoutElementTypes(): array
    {
        return match ($this) {
            self::EntryTypes => ['fieldLayout' => Entry::class],
            self::Volumes => ['fieldLayout' => Asset::class],
            default => [],
        };
    }
}
