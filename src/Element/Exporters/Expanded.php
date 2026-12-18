<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Exporters;

use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Support\DateTimeHelper;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class Expanded extends ElementExporter
{
    #[Override]
    public static function displayName(): string
    {
        return t('Expanded');
    }

    /** @param ElementQueryInterface&ElementQuery<ElementInterface> $query */
    public function export(ElementQueryInterface $query): mixed
    {
        $eagerLoadableFields = [];

        foreach (app(Fields::class)->getAllFields() as $field) {
            // Link fields export their values, not their linked elements
            if (! $field instanceof EagerLoadingFieldInterface || $field instanceof Link) {
                continue;
            }

            $eagerLoadableFields[] = [
                'path' => $field->handle,
                'criteria' => [
                    'status' => null,
                ],
            ];
        }

        $data = [];
        // fields whose nested elements hold sensitive data are masked within each element, rather than removed
        $nestedSensitiveDataMask = $this->sensitiveDataKeys !== [] ? ExportMask::Remove : null;
        $nestedSensitiveDataKeys = array_flip($this->nestedSensitiveDataKeys);
        $this->sensitiveDataKeys = array_values(array_diff($this->sensitiveDataKeys, $this->nestedSensitiveDataKeys));

        $query->with($eagerLoadableFields);

        $query->each(function (ElementInterface $element) use (&$data, $nestedSensitiveDataMask, $nestedSensitiveDataKeys): void {
            $attributes = array_flip($element->attributes());

            if (($fieldLayout = $element->getFieldLayout()) !== null) {
                foreach ($fieldLayout->getCustomFields() as $field) {
                    unset($attributes[$field->handle]);
                }
            }

            $datetimeAttributes = array_intersect(ComponentHelper::datetimeAttributes($element), array_keys($attributes));
            $otherAttributes = array_diff(array_keys($attributes), $datetimeAttributes);
            $elementArr = $element->toArray($otherAttributes);

            foreach ($datetimeAttributes as $attribute) {
                $date = $element->$attribute;
                $elementArr[$attribute] = $date ? DateTimeHelper::toIso8601($date) : $element->$attribute;
            }

            uksort($elementArr, fn ($a, $b): int => $attributes[$a] <=> $attributes[$b]);

            if ($fieldLayout !== null) {
                foreach ($fieldLayout->getCustomFields() as $field) {
                    $value = $element->getFieldValue($field->handle);
                    $elementArr[$field->handle] = $nestedSensitiveDataMask !== null && isset($nestedSensitiveDataKeys[$field->handle])
                        ? $field->serializeValueForExport($value, $element, [ExportColumn::SENSITIVE_DATA_MASK => $nestedSensitiveDataMask])
                        : $field->serializeValue($value, $element);
                }
            }

            $data[] = $elementArr;
        }, 100);

        return $data;
    }
}
