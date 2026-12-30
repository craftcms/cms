<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\DeletionBlocker\BlockerRegistry;
use CraftCms\Cms\DeletionBlocker\ConditionReferencesBlocker;
use CraftCms\Cms\DeletionBlocker\Contracts\ResolvableDeletionBlockerInterface;
use CraftCms\Cms\DeletionBlocker\SubjectTypeRegistry;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\DeletionBlockerInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\ReplaceableDeletionBlockerInterface;
use CraftCms\Cms\Element\DeletionBlockers\EntryAuthorsBlocker;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface;
use CraftCms\Cms\Mcp\Enums\ConfigurationType;
use CraftCms\Cms\Support\Json;

/**
 * Describes what writes affect: the deletion blockers the control panel shows before configuration or elements are
 * deleted, and the conditions a field layout change leaves referring to a field that’s gone.
 *
 * @since 6.0.0
 */
readonly class ChangeWarnings
{
    public function __construct(
        private SubjectTypeRegistry $subjectTypes,
        private BlockerRegistry $blockers,
        private Fields $fields,
    ) {}

    /**
     * Returns the active deletion blockers for a record, as the control panel lists them before deleting it.
     *
     * @param  array<string, mixed>  $item  The record as configuration_get returns it
     * @return list<array<string, mixed>>
     */
    public function configurationBlockers(ConfigurationTypeInterface $type, array $item): array
    {
        $subject = $type->deletionSubject($item);

        if ($subject === null) {
            return [];
        }

        $found = $this->subjectTypes->find($subject['type'], $subject['id']);

        return $found !== null ? $this->format($this->blockers->blockers($subject['type'], $found)) : [];
    }

    /**
     * Returns the active deletion blockers for an element, as the control panel lists them before deleting it.
     *
     * @param  bool  $transfersContent  Whether a user’s entries will be transferred to another user, which takes care
     *                                  of the blocker for the entries they author
     * @param  bool  $replacesRelations  Whether references to the element will be replaced with another element,
     *                                   which takes care of the blockers that can replace them
     * @return list<array<string, mixed>>
     */
    public function elementBlockers(ElementInterface $element, bool $hardDelete, bool $transfersContent = false, bool $replacesRelations = false): array
    {
        return $this->format(array_filter(
            $element::deletionBlockers(ElementCollection::make([$element]), $hardDelete),
            fn (DeletionBlockerInterface $blocker): bool => (
                (! $transfersContent || ! $blocker instanceof EntryAuthorsBlocker) &&
                (! $replacesRelations || ! $blocker instanceof ReplaceableDeletionBlockerInterface)
            ),
        ));
    }

    /**
     * Returns the jobs that replace references to an element with another element, as the control panel’s “Replace
     * relations” action does. Call it before the element is deleted, while its references can still be found.
     *
     * @return list<object>
     */
    public function replacementJobs(ElementInterface $element, bool $hardDelete, ElementInterface $replacement): array
    {
        $jobs = [];

        foreach ($element::deletionBlockers(ElementCollection::make([$element]), $hardDelete) as $blocker) {
            if ($blocker instanceof ReplaceableDeletionBlockerInterface && $blocker->isActive()) {
                array_push($jobs, ...$blocker->getReplacementJobs($replacement));
            }
        }

        return $jobs;
    }

    /**
     * Returns the acknowledgement a delete with these blockers needs, or `null` when it needs none.
     *
     * Counts and descriptions are part of it, so it no longer matches once what the delete affects changes.
     *
     * @param  list<array<string, mixed>>  $blockers
     * @param  array<mixed>  $subject  What’s being deleted, such as its type and ID
     */
    public function acknowledgement(array $blockers, array $subject): ?string
    {
        return $blockers !== [] ? substr(hash('sha256', (string) Json::encode([$subject, $blockers], JSON_THROW_ON_ERROR)), 0, 16) : null;
    }

    /**
     * @param  DeletionBlockerInterface[]  $blockers
     * @return list<array<string, mixed>>
     */
    private function format(array $blockers): array
    {
        $active = array_filter($blockers, fn (DeletionBlockerInterface $blocker): bool => $blocker->isActive());

        // Details are control panel HTML, such as element indexes, so only resolvable blockers’ items are listed
        return array_values(array_map(fn (DeletionBlockerInterface $blocker): array => array_filter([
            'key' => $blocker instanceof ResolvableDeletionBlockerInterface ? $blocker->getKey() : null,
            'summary' => $blocker->getSummary(),
            'replaceable' => $blocker instanceof ReplaceableDeletionBlockerInterface ? true : null,
            'items' => match (true) {
                $blocker instanceof ConditionReferencesBlocker => $this->conditionItems($blocker),
                $blocker instanceof ResolvableDeletionBlockerInterface => array_map(fn (array $item): array => array_filter([
                    'label' => $item['label'],
                    'count' => $item['count'],
                    'description' => $item['description'],
                ], fn (mixed $value): bool => $value !== null), $blocker->getItems()),
                default => null,
            },
        ], fn (mixed $value): bool => $value !== null), $active));
    }

    /**
     * Returns the conditions that a field layout update will leave referring to fields it removes. Call it before the
     * write: Craft drops rules for fields that are gone, so afterward they can no longer be found.
     *
     * @param  array<string, mixed>  $item  The record as configuration_get returns it, before the write
     * @param  array<string, mixed>  $attributes  The attributes the update changes
     * @return list<array<string, mixed>>
     */
    public function layoutWarnings(ConfigurationTypeInterface $type, array $item, array $attributes): array
    {
        // Layouts the update replaces, grouped by element type
        $changes = [];

        foreach ($type->fieldLayoutElementTypes() as $attribute => $elementType) {
            if (array_key_exists($attribute, $attributes)) {
                $changes[$elementType][] = [$item[$attribute]['id'] ?? null, $this->layoutFieldUids($attributes[$attribute])];
            }
        }

        $warnings = [];

        foreach ($changes as $elementType => $layouts) {
            // Layout conditions only find fields in their own layout, which the new layout is validated against, and
            // the old layout’s conditions go away with it. Selection and source conditions find fields in any layout of
            // the element type, so only fields that leave all of them matter.
            $layoutIds = array_column($layouts, 0);
            $kept = array_merge(...array_column($layouts, 1));

            foreach ($this->fields->getLayoutsByType($elementType) as $layout) {
                if (! in_array($layout->id, $layoutIds, true)) {
                    foreach ($layout->getCustomFields() as $field) {
                        $kept[] = $field->uid;
                    }
                }
            }

            foreach ($layoutIds as $layoutId) {
                foreach ($this->fields->getLayoutById($layoutId ?? 0)?->getCustomFields() ?? [] as $field) {
                    if (! in_array($field->uid, $kept, true)) {
                        array_push($warnings, ...$this->conditionItems(new ConditionReferencesBlocker($field->uid, $field->name, $layoutId, $elementType)));
                        $kept[] = $field->uid;
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * Returns the UIDs of the fields in a field layout config.
     *
     * @return list<string>
     */
    private function layoutFieldUids(mixed $config): array
    {
        $config = is_array($config) ? $config : [];
        $config = is_array($config['config'] ?? null) ? $config['config'] : $config;
        $uids = [];

        // The layout hasn’t been validated yet, so this skips anything malformed and leaves it to the write to reject
        foreach (is_array($config['tabs'] ?? null) ? $config['tabs'] : [] as $tab) {
            // Elements can also be passed as JSON, as FieldLayoutConfig accepts them
            $elements = is_array($tab) ? ($tab['elements'] ?? null) : null;
            $elements = is_string($elements) ? Json::decodeIfJson($elements) : $elements;

            foreach (is_array($elements) ? $elements : [] as $element) {
                if (is_array($element) && is_string($element['fieldUid'] ?? null)) {
                    $uids[] = $element['fieldUid'];
                }
            }
        }

        return $uids;
    }

    /** @return list<array<string, mixed>> */
    private function conditionItems(ConditionReferencesBlocker $blocker): array
    {
        return array_map(fn (array $reference): array => array_filter([
            'label' => $reference['label'],
            'description' => $reference['description'],
            'fix' => $this->fix($reference['owner']),
        ]), $blocker->getReferences());
    }

    /**
     * Returns the tool and arguments that change a condition’s owner.
     *
     * @param  array{type: string, uid?: string, elementType?: string}|null  $owner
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
                'identifier' => ['uid' => $owner['uid'] ?? null],
            ],
            'elementSources' => ['tool' => 'element_sources_save', 'elementType' => $owner['elementType'] ?? null],
            default => null,
        };
    }
}
