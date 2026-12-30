<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Mcp\ElementResourceLinks;
use CraftCms\Cms\Mcp\Elements\ElementAdapter;
use CraftCms\Cms\Mcp\Elements\ElementAdapterRegistry;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\Mcp\Serializers\ElementSerializer;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;

/**
 * Entry-specific MCP capabilities. Entries are listed and managed through the `elements_*` tools.
 *
 * @since 6.0.0
 */
readonly class Entries
{
    private const array PositionSchema = [
        'type' => 'object',
        'description' => 'Where to put the entry among the target field’s entries: {"index": 0} for a zero-based position, {"before": <entry ID>}, or {"after": <entry ID>}. Defaults to the end.',
        'properties' => [
            'index' => ['type' => 'integer', 'minimum' => 0],
            'before' => ['type' => 'integer'],
            'after' => ['type' => 'integer'],
        ],
        'additionalProperties' => false,
        'maxProperties' => 1,
    ];

    public function __construct(
        private McpActor $actor,
        private ElementSerializer $elementSerializer,
        private Elements $elements,
        private ElementAdapterRegistry $adapters,
        private Workflows $workflows,
    ) {}

    /** @return array{entry: array<string, mixed>} */
    #[McpResourceTemplate(
        uriTemplate: ElementResourceLinks::Templates[Entry::class],
        name: 'craft-entries-get',
        title: 'Craft Entry',
        description: 'A JSON Craft CMS entry record addressed by element ID and site ID.',
        mimeType: 'application/json',
    )]
    public function resourceByIdAndSite(int $id, int $siteId): array
    {
        $entry = $this->elements->getElementById($id, Entry::class, $siteId, [
            'status' => [Entry::STATUS_ENABLED, Entry::STATUS_DISABLED, Entry::STATUS_ARCHIVED],
            'trashed' => null,
        ]);

        if (! $entry || ! Gate::forUser($this->actor->user())->allows('view', $entry)) {
            throw new ResourceReadException('Entry not found.');
        }

        return ['entry' => $this->elementSerializer->serialize($entry)];
    }

    /**
     * @param  int  $id  ID of the nested entry to move.
     * @param  int  $ownerId  ID of the entry that holds it. To change only a draft, give the draft’s ID, or the ID of a nested entry the draft has its own copy of.
     * @param  int|null  $toOwnerId  ID of the entry to move it into, such as another column. Defaults to ownerId. In a draft, the same rule as ownerId applies.
     * @param  string|null  $toField  Handle of the target owner’s Matrix field. Defaults to the entry’s current field.
     * @param  array<string, int>  $position
     * @param  int|null  $siteId  Site ID to load the owners in, for entries that exist only in some sites.
     * @return array{id: int, ownerId: int, field: string, entries: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'nested_entries_move',
        description: 'Moves a nested entry, such as a Matrix entry, to a position in its field, or into another owner’s Matrix field that accepts its entry type, leaving the other entries as they are. Moving it to another owner or field copies it with its nested entries and deletes the original, so it gets a new ID. A draft shares the nested entries it hasn’t changed with its canonical entry, so moving into or out of one of those changes both; update the draft’s Matrix field first to give the draft its own copy. Returns its ID and the target field’s entries in order.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    public function moveNested(
        int $id,
        int $ownerId,
        ?int $toOwnerId = null,
        ?string $toField = null,
        #[Schema(definition: self::PositionSchema)]
        array $position = [],
        ?int $siteId = null,
    ): array {
        $owner = $this->owner($ownerId, $siteId);
        $entry = Entry::find()->id($id)->owner($owner)->drafts(null)->status(null)->one();

        if (! $entry instanceof Entry || ! $entry->getField() instanceof Matrix) {
            throw new ToolCallException("Entry $id isn’t a nested entry of entry $ownerId. In a draft, use the nested entry IDs the draft lists.");
        }

        $field = $entry->getField()->handle;
        $target = $toOwnerId === null || $toOwnerId === $owner->id ? $owner : $this->owner($toOwnerId, $siteId);
        $toField ??= $field;
        $targetField = $this->matrix($target, $toField);

        if ($target === $owner && $toField === $field) {
            $this->assertSavesInPlace($owner);
            $ids = array_values(array_diff($this->ids($owner, $targetField), [$entry->id]));
            $this->save($owner, [$field => ['sortOrder' => $this->insert($ids, $entry->id, $position)]]);

            return $this->moved($entry->id, $this->owner($owner->id, $siteId), $targetField);
        }

        if (! $targetField->isEntryTypeAvailableForOwner($entry->getTypeId(), $target)) {
            throw new ToolCallException(sprintf('The %s field doesn’t accept %s entries.', $toField, $entry->getType()->handle));
        }

        for ($ancestor = $target; $ancestor !== null; $ancestor = $ancestor->getOwner()) {
            if ($ancestor->id === $entry->id || $ancestor->getCanonicalId() === $entry->getCanonicalId()) {
                throw new ToolCallException("Entry $id can’t be moved into itself or its own nested entries.");
            }
        }

        foreach ([$owner, $target] as $element) {
            if (! Gate::forUser($this->actor->user())->allows('save', $element)) {
                throw new ToolCallException("You are not authorized to save entry $element->id.");
            }

            $this->assertSavesInPlace($element);
        }

        $sortOrder = $this->insert($this->ids($target, $targetField), 0, $position);

        $newId = DB::transaction(function () use ($entry, $owner, $field, $target, $targetField, $sortOrder, $siteId): int {
            $copy = $this->elements->duplicateElement($entry, [
                'fieldId' => $targetField->id,
                'primaryOwner' => $target,
                'owner' => $target,
                'sortOrder' => null,
            ]);
            $sortOrder[array_search(0, $sortOrder, true)] = $copy->id;

            if ($target === $owner) {
                $this->save($owner, [$field => ['delete' => [$entry->id]], $targetField->handle => ['sortOrder' => $sortOrder]]);
            } else {
                $this->save($target, [$targetField->handle => ['sortOrder' => $sortOrder]]);
                $this->save($this->owner($owner->id, $siteId), [$field => ['delete' => [$entry->id]]]);
            }

            return $copy->id;
        });

        return $this->moved($newId, $this->owner($target->id, $siteId), $targetField);
    }

    /**
     * Saving an entry that requires approval saves a new draft of it instead, which the move wouldn’t show, and a copy
     * wouldn’t belong to. Nested entries require approval when their root owner does.
     */
    private function assertSavesInPlace(Entry $owner): void
    {
        $root = $owner->getRootOwner();

        if (! $root->getIsDraft() && $this->workflows->requiresApproval($root)) {
            throw new ToolCallException("Entry $owner->id requires approval. Create a draft of it with drafts_create, and move the entry within the draft.");
        }
    }

    private function owner(int $id, ?int $siteId): Entry
    {
        $owner = $this->entryAdapter()->find($id, null, $siteId);

        if (! $owner instanceof Entry || ! Gate::forUser($this->actor->user())->allows('view', $owner)) {
            throw new ToolCallException("Entry $id not found.");
        }

        return $owner;
    }

    private function matrix(Entry $owner, string $handle): Matrix
    {
        $field = $owner->getFieldLayout()?->getFieldByHandle($handle);

        if (! $field instanceof Matrix) {
            throw new ToolCallException("Entry $owner->id has no Matrix field with the handle “{$handle}”.");
        }

        return $field;
    }

    /** @return list<int> */
    private function ids(Entry $owner, Matrix $field): array
    {
        return array_values(Entry::find()->fieldId($field->id)->owner($owner)->drafts(null)->status(null)->ids());
    }

    /**
     * Inserts an ID into a list of IDs at a position.
     *
     * @param  list<int>  $ids
     * @param  array<string, int>  $position
     * @return list<int>
     */
    private function insert(array $ids, int $id, array $position): array
    {
        $index = count($ids);

        if (isset($position['index'])) {
            $index = min($position['index'], $index);
        } elseif (isset($position['before']) || isset($position['after'])) {
            $anchor = $position['before'] ?? $position['after'];
            $index = array_search($anchor, $ids, true);

            if ($index === false) {
                throw new ToolCallException("Entry $anchor isn’t in the target field.");
            }

            $index += isset($position['after']) ? 1 : 0;
        }

        array_splice($ids, $index, 0, [$id]);

        return $ids;
    }

    /** @param  array<string, mixed>  $fields */
    private function save(Entry $owner, array $fields): void
    {
        $this->entryAdapter()->update($owner, [], $fields, $this->actor->user());
    }

    /** @return array{id: int, ownerId: int, field: string, entries: list<array<string, mixed>>} */
    private function moved(int $id, Entry $owner, Matrix $field): array
    {
        $entries = Entry::find()->fieldId($field->id)->owner($owner)->drafts(null)->status(null)->all();

        return [
            'id' => $id,
            'ownerId' => $owner->id,
            'field' => $field->handle,
            'entries' => array_values(array_map($this->elementSerializer->summarize(...), $entries)),
        ];
    }

    private function entryAdapter(): ElementAdapter
    {
        return $this->adapters->find('entries') ?? throw new ToolCallException('Entries aren’t supported.');
    }
}
