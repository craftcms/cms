<?php

declare(strict_types=1);

namespace CraftCms\Cms\ProjectConfig;

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementSources as ElementSourceTypes;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Site\SiteGroups;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserGroups;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;

/**
 * @internal
 *
 * @since 6.0.0
 */
class ConfigRebuilder
{
    public function __construct(
        private readonly ImageTransforms $imageTransforms,
        private readonly Conditions $conditions,
        private readonly EntryTypes $entryTypes,
        private readonly Fields $fields,
        private readonly Gql $gql,
        private readonly Sections $sections,
        private readonly SiteGroups $siteGroups,
        private readonly Sites $sites,
        private readonly UserGroups $userGroups,
        private readonly Volumes $volumes,
        private readonly Workflows $workflows,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @param  array<string|int, mixed>  $config
     * @return array<string|int, mixed>
     */
    public function build(array $config): array
    {
        unset($config[ProjectConfig::PATH_META]);
        $config[ProjectConfig::PATH_DATE_MODIFIED] = now()->getTimestamp();
        $config[ProjectConfig::PATH_SYSTEM]['migrationsHash'] = Info::fetch()->migrationsHash;
        $config[ProjectConfig::PATH_ADDRESSES] = $this->fieldLayout(Address::class);
        $config[ProjectConfig::PATH_ENTRY_TYPES] = $this->components($this->entryTypes->getAllEntryTypes());
        $config[ProjectConfig::PATH_FIELDS] = collect($this->fields->getAllFields('global'))
            ->mapWithKeys(fn ($field): array => [$field->uid => $this->fields->createFieldConfig($field)])
            ->all();
        $config[ProjectConfig::PATH_IMAGE_TRANSFORMS] = $this->components($this->imageTransforms->getAllTransforms());
        $config[ProjectConfig::PATH_SECTIONS] = $this->components($this->sections->getAllSections());
        $config[ProjectConfig::PATH_SITES] = $this->components($this->sites->getAllSites(true));
        $config[ProjectConfig::PATH_SITE_GROUPS] = $this->components($this->siteGroups->getAllGroups());
        $config[ProjectConfig::PATH_VOLUMES] = $this->components($this->volumes->getAllVolumes());
        $config[ProjectConfig::PATH_WORKFLOWS] = $this->components($this->workflows->getAllWorkflows());
        $config[ProjectConfig::PATH_USERS]['groups'] = $this->components($this->userGroups->getAllGroups());
        unset($config[ProjectConfig::PATH_USERS]['fieldLayouts']);
        $config[ProjectConfig::PATH_USERS] = array_replace($config[ProjectConfig::PATH_USERS], $this->fieldLayout(User::class));

        // The API's settings and the public token's settings only live in the project config, so keep them as they are.
        $publicToken = $config[ProjectConfig::PATH_GRAPHQL]['publicToken'] ?? [];
        $config[ProjectConfig::PATH_GRAPHQL] = [
            ...array_intersect_key($config[ProjectConfig::PATH_GRAPHQL] ?? [], array_flip(GqlSettings::CONFIG_KEYS)),
            'schemas' => $this->components($this->gql->getSchemas()),
            'publicToken' => [
                'enabled' => (bool) ($publicToken['enabled'] ?? false),
                'expiryDate' => $publicToken['expiryDate'] ?? null,
            ],
        ];

        $plugins = $config[ProjectConfig::PATH_PLUGINS] ?? [];
        $config[ProjectConfig::PATH_PLUGINS] = [];

        foreach ($this->database->table(Table::PLUGINS)->get(['handle', 'schemaVersion', 'migrationsHash']) as $plugin) {
            $config[ProjectConfig::PATH_PLUGINS][$plugin->handle] = array_filter(
                array_replace($plugins[$plugin->handle] ?? [], [
                    'schemaVersion' => $plugin->schemaVersion,
                    'migrationsHash' => $plugin->migrationsHash,
                ]),
                fn ($value): bool => $value !== null,
            );
        }

        $config[ProjectConfig::PATH_ELEMENT_SOURCES] ??= [];

        foreach ($config[ProjectConfig::PATH_ELEMENT_SOURCES] as &$sources) {
            foreach ($sources as &$source) {
                if (
                    ($source['type'] ?? null) !== ElementSourceTypes::TYPE_CUSTOM ||
                    empty($source['condition']) ||
                    (is_array($source['condition']) && ! $this->isConditionResolvable($source['condition']))
                ) {
                    continue;
                }

                try {
                    $source['condition'] = $this->conditions->createCondition($source['condition'])->getConfig();
                } catch (InvalidArgumentException|RuntimeException) {
                    // Preserve conditions whose plugin is currently unavailable.
                }
            }
            unset($source);
        }
        unset($sources);

        return $config;
    }

    /**
     * @param  iterable<object>  $components
     * @return array<string, mixed>
     */
    private function components(iterable $components): array
    {
        return collect($components)->mapWithKeys(fn ($component): array => [$component->uid => $component->getConfig()])->all();
    }

    /**
     * Returns whether a condition’s element type and rule classes all exist.
     *
     * Recreating a condition drops rules whose class is missing and fails on a missing element type, so conditions
     * that depend on an unavailable plugin are kept as they are.
     *
     * @param  array<string, mixed>  $config
     */
    private function isConditionResolvable(array $config): bool
    {
        // A condition builder's JSON `config` is merged in, as in Conditions::createCondition().
        if (isset($config['config']) && Str::isJson($config['config'])) {
            $baseConfig = Json::decode($config['config']);

            if (! is_array($baseConfig)) {
                return false;
            }

            $config = array_merge($baseConfig, $config);
        }

        if (isset($config['elementType']) && ! class_exists($config['elementType'])) {
            return false;
        }

        return $this->areConditionRulesResolvable($config['conditionRules'] ?? []);
    }

    /** @param  array<int|string, mixed>  $rules */
    private function areConditionRulesResolvable(array $rules): bool
    {
        foreach ($rules['rules'] ?? (isset($rules['operator']) ? [] : $rules) as $rule) {
            // A condition builder's `type` overrides `class`, as in Conditions::createConditionRule().
            if (is_array($rule) && isset($rule['type'])) {
                $type = Json::decodeIfJson($rule['type']);
                $rule['class'] = is_array($type) ? ($type['class'] ?? '') : $type;
            }

            $resolvable = match (true) {
                is_string($rule) => is_subclass_of($rule, ConditionRuleInterface::class),
                isset($rule['class']) => is_subclass_of($rule['class'], ConditionRuleInterface::class),
                isset($rule['rules']) => $this->areConditionRulesResolvable($rule),
                default => true,
            };

            if (! $resolvable) {
                return false;
            }
        }

        return true;
    }

    /** @return array{fieldLayouts?: array<string, mixed>} */
    private function fieldLayout(string $elementType): array
    {
        $layout = $this->fields->getLayoutByType($elementType, false);
        $config = $layout?->getConfig();

        return $config ? ['fieldLayouts' => [$layout->uid => $config]] : [];
    }
}
