<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Field;
use craft\db\Table;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\db\ContentBlockQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\ContentBlock;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\QueueInterface;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use DateTime;
use RuntimeException;
use yii\base\Event;

/**
 * Unit tests for the Content Block field
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class ContentBlockTest extends TestCase
{
    private PlainText $textField;
    private ContentBlock $contentBlockField;
    private EntryType $entryType;
    private Section $section;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $fieldsService = Craft::$app->getFields();
        $entriesService = Craft::$app->getEntries();

        $this->textField = new PlainText([
            'name' => 'Block Text',
            'handle' => 'blockText',
            'translationMethod' => Field::TRANSLATION_METHOD_SITE,
        ]);
        if (!$fieldsService->saveField($this->textField)) {
            throw new RuntimeException('Could not save text field.');
        }

        $this->contentBlockField = new ContentBlock(['name' => 'Test Block', 'handle' => 'testBlock']);
        $this->contentBlockField->setFieldLayout($this->_makeFieldLayout(ContentBlockElement::class, new CustomField($this->textField)));
        if (!$fieldsService->saveField($this->contentBlockField)) {
            throw new RuntimeException('Could not save content block field.');
        }

        $this->entryType = new EntryType(['name' => 'Test Block Entry Type', 'handle' => 'testBlockEntryType']);
        $this->entryType->setFieldLayout($this->_makeFieldLayout(Entry::class, new CustomField($this->contentBlockField)));
        if (!$entriesService->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section([
            'name' => 'Test Block Section',
            'handle' => 'testBlockSection',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => false,
        ]), [$this->_primarySiteId(), $this->_otherSiteId()]));
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->contentBlockField);
        Craft::$app->getFields()->deleteField($this->textField);
        parent::_after();
    }

    private function _makeFieldLayout(string $type, CustomField $element): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $fieldLayout]);
        $tab->setElements([$element]);
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }

    private function _primarySiteId(): int
    {
        return (int)Craft::$app->getSites()->getPrimarySite()->id;
    }

    private function _otherSiteId(): int
    {
        return (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
    }

    public function testMalformedNestedFields(): void
    {
        $entry = new Entry(['sectionId' => $this->section->id, 'typeId' => $this->entryType->id]);
        $entry->setFieldValueFromRequest('testBlock', ['fields' => 'x']);
        self::assertNull($entry->getFieldValue('testBlock')->getFieldValue('blockText'));
    }

    public function testResavingEntriesWithTheirRevisionsPreservesContentBlocks(): void
    {
        $expected = [];
        foreach (['First', 'Second'] as $text) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => $text,
            ]);
            $entry->setFieldValue('testBlock', ['fields' => ['blockText' => $text]]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry));
            $revisionId = Craft::$app->getRevisions()->createRevision($entry, force: true);
            $block = Entry::find()->id($revisionId)->revisions()->one()->getFieldValue('testBlock');
            self::assertSame($text, $block->getFieldValue('blockText'));
            $expected[$revisionId] = [$block->id, $text];
        }

        $this->section->type = Section::TYPE_STRUCTURE;
        self::assertTrue(Craft::$app->getEntries()->saveSection($this->section));
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(QueueInterface::class, $queue);
        $queue->run();

        $actual = [];
        foreach (array_keys($expected) as $revisionId) {
            $block = Entry::find()->id($revisionId)->revisions()->one()->getFieldValue('testBlock');
            $actual[$revisionId] = [$block->id, $block->getFieldValue('blockText')];
        }
        self::assertSame($expected, $actual);
    }

    /**
     * Content blocks that are lazy-loaded for a query result shouldn't query for their owners.
     *
     * @see https://github.com/craftcms/cms/issues/20776
     */
    public function testLazyLoadedContentBlocksDontQueryOwners(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => "Entry $i",
            ]);
            $entry->setFieldValue('testBlock', ['fields' => ['blockText' => "Text $i"]]);
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }
        }

        $entries = Entry::find()->sectionId($this->section->id)->siteId($this->_primarySiteId())->orderBy(['elements.id' => SORT_ASC])->all();
        self::assertCount(3, $entries);

        $entryQueries = 0;
        $handler = function () use (&$entryQueries): void {
            $entryQueries++;
        };
        Event::on(EntryQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);

        try {
            foreach ($entries as $i => $entry) {
                /** @var ContentBlockElement $contentBlock */
                $contentBlock = $entry->getFieldValue('testBlock');
                self::assertSame('Text ' . ($i + 1), $contentBlock->getFieldValue('blockText'));
                self::assertSame($entry, $contentBlock->getOwner());
                self::assertSame($entry, $contentBlock->getPrimaryOwner());
            }
        } finally {
            Event::off(EntryQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);
        }

        self::assertSame(0, $entryQueries);
    }

    /**
     * Content blocks queried for several localized versions of the same owner get the owner from their own site.
     */
    public function testOwnersForMultipleSites(): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Entry',
        ]);
        $entry->setFieldValue('testBlock', ['fields' => ['blockText' => 'Text']]);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        $owners = [
            Entry::find()->id($entry->id)->siteId($this->_primarySiteId())->one(),
            Entry::find()->id($entry->id)->siteId($this->_otherSiteId())->one(),
        ];

        $contentBlocks = ContentBlockElement::find()
            ->fieldId($this->contentBlockField->id)
            ->owner($owners)
            ->all();

        self::assertCount(2, $contentBlocks);
        foreach ($contentBlocks as $contentBlock) {
            $owner = $contentBlock->getOwner();
            self::assertContains($owner, $owners);
            self::assertSame($contentBlock->siteId, $owner->siteId);
        }
    }

    /**
     * Content blocks load for the owner's site, whichever sites the owner was queried in alongside other elements.
     *
     * @see https://github.com/craftcms/cms/issues/22046
     */
    #[DataProvider('ownersInEachSiteDataProvider')]
    public function testLoadsTheContentBlockOfEachOwnersOwnSite(callable $owners, array $expected): void
    {
        $ids = $this->_createMultiSiteEntries();
        $query = Entry::find()->status(null)->orderBy(['elements_sites.siteId' => SORT_ASC, 'elements.id' => SORT_ASC]);

        $texts = array_map(
            fn (Entry $owner) => $owner->getFieldValue('testBlock')->getFieldValue('blockText'),
            $owners($query, $ids, $this->_otherSiteId())->all(),
        );

        self::assertSame($expected, $texts);
    }

    public static function ownersInEachSiteDataProvider(): array
    {
        return [
            'one owner in every site' => [
                fn ($query, $ids) => $query->id($ids['a'])->site('*'),
                ['a, first site', 'a, second site'],
            ],
            'several owners in every site' => [
                fn ($query, $ids) => $query->id([$ids['a'], $ids['b']])->site('*'),
                ['a, first site', 'b, first site', 'a, second site', 'b, second site'],
            ],
            'several owners in one site and one in another' => [
                fn ($query, $ids, $otherSiteId) => $query
                    ->id([$ids['c'], $ids['a']])
                    ->site('*')
                    ->andWhere(['not', ['elements.id' => $ids['c'], 'elements_sites.siteId' => $otherSiteId]]),
                ['c, first site', 'a, first site', 'a, second site'],
            ],
            'several owners in a non-primary site' => [
                fn ($query, $ids, $otherSiteId) => $query->id([$ids['a'], $ids['b']])->siteId($otherSiteId),
                ['a, second site', 'b, second site'],
            ],
            'one owner in a non-primary site' => [
                fn ($query, $ids, $otherSiteId) => $query->id($ids['a'])->siteId($otherSiteId),
                ['a, second site'],
            ],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    public function testLoadsContentBlocksOfOwnersQueriedInSeveralSitesWithOneQueryPerSite(): void
    {
        $ids = $this->_createMultiSiteEntries();
        $owners = Entry::find()->id([$ids['a'], $ids['b']])->site('*')->status(null)->all();

        $contentBlockQueries = 0;
        $handler = function () use (&$contentBlockQueries): void {
            $contentBlockQueries++;
        };
        Event::on(ContentBlockQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);

        try {
            foreach ($owners as $owner) {
                $owner->getFieldValue('testBlock')->getFieldValue('blockText');
            }
        } finally {
            Event::off(ContentBlockQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $handler);
        }

        self::assertSame(2, $contentBlockQueries);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    public function testSavingAnOwnerQueriedInSeveralSitesKeepsEachSitesContentBlock(): void
    {
        $ids = $this->_createMultiSiteEntries();
        $blockIds = fn (): array => ContentBlockElement::find()->fieldId($this->contentBlockField->id)->ownerId($ids['a'])->site('*')->status(null)->orderBy('elements_sites.siteId')->ids();
        $originalBlockIds = $blockIds();

        $owners = Entry::find()->id([$ids['a'], $ids['b']])->site('*')->status(null)->all();
        $owner = array_values(array_filter($owners, fn (Entry $owner): bool => $owner->id === $ids['a'] && $owner->siteId === $this->_otherSiteId()))[0];
        $owner->title = 'Renamed';
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));

        $texts = array_map(
            fn (Entry $entry) => $entry->getFieldValue('testBlock')->getFieldValue('blockText'),
            Entry::find()->id($ids['a'])->site('*')->status(null)->orderBy('elements_sites.siteId')->all(),
        );

        self::assertSame(['a, first site', 'a, second site'], $texts);
        self::assertSame($originalBlockIds, $blockIds());
    }

    /**
     * Creates entries `a`, `b`, and `c` in both sites, with content block text that names the entry and site, such
     * as “a, second site”.
     *
     * @return array<string,int>
     */
    private function _createMultiSiteEntries(): array
    {
        $elementsService = Craft::$app->getElements();
        $ids = [];

        foreach (['c', 'a', 'b'] as $name) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => $name,
            ]);
            $entry->setFieldValue('testBlock', ['fields' => ['blockText' => "$name, first site"]]);
            if (!$elementsService->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }
            $ids[$name] = $entry->id;

            $block = ContentBlockElement::find()
                ->fieldId($this->contentBlockField->id)
                ->ownerId($entry->id)
                ->siteId($this->_otherSiteId())
                ->status(null)
                ->one();
            $block->setFieldValue('blockText', "$name, second site");
            if (!$elementsService->saveElement($block)) {
                throw new RuntimeException('Could not save content block: ' . implode(', ', $block->getFirstErrors()));
            }
        }

        return $ids;
    }

    /**
     * A content block counts as empty when none of its fields have a value.
     */
    public function testEmptyParams(): void
    {
        $ids = [];
        foreach (['filled' => 'Text', 'empty' => ''] as $key => $text) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => $key,
            ]);
            $entry->setFieldValue('testBlock', ['fields' => ['blockText' => $text]]);
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }
            $ids[$key] = $entry->id;
        }

        $matchingIds = function (mixed $value) use ($ids): array {
            $query = Entry::find()->id(array_values($ids))->siteId($this->_primarySiteId());
            Craft::configure($query, ['testBlock' => $value]);
            return $query->ids();
        };

        self::assertSame([$ids['filled']], $matchingIds(':notempty:'));
        self::assertSame([$ids['filled']], $matchingIds([':notempty:']));
        self::assertSame([$ids['filled']], $matchingIds('not :empty:'));
        self::assertSame([$ids['empty']], $matchingIds(':empty:'));
        self::assertSame([$ids['empty']], $matchingIds([':empty:']));
    }

    /**
     * A content block field without any fields has nothing to fill, so its blocks are always empty.
     */
    public function testEmptyParamsWithoutBlockFields(): void
    {
        $field = new ContentBlock(['name' => 'Empty Block', 'handle' => 'emptyBlock']);
        $field->setFieldLayout(new FieldLayout(['type' => ContentBlockElement::class]));
        if (!Craft::$app->getFields()->saveField($field)) {
            throw new RuntimeException('Could not save content block field.');
        }

        try {
            $entryType = new EntryType(['name' => 'Empty Block Entry Type', 'handle' => 'emptyBlockEntryType']);
            $entryType->setFieldLayout($this->_makeFieldLayout(Entry::class, new CustomField($field)));
            if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
                throw new RuntimeException('Could not save entry type.');
            }
            $this->section->setEntryTypes([$this->entryType, $entryType]);
            if (!Craft::$app->getEntries()->saveSection($this->section)) {
                throw new RuntimeException('Could not save section.');
            }

            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $entryType->id,
                'title' => 'Entry',
            ]);
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
            }

            $matchingIds = function (mixed $value) use ($entry): array {
                $query = Entry::find()->id($entry->id)->siteId($this->_primarySiteId());
                Craft::configure($query, ['emptyBlock' => $value]);
                return $query->ids();
            };

            self::assertSame([], $matchingIds(':notempty:'));
            self::assertSame([$entry->id], $matchingIds(':empty:'));
        } finally {
            if (isset($entryType)) {
                Craft::$app->getEntries()->deleteEntryType($entryType);
            }
            Craft::$app->getFields()->deleteField($field);
        }
    }

    /**
     * Unpublished drafts of a content block don't count toward its owner's value.
     */
    public function testEmptyParamsIgnoreDrafts(): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Entry',
        ]);
        $entry->setFieldValue('testBlock', ['fields' => ['blockText' => '']]);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        /** @var ContentBlockElement $contentBlock */
        $contentBlock = $entry->getFieldValue('testBlock');
        $draft = Craft::$app->getDrafts()->createDraft($contentBlock, 1);
        $draft->setFieldValue('blockText', 'Draft text');
        if (!Craft::$app->getElements()->saveElement($draft)) {
            throw new RuntimeException('Could not save draft: ' . implode(', ', $draft->getFirstErrors()));
        }

        $matchingIds = function (mixed $value) use ($entry): array {
            $query = Entry::find()->id($entry->id)->siteId($this->_primarySiteId());
            Craft::configure($query, ['testBlock' => $value]);
            return $query->ids();
        };

        self::assertSame([], $matchingIds(':notempty:'));
        self::assertSame([$entry->id], $matchingIds(':empty:'));
    }

    /**
     * Revisions read content blocks that were trashed since, so their content still counts.
     */
    public function testEmptyParamsIncludeTrashedBlocksOfRevisions(): void
    {
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Entry',
        ]);
        $entry->setFieldValue('testBlock', ['fields' => ['blockText' => 'Text']]);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        $revisionId = Craft::$app->getRevisions()->createRevision($entry);
        $revision = Entry::find()->id($revisionId)->revisions()->siteId($this->_primarySiteId())->one();
        /** @var ContentBlockElement $contentBlock */
        $contentBlock = $revision->getFieldValue('testBlock');
        Db::update(Table::ELEMENTS, ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $contentBlock->id]);

        $revision = Entry::find()->id($revisionId)->revisions()->siteId($this->_primarySiteId())->one();
        self::assertSame('Text', $revision->getFieldValue('testBlock')->getFieldValue('blockText'));

        $matchingIds = function (mixed $value) use ($revisionId): array {
            $query = Entry::find()->id($revisionId)->revisions()->siteId($this->_primarySiteId());
            Craft::configure($query, ['testBlock' => $value]);
            return $query->ids();
        };

        self::assertSame([$revisionId], $matchingIds(':notempty:'));
        self::assertSame([], $matchingIds(':empty:'));
    }
}
