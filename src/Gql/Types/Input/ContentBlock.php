<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Types\Input;

use CraftCms\Cms\Field\ContentBlock as ContentBlockField;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\GqlHelper;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @since 6.0.0
 */
class ContentBlock extends InputObjectType
{
    public static function getType(ContentBlockField $context): mixed
    {
        $typeName = $context->handle.'_ContentBlockInput';

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'description' => sprintf('Defines the content within the “%s” Content Block field’s data.', $context->name),
            'fields' => function () use ($context): array {
                $fields = [];

                // Get the field input types
                foreach (GqlHelper::filterMutableFields($context->getFieldLayout()->getCustomFields()) as $field) {
                    /** @var Field $field */
                    $fields[$field->handle] = $field->getContentGqlMutationArgumentType();
                }

                return $fields;
            },
            'normalizeValue' => [self::class, 'normalizeValue'],
        ]));
    }

    public static function normalizeValue(mixed $value): mixed
    {
        return $value ? ['fields' => $value] : [];
    }
}
