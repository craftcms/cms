<?php

declare(strict_types=1);

namespace CraftCms\Cms\Import;

use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Support\Facades\Import;

/**
 * Suggests the keys an import step's row filter can use, each with values its items have for it.
 *
 * @since 6.0.0
 */
class RowFilterSuggestions
{
    /** How many different values are suggested for each key. */
    public const int MAX_VALUES = 50;

    /** Longer values, such as body text, aren't suggested. */
    public const int MAX_VALUE_LENGTH = 100;

    /**
     * Only keys the row filter can read a scalar from are suggested, so nothing inside a list is.
     *
     * @return list<array{key: string, values: list<string>}>
     */
    public function suggest(BaseImporter $step): array
    {
        $items = $step->withLocalFile(fn (string $filePath): array => Import::getFormattedData($filePath, $step));
        $keys = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $this->collect($item, '', $keys);
            }
        }

        ksort($keys, SORT_NATURAL | SORT_FLAG_CASE);

        // PHP turns numeric array keys into integers
        return array_map(fn (int|string $key, array $values): array => [
            'key' => (string) $key,
            'values' => array_map(strval(...), array_keys($values)),
        ], array_keys($keys), $keys);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, array<array-key, true>>  $keys
     */
    private function collect(array $data, string $prefix, array &$keys): void
    {
        foreach ($data as $name => $value) {
            $key = $prefix.$name;

            if (is_array($value)) {
                if (! array_is_list($value)) {
                    $this->collect($value, "$key.", $keys);
                }

                continue;
            }

            if (! is_scalar($value) || ImportHelper::isReservedDataPath($key)) {
                continue;
            }

            $keys[$key] ??= [];
            $value = BaseImporter::rowFilterString($value);

            // the filter's own values are trimmed, so one with space around it would never match
            if ($value !== '' && $value === trim($value) && mb_strlen($value) <= self::MAX_VALUE_LENGTH && count($keys[$key]) < self::MAX_VALUES) {
                $keys[$key][$value] = true;
            }
        }
    }
}
