<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input\Criteria;

use CraftCms\Cms\Gql\Arguments\Elements\Entry as EntryArguments;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @since 6.0.0
 */
class Entry extends InputObjectType
{
    public static function getType(): mixed
    {
        $typeName = 'EntryCriteriaInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn (): array => [
                ...EntryArguments::getArguments(),
                ...EntryArguments::getContentArguments(),
            ],
        ]));
    }
}
