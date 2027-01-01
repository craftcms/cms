<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Generators;

use CraftCms\Cms\Gql\Contracts\GeneratorInterface;
use CraftCms\Cms\Gql\Contracts\SingleGeneratorInterface;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Types\Number;
use CraftCms\Cms\Gql\Types\NumberData;
use CraftCms\Cms\Gql\Types\ObjectType;
use CraftCms\Cms\Support\Facades\Gql;
use GraphQL\Type\Definition\Type;

/**
 * @since 6.0.0
 */
class NumberDataType implements GeneratorInterface, SingleGeneratorInterface
{
    public static function generateTypes(mixed $context = null): array
    {
        return [static::generateType($context)];
    }

    public static function getName(): string
    {
        return 'NumberData';
    }

    public static function generateType(mixed $context): ObjectType
    {
        $typeName = self::getName();

        return GqlEntityRegistry::getOrCreate($typeName, fn (): NumberData => new NumberData([
            'name' => $typeName,
            'fields' => fn () => Gql::prepareFieldDefinitions([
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
