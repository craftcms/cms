<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\gql\base\Resolver;
use craft\gql\resolvers\elements\Asset as AssetResolver;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\gql\resolvers\elements\GlobalSet as GlobalSetResolver;
use craft\gql\resolvers\elements\User as UserResolver;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\StringHelper;
use craft\imagetransforms\ImageTransformer;
use craft\models\ImageTransform;
use craft\services\ImageTransforms;
use craft\test\mockclasses\elements\ExampleElement;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\GlobalSetFixture;
use crafttests\fixtures\GqlSchemasFixture;
use crafttests\fixtures\UserFixture;
use Exception;
use GraphQL\Type\Definition\ResolveInfo;

class TypeResolverTest extends TestCase
{
    protected function _before(): void
    {
        $gqlService = Craft::$app->getGql();
        $gqlService->flushCaches();
        $schema = $gqlService->getSchemaById(1000);
        $gqlService->setActiveSchema($schema);
    }

    protected function _after(): void
    {
        Craft::$app->getGql()->flushCaches();
    }

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'assets' => [
                'class' => AssetFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
            'globalSets' => [
                'class' => GlobalSetFixture::class,
            ],
            'gqlSchemas' => [
                'class' => GqlSchemasFixture::class,
            ],
        ];
    }

    public function testUnknownTransformOnlyAffectsItsField(): void
    {
        $result = Craft::$app->getGql()->executeQuery(GqlHelper::createFullAccessSchema(), <<<'GQL'
            { assets(filename: "shinybrad.png") { filename width @transform(handle: "missing") } }
            GQL);

        self::assertSame('Invalid transform handle: missing', $result['errors'][0]['message']);
        self::assertSame(['filename' => 'shinybrad.png', 'width' => null], $result['data']['assets'][0]);
    }

    #[DataProvider('debugModeProvider')]
    public function testConcreteTypeFieldsWithoutInlineFragment(bool $debugMode): void
    {
        $result = Craft::$app->getGql()->executeQuery(GqlHelper::createFullAccessSchema(), <<<'GQL'
            { entries(title: "Theories of life") { title plainTextField } }
            GQL, debugMode: $debugMode);

        self::assertArrayNotHasKey('errors', $result, json_encode($result['errors'] ?? null));
        self::assertSame([['title' => 'Theories of life', 'plainTextField' => 'foo']], $result['data']['entries']);
    }

    public static function debugModeProvider(): array
    {
        return [
            'debug mode' => [true],
            'production' => [false],
        ];
    }

    public function testImmediateUrlsKeepTheParentOrFieldTransform(): void
    {
        $transformer = $this->make(ImageTransformer::class, [
            'getTransformUrl' => static fn (Asset $asset, ImageTransform $transform, bool $immediately): string => $immediately ? "/$transform->width.jpg" : '/pending',
        ]);
        $service = Craft::$app->getImageTransforms();
        $config = Craft::$app->getConfig()->getGeneral();
        $immediately = $config->generateTransformsBeforePageLoad;
        $config->generateTransformsBeforePageLoad = false;
        Craft::$app->set('imageTransforms', $this->make(ImageTransforms::class, ['getImageTransformer' => $transformer]));

        try {
            $result = Craft::$app->getGql()->executeQuery(GqlHelper::createFullAccessSchema(), <<<'GQL'
                query($width: Int = null) { assets(filename: "shinybrad.png") @transform(width: 200) {
                    parent: url @transform(immediately: true)
                    field: url(width: 80) @transform(width: null, immediately: true)
                    variable: url(width: 90) @transform(width: $width, immediately: true)
                } }
                GQL);
        } finally {
            Craft::$app->set('imageTransforms', $service);
            $config->generateTransformsBeforePageLoad = $immediately;
        }

        self::assertSame(['parent' => '/200.jpg', 'field' => '/80.jpg', 'variable' => '/90.jpg'], $result['data']['assets'][0]);
    }

    #[DataProvider('transformArgumentsProvider')]
    public function testTransformDirectiveAppliesAfterFieldArguments(string $selection): void
    {
        $result = Craft::$app->getGql()->executeQuery(GqlHelper::createFullAccessSchema(), <<<GQL
            { assets(filename: "shinybrad.png") { $selection } }
            GQL);

        self::assertArrayNotHasKey('errors', $result);
        self::assertSame(20, $result['data']['assets'][0]['width']);
    }

    public static function transformArgumentsProvider(): array
    {
        return [
            'overlapping widths' => ['width(width: 10) @transform(width: 20)'],
            'null base transform' => ['width(transform: null, width: 10) @transform(width: 20)'],
            'null string overrides' => ['width @transform(transform: "_20x30_crop", mode: null, position: null, interlace: null)'],
            'empty field transform' => ['width(immediately: true) @transform(width: 20)'],
            'empty directive transform' => ['width(width: 20) @transform(immediately: true)'],
        ];
    }

    /**
     * Test resolving a related element.
     **/
    public function testRunGqlResolveTest(): void
    {
        // Not using a data provider for this because of fixture load/unload on *every* iteration.
        $data = [
            // Assets
            [Asset::class, ['filename' => 'shinybrad.png'], AssetResolver::class],
            [Asset::class, ['folderId' => 1000], AssetResolver::class],
            [Asset::class, ['filename' => StringHelper::randomString(128)], AssetResolver::class],

            // Entries
            [Entry::class, ['title' => 'Theories of life'], EntryResolver::class],
            [Entry::class, ['title' => StringHelper::randomString(128)], EntryResolver::class],

            // Globals
            [GlobalSet::class, ['handle' => 'aGlobalSet'], GlobalSetResolver::class, true],
            [GlobalSet::class, ['handle' => ['aGlobalSet', 'aDifferentGlobalSet']], GlobalSetResolver::class, true],
            [GlobalSet::class, ['handle' => 'aDeletedGlobalSet'], GlobalSetResolver::class, true],
            [GlobalSet::class, ['handle' => StringHelper::randomString(128)], GlobalSetResolver::class, true],

            // Users
            [User::class, ['username' => 'user1'], UserResolver::class],
            [User::class, ['username' => ['user1', 'admin']], UserResolver::class],
            [User::class, ['username' => ['user1', 'admin', 'user2', 'user3']], UserResolver::class],
            [User::class, ['username' => StringHelper::randomString(128)], UserResolver::class],
        ];

        foreach ($data as $testData) {
            $this->_runResolverTest(...$testData);
        }
    }

    /**
     * Run the test.
     *
     * @param class-string<ElementInterface> $elementType The element class providing the elements
     * @param array $params Querying parameters to use
     * @param class-string<Resolver> $resolverClass The resolver class being tested
     * @param bool $mustNotBeSame Whether the results should differ instead
     * @throws Exception
     */
    public function _runResolverTest(string $elementType, array $params, string $resolverClass, bool $mustNotBeSame = false): void
    {
        $elementQuery = Craft::configure($elementType::find(), $params);

        // Get the elements and their IDs. Element types' default orders can tie (users all sort
        // equally by active/pending status), so the resolver's query keeps these results' order.
        $elementResults = $elementQuery->all();
        $ids = array_map(fn (ElementInterface $element): ?int => $element->id, $elementResults);

        $sourceElement = new ExampleElement();
        $sourceElement->someField = $elementType::find()->id($ids)->fixedOrder();

        $filterParameters = [];

        $resolveInfo = $this->make(ResolveInfo::class, ['fieldName' => 'someField', 'fieldNodes' => new \ArrayObject([null])]);

        $resolvedField = $resolverClass::resolve($sourceElement, $filterParameters, null, $resolveInfo);

        if ($mustNotBeSame) {
            self::assertNotEquals($resolvedField, $elementResults);
        } else {
            self::assertEquals($resolvedField, $elementResults);
        }
    }
}
