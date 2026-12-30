<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\Field;

use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\Types\QueryArgument;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\User\Elements\User;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * A nested element field that isn’t Matrix, whose GraphQL input takes `sortOrder` plus `blocks`, like plugin fields
 * such as Neo. Its blocks use the `block` entry type’s field layout.
 */
class BlocksField extends Field implements ElementContainerFieldInterface
{
    public static function displayName(): string
    {
        return 'Blocks';
    }

    public static function icon(): string
    {
        return 'cubes';
    }

    public static function phpType(): string
    {
        return 'mixed';
    }

    public static function dbType(): array|string|null
    {
        return null;
    }

    public function getFieldLayoutProviders(): array
    {
        return array_filter([EntryTypes::getEntryTypeByHandle('block')]);
    }

    public function getContentGqlMutationArgumentType(): Type|array
    {
        $typeName = "{$this->handle}_BlocksInput";

        return GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn (): array => [
                'sortOrder' => Type::listOf(QueryArgument::getType()),
                'blocks' => Type::listOf(new InputObjectType([
                    'name' => "{$typeName}_Block",
                    'fields' => [
                        'block' => new InputObjectType([
                            'name' => "{$typeName}_block",
                            'fields' => ['id' => Type::id(), 'text' => Type::string()],
                        ]),
                    ],
                ])),
            ],
            // Keys blocks by ID, or `new:1`, `new:2`, … for new blocks, as Neo’s normalizer does.
            'normalizeValue' => static function (mixed $value): mixed {
                $blocks = [];
                $new = 1;

                foreach ($value['blocks'] ?? [] as $block) {
                    $type = array_key_first($block);
                    $fields = $block[$type];
                    $id = $fields['id'] ?? 'new:'.$new++;
                    unset($fields['id']);
                    $blocks[$id] = ['type' => $type, 'fields' => $fields];
                }

                if (isset($value['blocks'])) {
                    $value['blocks'] = $blocks;
                }

                return $value;
            },
        ]));
    }

    public function getUriFormatForElement(NestedElementInterface $element): ?string
    {
        return null;
    }

    public function getRouteForElement(NestedElementInterface $element): mixed
    {
        return null;
    }

    public function getSupportedSitesForElement(NestedElementInterface $element): array
    {
        return [];
    }

    public function canViewElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canSaveElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDuplicateElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDeleteElement(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }

    public function canDeleteElementForSite(NestedElementInterface $element, User $user): ?bool
    {
        return null;
    }
}
