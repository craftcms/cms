<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input\Criteria;

use CraftCms\Cms\Address\Enums\DistanceUnit;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * @since 6.0.0
 */
class Distance extends InputObjectType
{
    public static function getType(): InputObjectType
    {
        $typeName = 'DistanceCriteriaInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn (): array => [
                'latitude' => [
                    'name' => 'latitude',
                    'type' => Type::nonNull(Type::float()),
                    'description' => 'The latitude of the point to measure distances from.',
                ],
                'longitude' => [
                    'name' => 'longitude',
                    'type' => Type::nonNull(Type::float()),
                    'description' => 'The longitude of the point to measure distances from.',
                ],
                'min' => [
                    'name' => 'min',
                    'type' => Type::float(),
                    'description' => 'The minimum distance, in meters unless `unit` is set.',
                ],
                'max' => [
                    'name' => 'max',
                    'type' => Type::float(),
                    'description' => 'The maximum distance, in meters unless `unit` is set.',
                ],
                'unit' => [
                    'name' => 'unit',
                    'type' => self::getUnitType(),
                    'description' => 'The unit `min` and `max` are in.',
                ],
            ],
        ]));
    }

    /**
     * Returns the enum type for distance units, such as `km` and `mi`.
     */
    public static function getUnitType(): EnumType
    {
        $typeName = 'DistanceUnit';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): EnumType => new EnumType([
            'name' => $typeName,
            'description' => 'A unit of distance.',
            'values' => array_combine(
                array_column(DistanceUnit::cases(), 'value'),
                array_map(fn (DistanceUnit $unit): array => [
                    'value' => $unit->value,
                    'description' => preg_replace('/(?<!^)[A-Z]/', ' $0', $unit->name),
                ], DistanceUnit::cases()),
            ),
        ]));
    }
}
