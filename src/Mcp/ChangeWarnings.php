<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\DeletionBlocker\BlockerRegistry;
use CraftCms\Cms\DeletionBlocker\Contracts\ResolvableDeletionBlockerInterface;
use CraftCms\Cms\DeletionBlocker\SubjectTypeRegistry;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\DeletionBlockers\Contracts\DeletionBlockerInterface;
use CraftCms\Cms\Element\DeletionBlockers\EntryAuthorsBlocker;
use CraftCms\Cms\Element\DeletionBlockers\RelationDeletionBlocker;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Jobs\ReplaceRelations;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface;
use CraftCms\Cms\Mcp\Enums\ConfigurationType;
use CraftCms\Cms\Support\Json;

/**
 * Describes what deletes affect: the deletion blockers the control panel shows before configuration or elements are
 * deleted.
 *
 * @since 6.0.0
 */
readonly class ChangeWarnings
{
    public function __construct(
        private SubjectTypeRegistry $subjectTypes,
        private BlockerRegistry $blockers,
    ) {}

    /**
     * Returns the active deletion blockers for a record, as the control panel lists them before deleting it.
     *
     * @param  array<string, mixed>  $item  The record as configuration_get returns it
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
            // Other types, including those plugins register, have no deletion subject type
            default => [null, null],
        };

        if ($subjectType === null) {
            return [];
        }

        $subject = $this->subjectTypes->find($subjectType, $id);

        return $subject !== null ? $this->format($this->blockers->blockers($subjectType, $subject)) : [];
    }

    /**
     * Returns the active deletion blockers for an element, as the control panel lists them before deleting it.
     *
     * @param  bool  $transfersContent  Whether a user’s entries will be transferred to another user, which takes care
     *                                  of the blocker for the entries they author
     * @param  bool  $replacesRelations  Whether relations to the element will be replaced, which takes care of the
     *                                   blockers for elements that relate to it
     * @return list<array<string, mixed>>
     */
    public function elementBlockers(ElementInterface $element, bool $hardDelete, bool $transfersContent = false, bool $replacesRelations = false): array
    {
        return $this->format(array_filter(
            $element::deletionBlockers(ElementCollection::make([$element]), $hardDelete),
            fn (DeletionBlockerInterface $blocker): bool => (
                (! $transfersContent || ! $blocker instanceof EntryAuthorsBlocker) &&
                (! $replacesRelations || ! $blocker instanceof RelationDeletionBlocker)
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

        foreach ($element::deletionBlockers(ElementCollection::make([$element]), $hardDelete) as $blocker) {
            if (! $blocker instanceof RelationDeletionBlocker || ! $blocker->isActive()) {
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
            'items' => $blocker instanceof ResolvableDeletionBlockerInterface
                ? array_map(fn (array $item): array => array_filter([
                    'label' => $item['label'],
                    'count' => $item['count'],
                    'description' => $item['description'],
                ], fn (mixed $value): bool => $value !== null), $blocker->getItems())
                : null,
        ], fn (mixed $value): bool => $value !== null), $active));
    }
}
