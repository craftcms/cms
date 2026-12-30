<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Generators;

use CraftCms\Cms\Gql\Contracts\GeneratorInterface;
use CraftCms\Cms\Gql\Contracts\SingleGeneratorInterface;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Types\IconData;
use CraftCms\Cms\Gql\Types\ObjectType;
use CraftCms\Cms\Support\Facades\Gql;
use GraphQL\Type\Definition\Type;

/**
 * @since 6.0.0
 */
class IconDataType implements GeneratorInterface, SingleGeneratorInterface
{
    public static function generateTypes(mixed $context = null): array
    {
        return [static::generateType($context)];
    }

    public static function getName(): string
    {
        return 'IconData';
    }

    public static function generateType(mixed $context): ObjectType
    {
        $typeName = self::getName();

        return GqlEntityRegistry::getOrCreate($typeName, fn (): IconData => new IconData([
            'name' => $typeName,
            'fields' => function () use ($typeName) {
                $fields = [
                    'name' => Type::string(),
                    'styles' => Type::listOf(Type::string()),
                    'set' => [
                        'name' => 'set',
                        'type' => Type::string(),
                        'description' => 'The handle of the custom icon set the icon belongs to, or `null` for Font Awesome icons.',
                    ],
                    'svg' => [
                        'name' => 'svg',
                        'type' => Type::string(),
                        'description' => 'The icon’s SVG markup.',
                    ],
                    'keywords' => [
                        'name' => 'keywords',
                        'type' => Type::listOf(Type::string()),
                        'description' => 'The icon’s search keywords.',
                    ],
                ];

                return Gql::prepareFieldDefinitions($fields, $typeName);
            },
        ]));
    }
}
