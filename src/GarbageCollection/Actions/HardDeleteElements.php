<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Eloquent\EloquentElement;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

/**
 * Hard-deletes eligible elements.
 *
 * Any soft-deleted nested elements that have revisions will be skipped, as their revisions may still be needed by the owner element.
 * Section entries aren’t nested, so they are hard-deleted along with their drafts and revisions.
 *
 * @since 6.0.0
 */
class HardDeleteElements extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        if (! $this->shouldHardDelete()) {
            return;
        }

        $normalElementTypes = [];
        $nestedElementTypes = [];

        foreach (Elements::getAllElementTypes() as $elementType) {
            if (is_subclass_of($elementType, NestedElementInterface::class)) {
                $nestedElementTypes[] = $elementType;
            } else {
                $normalElementTypes[] = $elementType;
            }
        }

        $this->components->task(
            'deleting trashed elements',
            function () use ($normalElementTypes, $nestedElementTypes): void {
                $this->deleteTrashedElements($normalElementTypes, $nestedElementTypes);
            },
        );
    }

    /**
     * @param  list<class-string>  $normalElementTypes
     * @param  list<class-string<NestedElementInterface>>  $nestedElementTypes
     */
    private function deleteTrashedElements(array $normalElementTypes, array $nestedElementTypes): void
    {
        // Users keep their photos while they’re in the trash, unless there’s a trash disk, so delete the photos of the
        // users being purged
        $this->hardDeleteQuery(DB::table(Table::ELEMENTS, 'e'), 'e')
            ->join(Table::USERS.' as u', 'u.id', 'e.id')
            ->whereNotNull('u.photoId')
            ->pluck('u.photoId')
            ->chunk($this->garbageCollection::CHUNK_SIZE)
            ->each(function ($photoIds): void {
                $photos = Asset::find()
                    ->id($photoIds->values()->all())
                    ->site('*')
                    ->unique()
                    ->status(null)
                    ->trashed(null)
                    ->all();

                foreach ($photos as $photo) {
                    Elements::deleteElement($photo, true);
                }
            });

        // Eloquent elements take their models with them, and stay in the trash if a model refuses to go
        [$eloquentElementTypes, $normalElementTypes] = collect($normalElementTypes)
            ->partition(fn (string $elementType): bool => is_subclass_of($elementType, EloquentElement::class))
            ->map->values()
            ->map->all()
            ->all();

        foreach ($eloquentElementTypes as $elementType) {
            $this->hardDeleteQuery(DB::table(Table::ELEMENTS))
                ->where('type', $elementType)
                ->pluck('id')
                ->chunk($this->garbageCollection::CHUNK_SIZE)
                ->each(fn ($idsChunk) => DB::table(Table::ELEMENTS)
                    ->whereIn('id', $elementType::deleteModels($idsChunk->values()->all()))
                    ->delete());
        }

        if ($normalElementTypes) {
            $this->hardDeleteQuery(DB::table(Table::ELEMENTS))
                ->whereIn('type', $normalElementTypes)
                ->delete();
        }

        if ($nestedElementTypes === []) {
            return;
        }

        // section entries aren't nested, so their revisions can't hold them back
        $this->hardDeleteQuery(DB::table(Table::ELEMENTS, 'e'), 'e')
            ->join(Table::ENTRIES.' as en', 'en.id', 'e.id')
            ->whereIn('e.type', $nestedElementTypes)
            ->whereNull('en.fieldId')
            ->pluck('e.id')
            ->chunk($this->garbageCollection::CHUNK_SIZE)
            ->each(function ($idsChunk): void {
                // delete drafts and revisions first, as PostgreSQL may not be able to cascade-delete them
                DB::table(Table::ELEMENTS)
                    ->whereIn('canonicalId', $idsChunk)
                    ->delete();
                DB::table(Table::ELEMENTS)
                    ->whereIn('id', $idsChunk)
                    ->delete();
            });

        // first get nested elements which are not nested (owned) and that don't have any revisions
        $ids1 = $this->hardDeleteQuery(DB::table(Table::ELEMENTS, 'e'), 'e')
            ->leftJoin(Table::REVISIONS.' as r', 'r.canonicalId', 'e.id')
            ->leftJoin(Table::ELEMENTS_OWNERS.' as eo', 'eo.elementId', '=', new Coalesce(['e.canonicalId', 'e.id']))
            ->whereIn('e.type', $nestedElementTypes)
            ->whereNull('r.id')
            ->whereNull('eo.elementId')
            ->pluck('e.id');

        // then get any nested elements that don't have any revisions, including nested ones
        $ids2 = $this->hardDeleteQuery(DB::table(Table::ELEMENTS, 'e'), 'e')
            ->leftJoin(Table::REVISIONS.' as r', 'r.canonicalId', '=', new Coalesce(['e.canonicalId', 'e.id']))
            ->whereIn('type', $nestedElementTypes)
            ->whereNull('r.id')
            ->pluck('e.id');

        $ids1
            ->merge($ids2)
            ->unique()
            ->chunk($this->garbageCollection::CHUNK_SIZE)
            ->each(function ($idsChunk): void {
                DB::table(Table::ELEMENTS)
                    ->whereIn('id', $idsChunk)
                    ->delete();
            });
    }
}
