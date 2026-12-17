<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Eloquent;

use CraftCms\Cms\Database\Table;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Records which Eloquent model row each {@see EloquentElement} represents.
 *
 * The links live in Craft's own `elements_models` table, so the model and its table stay unchanged.
 *
 * @since 6.0.0
 */
#[Singleton]
class ModelLinks
{
    public function elementId(Model $model): ?int
    {
        if ($model->getKey() === null) {
            return null;
        }

        $elementId = DB::table(Table::ELEMENTS_MODELS)
            ->whereIn('modelType', $this->modelTypes($model))
            ->where('modelKey', (string) $model->getKey())
            ->value('elementId');

        return $elementId === null ? null : (int) $elementId;
    }

    /**
     * @param  list<int|string>  $keys
     * @return list<string> Which of a model class's keys are linked to an element
     */
    public function linkedKeys(Model $model, array $keys): array
    {
        return DB::table(Table::ELEMENTS_MODELS)
            ->whereIn('modelType', $this->modelTypes($model))
            ->whereIn('modelKey', array_map(strval(...), $keys))
            ->pluck('modelKey')
            ->all();
    }

    /**
     * @param  list<int|string>  $keys
     * @return array<string, int> The elements linked to a model class's keys, indexed by key
     */
    public function elementIds(Model $model, array $keys): array
    {
        return DB::table(Table::ELEMENTS_MODELS)
            ->useWritePdo()
            ->whereIn('modelType', $this->modelTypes($model))
            ->whereIn('modelKey', array_map(strval(...), $keys))
            ->pluck('elementId', 'modelKey')
            ->map(fn (mixed $elementId): int => (int) $elementId)
            ->all();
    }

    /**
     * The elements linked to a model class's rows that no longer exist, such as rows
     * deleted by a query builder or in SQL, which fire no model events.
     *
     * Rows hidden by global scopes or soft-deleted still count as existing.
     *
     * @return list<int>
     */
    public function orphanedElementIds(Model $model): array
    {
        $elementIds = [];

        DB::table(Table::ELEMENTS_MODELS)
            ->whereIn('modelType', $this->modelTypes($model))
            ->chunkById(1000, function (Collection $links) use ($model, &$elementIds): void {
                $existingKeys = array_flip(array_map(strval(...), $model->newQueryWithoutScopes()
                    ->useWritePdo()
                    ->whereKey($links->pluck('modelKey')->all())
                    ->pluck($model->getKeyName())
                    ->all()));

                foreach ($links as $link) {
                    if (! isset($existingKeys[$link->modelKey])) {
                        $elementIds[] = (int) $link->elementId;
                    }
                }
            }, 'elementId');

        return $elementIds;
    }

    /**
     * Whether the row an element is linked to exists, read from the write connections so a lagging read replica can't hide it.
     */
    public function linkedRowExists(Model $model, int $elementId): bool
    {
        $key = DB::table(Table::ELEMENTS_MODELS)->useWritePdo()->where('elementId', $elementId)->value('modelKey');

        return $key !== null && $model->newQueryWithoutScopes()->useWritePdo()->whereKey($key)->exists();
    }

    /**
     * Moves a model's link to its new key, after the key itself has changed.
     */
    public function rekey(Model $model, int|string $originalKey): void
    {
        DB::table(Table::ELEMENTS_MODELS)
            ->whereIn('modelType', $this->modelTypes($model))
            ->where('modelKey', (string) $originalKey)
            ->update(['modelKey' => (string) $model->getKey()]);
    }

    /**
     * The names a model's links can be stored under: its current morph class, its class name, and any of its
     * morph map aliases. A link keeps the name the model had when it was linked, so adding the model to the
     * morph map later doesn't strand its links.
     *
     * @return list<string>
     */
    public function modelTypes(Model $model): array
    {
        return array_values(array_unique([
            $model->getMorphClass(),
            $model::class,
            ...array_keys(Relation::morphMap(), $model::class, true),
        ]));
    }

    public function link(int $elementId, Model $model): void
    {
        DB::table(Table::ELEMENTS_MODELS)->upsert([
            'elementId' => $elementId,
            'modelType' => $model->getMorphClass(),
            'modelKey' => (string) $model->getKey(),
        ], ['elementId'], ['modelType', 'modelKey']);
    }

    /**
     * @param  list<int>  $elementIds
     * @return array<int, string> The linked models' keys, indexed by element ID
     */
    public function modelKeys(array $elementIds): array
    {
        return DB::table(Table::ELEMENTS_MODELS)
            ->whereIn('elementId', $elementIds)
            ->pluck('modelKey', 'elementId')
            ->all();
    }

    /**
     * The two sides of the join between a model's table and its links: the model's
     * key and the link's `modelKey`, made comparable.
     *
     * The link stores keys as strings, so an integer key compares against it cast
     * to an integer, and any other key — a PostgreSQL `uuid`, say — as text.
     *
     * @return array{0: Expression<*>|string, 1: Expression<*>}
     */
    public function joinColumns(Model $model): array
    {
        $grammar = DB::getQueryGrammar();
        $modelKey = $model->getQualifiedKeyName();
        $linkKey = $grammar->wrap(Table::ELEMENTS_MODELS.'.modelKey');

        if ($model->getKeyType() === 'int') {
            $type = match (DB::getDriverName()) {
                'mysql', 'mariadb' => 'SIGNED',
                'pgsql' => 'BIGINT',
                default => 'INTEGER',
            };

            return [$modelKey, new Expression("CAST($linkKey AS $type)")];
        }

        if (DB::getDriverName() === 'pgsql') {
            return [new Expression('CAST('.$grammar->wrap($modelKey).' AS TEXT)'), new Expression($linkKey)];
        }

        return [$modelKey, new Expression($linkKey)];
    }
}
