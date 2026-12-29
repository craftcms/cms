<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\Field;
use craft\base\NestedElementInterface;
use craft\elements\User;
use craft\gql\GqlEntityRegistry;
use craft\gql\types\QueryArgument;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * A nested element field that isn’t Matrix, whose GraphQL input takes `sortOrder` plus `blocks`, like plugin fields
 * such as Neo. Its blocks use the NEM block entry type’s field layout.
 */
class BlocksFieldStub extends Field implements ElementContainerFieldInterface
{
    public static function displayName(): string
    {
        return 'Blocks';
    }

    public function getFieldLayoutProviders(): array
    {
        return [Craft::$app->getEntries()->getEntryTypeByHandle('nemBlock')];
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
                        'nemBlock' => new InputObjectType([
                            'name' => "{$typeName}_nemBlock",
                            'fields' => ['id' => Type::id(), 'nemText' => Type::string()],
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
                    $id = $fields['id'] ?? 'new:' . $new++;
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
