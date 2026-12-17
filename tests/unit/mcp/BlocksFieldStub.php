<?php

namespace crafttests\unit\mcp;

use craft\fields\Matrix;
use craft\gql\GqlEntityRegistry;
use craft\gql\types\input\Matrix as MatrixInput;
use craft\gql\types\QueryArgument;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Arr;

/**
 * A nested entry field whose GraphQL input takes `sortOrder` plus `blocks`, like plugin fields such as Neo, rather
 * than Matrix’s `sortOrder` plus `entries`.
 */
class BlocksFieldStub extends Matrix
{
    public function getContentGqlMutationArgumentType(): Type|array
    {
        /** @var InputObjectType $matrixType */
        $matrixType = parent::getContentGqlMutationArgumentType();
        $typeName = "{$this->handle}_BlocksInput";

        return GqlEntityRegistry::getOrCreate($typeName, fn(): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'fields' => fn(): array => [
                'sortOrder' => ['name' => 'sortOrder', 'type' => Type::listOf(QueryArgument::getType())],
                'blocks' => ['name' => 'blocks', 'type' => $matrixType->getField('entries')->getType()],
            ],
            // Matrix’s normalizer keys elements by ID under `entries`; this field holds them under `blocks`.
            'normalizeValue' => static function(mixed $value): mixed {
                $value = MatrixInput::normalizeValue($value);

                if (is_array($value) && isset($value['entries'])) {
                    $value['blocks'] = Arr::pull($value, 'entries');
                }

                return $value;
            },
        ]));
    }
}
