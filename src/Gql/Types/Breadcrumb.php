<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types;

use CraftCms\Cms\Gql\Contracts\SingularTypeInterface;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Support\Facades\Gql;
use GraphQL\Type\Definition\Type;

/**
 * An item in an entry’s breadcrumb trail.
 *
 * @since 6.0.0
 */
class Breadcrumb extends ObjectType implements SingularTypeInterface
{
    public static function getName(): string
    {
        return 'Breadcrumb';
    }

    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate(self::getName(), fn (): Breadcrumb => new self([
            'name' => self::getName(),
            'description' => 'An item in an entry’s breadcrumb trail.',
            'fields' => fn () => Gql::prepareFieldDefinitions([
                'name' => [
                    'name' => 'name',
                    'type' => Type::nonNull(Type::string()),
                    'description' => 'The item’s title.',
                ],
                'url' => [
                    'name' => 'url',
                    'type' => Type::nonNull(Type::string()),
                    'description' => 'The item’s URL.',
                ],
            ], self::getName()),
        ]));
    }
}
