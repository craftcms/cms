<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\types\generators;

use Craft;
use craft\gql\base\GeneratorInterface;
use craft\gql\base\ObjectType;
use craft\gql\base\SingleGeneratorInterface;
use craft\gql\GqlEntityRegistry;
use craft\gql\types\Number;
use craft\gql\types\NumberData;
use GraphQL\Type\Definition\Type;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class NumberDataType implements GeneratorInterface, SingleGeneratorInterface
{
    public static function generateTypes(mixed $context = null): array
    {
        return [static::generateType($context)];
    }

    /**
     * Returns the generator name.
     */
    public static function getName(): string
    {
        return 'NumberData';
    }

    public static function generateType(mixed $context): ObjectType
    {
        $typeName = self::getName();
        return GqlEntityRegistry::getOrCreate($typeName, fn (): NumberData => new NumberData([
            'name' => $typeName,
            'fields' => fn () => Craft::$app->getGql()->prepareFieldDefinitions([
                'value' => Number::getType(),
                'unit' => [
                    'name' => 'unit',
                    'type' => Type::string(),
                    'description' => 'The unit’s CLDR name, such as `kilometer`.',
                ],
                'unitLabel' => [
                    'name' => 'unitLabel',
                    'type' => Type::string(),
                    'description' => 'The unit’s short label, such as “km”.',
                ],
                'unitName' => [
                    'name' => 'unitName',
                    'type' => Type::string(),
                    'description' => 'The unit’s name, such as “Kilometer”.',
                ],
                'unitType' => [
                    'name' => 'unitType',
                    'type' => Type::string(),
                    'description' => 'The type of unit: `distance`, `duration`, `fileSize`, or `weight`.',
                ],
                'formatted' => [
                    'name' => 'formatted',
                    'type' => Type::string(),
                    'description' => 'The number and unit, such as “1,234.5 km”.',
                    'args' => [
                        'decimals' => [
                            'name' => 'decimals',
                            'type' => Type::int(),
                            'description' => 'The number of decimal places to show, from 0 to 16. All of them are shown by default.',
                        ],
                    ],
                ],
            ], $typeName),
        ]));
    }
}
