<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Sources;

use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Nodes\Field;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports the rows of an Eloquent model.
 *
 * Each exportable model has its own subclass, which names it in `targetClass()`, declares its columns, and can
 * scope its query (see `SystemMessageExportSource`).
 *
 * @since 6.0.0
 */
abstract class ModelExportSource extends ExportSource
{
    /**
     * How many models are loaded at a time.
     */
    public const int BATCH_SIZE = 500;

    public protected(set) ?int $offset = null;

    public protected(set) ?int $limit = null;

    /**
     * Returns the model class the source exports.
     *
     * @return class-string<Model>
     */
    abstract public static function targetClass(): string;

    #[Override]
    protected static function settingNames(): array
    {
        return ['offset', 'limit'];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [
            'offset' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function offset(int|string|null $offset): self
    {
        $this->offset = $offset === null || $offset === '' ? null : (int) $offset;

        return $this;
    }

    public function limit(int|string|null $limit): self
    {
        $this->limit = $limit === null || $limit === '' ? null : (int) $limit;

        return $this;
    }

    /**
     * Returns the query for the models to export, ordered by primary key.
     *
     * @return Builder<Model>
     */
    public function query(): Builder
    {
        $model = new (static::targetClass());

        return $this->scopeQuery($model->newQuery()->orderBy($model->getKeyName()))
            ->offset($this->offset ?? 0)
            ->limit($this->limit);
    }

    /**
     * Narrows the query to the models the source's settings name.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected function scopeQuery(Builder $query): Builder
    {
        return $query;
    }

    #[Override]
    public function items(array $with = []): iterable
    {
        return $this->query()->lazy(self::BATCH_SIZE);
    }

    #[Override]
    public function settingsUi(): array
    {
        return [
            Field::make(t('Offset'), Number::make('offset')->min(0)->size(5)),
            Field::make(t('Limit'), Number::make('limit')->min(1)->size(5)),
        ];
    }

    #[Override]
    public function ids(): array
    {
        return $this->query()->pluck((new (static::targetClass()))->getKeyName())->all();
    }

    #[Override]
    public function itemsForIds(array $ids, array $with = []): iterable
    {
        return self::modelsInOrder(static::targetClass(), $ids);
    }

    /**
     * Returns the models with the given primary keys, in the order given.
     *
     * @param  class-string<Model>  $modelClass
     * @param  list<int|string>  $ids
     * @return list<Model>
     */
    public static function modelsInOrder(string $modelClass, array $ids): array
    {
        $models = (new $modelClass)->newQuery()->whereKey($ids)->get()->keyBy(fn (Model $model): string => (string) $model->getKey());

        return array_values(array_filter(array_map(fn (int|string $id): ?Model => $models[(string) $id] ?? null, $ids)));
    }

    #[Override]
    public function count(): ?int
    {
        return $this->query()->count();
    }

    /**
     * Returns a column for each attribute name.
     *
     * @param  array<string, string>  $labels  Column labels, keyed by attribute name.
     * @return list<ExportColumn>
     */
    protected static function attributeColumns(array $labels): array
    {
        return array_map(
            fn (string $attribute, string $label): ExportColumn => ExportColumn::make($attribute, $label, fn (Model $model): mixed => $model->getAttribute($attribute)),
            array_keys($labels),
            $labels,
        );
    }
}
