<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types;

use CraftCms\Cms\Field\Data\NumberData as FieldNumberData;
use GraphQL\Type\Definition\ResolveInfo;
use Override;

/**
 * @since 6.0.0
 */
class NumberData extends ObjectType
{
    #[Override]
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        if (! $source instanceof FieldNumberData) {
            return null;
        }

        return match ($resolveInfo->fieldName) {
            'value' => $source->value,
            'unit' => $source->unit,
            'unitLabel' => $source->getUnitLabel(),
            'unitName' => $source->getUnitName(),
            'unitType' => $source->getUnitType()?->value,
            'formatted' => $source->format($arguments['decimals'] ?? null),
            default => null,
        };
    }
}
