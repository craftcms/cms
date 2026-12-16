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
use craft\models\EntryType;
use craft\models\Section;
use craft\services\Elements;
use craft\test\TestCase;
use GraphQL\Type\Definition\ResolveInfo;
use Throwable;

class EntryMutationResolverTest extends TestCase
{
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

        /** @var EntryQuery<array-key, Entry> $query */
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
