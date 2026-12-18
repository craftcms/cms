<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use Override;

use function CraftCms\Cms\t;

/**
 * Writes rows as comma-separated values, with the same `delimiter` and `listSeparator` settings that Import reads
 * CSV files with.
 *
 * @since 6.0.0
 */
class Csv implements ExportFormatInterface
{
    /**
     * Characters that make a spreadsheet read a cell as a formula, so cells starting with them get a leading tab.
     */
    private const array FORMULA_PREFIXES = ['=', '-', '+', '@'];

    /**
     * The characters the `delimiter` setting can choose, by name.
     */
    public const array DELIMITERS = [
        'comma' => ',',
        'tab' => "\t",
        'semicolon' => ';',
        'pipe' => '|',
    ];

    #[Override]
    public static function displayName(): string
    {
        return t('CSV');
    }

    #[Override]
    public static function extension(): string
    {
        return 'csv';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'text/csv';
    }

    #[Override]
    public static function settingsUi(array $settings): array
    {
        return [
            Field::make(t('Column Delimiter'), Choice::make('delimiter')
                ->options([
                    ['label' => t('Comma'), 'value' => 'comma'],
                    ['label' => t('Tab'), 'value' => 'tab'],
                    ['label' => t('Semicolon'), 'value' => 'semicolon'],
                    ['label' => t('Pipe'), 'value' => 'pipe'],
                ])
                ->value($settings['delimiter'] ?? 'comma')),
            Field::make(t('List Separator'), Text::make('listSeparator')
                ->value($settings['listSeparator'] ?? null))
                ->instructions(t('Lists, such as related entries, are written as JSON unless a separator is set.')),
        ];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [
            'delimiter' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::DELIMITERS))],
            'listSeparator' => ['nullable', 'string', 'max:16'],
        ];
    }

    #[Override]
    public static function write(iterable $rows, array $headers, $stream, array $settings = []): void
    {
        if ($headers === []) {
            return;
        }

        $delimiter = self::DELIMITERS[$settings['delimiter'] ?? 'comma'] ?? ',';
        fputcsv($stream, array_values($headers), $delimiter, escape: '');

        foreach ($rows as $row) {
            $cells = [];

            foreach (array_keys($headers) as $key) {
                $cells[] = self::cell($row[$key] ?? null, $settings);
            }

            fputcsv($stream, $cells, $delimiter, escape: '');
        }
    }

    /**
     * Returns a value as the text of a spreadsheet cell: lists joined by the `listSeparator` setting when they hold
     * only scalars and it's set, other arrays as JSON, and text that a spreadsheet would read as a formula with a
     * leading tab.
     *
     * @param  array<string, mixed>  $settings  The format's settings.
     */
    public static function cell(mixed $value, array $settings = []): string
    {
        if (is_array($value)) {
            $separator = $settings['listSeparator'] ?? null;

            if (is_string($separator) && $separator !== '' && array_is_list($value) && array_filter($value, fn (mixed $item): bool => ! is_scalar($item) && $item !== null) === []) {
                $value = implode($separator, array_map(fn (mixed $item): string => self::cell($item), $value));
            } else {
                return Json::encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $value = (string) $value;

        if ($value !== '' && in_array($value[0], self::FORMULA_PREFIXES, true) && ! is_numeric($value)) {
            return "\t$value";
        }

        return $value;
    }
}
