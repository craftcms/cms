<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\GarbageCollection\GarbageCollection;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Deletes elements which have a `fieldId` value, but it’s set to an invalid field ID or a field whose type
 * can’t own nested elements, or they're missing a row in the `elements_owners` table.
 *
 * @since 6.0.0
 */
class DeleteOrphanedNestedElements extends GarbageCollectionAction
{
    public function __construct(
        GarbageCollection $garbageCollection,
        GeneralConfig $generalConfig,
        /** @var class-string<ElementInterface> */
        private readonly string $elementType,
        private readonly string $table,
        private readonly string $fieldForeignKey = 'fieldId',
    ) {
        parent::__construct($garbageCollection, $generalConfig);
    }

    public function __invoke(): void
    {
        $this->components->task(
            sprintf('deleting orphaned nested %s', $this->elementType::pluralLowerDisplayName()),
            function (): void {
                // IDs of nested elements where the owner no longer exists
                $ids1 = DB::table(Table::ELEMENTS, 'el')
                    ->join($this->table.' as t', 't.id', 'el.id')
                    ->leftJoin(Table::ELEMENTS_OWNERS.' as eo', 'eo.elementId', 'el.id')
                    ->whereNotNull("t.{$this->fieldForeignKey}")
                    ->whereNull('eo.elementId')
                    ->pluck('el.id');

                // IDs of fields whose type can't own nested elements, such as a Matrix field changed to Plain Text.
                // Fields whose type class is missing are left alone, as their plugin may be reinstalled.
                $nonContainerFieldIds = DB::table(Table::FIELDS)
                    ->pluck('type', 'id')
                    ->filter(fn (string $type): bool => class_exists($type) && ! is_subclass_of($type, ElementContainerFieldInterface::class))
                    ->keys();

                // IDs of nested elements where the field no longer exists or can't own them
                $ids2 = DB::table(Table::ELEMENTS, 'el')
                    ->join($this->table.' as t', 't.id', 'el.id')
                    ->leftJoin(Table::FIELDS.' as f', 'f.id', "t.{$this->fieldForeignKey}")
                    ->whereNotNull("t.{$this->fieldForeignKey}")
                    ->where(fn (Builder $query) => $query
                        ->whereNull('f.id')
                        ->orWhereIn('f.id', $nonContainerFieldIds))
                    ->pluck('el.id');

                $ids = $ids1->merge($ids2)->unique();

                if ($ids->isNotEmpty()) {
                    DB::table(Table::ELEMENTS)
                        ->whereIn('id', $ids)
                        ->delete();
                }
            }
        );
    }
}
