<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input;

use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Types\Number;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * @since 6.0.0
 */
class NumberData extends InputObjectType
{
    public static function getType(): InputObjectType
    {
        $typeName = 'NumberDataInput';

        /** @var InputObjectType $type */
        $type = GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => [
                'value' => Number::getType(),
                'unit' => [
                    'type' => Type::string(),
                    'description' => 'The unit’s CLDR name, such as `kilometer`. Defaults to the field’s first unit.',
                ],
            ],
        ]));

        return $type;
    }
}
