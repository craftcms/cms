<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types;

use CraftCms\Cms\Gql\Contracts\SingularTypeInterface;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Support\Facades\Gql;
use GraphQL\Type\Definition\Type;

/**
 * The attributes of a `<meta>` tag, such as an Open Graph or X card tag.
 *
 * @since 6.0.0
 */
class MetaTag extends ObjectType implements SingularTypeInterface
{
    public static function getName(): string
    {
        return 'MetaTag';
    }

    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate(self::getName(), fn (): MetaTag => new self([
            'name' => self::getName(),
            'description' => 'The attributes of a `<meta>` tag. Open Graph tags have a `property` and X card tags a `name`.',
            'fields' => fn () => Gql::prepareFieldDefinitions([
                'property' => [
                    'name' => 'property',
                    'type' => Type::string(),
                    'description' => 'The tag’s `property` attribute, such as `og:title`.',
                ],
                'name' => [
                    'name' => 'name',
                    'type' => Type::string(),
                    'description' => 'The tag’s `name` attribute, such as `twitter:card`.',
                ],
                'content' => [
                    'name' => 'content',
                    'type' => Type::nonNull(Type::string()),
                    'description' => 'The tag’s `content` attribute.',
                ],
            ], self::getName()),
        ]));
    }
}
