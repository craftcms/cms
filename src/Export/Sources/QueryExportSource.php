<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Sources;

use Closure;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\ExportSourceTypes;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laravel\SerializableClosure\SerializableClosure;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports whatever a closure returns: an element query, an Eloquent or query builder, or any iterable.
 *
 * Only code can create one, never the control panel, since a query can read any table:
 *
 * ```php
 * new QueryExportSource(
 *     fn () => DB::table('orders')->where('total', '>', 100),
 *     columns: ['id', 'email', 'total'],
 * );
 * ```
 *
 * An element query exports through its element type's source, with that source's columns. Anything else exports
 * the columns given, or else the keys of the first item. A generator can only be read once, so return a closure that
 * yields the rows instead, or give the columns.
 *
 * @since 6.0.0
 */
class QueryExportSource extends ExportSource
{
    /**
     * How many rows a builder loads at a time.
     */
    public const int BATCH_SIZE = 500;

    private ?ExportSource $elementSource = null;

    private bool $isResolved = false;

    private mixed $resolved = null;

    /**
     * @param  Closure(): (ElementQueryInterface|EloquentBuilder<*>|QueryBuilder|iterable<mixed>)  $query
     * @param  list<string|ExportColumn>|null  $columns  The columns to export, by key or as `ExportColumn` objects.
     */
    public function __construct(
        private readonly Closure $query,
        private readonly ?array $columns = null,
        private readonly string $name = '',
    ) {
        parent::__construct();
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Query');
    }

    #[Override]
    public function filename(): string
    {
        return $this->elementSource()?->filename() ?? ($this->name !== '' ? $this->name : 'export');
    }

    #[Override]
    public function rootTag(): string
    {
        return $this->elementSource()?->rootTag() ?? 'items';
    }

    #[Override]
    public function columns(?array $keys = null): array
    {
        if (($source = $this->elementSource()) !== null) {
            return $source->columns($keys ?? $this->columnKeys());
        }

        return parent::columns($keys);
    }

    #[Override]
    protected function defineColumns(): array
    {
        $columns = $this->columns;

        if ($columns === null) {
            $first = null;

            foreach ($this->rows() as $item) {
                $first = $item;
                break;
            }

            $columns = $first === null ? [] : array_map(strval(...), array_keys((array) (is_object($first) && method_exists($first, 'toArray') ? $first->toArray() : $first)));
        }

        return array_map(fn (string|ExportColumn $column): ExportColumn => $column instanceof ExportColumn ? $column : ExportColumn::make($column), $columns);
    }

    #[Override]
    public function items(array $with = []): iterable
    {
        return $this->elementSource()?->items($with) ?? $this->rows();
    }

    /**
     * Returns the IDs of an element query's elements or an Eloquent builder's models; other results have none.
     */
    #[Override]
    public function ids(): ?array
    {
        $result = $this->result();

        return match (true) {
            $this->elementSource() !== null => $this->elementSource()->ids(),
            $result instanceof EloquentBuilder => (clone $result)->pluck($result->getModel()->getQualifiedKeyName())->all(),
            default => null,
        };
    }

    #[Override]
    public function itemsForIds(array $ids, array $with = []): iterable
    {
        $result = $this->result();

        return match (true) {
            $this->elementSource() !== null => $this->elementSource()->itemsForIds($ids, $with),
            $result instanceof EloquentBuilder => ModelExportSource::modelsInOrder($result->getModel()::class, $ids),
            default => parent::itemsForIds($ids, $with),
        };
    }

    /**
     * Queued runs carry the closure to each job, so it must be one Laravel can serialize, such as one that's defined
     * in a file and uses no objects that can't be serialized.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function __serialize(): array
    {
        return [
            'query' => new SerializableClosure($this->query),
            'columns' => $this->columns,
            'name' => $this->name,
        ];
    }

    #[Override]
    public function __unserialize(array $data): void
    {
        $this->__construct($data['query']->getClosure(), $data['columns'], $data['name']);
    }

    #[Override]
    public function count(): ?int
    {
        $result = $this->result();

        return match (true) {
            $this->elementSource() !== null => $this->elementSource()->count(),
            $result instanceof EloquentBuilder, $result instanceof QueryBuilder => $result->count(),
            is_array($result) => count($result),
            default => null,
        };
    }

    /**
     * @return list<string>|null
     */
    private function columnKeys(): ?array
    {
        return $this->columns === null
            ? null
            : array_map(fn (string|ExportColumn $column): string => $column instanceof ExportColumn ? $column->key : $column, $this->columns);
    }

    private function elementSource(): ?ExportSource
    {
        $result = $this->result();

        if ($this->elementSource === null && $result instanceof ElementQueryInterface) {
            $sourceClass = app(ExportSourceTypes::class)->forElementType($result->elementType) ?? ElementExportSource::class;
            $this->elementSource = ElementExportSource::forQuery($result, $sourceClass);
        }

        return $this->elementSource;
    }

    private function result(): mixed
    {
        if (! $this->isResolved) {
            $this->resolved = ($this->query)();
            $this->isResolved = true;
        }

        return $this->resolved;
    }

    /**
     * @return iterable<mixed>
     */
    private function rows(): iterable
    {
        $result = $this->result();

        if ($result instanceof EloquentBuilder || $result instanceof QueryBuilder) {
            if (empty($result instanceof EloquentBuilder ? $result->getQuery()->orders : $result->orders)) {
                return $result->cursor();
            }

            return $result->lazy(self::BATCH_SIZE);
        }

        // a closure that yields the rows can be read more than once, unlike a generator
        if ($result instanceof Closure) {
            return $result();
        }

        return $result;
    }
}
