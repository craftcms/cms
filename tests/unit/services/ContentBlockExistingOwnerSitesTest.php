<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\db\Table;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Covers how a content block’s values reach an entry’s other sites, which should follow the translation method of
 * each field in the block and the propagation method of each Matrix field in it, as they would outside a block.
 *
 * @see https://github.com/craftcms/cms/issues/22051
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class ContentBlockExistingOwnerSitesTest extends TestCase
{
    private PlainText $textField;
    private EntryType $childEntryType;
    private Matrix $matrixField;
    private ContentBlock $contentBlockField;
    private EntryType $entryType;
    private Section $section;
    private int $primarySiteId;
    private int $otherSiteId;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->contentBlockField);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->childEntryType);
        Craft::$app->getFields()->deleteField($this->textField);
        parent::_after();
    }

    /**
     * @dataProvider newEntryDataProvider
     */
    public function testNewEntryCopiesEveryContentBlockValue(string $translationMethod, PropagationMethod $propagationMethod, bool $sharesChildren): void
    {
        $this->createFixture($translationMethod, $propagationMethod);

        $entryId = $this->saveEntry($this->otherSiteId, null, 'other site text', 'Other site child');

        $otherSiteBlock = $this->contentBlockInSite($entryId, $this->otherSiteId);
        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);

        self::assertSame($otherSiteBlock['blockId'], $primaryBlock['blockId']);
        self::assertSame('other site text', $primaryBlock['text']);
        self::assertSame(['Other site child'], $primaryBlock['childTitles']);
        self::assertSame($sharesChildren, $primaryBlock['childIds'] === $otherSiteBlock['childIds']);
    }

    public static function newEntryDataProvider(): array
    {
        return [
            'field translated for each site, entries not propagated' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::None, false],
            'field not translated, entries propagated to all sites' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::All, true],
            'field translated for each site, entries propagated to all sites' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::All, true],
            'field not translated, entries not propagated' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::None, false],
        ];
    }

    /**
     * @dataProvider existingEntryDataProvider
     */
    public function testFirstContentBlockOfExistingEntryOnlyPropagatesSharedValues(string $translationMethod, PropagationMethod $propagationMethod, ?string $expectedText, array $expectedChildTitles, bool $sharesChildren): void
    {
        $this->createFixture($translationMethod, $propagationMethod);
        $entryId = $this->saveEntry($this->primarySiteId);

        $this->deleteContentBlocks();

        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child');

        $otherSiteBlock = $this->contentBlockInSite($entryId, $this->otherSiteId);
        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);

        self::assertSame('other site text', $otherSiteBlock['text']);
        self::assertSame(['Other site child'], $otherSiteBlock['childTitles']);
        self::assertSame($otherSiteBlock['blockId'], $primaryBlock['blockId']);
        self::assertSame($expectedText, $primaryBlock['text']);
        self::assertSame($expectedChildTitles, $primaryBlock['childTitles']);
        self::assertSame($sharesChildren, $primaryBlock['childIds'] === $otherSiteBlock['childIds']);
    }

    public static function existingEntryDataProvider(): array
    {
        return [
            'field translated for each site, entries not propagated' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::None, null, [], false],
            'field not translated, entries propagated to all sites' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::All, 'other site text', ['Other site child'], true],
            'field translated for each site, entries propagated to all sites' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::All, null, ['Other site child'], true],
            'field not translated, entries not propagated' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::None, 'other site text', [], false],
        ];
    }

    /**
     * @dataProvider existingContentBlockDataProvider
     */
    public function testExistingContentBlockOnlyPropagatesSharedValues(string $translationMethod, PropagationMethod $propagationMethod, string $expectedText, array $expectedChildTitles): void
    {
        $this->createFixture($translationMethod, $propagationMethod);
        $entryId = $this->saveEntry($this->primarySiteId, null, 'primary text', 'Primary child');

        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child');

        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);

        self::assertSame($expectedText, $primaryBlock['text']);
        self::assertSame($expectedChildTitles, $primaryBlock['childTitles']);
    }

    public static function existingContentBlockDataProvider(): array
    {
        return [
            'field translated for each site, entries not propagated' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::None, 'primary text', ['Primary child']],
            'field not translated, entries propagated to all sites' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::All, 'other site text', ['Other site child']],
            'field translated for each site, entries propagated to all sites' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::All, 'primary text', ['Other site child']],
            'field not translated, entries not propagated' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::None, 'other site text', ['Primary child']],
        ];
    }

    public function testSiteGainedByExistingEntryGetsEveryContentBlockValue(): void
    {
        $this->createFixture(Field::TRANSLATION_METHOD_SITE, PropagationMethod::None);
        $entryId = $this->saveEntry($this->primarySiteId);
        $this->deleteContentBlocks();

        $newSiteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite2')->id;
        Craft::$app->getDb()->createCommand()
            ->insert(Table::SECTIONS_SITES, [
                'sectionId' => $this->section->id,
                'siteId' => $newSiteId,
                'hasUrls' => false,
                'enabledByDefault' => true,
            ])
            ->execute();
        Craft::$app->getEntries()->reset();

        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child');

        $otherSiteBlock = $this->contentBlockInSite($entryId, $this->otherSiteId);
        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);
        $newSiteBlock = $this->contentBlockInSite($entryId, $newSiteId);

        self::assertNull($primaryBlock['text']);
        self::assertSame([], $primaryBlock['childTitles']);
        self::assertSame($otherSiteBlock['blockId'], $newSiteBlock['blockId']);
        self::assertSame('other site text', $newSiteBlock['text']);
        self::assertSame(['Other site child'], $newSiteBlock['childTitles']);
        self::assertNotSame($otherSiteBlock['childIds'], $newSiteBlock['childIds']);
    }

    /**
     * @dataProvider propagateRequiredDataProvider
     */
    public function testFirstContentBlockOfExistingEntryPropagatesRequiredValuesWhenAsked(bool $propagateRequired, ?string $expectedText): void
    {
        $this->createFixture(Field::TRANSLATION_METHOD_SITE, PropagationMethod::None, true);
        $entryId = $this->saveEntry($this->primarySiteId);
        $this->deleteContentBlocks();

        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child', $propagateRequired);

        self::assertSame($expectedText, $this->contentBlockInSite($entryId, $this->primarySiteId)['text']);
    }

    public static function propagateRequiredDataProvider(): array
    {
        return [
            'propagating required values' => [true, 'other site text'],
            'not propagating required values' => [false, null],
        ];
    }

    /**
     * Deleting an entry for a site its section still propagates to brings the entry back there with the content of
     * the site it’s resaved from, the way its own fields come back, so its content block should come back the same way.
     *
     * @dataProvider deleteForSiteDataProvider
     */
    public function testDeletingEntryForSiteItStillPropagatesToRestoresContentBlockFromRemainingSite(string $translationMethod, PropagationMethod $propagationMethod): void
    {
        $this->createFixture($translationMethod, $propagationMethod);
        $this->section->enableVersioning = false;
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
        $entryId = $this->saveEntry($this->primarySiteId, null, 'primary text', 'Primary child');
        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child');
        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);

        Craft::$app->getElements()->deleteElementForSite(Entry::find()->id($entryId)->siteId($this->otherSiteId)->status(null)->one());

        $otherSiteBlock = $this->contentBlockInSite($entryId, $this->otherSiteId);
        self::assertSame($primaryBlock, $this->contentBlockInSite($entryId, $this->primarySiteId));
        self::assertSame($primaryBlock['blockId'], $otherSiteBlock['blockId']);
        self::assertSame($primaryBlock['text'], $otherSiteBlock['text']);
        self::assertSame($primaryBlock['childTitles'], $otherSiteBlock['childTitles']);
    }

    /**
     * Deleting an entry for a site its section lets entries leave removes its content block from that site only.
     *
     * @dataProvider deleteForSiteDataProvider
     */
    public function testDeletingEntryForSiteRemovesContentBlockFromThatSiteOnly(string $translationMethod, PropagationMethod $propagationMethod): void
    {
        $this->createFixture($translationMethod, $propagationMethod);
        $this->section->propagationMethod = PropagationMethod::Custom;
        $this->section->enableVersioning = false;
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
        $entryId = $this->saveEntry($this->primarySiteId, null, 'primary text', 'Primary child', enabledForOtherSite: true);
        $this->saveEntry($this->otherSiteId, $entryId, 'other site text', 'Other site child');
        $primaryBlock = $this->contentBlockInSite($entryId, $this->primarySiteId);

        Craft::$app->getElements()->deleteElementForSite(Entry::find()->id($entryId)->siteId($this->otherSiteId)->status(null)->one());

        self::assertNull(Entry::find()->id($entryId)->siteId($this->otherSiteId)->status(null)->one());
        self::assertSame($primaryBlock, $this->contentBlockInSite($entryId, $this->primarySiteId));
        self::assertSame(
            [$this->primarySiteId],
            ContentBlockElement::find()->id($primaryBlock['blockId'])->site('*')->status(null)->select(['elements_sites.siteId'])->column(),
        );
    }

    public static function deleteForSiteDataProvider(): array
    {
        return [
            'field translated for each site, entries not propagated' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::None],
            'field not translated, entries propagated to all sites' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::All],
            'field translated for each site, entries propagated to all sites' => [Field::TRANSLATION_METHOD_SITE, PropagationMethod::All],
            'field not translated, entries not propagated' => [Field::TRANSLATION_METHOD_NONE, PropagationMethod::None],
        ];
    }

    /**
     * Deletes the content blocks that saving entries created, as if the block had been added to the entry type later.
     */
    private function deleteContentBlocks(): void
    {
        Craft::$app->getDb()->createCommand()
            ->delete(Table::ELEMENTS, ['type' => ContentBlockElement::class])
            ->execute();
    }

    /**
     * Creates a section on two sites whose entry type has a content block holding a Plain Text field and a Matrix
     * field with the given settings.
     */
    private function createFixture(string $translationMethod, PropagationMethod $propagationMethod, bool $required = false): void
    {
        $fieldsService = Craft::$app->getFields();
        $entriesService = Craft::$app->getEntries();
        $this->primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        $this->otherSiteId = (int)Craft::$app->getSites()->getSiteByHandle('testSite1')->id;

        $this->textField = new PlainText();
        $this->textField->name = 'Block Text';
        $this->textField->handle = 'blockText';
        $this->textField->translationMethod = $translationMethod;
        if (!$fieldsService->saveField($this->textField)) {
            throw new RuntimeException('Could not save text field.');
        }

        $this->childEntryType = new EntryType();
        $this->childEntryType->name = 'Child';
        $this->childEntryType->handle = 'child';
        $childFieldLayout = $this->makeFieldLayout(Entry::class);
        $childFieldLayout->getTabs()[0]->setElements([new EntryTitleField()]);
        $this->childEntryType->setFieldLayout($childFieldLayout);
        if (!$entriesService->saveEntryType($this->childEntryType)) {
            throw new RuntimeException('Could not save child entry type.');
        }

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Block Entries';
        $this->matrixField->handle = 'blockEntries';
        $this->matrixField->propagationMethod = $propagationMethod;
        $this->matrixField->setEntryTypes([$this->childEntryType]);
        if (!$fieldsService->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->contentBlockField = new ContentBlock();
        $this->contentBlockField->name = 'Test Block';
        $this->contentBlockField->handle = 'testBlock';
        $blockFieldLayout = $this->makeFieldLayout(ContentBlockElement::class, $this->textField, $this->matrixField);
        $blockFieldLayout->getTabs()[0]->setElements([
            new CustomField($this->textField, ['required' => $required]),
            new CustomField($this->matrixField),
        ]);
        $this->contentBlockField->setFieldLayout($blockFieldLayout);
        if (!$fieldsService->saveField($this->contentBlockField)) {
            throw new RuntimeException('Could not save content block field.');
        }

        $this->entryType = new EntryType();
        $this->entryType->name = 'Test Block Entry Type';
        $this->entryType->handle = 'testBlockEntryType';
        $this->entryType->setFieldLayout($this->makeFieldLayout(Entry::class, $this->contentBlockField));
        if (!$entriesService->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Test Block Section';
        $this->section->handle = 'testBlockSection';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$this->primarySiteId, $this->otherSiteId]));
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    private function saveEntry(int $siteId, ?int $entryId = null, ?string $text = null, ?string $childTitle = null, bool $propagateRequired = false, bool $enabledForOtherSite = false): int
    {
        if ($entryId) {
            $entry = Entry::find()->id($entryId)->siteId($siteId)->status(null)->one();
        } else {
            $entry = new Entry();
            $entry->sectionId = $this->section->id;
            $entry->typeId = $this->entryType->id;
            $entry->siteId = $siteId;
            $entry->title = 'Test Entry';
            if ($enabledForOtherSite) {
                $entry->setEnabledForSite([$this->primarySiteId => true, $this->otherSiteId => true]);
            }
        }

        if ($text !== null) {
            $entry->setFieldValue('testBlock', [
                'fields' => [
                    'blockText' => $text,
                    'blockEntries' => ['new1' => ['type' => 'child', 'title' => $childTitle]],
                ],
            ]);
        }

        $entry->propagateRequired = $propagateRequired;
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }

        return $entry->id;
    }

    /**
     * Returns what the entry’s content block holds in a site.
     *
     * @return array{blockId: ?int, text: ?string, childIds: int[], childTitles: string[]}
     */
    private function contentBlockInSite(int $entryId, int $siteId): array
    {
        $entry = Entry::find()->id($entryId)->siteId($siteId)->status(null)->one();
        /** @var ContentBlockElement $block */
        $block = $entry->getFieldValue('testBlock');
        $children = $block->id
            ? Entry::find()
                ->ownerId($block->id)
                ->fieldId($this->matrixField->id)
                ->siteId($siteId)
                ->status(null)
                ->all()
            : [];

        return [
            'blockId' => $block->id,
            'text' => $block->getFieldValue('blockText'),
            'childIds' => array_map(fn (Entry $child): ?int => $child->id, $children),
            'childTitles' => array_map(fn (Entry $child): ?string => $child->title, $children),
        ];
    }

    /**
     * Builds a single-tab field layout containing the given custom fields.
     *
     * @param class-string $type
     */
    private function makeFieldLayout(string $type, FieldInterface ...$fields): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements(array_map(fn (FieldInterface $field): CustomField => new CustomField($field), $fields));
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }
}
