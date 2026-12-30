<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input\Criteria;

use CraftCms\Cms\Gql\Arguments\Elements\User as UserArguments;
use CraftCms\Cms\Gql\Arguments\RelationCriteria;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @since 6.0.0
 */
class UserRelation extends InputObjectType
{
    public static function getType(): InputObjectType
    {
        $typeName = 'UserRelationCriteriaInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn (): array => UserArguments::getArguments() + RelationCriteria::getArguments(),
        ]));
    }
}
