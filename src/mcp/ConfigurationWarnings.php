<?php

declare(strict_types=1);

namespace craft\mcp;

use craft\elements\Asset;
use craft\elements\deletionblockers\ConditionReferencesBlocker;
use craft\elements\deletionblockers\DeletionBlockerInterface;
use craft\elements\deletionblockers\ResolvableDeletionBlockerInterface;
use craft\elements\Entry;
use craft\mcp\enums\ConfigurationType;
use craft\services\DeletionBlockers;
use craft\services\Fields;

/**
 * Describes what configuration writes leave behind: the deletion blockers the control panel shows before a delete,
 * and the conditions a field layout change leaves referring to a field that’s gone.
 *
 * @since 5.13.0
 */
class ConfigurationWarnings
{
    public function __construct(
        private DeletionBlockers $deletionBlockers,
        private Fields $fields,
    ) {
    }

    /**
     * Returns the active deletion blockers for a record, as the control panel lists them before deleting it.
     *
     * @param array<string, mixed> $item The record as configuration_get returns it
     * @return list<array<string, mixed>>
     */
    public function deletionBlockers(ConfigurationType $type, array $item): array
    {
        $subjectType = match ($type) {
            ConfigurationType::Sections => 'section',
            ConfigurationType::EntryTypes => 'entry-type',
            ConfigurationType::Fields => 'field',
            ConfigurationType::Volumes => 'volume',
            ConfigurationType::Sites => 'site',
            ConfigurationType::SiteGroups => 'site-group',
            ConfigurationType::UserGroups => 'user-group',
            default => null,
        };
        $subject = $subjectType !== null ? $this->deletionBlockers->findSubject($subjectType, $item['id']) : null;

        if ($subject === null) {
            return [];
        }

        $blockers = array_filter(
            $this->deletionBlockers->getBlockers($subjectType, $subject),
            fn(DeletionBlockerInterface $blocker) => $blocker->isActive(),
        );

        // Details are control panel HTML, such as element indexes, so only resolvable blockers’ items are listed
        return array_values(array_map(fn(DeletionBlockerInterface $blocker): array => array_filter([
            'key' => $blocker instanceof ResolvableDeletionBlockerInterface ? $blocker->getKey() : null,
            'summary' => $blocker->getSummary(),
            'items' => match (true) {
                $blocker instanceof ConditionReferencesBlocker => $this->conditionItems($blocker),
                $blocker instanceof ResolvableDeletionBlockerInterface => array_map(fn(array $item): array => array_filter([
                    'label' => $item['label'],
                    'count' => $item['count'],
                    'description' => $item['description'],
                ], fn($value) => $value !== null), $blocker->getItems()),
                default => null,
            },
        ], fn($value) => $value !== null), $blockers));
    }

    /**
     * Returns the conditions that a field layout update will leave referring to fields it removes. Call it before the
     * write: Craft drops rules for fields that are gone, so afterward they can no longer be found.
     *
     * @param array<string, mixed> $item The record as configuration_get returns it, before the write
     * @param array<string, mixed> $attributes The attributes the update changes
     * @return list<array<string, mixed>>
     */
    public function layoutWarnings(ConfigurationType $type, array $item, array $attributes): array
    {
        $elementType = match ($type) {
            ConfigurationType::EntryTypes => Entry::class,
            ConfigurationType::Volumes => Asset::class,
            default => null,
        };

        if ($elementType === null || !array_key_exists('fieldLayout', $attributes)) {
            return [];
        }

        // Layout conditions only find fields in their own layout, which the new layout is validated against, and the
        // old layout’s conditions go away with it. Selection and source conditions find fields in any layout of the
        // element type, so only fields that leave all of them matter.
        $config = is_array($attributes['fieldLayout']) ? $attributes['fieldLayout'] : [];
        $config = is_array($config['config'] ?? null) ? $config['config'] : $config;
        $kept = [];

        // The layout hasn’t been validated yet, so this skips anything malformed and leaves it to the write to reject
        foreach (is_array($config['tabs'] ?? null) ? $config['tabs'] : [] as $tab) {
            foreach (is_array($tab['elements'] ?? null) ? $tab['elements'] : [] as $element) {
                if (is_string($element['fieldUid'] ?? null)) {
                    $kept[] = $element['fieldUid'];
                }
            }
        }

        $layoutId = $item['fieldLayout']['id'] ?? null;
        $warnings = [];

        foreach ($this->fields->getLayoutsByType($elementType) as $layout) {
            if ($layout->id !== $layoutId) {
                foreach ($layout->getCustomFields() as $field) {
                    $kept[] = $field->uid;
                }
            }
        }

        foreach ($this->fields->getLayoutById($layoutId ?? 0)?->getCustomFields() ?? [] as $field) {
            if (!in_array($field->uid, $kept, true)) {
                array_push($warnings, ...$this->conditionItems(new ConditionReferencesBlocker($field->uid, $field->name, $layoutId, $elementType)));
                $kept[] = $field->uid;
            }
        }

        return $warnings;
    }

    /** @return list<array<string, mixed>> */
    private function conditionItems(ConditionReferencesBlocker $blocker): array
    {
        return array_map(fn(array $reference): array => array_filter([
            'label' => $reference['label'],
            'description' => $reference['description'],
            'fix' => $this->fix($reference['owner']),
        ]), $blocker->getReferences());
    }

    /**
     * Returns the tool and arguments that change a condition’s owner.
     *
     * @param array<string, string>|null $owner
     * @return array<string, mixed>|null
     */
    private function fix(?array $owner): ?array
    {
        return match ($owner['type'] ?? null) {
            'entryType', 'volume', 'field' => [
                'tool' => 'configuration_update',
                'type' => match ($owner['type']) {
                    'entryType' => ConfigurationType::EntryTypes->value,
                    'volume' => ConfigurationType::Volumes->value,
                    default => ConfigurationType::Fields->value,
                },
                'identifier' => ['uid' => $owner['uid']],
            ],
            'elementSources' => ['tool' => 'element_sources_save', 'elementType' => $owner['elementType']],
            default => null,
        };
    }
}
