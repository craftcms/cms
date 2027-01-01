<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql\mutations;

use Codeception\Attribute\DataProvider;
use craft\gql\GqlEntityRegistry;
use craft\gql\types\input\File;
use craft\gql\types\input\Matrix;
use craft\test\TestCase;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\Matrix as MatrixField;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\RadioButtons;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;

class InputTypeTest extends TestCase
{
    public function testFileInput(): void
    {
        $this->assertInstanceOf(InputType::class, File::getType());
    }

    /**
     * Test allowed multiple options for field types.
     */
    #[DataProvider('multipleOptionsDataProvider')]
    public function testMultipleOptions(Field $field, bool $isMulti): void
    {
        $type = $field->getContentGqlMutationArgumentType();

        if (is_array($type)) {
            $type = $type['type'];
        }

        while ($type instanceof NonNull) {
            $type = $type->getWrappedType();
        }

        if ($isMulti) {
            $this->assertInstanceOf(ListOfType::class, $type);
        } else {
            $this->assertNotInstanceOf(ListOfType::class, $type);
        }
    }

    public function testMatrixInput(): void
    {
        $matrixField = new MatrixField([
            'handle' => 'matrixField',
        ]);

        // Trigger addition to the registry
        Matrix::getType($matrixField);

        $fieldTypeName = $matrixField->handle . '_MatrixInput';
        $this->assertNotFalse(GqlEntityRegistry::getEntity($fieldTypeName));
        $this->assertNotEmpty(GqlEntityRegistry::getEntity($fieldTypeName)->getFields());
    }

    /**
     * Test Matrix input type normalizing values
     */
    #[DataProvider('matrixInputValueNormalizerDataProvider')]
    public function testMatrixInputValueNormalization(array $input, array $normalized): void
    {
        $this->assertEquals($normalized, Matrix::normalizeValue($input));
    }

    public static function matrixInputValueNormalizerDataProvider(): array
    {
        return [
            [
                [
                    'entries' =>
                        [
                            ['blockType' => ['id' => 2, 'title' => 'Kept', 'one', 'two']],
                            ['blockTypeA' => ['snap' => 1, 'crackle' => 2, 'pop' => 3], 'blockTypeB' => ['id' => 88, 'stuff' => 'ok']],
                        ],
                    'sortOrder' => [2, 'new:1'],
                ],
                [
                    'entries' =>
                        [
                            2 => [
                                'type' => 'blockType',
                                'title' => 'Kept',
                                'fields' => [
                                    'one',
                                    'two',
                                ],
                            ],
                            'new:1' => [
                                'type' => 'blockTypeA',
                                'fields' => [
                                    'snap' => 1,
                                    'crackle' => 2,
                                    'pop' => 3,
                                ],
                            ],
                        ],
                    'sortOrder' => [2, 'new:1'],
                ],
            ],
            [
                [
                    'entries' =>
                        [
                            ['blockType' => ['id' => 2, 'one', 'two']],
                            ['blockTypeB' => ['id' => 88, 'stuff' => 'ok'], 'blockTypeA' => ['snap' => 1, 'crackle' => 2, 'pop' => 3]],
                        ],
                ],
                [
                    'entries' =>
                        [
                            2 => [
                                'type' => 'blockType',
                                'fields' => [
                                    'one',
                                    'two',
                                ],
                            ],
                            88 => [
                                'type' => 'blockTypeB',
                                'fields' => [
                                    'stuff' => 'ok',
                                ],
                            ],
                        ],
                ],
            ],
            [
                [
                    'entries' =>
                        [
                            ['blockType' => ['one']],
                            ['blockType' => ['two']],
                            ['blockType' => ['three']],
                            ['blockType' => ['four']],
                        ],
                    'sortOrder' => ['new:1', 'new:2', 'new:3', 'new:4'],
                ],
                [
                    'entries' =>
                        [
                            'new:1' => [
                                'type' => 'blockType',
                                'fields' => ['one'],
                            ],
                            'new:2' => [
                                'type' => 'blockType',
                                'fields' => ['two'],
                            ],
                            'new:3' => [
                                'type' => 'blockType',
                                'fields' => ['three'],
                            ],
                            'new:4' => [
                                'type' => 'blockType',
                                'fields' => ['four'],
                            ],
                        ],
                    'sortOrder' => ['new:1', 'new:2', 'new:3', 'new:4'],
                ],
            ],
        ];
    }

    public static function multipleOptionsDataProvider(): array
    {
        return [
            [new RadioButtons(['handle' => 'someField']), false],
            [new Dropdown(['handle' => 'someField']), false],
            [new Checkboxes(['handle' => 'someField']), true],
            [new MultiSelect(['handle' => 'someField']), true],
        ];
    }
}
