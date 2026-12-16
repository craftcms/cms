<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input\Criteria;

use CraftCms\Cms\Gql\Arguments\Elements\Asset as AssetArguments;
use CraftCms\Cms\Gql\Arguments\RelationCriteria;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @since 6.0.0
 */
class AssetRelation extends InputObjectType
{
    public static function getType(): InputObjectType
    {
        $typeName = 'AssetRelationCriteriaInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn (): array => AssetArguments::getArguments() + RelationCriteria::getArguments(),
        ]));
    }
}
