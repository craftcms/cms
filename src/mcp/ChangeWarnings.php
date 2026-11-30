<?php

declare(strict_types=1);

namespace craft\mcp;

use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\deletionblockers\ConditionReferencesBlocker;
use craft\elements\deletionblockers\DeletionBlockerInterface;
use craft\elements\deletionblockers\EntryAuthorsBlocker;
use craft\elements\deletionblockers\RelationDeletionBlocker;
use craft\elements\deletionblockers\ResolvableDeletionBlockerInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\mcp\configuration\ConfigurationTypeInterface;
use craft\mcp\enums\ConfigurationType;
use craft\queue\jobs\ReplaceRelations;
use craft\services\DeletionBlockers;
use craft\services\Fields;

/**
 * Describes what writes affect: the deletion blockers the control panel shows before configuration or elements are
 * deleted, and the conditions a field layout change leaves referring to a field that’s gone.
 *
 * @since 5.13.0
 */
class ChangeWarnings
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
    public function configurationBlockers(ConfigurationTypeInterface $type, array $item): array
    {
        [$subjectType, $id] = match ($type) {
            ConfigurationType::Sections => ['section', $item['id']],
            ConfigurationType::EntryTypes => ['entry-type', $item['id']],
            ConfigurationType::Fields => ['field', $item['id']],
            ConfigurationType::Volumes => ['volume', $item['id']],
            ConfigurationType::Sites => ['site', $item['id']],
            ConfigurationType::SiteGroups => ['site-group', $item['id']],
            ConfigurationType::UserGroups => ['user-group', $item['id']],
            ConfigurationType::ImageTransforms => ['image-transform', $item['id']],
            // Routes are found by their UID, which is their key in project config
            ConfigurationType::Routes => ['route', $item['uid']],
            // Types that plugins register have no deletion blockers
            default => [null, null],
        };

        if ($subjectType === null) {
            return [];
        }

        $subject = $this->deletionBlockers->findSubject($subjectType, $id);

        return $subject !== null ? $this->format($this->deletionBlockers->getBlockers($subjectType, $subject)) : [];
    }

    /**
     * Returns the active deletion blockers for an element, as the control panel lists them before deleting it.
     *
     * @param bool $transfersContent Whether a user’s entries will be transferred to another user, which takes care of
     * the blocker for the entries they author
     * @param bool $replacesRelations Whether relations to the element will be replaced, which takes care of the
     * blockers for elements that relate to it
     * @return list<array<string, mixed>>
     */
    public function elementBlockers(ElementInterface $element, bool $hardDelete, bool $transfersContent = false, bool $replacesRelations = false): array
    {
        return $this->format(array_filter(
            $this->deletionBlockers->getElementBlockers($element::class, ElementCollection::make([$element]), $hardDelete),
            fn(DeletionBlockerInterface $blocker) => (
                (!$transfersContent || !$blocker instanceof EntryAuthorsBlocker) &&
                (!$replacesRelations || !$blocker instanceof RelationDeletionBlocker)
            ),
        ));
    }

    /**
     * Returns the jobs that replace relations to an element with another element, as the control panel’s “Replace
     * relations” action does. Call it before the element is deleted, while its relations can still be found.
     *
     * @return list<ReplaceRelations>
     */
    public function relationReplacements(ElementInterface $element, bool $hardDelete, int $newTargetId): array
    {
        $jobs = [];

        foreach ($this->deletionBlockers->getElementBlockers($element::class, ElementCollection::make([$element]), $hardDelete) as $blocker) {
            if (!$blocker instanceof RelationDeletionBlocker || !$blocker->isActive()) {
                continue;
            }

            $jobs[] = ReplaceRelations::create($blocker->getSourceElementType(), $element::class, [$element->id], $newTargetId);
        }

        return $jobs;
    }

    /**
     * Returns the acknowledgement a delete with these blockers needs, or `null` when it needs none.
     *
     * Counts and descriptions are part of it, so it no longer matches once what the delete affects changes.
     *
     * @param list<array<string, mixed>> $blockers
     * @param array<mixed> $subject What’s being deleted, such as its type and ID
     */
    public function acknowledgement(array $blockers, array $subject): ?string
    {
        return $blockers !== [] ? substr(hash('sha256', json_encode([$subject, $blockers], JSON_THROW_ON_ERROR)), 0, 16) : null;
    }

    /**
     * @param DeletionBlockerInterface[] $blockers
     * @return list<array<string, mixed>>
     */
    private function format(array $blockers): array
    {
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
        ], fn($value) => $value !== null), array_filter($blockers, fn(DeletionBlockerInterface $blocker) => $blocker->isActive())));
    }

    /**
     * Returns the conditions that a field layout update will leave referring to fields it removes. Call it before the
     * write: Craft drops rules for fields that are gone, so afterward they can no longer be found.
     *
     * @param array<string, mixed> $item The record as configuration_get returns it, before the write
     * @param array<string, mixed> $attributes The attributes the update changes
     * @return list<array<string, mixed>>
     */
    public function layoutWarnings(ConfigurationTypeInterface $type, array $item, array $attributes): array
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
            // Elements can also be passed as JSON, as FieldLayoutConfig accepts them
            $elements = is_string($tab['elements'] ?? null) ? json_decode($tab['elements'], true) : ($tab['elements'] ?? null);

            foreach (is_array($elements) ? $elements : [] as $element) {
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
