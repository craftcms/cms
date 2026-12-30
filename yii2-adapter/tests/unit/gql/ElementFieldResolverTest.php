<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Category as CategoryElement;
use craft\elements\GlobalSet as GlobalSetElement;
use craft\fs\Local;
use craft\gql\base\ObjectType;
use craft\gql\types\elements\Asset as AssetGqlType;
use craft\gql\types\elements\Category as CategoryGqlType;
use craft\gql\types\elements\Entry as EntryGqlType;
use craft\gql\types\elements\GlobalSet as GlobalSetGqlType;
use craft\gql\types\elements\Tag as TagGqlType;
use craft\gql\types\elements\User as UserGqlType;
use craft\imagetransforms\ImageTransformer;
use craft\models\CategoryGroup;
use craft\models\GqlSchema;
use craft\models\ImageTransform;
use craft\services\ImageTransforms;
use craft\test\TestCase;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User as UserElement;
use DateTime;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Facades\Storage;
use UnitTester;

class ElementFieldResolverTest extends TestCase
{
    protected UnitTester $tester;

    protected function _before(): void
    {
        // Mock the GQL schema for the volumes below
        $this->tester->mockMethods(
            Craft::$app,
            'gql',
            [
                'getActiveSchema' => $this->make(GqlSchema::class, [
                    'scope' => [
                        'usergroups.group-1-uid:read',
                        'usergroups.group-2-uid:read',
                    ],
                ]),
            ]
        );
    }

    protected function _after(): void
    {
    }

    /**
     * Test resolving fields on entries.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('entryFieldTestDataProvider')]
    public function testEntryFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $sectionHandle = Str::uuid()->toString();
        $typeHandle = Str::uuid()->toString();

        $mockElement = $this->make(
            EntryElement::class, [
                'postDate' => new DateTime(),
                '__get' => fn ($property) =>
                    // Assume fields 'plainTextField' and 'typeface'
                    in_array($property, ['plainTextField', 'typeface'], false) ? 'ok' : $this->{$property},
                'getSection' => fn (): Section => new Section(['handle' => $sectionHandle]),
                'getType' => fn (): EntryType => new EntryType(['handle' => $typeHandle]),
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on assets.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('assetFieldTestDataProvider')]
    public function testAssetFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $mockElement = $this->make(
            AssetElement::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'plainTextField'
                    in_array($property, ['imageDescription', 'volumeAndMass'], false) ? 'ok' : $this->{$property},
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on global sets.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('globalSetFieldTestDataProvider')]
    public function testGlobalSetFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $mockElement = $this->make(
            GlobalSetElement::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'plainTextField'
                    $property == 'plainTextField' ? 'ok' : $this->{$property},
                'handle' => 'aHandle',
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on categories
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('categoryFieldTestDataProvider')]
    public function testCategoryFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $groupHandle = Str::uuid()->toString();

        $mockElement = $this->make(
            CategoryElement::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'plainTextField'
                    $property == 'plainTextField' ? 'ok' : $this->{$property},
                'getGroup' => fn () => $this->make(CategoryGroup::class, ['handle' => $groupHandle]),
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on tags
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('tagFieldTestDataProvider')]
    public function testTagFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $groupHandle = Str::uuid()->toString();

        $mockElement = $this->make(
            CategoryElement::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'plainTextField'
                    $property == 'plainTextField' ? 'ok' : $this->{$property},
                'getGroup' => fn () => $this->make(CategoryGroup::class, ['handle' => $groupHandle]),
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on Matrix entries.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('matrixEntryFieldTestDataProvider')]
    public function testMatrixEntryFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $typeHandle = Str::uuid()->toString();

        $mockElement = $this->make(
            Entry::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'firstSubfield'
                    match ($property) {
                        'firstSubfield' => 'ok',
                    'ownerId' => 80,
                    'typeId' => 99,
                    default => $this->{$property},
                    },
                'fieldId' => 1000,
                'ownerId' => 80,
                'typeId' => 99,
                'getTypeId' => 99,
                'getType' => fn (): EntryType => new EntryType(['handle' => $typeHandle]),
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test resolving fields on users.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    #[DataProvider('userFieldTestDataProvider')]
    public function testUserFieldResolving(string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $mockElement = $this->make(
            UserElement::class, [
                '__get' => fn ($property) =>
                    // Assume a content field named 'plainTextField'
                    $property == 'shortBio' ? 'ok' : $this->{$property},
                'username' => 'admin',
                'getPreferences' => fn (): array => [
                    'aPreference' => 'value',
                    'timeZone' => 'Fiji',
                ],
                'getGroups' => fn (): array => [
                    new UserGroup(['uid' => 'group-1-uid', 'handle' => 'Group 1']),
                    new UserGroup(['uid' => 'group-2-uid', 'handle' => 'Group 2']),
                    new UserGroup(['uid' => 'group-3-uid', 'handle' => 'Group 3']),
                ],
            ]
        );

        $this->_runTest($mockElement, $gqlTypeClass, $propertyName, $result);
    }

    /**
     * Test whether url transform properties are correctly passed on when transforming
     */
    #[DataProvider('assetTransformDataProvider')]
    public function testAssetUrlTransform(array $fieldArguments, mixed $expectedArguments): void
    {
        $this->markTestSkipped('This test uses too much mocking of legacy services and does not work currently.');

        $imageTransformService = $this->make(ImageTransforms::class, [
            'getImageTransformer' => $this->make(ImageTransformer::class, [
                'getTransformUrl' => function ($asset, ImageTransform $imageTransform) use ($expectedArguments): string {
                    $this->assertEquals($expectedArguments, $imageTransform->toArray(array_keys($expectedArguments)));
                    return 'ok';
                },
            ]),
            'getTransformByHandle' => fn ($handle): ImageTransform => new ImageTransform(['handle' => $handle]),
        ]);

        Craft::$app->set('imageTransforms', $imageTransformService);

        $asset = $this->make(Asset::class, [
            'id' => 1,
            'getVolume' => $this->make(Volume::class, [
                'getFs' => $this->make(Local::class, [
                    'hasUrls' => true,
                ]),
                'getTransformFs' => $this->make(Local::class, [
                    'hasUrls' => true,
                ]),
                'transformDisk' => Storage::disk('local'),
            ]),
            'folderId' => 2,
            'filename' => 'foo.jpg',
        ]);
        $resolveInfo = $this->make(ResolveInfo::class, ['fieldName' => 'url']);


        $this->make(AssetGqlType::class)->resolveWithDirectives($asset, $fieldArguments, null, $resolveInfo);
    }

    /**
     * Run the test on an element for a type class with the property name.
     *
     * @param string $gqlTypeClass The Gql type class
     * @phpstan-param class-string<ObjectType> $gqlTypeClass
     * @param string $propertyName The property being tested
     * @param mixed $result True for exact match, false for non-existing or a callback for fetching the data
     */
    public function _runTest(mixed $element, string $gqlTypeClass, string $propertyName, mixed $result): void
    {
        $resolveInfo = $this->make(ResolveInfo::class, ['fieldName' => $propertyName]);
        $resolve = function () use ($gqlTypeClass, $element, $resolveInfo) {
            /** @var ObjectType $type */
            $type = $this->make($gqlTypeClass);
            return $type->resolveWithDirectives($element, [], null, $resolveInfo);
        };

        if (is_callable($result)) {
            $this->assertEquals($result($element), $resolve());
        } elseif ($result === true) {
            $this->assertEquals($element->{$propertyName}, $resolve());
            $this->assertNotNull($element->{$propertyName});
        } else {
            $this->tester->expectThrowable(GqlException::class, $resolve);
        }
    }

    public static function entryFieldTestDataProvider(): array
    {
        return [
            // Entries
            [
                EntryGqlType::class, 'sectionHandle', fn ($source) => $source->getSection()->handle,
            ],
            [
                EntryGqlType::class, 'typeHandle', fn ($source) => $source->getType()->handle,
            ],
            [EntryGqlType::class, 'typeface', true],
            [EntryGqlType::class, 'missingProperty', false],
            [EntryGqlType::class, 'typeInvalid', false],
            [EntryGqlType::class, 'plainTextField', true],
            [EntryGqlType::class, 'postDate', true],
        ];
    }

    public static function assetFieldTestDataProvider(): array
    {
        return [
            [AssetGqlType::class, 'missingProperty', false],
            [AssetGqlType::class, 'imageDescription', true],
            [AssetGqlType::class, 'volumeAndMass', true],
        ];
    }

    public static function globalSetFieldTestDataProvider(): array
    {
        return [
            [GlobalSetGqlType::class, 'missingProperty', false],
            [GlobalSetGqlType::class, 'plainTextField', true],
            [GlobalSetGqlType::class, 'handle', true],
        ];
    }

    public static function categoryFieldTestDataProvider(): array
    {
        return [
            [CategoryGqlType::class, 'missingProperty', false],
            [CategoryGqlType::class, 'plainTextField', true],
            [
                CategoryGqlType::class, 'groupHandle', fn ($source) => $source->getGroup()->handle,
            ],
        ];
    }

    public static function tagFieldTestDataProvider(): array
    {
        return [
            [TagGqlType::class, 'missingProperty', false],
            [TagGqlType::class, 'plainTextField', true],
            [
                TagGqlType::class, 'groupHandle', fn ($source) => $source->getGroup()->handle,
            ],
        ];
    }

    public static function matrixEntryFieldTestDataProvider(): array
    {
        return [
            [EntryGqlType::class, 'missingProperty', false],
            [EntryGqlType::class, 'firstSubfield', true],
            [EntryGqlType::class, 'fieldId', true],
            [EntryGqlType::class, 'typeInvalid', false],
            [EntryGqlType::class, 'ownerId', true],
            [EntryGqlType::class, 'typeId', true],
            [
                EntryGqlType::class, 'typeHandle', fn ($source) => $source->getType()->handle,
            ],
        ];
    }

    public static function userFieldTestDataProvider(): array
    {
        return [
            [UserGqlType::class, 'missingProperty', false],
            [UserGqlType::class, 'shortBio', true],
            [UserGqlType::class, 'username', true],
            [
                UserGqlType::class, 'preferences', fn ($source): string|false => Json::encode($source->getPreferences()),
            ],
        ];
    }

    public static function assetTransformDataProvider(): array
    {
        return [
            [['width' => 200, 'height' => 200], ['width' => 200, 'height' => 200]],
            [['width' => 400, 'height' => 200], ['width' => 400, 'height' => 200]],
            [['width' => 200, 'height' => 500], ['width' => 200, 'height' => 500]],
            // Overriding named transforms
            [['width' => 200, 'height' => 200, 'handle' => 'testHandle'], ['handle' => 'testHandle']],
            [['width' => 200, 'height' => 200, 'transform' => 'testHandle2'], ['handle' => null, 'width' => 200, 'height' => 200]],
        ];
    }
}
