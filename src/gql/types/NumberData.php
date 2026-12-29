<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\types;

use craft\fields\data\NumberData as FieldNumberData;
use craft\gql\base\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class NumberData extends ObjectType
{
    protected function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        if (!$source instanceof FieldNumberData) {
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
