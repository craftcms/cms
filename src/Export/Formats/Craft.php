<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Address\Addresses as AddressesService;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json as JsonSupport;
use CraftCms\Cms\Support\Str;
use InvalidArgumentException;
use Override;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Writes rows as a file Import reads, to move content between environments: a JSON object with a `craft` header and
 * the rows as `items`, streamed as they arrive.
 *
 * ```json
 * {
 *     "craft": {"formatVersion": 1, "source": "entries", "site": "default", "section": "news", "map": {…}, "matchCriteria": {"slug": "slug"}, "fieldSettings": {…}},
 *     "items": [{"uid": "…", "title": "…", "authors": [{"uid": "…", "username": "jo"}], "fields": {"body": "…"}}]
 * }
 * ```
 *
 * Items never hold IDs. They and the content they refer to (related elements, authors, parents) are identified by
 * UID along with a readable key, such as a slug. The header suggests how Import maps the items (`map`), matches them
 * (`matchCriteria`) and looks up what they refer to (`fieldSettings`) by the readable keys, which find what an earlier
 * import created, as Import gives each element it creates a new UID. Import's mapping screen starts from these
 * suggestions, and the person importing can match by UID instead.
 *
 * @since 6.0.0
 */
class Craft implements ExportFormatInterface
{
    /**
     * The version of the file's shape, which changes when Import would read files of the old shape differently.
     */
    public const int FORMAT_VERSION = 1;

    /**
     * The item key that says an item is an unpublished draft, which Import reads to save it as one.
     */
    public const string SAVE_AS_DRAFT = 'saveAsDraft';

    /**
     * The format setting holding the header, from `settings()`.
     */
    public const string HEADER = 'craftHeader';

    /**
     * The format setting holding where each column's value goes in an item, keyed by column key, from `settings()`.
     * Null leaves the column out.
     */
    public const string PATHS = 'craftPaths';

    private const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    #[Override]
    public static function displayName(): string
    {
        return t('Craft (for Import)');
    }

    /**
     * Files end in `.craft.json`, so Import reads them as JSON.
     */
    #[Override]
    public static function extension(): string
    {
        return 'craft.json';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'application/json';
    }

    #[Override]
    public static function settingsUi(array $settings): array
    {
        return [];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [];
    }

    /**
     * Returns why a source can't be exported in the Craft format, or null if it can. For now, the header maps one
     * field layout's fields, so a source whose elements can have several, such as a section with several entry types,
     * can't be.
     */
    public static function sourceError(ExportSource $source): ?string
    {
        if (! $source instanceof ElementExportSource || ! $source->spansLayouts()) {
            return null;
        }

        return t('{format} exports only one {layout} at a time, and these {elements} have several. Choose another format, or narrow the source to one {layout}.', [
            'format' => self::displayName(),
            'layout' => $source::layoutOwnerName(),
            'elements' => $source->elementType::pluralLowerDisplayName(),
        ]);
    }

    /**
     * Returns the format settings an export of a source's columns needs: the header, and where each column goes.
     *
     * @param  list<ExportColumn>  $columns
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException if the source's elements can have several field layouts, as the header has one
     *                                  map.
     */
    public static function settings(ExportSource $source, array $columns): array
    {
        $error = self::sourceError($source);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $paths = [];
        $map = [];
        $fieldSettings = [];

        foreach ($columns as $column) {
            if ($column->key === 'id') {
                // IDs differ between environments
                $paths[$column->key] = null;
            } elseif ($column->field !== null) {
                $paths[$column->key] = "fields.$column->key";
                $map[$column->key] = self::fieldMap($column->field, "fields.$column->key");
                $settings = self::fieldSettings($column->field);

                if ($settings !== []) {
                    $fieldSettings[$column->key] = $settings;
                }
            } elseif ($column->importAs !== null) {
                // Import reads unpublished drafts' flag by its own name
                $paths[$column->key] = $column->importAs === self::SAVE_AS_DRAFT ? $column->importAs : $column->key;
                $map[$column->importAs] = $paths[$column->key];

                if ($column->importSettings !== []) {
                    $fieldSettings[$column->importAs] = $column->importSettings;
                }
            }
        }

        $header = [
            'formatVersion' => self::FORMAT_VERSION,
            'source' => Str::camel(Str::plural(Str::beforeLast(class_basename($source), 'ExportSource'))),
        ];

        if ($source instanceof ElementExportSource) {
            $header['site'] = Sites::getSiteById($source->siteId())?->handle;
            $header += array_filter($source->scope(), fn (?string $value): bool => $value !== null);
        }

        $header['map'] = $map;

        // a readable key, which finds what earlier imports created too, as Import gives each element it creates a new UID
        foreach (['slug', 'username', 'filename'] as $key) {
            if (isset($map[$key])) {
                $header['matchCriteria'] = [$key => $map[$key]];
                break;
            }
        }

        if ($fieldSettings !== []) {
            $header['fieldSettings'] = $fieldSettings;
        }

        return [self::HEADER => $header, self::PATHS => $paths];
    }

    /**
     * Writes the header from the `craftHeader` setting, then each row as an item: custom fields' values under
     * `fields`, and the rest as they are, other than the columns the `craftPaths` setting leaves out.
     */
    #[Override]
    public static function write(iterable $rows, array $headers, $stream, array $settings = []): void
    {
        $paths = $settings[self::PATHS] ?? [];
        $header = JsonSupport::encode((object) ($settings[self::HEADER] ?? ['formatVersion' => self::FORMAT_VERSION]), self::FLAGS);
        $first = true;

        fwrite($stream, "{\n    \"craft\": ".self::indent($header).",\n    \"items\": [");

        foreach ($rows as $row) {
            $item = [];

            foreach ($row as $key => $value) {
                if (! array_key_exists($key, $paths)) {
                    // a key a transformer added
                    $item[$key] = $value;
                } elseif ($paths[$key] !== null) {
                    Arr::set($item, $paths[$key], $value);
                }
            }

            $encoded = self::indent(self::indent(JsonSupport::encode((object) $item, self::FLAGS)));
            fwrite($stream, ($first ? "\n        " : ",\n        ").$encoded);
            $first = false;
        }

        fwrite($stream, ($first ? ']' : "\n    ]")."\n}");
    }

    private static function indent(string $json): string
    {
        return str_replace("\n", "\n    ", $json);
    }

    /**
     * Returns how Import maps a custom field from the items: a Matrix field's entries by their own entry type, an
     * Addresses field's addresses one by one, a Content Block's fields, and anything else as the whole value. The
     * custom fields of nested elements are mapped the same way, under `fields`.
     *
     * @param  array<string, true>  $seen  The container fields already mapped, as Matrix fields can nest.
     * @return string|array<string, mixed>
     */
    private static function fieldMap(FieldInterface $field, string $path, array $seen = []): string|array
    {
        $key = $field->uid ?? (string) spl_object_id($field);

        if (isset($seen[$key])) {
            return $path;
        }

        $seen[$key] = true;

        if ($field instanceof Matrix) {
            $map = [];

            foreach ($field->getEntryTypes() as $entryType) {
                $map[$entryType->handle] = array_filter([
                    'title' => $entryType->hasTitleField ? "$path.title" : null,
                    'fields' => self::layoutMap($entryType->getFieldLayout(), "$path.fields", $seen),
                ]);
            }

            return array_filter($map);
        }

        if ($field instanceof Addresses) {
            $map = [];

            foreach (Addresses::EXPORT_ATTRIBUTES as $attribute) {
                $map[$attribute] = "$path.$attribute";
            }

            return array_filter([...$map, 'fields' => self::layoutMap(app(AddressesService::class)->getFieldLayout(), "$path.fields", $seen)]);
        }

        if ($field instanceof ContentBlock) {
            return array_filter(['fields' => self::layoutMap($field->getFieldLayout(), "$path.fields", $seen)]) ?: $path;
        }

        return $path;
    }

    /**
     * @param  array<string, true>  $seen
     * @return array<string, mixed>
     */
    private static function layoutMap(FieldLayout $fieldLayout, string $path, array $seen): array
    {
        $map = [];

        foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
            try {
                $field = $layoutElement->getField();
            } catch (Throwable) {
                continue;
            }

            $handle = $layoutElement->attribute();
            $map[$handle] = self::fieldMap($field, "$path.$handle", $seen);
        }

        return $map;
    }

    /**
     * Returns the Import settings that look up a field's related elements by their readable keys, including those of fields in
     * nested elements, keyed as Import's `fieldSettings` are. Assets fields download their files' URLs instead.
     *
     * @param  array<string, true>  $seen  The container fields already looked into, as Matrix fields can nest.
     * @return array<string, mixed>
     */
    private static function fieldSettings(FieldInterface $field, array $seen = []): array
    {
        if ($field instanceof BaseRelationField) {
            if ($field instanceof Assets) {
                return [];
            }

            return ['matchBy' => $field->exportReferenceAttribute()];
        }

        $key = $field->uid ?? (string) spl_object_id($field);

        if (isset($seen[$key])) {
            return [];
        }

        $seen[$key] = true;

        if ($field instanceof Matrix) {
            $settings = [];

            foreach ($field->getEntryTypes() as $entryType) {
                $nested = self::layoutFieldSettings($entryType->getFieldLayout(), $seen);

                if ($nested !== []) {
                    $settings[$entryType->handle] = ['fields' => $nested];
                }
            }

            return $settings;
        }

        $fieldLayout = match (true) {
            $field instanceof ContentBlock => $field->getFieldLayout(),
            $field instanceof Addresses => app(AddressesService::class)->getFieldLayout(),
            default => null,
        };
        $nested = $fieldLayout !== null ? self::layoutFieldSettings($fieldLayout, $seen) : [];

        return $nested !== [] ? ['fields' => $nested] : [];
    }

    /**
     * @param  array<string, true>  $seen
     * @return array<string, mixed>
     */
    private static function layoutFieldSettings(FieldLayout $fieldLayout, array $seen): array
    {
        $settings = [];

        foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
            try {
                $field = $layoutElement->getField();
            } catch (Throwable) {
                continue;
            }

            $fieldSettings = self::fieldSettings($field, $seen);

            if ($fieldSettings !== []) {
                $settings[$layoutElement->attribute()] = $fieldSettings;
            }
        }

        return $settings;
    }
}
