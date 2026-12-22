<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\db\ElementRelationParamParser;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\Tag;
use craft\elements\User;
use craft\errors\GqlException;
use craft\events\RegisterGqlArgumentHandlersEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\gql\ArgumentManager;
use craft\gql\base\ArgumentHandlerInterface;
use craft\gql\handlers\RelatedAssets;
use craft\gql\handlers\RelatedCategories;
use craft\gql\handlers\RelatedEntries;
use craft\gql\handlers\RelatedTags;
use craft\gql\handlers\RelatedUsers;
use craft\models\GqlSchema;
use craft\services\Elements;
use craft\services\Gql;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use Exception;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use yii\base\Event;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;

class ArgumentHandlerTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * Test whether it's possible to modify fields
     *
     * @throws Exception
     */
    #[DataProvider('integrationTestDataProvider')]
    public function testArgumentHandlerIntegration(string $argumentString, array $expectedResult): void
    {
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function (RegisterGqlQueriesEvent $event): void {
            $event->queries['integrationQuery'] = [
                'type' => Type::string(),
                'args' => [
                    'initial' => Type::int(),
                    'multiplier' => Type::int(),
                    'result' => Type::int(),
                    'wipeInitial' => Type::boolean(),
                ],
                'resolve' => function ($source, array $arguments, array $context, ResolveInfo $resolveInfo): string|false {
                    if (!empty($context['argumentManager'])) {
                        $arguments = $context['argumentManager']->prepareArguments($arguments);
                    }

                    ksort($arguments);
                    // Encode as string, so we can pass a data structure as a string.
                    return json_encode($arguments);
                },
            ];
        });

        $handler = $this->make(RelatedEntries::class, [
            'handleArgumentCollection' => function (array $argumentList = []): array {
                $argumentList['result'] = $argumentList['initial'] * $argumentList['multiplier'];

                if (!empty($argumentList['wipeInitial'])) {
                    unset($argumentList['initial']);
                }

                return $argumentList;
            },
        ]);

        Event::on(ArgumentManager::class, ArgumentManager::EVENT_DEFINE_GQL_ARGUMENT_HANDLERS, function (RegisterGqlArgumentHandlersEvent $event) use ($handler): void {
            $event->handlers['initial'] = $handler;
        });

        $result = $gql->executeQuery(new GqlSchema(['id' => 1]), "{integrationQuery ($argumentString)}");
        self::assertEquals($expectedResult, json_decode($result['data']['integrationQuery'], true));
    }

    /**
     * Test whether relation argument handlers return the right element query and format the `relatedTo` argument correctly.
     *
     * @throws InvalidConfigException
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('relationArgumentHandlerProvider')]
    public function testRelationArgumentHandlers(array $handlers, array $arguments, array $expectedRelatedTo): void
    {
        $argumentManager = new ArgumentManager();

        foreach ($handlers as $argumentName => $handler) {
            /** @var ArgumentHandlerInterface $handler */
            $handler->setArgumentManager($argumentManager);
            $argumentManager->setHandler($argumentName, $handler);
        }

        $arguments = $argumentManager->prepareArguments($arguments);

        self::assertSame($expectedRelatedTo, $arguments['relatedTo']);
    }

    /**
     * Test whether each relation criterion keeps its own `relatedViaField` value.
     */
    public function testRelationArgumentHandlerKeepsRelationParamsWithTheirCriteria(): void
    {
        $argumentManager = new ArgumentManager();
        $handler = $this->make(RelatedEntries::class, ['getIds' => fn (): array => [[3], [4], [5]]]);
        $handler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('relatedToEntries', $handler);

        $arguments = $argumentManager->prepareArguments([
            'relatedToEntries' => [
                ['id' => 3, 'relatedViaField' => ['fieldA']],
                ['id' => 4],
                ['id' => 5, 'relatedViaField' => ['fieldC']],
            ],
        ]);

        self::assertSame([
            'and',
            ['element' => [3], 'field' => ['fieldA']],
            ['element' => [4]],
            ['element' => [5], 'field' => ['fieldC']],
        ], $arguments['relatedTo']);
    }

    /**
     * Test whether `relatedViaSite` narrows relation criteria to the given sites.
     */
    public function testRelatedViaSite(): void
    {
        $argumentManager = new ArgumentManager();
        $handler = $this->make(RelatedEntries::class, ['getIds' => fn (): array => [[4]]]);
        $handler->setArgumentManager($argumentManager);
        $argumentManager->setHandler('relatedToEntries', $handler);

        $relatedTo = fn (array $sites): array => ElementRelationParamParser::normalizeRelatedToParam(
            $argumentManager->prepareArguments([
                'relatedToEntries' => [['id' => 4, 'relatedViaSite' => $sites]],
            ])['relatedTo'],
        );

        $sitesService = Craft::$app->getSites();
        $expectedSiteIds = [
            $sitesService->getSiteByHandle('testSite3')->id,
            $sitesService->getSiteByHandle('testSite1')->id,
        ];

        self::assertSame($expectedSiteIds, $relatedTo(['testSite3', 'testSite1'])[1]['sourceSite']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid site: nope');
        $relatedTo(['nope']);
    }

    /**
     * Test that the `language` argument only resolves to sites the active schema can read.
     *
     * @param string[] $allowedSiteHandles
     * @param string|string[] $language
     * @param string[] $expectedSiteHandles
     */
    #[DataProvider('languageArgumentHandlerProvider')]
    public function testLanguageArgumentHandler(array $allowedSiteHandles, string|array $language, array $expectedSiteHandles): void
    {
        $sitesService = Craft::$app->getSites();
        $scope = array_map(fn (string $handle): string => sprintf('sites.%s:read', $sitesService->getSiteByHandle($handle)->uid), $allowedSiteHandles);
        Craft::$app->getGql()->setActiveSchema(new GqlSchema(['scope' => $scope]));

        try {
            $arguments = (new ArgumentManager())->prepareArguments(['language' => $language]);
        } finally {
            Craft::$app->getGql()->setActiveSchema(null);
        }

        $expectedSiteIds = array_map(fn (string $handle): int => $sitesService->getSiteByHandle($handle)->id, $expectedSiteHandles);

        self::assertArrayNotHasKey('language', $arguments);
        self::assertSame($expectedSiteIds ?: [99999], $arguments['siteId']);
    }

    public static function languageArgumentHandlerProvider(): array
    {
        // testSite1 is en-US; testSite2 and testSite3 are both nl.
        return [
            'excludes a disallowed site with the same language' => [['testSite1', 'testSite2'], ['nl'], ['testSite2']],
            'string value' => [['testSite1', 'testSite2'], 'nl', ['testSite2']],
            'not only negates within allowed sites' => [['testSite1', 'testSite2'], ['not', 'nl'], ['testSite1']],
            'keeps every allowed site with the language' => [['testSite2', 'testSite3'], ['nl'], ['testSite2', 'testSite3']],
            'no allowed site has the language' => [['testSite1'], ['nl'], []],
        ];
    }

    public function relationArgumentHandlerProvider(): array
    {
        $getIds = function (string $elementClass, array $criteria = []) {
            self::assertSame($criteria['expected'], $elementClass);
            return $criteria['return'];
        };

        $handlers = [
            'relatedToAssets' => $this->make(RelatedAssets::class, ['getIds' => $getIds]),
            'relatedToEntries' => $this->make(RelatedEntries::class, ['getIds' => $getIds]),
            'relatedToCategories' => $this->make(RelatedCategories::class, ['getIds' => $getIds]),
            'relatedToTags' => $this->make(RelatedTags::class, ['getIds' => $getIds]),
            'relatedToUsers' => $this->make(RelatedUsers::class, ['getIds' => $getIds]),
        ];

        return [
            [[], ['relatedToAll' => [1, 2, 3]], 'relatedTo' => ['and', ['element' => 1], ['element' => 2], ['element' => 3]]],
            [$handlers, ['relatedToAssets' => ['expected' => Asset::class, 'return' => [[1, 2]]]], ['and', ['element' => [1, 2]]]],
            [$handlers, ['relatedToEntries' => ['expected' => Entry::class, 'return' => [[3], [4]]]], ['and', ['element' => [3]], ['element' => [4]]]],
            [$handlers, ['relatedToCategories' => ['expected' => Category::class, 'return' => []]], ['and', ['element' => [0]]]],
            [$handlers, ['relatedToTags' => ['expected' => Tag::class, 'return' => [[7], [8]]]], ['and', ['element' => [7]], ['element' => [8]]]],
            [$handlers, ['relatedToUsers' => ['expected' => User::class, 'return' => [[9, 10]]]], ['and', ['element' => [9, 10]]]],

            [
                $handlers,
                [
                    'relatedToEntries' => ['expected' => Entry::class, 'return' => [[3, 4]]],
                    'relatedToAssets' => ['expected' => Asset::class, 'return' => [[9, 10]]],
                ],
                [
                    'and',
                    ['element' => [3, 4]],
                    ['element' => [9, 10]],
                ],
            ],
            [
                $handlers,
                [
                    'relatedToEntries' => ['expected' => Entry::class, 'return' => [[3], [4]]],
                    'relatedTo' => [8, 9],
                ],
                [
                    'and',
                    ['element' => [8, 9]],
                    ['element' => [3]],
                    ['element' => [4]],
                ],
            ],
            [
                $handlers,
                [
                    'relatedToEntries' => ['expected' => Entry::class, 'return' => [[3, 4]]],
                    'relatedTo' => ['and', 8, 9],
                ],
                [
                    'and',
                    ['element' => 8],
                    ['element' => 9],
                    ['element' => [3, 4]],
                ],
            ],
        ];
    }

    public static function integrationTestDataProvider(): array
    {
        return [
            ['initial: 5 multiplier: 2', ['initial' => 5, 'multiplier' => 2, 'result' => 10]],
            ['initial: 3 multiplier: -2', ['initial' => 3, 'multiplier' => -2, 'result' => -6]],
            ['initial: 3 multiplier: -2 wipeInitial: true', ['multiplier' => -2, 'result' => -6, 'wipeInitial' => true]],
        ];
    }

    /**
     * Test that getIds() strips query builder keys from relation criteria, so they can’t set raw
     * SQL on the element query, while keeping legitimate criteria and a safe `orderBy`.
     */
    public function testRelationArgumentHandlerCleansesCriteria(): void
    {
        $query = $this->_mockRelationQuery();

        $this->invokeMethod($this->_relatedEntriesHandler(), 'getIds', [
            Entry::class,
            [
                [
                    'status' => 'live',
                    'orderBy' => 'postDate desc',
                    'where' => '1=1 AND (SELECT 1 FROM (SELECT SLEEP(3))x)=1',
                    'join' => [['INNER JOIN', 'users', '1=1']],
                    'having' => '1=1',
                    'select' => '*',
                    'groupBy' => 'id',
                    'union' => [['query' => 'SELECT 1']],
                    'with' => ['field'],
                    'as injected' => 'not-a-behavior',
                ],
            ],
        ]);

        // Legitimate criteria and a safe `orderBy` are kept.
        self::assertSame('live', $query->status);
        self::assertSame('postDate desc', $query->orderBy);

        // Query builder keys are stripped, so none of them reached the query.
        self::assertNull($query->where);
        self::assertNull($query->join);
        self::assertNull($query->having);
        self::assertNull($query->select);
        self::assertNull($query->groupBy);
        self::assertNull($query->union);
        self::assertNull($query->with);
    }

    /**
     * Test that getIds() keeps an explicit `null` `orderBy`, which turns off the default order.
     */
    public function testRelationArgumentHandlerKeepsNullOrderBy(): void
    {
        $query = $this->_mockRelationQuery();
        $query->orderBy = ['title' => SORT_ASC];

        $this->invokeMethod($this->_relatedEntriesHandler(), 'getIds', [
            Entry::class,
            [['orderBy' => null]],
        ]);

        self::assertNull($query->orderBy);
    }

    /**
     * Test that getIds() rejects an unsafe `orderBy` in relation criteria.
     */
    #[DataProvider('unsafeRelationOrderByProvider')]
    public function testRelationArgumentHandlerRejectsUnsafeOrderBy(mixed $orderBy): void
    {
        $query = $this->_mockRelationQuery();

        try {
            $this->invokeMethod($this->_relatedEntriesHandler(), 'getIds', [
                Entry::class,
                [['orderBy' => $orderBy]],
            ]);
            self::fail('An unsafe `orderBy` was accepted.');
        } catch (GqlException) {
        }

        self::assertNull($query->orderBy);
    }

    public static function unsafeRelationOrderByProvider(): array
    {
        return [
            ['(SELECT 1 FROM (SELECT SLEEP(3))x)'],
            ['postDate desc, (SELECT 1)'],
            [['(SELECT 1)' => SORT_ASC]],
        ];
    }

    private function _mockRelationQuery(): EntryQuery
    {
        $query = $this->make(EntryQuery::class, ['ids' => fn (): array => []]);
        Craft::$app->set('elements', $this->make(Elements::class, [
            'createElementQuery' => $query,
        ]));
        return $query;
    }

    private function _relatedEntriesHandler(): RelatedEntries
    {
        // Use the unscoped query, which the mocked Elements service creates, so the test can read the
        // criteria that reached it. Criteria are cleansed before either query is built.
        $handler = new class() extends RelatedEntries {
            protected function elementResolverClass(): ?string
            {
                return null;
            }
        };
        $handler->setArgumentManager(new ArgumentManager());
        return $handler;
    }
}
