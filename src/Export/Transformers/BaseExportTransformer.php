<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Transformers;

use CraftCms\Cms\Export\Sources\ExportSource;

/**
 * Reshapes exported rows: adds, drops, renames or combines their keys.
 *
 * @since 6.0.0
 */
abstract class BaseExportTransformer
{
    /**
     * Returns the row to write for an item.
     *
     * Formats that hold rows in columns, such as CSV, take their columns from the first row this returns.
     *
     * `$row` is already masked, but `$item` isn't, so a transformer that reads sensitive data from `$item` exports it
     * unmasked unless it masks it itself.
     *
     * @param  array<string, mixed>  $row  The item's values, keyed by column key.
     * @param  mixed  $item  What the source read: an element, an Eloquent model, or a value a query source yielded.
     * @return array<string, mixed>
     */
    abstract public function transform(array $row, mixed $item, ExportSource $source): array;

    /**
     * Returns the eager-loading paths `transform()` reads from element items, so they're loaded for each batch of
     * items instead of one item at a time.
     *
     * @return list<string|array<string, mixed>>
     */
    public function with(): array
    {
        return [];
    }
}
