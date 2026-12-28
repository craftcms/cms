<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input\Criteria;

use CraftCms\Cms\Gql\GqlEntityRegistry;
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
                    'description' => 'The minimum distance in meters.',
                ],
                'max' => [
                    'name' => 'max',
                    'type' => Type::float(),
                    'description' => 'The maximum distance in meters.',
                ],
            ],
        ]));
    }
}
