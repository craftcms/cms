<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql\mutations;

use Codeception\Attribute\DataProvider;
use Codeception\Stub\Expected;
use Craft;
use craft\base\Element;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\gql\resolvers\mutations\Entry as EntryMutationResolver;
use craft\helpers\Gql;
use craft\models\EntryType;
use craft\models\Section;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use GraphQL\Type\Definition\ResolveInfo;
use Throwable;
use UnitTester;

class EntryMutationResolverTest extends TestCase
{
    protected UnitTester $tester;

    public function testSaveEntryReturnsDraftsAndRevisions(): void
    {
        $this->tester->haveFixtures(['entries' => ['class' => EntryFixture::class]]);
        $entry = Entry::find()->section('withUri1')->title('With URL 1')->one();
        $draft = Craft::$app->getDrafts()->createDraft($entry);
        $revisionId = Craft::$app->getRevisions()->createRevision($entry, force: true);

        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        $result = $gql->executeQuery(Gql::createFullAccessSchema(), <<<GRAPHQL
mutation {
  saved: save_withUri1_withUrls_Entry(id: $entry->id, title: "Updated") {
    revisions: drafts { revisions { id } }
    ignored: drafts(orderBy: "invalid()") @skip(if: true) { id }
  }
  saved: save_withUri1_withUrls_Entry(id: $entry->id, title: "Updated") {
    ...History
  }
}
fragment History on withUrls_Entry {
  revisions: drafts { id }
  drafts: revisions { id }
  parent: drafts(id: -1) { id }
  actualParent: parent { id }
  title: revisions(id: -1) { id }
}
GRAPHQL);

        self::assertArrayNotHasKey('errors', $result, print_r($result['errors'] ?? [], true));
        self::assertSame((string)$draft->id, $result['data']['saved']['revisions'][0]['id']);
        self::assertIsArray($result['data']['saved']['revisions'][0]['revisions']);
        self::assertSame([], $result['data']['saved']['parent']);
        self::assertNull($result['data']['saved']['actualParent']);
        self::assertSame([], $result['data']['saved']['title']);
        self::assertContains(['id' => (string)$revisionId], $result['data']['saved']['drafts']);
    }

    /**
     * Test whether various argument combos set the correct scenario on the element.
     *
     * @throws Throwable
     */
    #[DataProvider('saveEntryDataProvider')]
    public function testSavingDraftOrEntrySetsRelevantScenario(array $arguments, string $scenario): void
    {
        $entry = $this->make(Entry::class, [
            'getType' => new EntryType(),
        ]);

        $resolver = $this->make(EntryMutationResolver::class, [
            'getEntryElement' => $entry,
            'identifyEntry' => $this->make(EntryQuery::class, [
                'one' => $entry,
            ]),
            'recursivelyNormalizeArgumentValues' => $arguments,
        ]);

        Craft::$app->set('elements', $this->make(Elements::class, [
            'saveElement' => true,
        ]));

        $resolver->saveEntry(null, $arguments, null, $this->make(ResolveInfo::class));
        self::assertSame($scenario, $entry->scenario);
    }

    /**
     * Test that saving new entries does not attempt to identify them in the database.
     *
     * @throws Throwable
     */
    #[DataProvider('saveNewEntryDataProvider')]
    public function testSavingNewEntryDoesNotSearchForIt(array $arguments, bool $identifyCalled): void
    {
        $entry = $this->make(Entry::class, [
            'getType' => new EntryType(),
        ]);

        $query = $this->make(EntryQuery::class, [
            'one' => $entry,
        ]);

        $resolver = $this->make(EntryMutationResolver::class, [
            'getEntryElement' => $entry,
            'recursivelyNormalizeArgumentValues' => $arguments,
            'identifyEntry' => $identifyCalled ? Expected::atLeastOnce($query) : Expected::never($query),
        ]);

        Craft::$app->set('elements', $this->make(Elements::class, [
            'saveElement' => true,
            'createElementQuery' => $query,
        ]));

        $resolver->saveEntry(null, $arguments, null, $this->make(ResolveInfo::class));
    }

    /**
     * Test that a single’s entry is identified within its own section, since its entry type may be shared with other sections.
     */
    public function testIdentifyingSingleEntryLimitsQueryToSection(): void
    {
        $resolver = new EntryMutationResolver();
        $resolver->setResolutionData('section', new Section(['id' => 1005, 'type' => Section::TYPE_SINGLE]));
        $resolver->setResolutionData('entryType', new EntryType(['id' => 1000]));

        /** @var EntryQuery $query */
        $query = $this->invokeMethod($resolver, 'identifyEntry', [Entry::find(), []]);

        self::assertSame(1005, $query->sectionId);
        self::assertSame(1000, $query->typeId);
    }

    public static function saveEntryDataProvider(): array
    {
        return [
            [['draftId' => 5], Element::SCENARIO_ESSENTIALS],
            [['id' => 5, 'enabled' => true], Element::SCENARIO_LIVE],
            [['id' => 5, 'enabled' => false], Element::SCENARIO_DEFAULT],
        ];
    }

    public static function saveNewEntryDataProvider(): array
    {
        return [
            [['draftId' => 5], true],
            [['id' => 5, 'enabled' => true], true],
            [['id' => 5, 'enabled' => false], true],
            [['title' => 'Chet Faker', 'enabled' => false], false],
        ];
    }
}
