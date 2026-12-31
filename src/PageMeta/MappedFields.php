<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\PageMeta\Data\PageImage;
use CraftCms\Cms\Support\Url;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Stringable;

/**
 * Reads the fields an entry type maps to schema.org properties, and returns plain values that JSON-LD and Open Graph
 * tags can both use.
 *
 * - Image assets become {@see PageImage}s, and other assets their absolute URLs.
 * - Other elements, such as categories or related entries, become their titles.
 * - Rich text and other HTML becomes plain text.
 * - Dates, numbers and booleans are kept.
 * - Fields with several values, such as relation fields, become a list, or a single value when they have one.
 *
 * It leaves out empty values and values these rules don’t cover, such as table rows.
 *
 * @since 6.0.0
 */
class MappedFields
{
    /**
     * Returns the mapped properties’ values for an element, indexed by property. Only entries have a mapping, so other
     * elements get none.
     *
     * @return array<string, mixed>
     */
    public static function forElement(ElementInterface $element): array
    {
        if (! $element instanceof Entry) {
            return [];
        }

        $schema = EntryTypeSchema::forEntryType($element->getType());
        $fieldLayout = $element->getFieldLayout();
        $access = app(PageMetaAccess::class);
        $values = [];

        foreach ($schema->properties as $property => $handle) {
            $field = $fieldLayout?->getFieldByHandle($handle);

            if ($field === null || ! $access->allowsField($element, $field)) {
                continue;
            }

            $value = self::value($element->getFieldValue($handle));

            if ($value !== null) {
                $values[$property] = $value;
            }
        }

        return $values;
    }

    /**
     * Returns a field value as a plain value, or `null` when it has none.
     */
    public static function value(mixed $value): mixed
    {
        if (is_iterable($value) && ! is_array($value)) {
            $value = $value instanceof Collection ? $value->all() : iterator_to_array($value, false);
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                return null;
            }

            $list = array_values(array_filter(array_map(self::value(...), $value), fn (mixed $item): bool => $item !== null));

            return match (count($list)) {
                0 => null,
                1 => $list[0],
                default => $list,
            };
        }

        // GraphQL leaves out elements its schema can't query
        if ($value instanceof ElementInterface && ! app(PageMetaAccess::class)->allowsElement($value)) {
            return null;
        }

        return match (true) {
            $value instanceof Asset => self::asset($value),
            $value instanceof ElementInterface => self::text((string) $value),
            $value instanceof DateTimeInterface, is_int($value), is_float($value), is_bool($value) => $value,
            is_string($value), $value instanceof Stringable => self::text((string) $value),
            default => null,
        };
    }

    private static function asset(Asset $asset): PageImage|string|null
    {
        if ($asset->kind === 'image') {
            return PageImage::fromAsset($asset);
        }

        $url = $asset->getUrl() ?: null;

        return $url !== null ? Url::absoluteUrl($url, $asset->getSite()->getBaseUrl()) : null;
    }

    private static function text(string $value): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5)) ?? '');

        return $text !== '' ? $text : null;
    }
}
