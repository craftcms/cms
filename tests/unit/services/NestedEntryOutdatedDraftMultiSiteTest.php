<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Drafts;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Reproduction tests for https://github.com/craftcms/cms/issues/21341 and https://github.com/craftcms/cms/issues/22188
 *
 * Applying an outdated draft used to revert Matrix changes that were published on another site after the
 * draft was created, when the Matrix field only saves nested entries to the site they were created in.
 * It also used to revert the draft’s own reorder of nested entries saved to all sites, when the reorder
 * was made from a site other than the first one merged.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NestedEntryOutdatedDraftMultiSiteTest extends TestCase
{
    protected Elements $elements;
    protected Drafts $drafts;
    private PlainText $summaryField;
    private EntryType $blockEntryType;
    private Matrix $matrixField;
    private Matrix $sharedMatrixField;
    private EntryType $pageEntryType;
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
        $this->elements = Craft::$app->getElements();
        $this->drafts = Craft::$app->getDrafts();
        $fieldsService = Craft::$app->getFields();
        $entriesService = Craft::$app->getEntries();

        $this->summaryField = new PlainText();
        $this->summaryField->name = 'Summary';
        $this->summaryField->handle = 'summary';
        $this->summaryField->translationMethod = PlainText::TRANSLATION_METHOD_SITE;
        if (!$fieldsService->saveField($this->summaryField)) {
            throw new RuntimeException('Could not save summary field.');
        }

        $this->blockEntryType = new EntryType();
        $this->blockEntryType->name = 'Block';
        $this->blockEntryType->handle = 'block';
        $this->blockEntryType->setFieldLayout($this->_makeFieldLayout());
        if (!$entriesService->saveEntryType($this->blockEntryType)) {
            throw new RuntimeException('Could not save block entry type.');
        }

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Blocks';
        $this->matrixField->handle = 'blocks';
        $this->matrixField->propagationMethod = PropagationMethod::None;
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        if (!$fieldsService->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->sharedMatrixField = new Matrix();
        $this->sharedMatrixField->name = 'Shared Blocks';
        $this->sharedMatrixField->handle = 'sharedBlocks';
        $this->sharedMatrixField->propagationMethod = PropagationMethod::All;
        $this->sharedMatrixField->setEntryTypes([$this->blockEntryType]);
        if (!$fieldsService->saveField($this->sharedMatrixField)) {
            throw new RuntimeException('Could not save shared Matrix field.');
        }

        $this->pageEntryType = new EntryType();
        $this->pageEntryType->name = 'Page';
        $this->pageEntryType->handle = 'page';
        $this->pageEntryType->setFieldLayout($this->_makeFieldLayout($this->summaryField, $this->matrixField, $this->sharedMatrixField));
        if (!$entriesService->saveEntryType($this->pageEntryType)) {
            throw new RuntimeException('Could not save page entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Pages';
        $this->section->handle = 'pages';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->enableVersioning = true;
        $this->section->propagationMethod = PropagationMethod::All;
        $this->section->setEntryTypes([$this->pageEntryType]);
        $this->section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$this->_primarySiteId(), $this->_otherSiteId()]));
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->pageEntryType);
        Craft::$app->getFields()->deleteField($this->sharedMatrixField);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        Craft::$app->getFields()->deleteField($this->summaryField);
        parent::_after();
    }

    public function testApplyingOutdatedDraftKeepsReorderPublishedForOtherSite(): void
    {
        [$page, $draftA] = $this->_createPageAndDraft(['X', 'Y', 'Z']);
        [$x, $y, $z] = $this->_blocks($page, $this->_otherSiteId());

        // Another author reorders the other site’s blocks and publishes that
        $this->_publishOtherSiteChange($page, [
            'sortOrder' => [$x->id, $z->id, $y->id],
            'entries' => [
                $x->id => ['type' => 'block'],
                $z->id => ['type' => 'block'],
                $y->id => ['type' => 'block'],
            ],
        ]);
        self::assertSame(['X', 'Z', 'Y'], $this->_titles($page, $this->_otherSiteId()));

        $page = $this->_applyDraft($draftA);

        self::assertSame('Summary A', $page->getFieldValue('summary'));
        self::assertSame(['P1', 'P2'], $this->_titles($page, $this->_primarySiteId()));
        self::assertSame(['X', 'Z', 'Y'], $this->_titles($page, $this->_otherSiteId()));
    }

    public function testApplyingOutdatedDraftKeepsItsOwnReorderForOtherSite(): void
    {
        [$page, $draftA] = $this->_createPageAndDraft(['X', 'Y', 'Z']);
        [$x, $y, $z] = $this->_blocks($page, $this->_otherSiteId());

        // The draft reorders the other site’s blocks too
        $otherSiteDraft = Entry::find()
            ->id($draftA->id)
            ->siteId($this->_otherSiteId())
            ->drafts()
            ->status(null)
            ->one();
        self::assertNotNull($otherSiteDraft);
        $otherSiteDraft->setFieldValue('blocks', [
            'sortOrder' => [$z->id, $y->id, $x->id],
            'entries' => [
                $z->id => ['type' => 'block'],
                $y->id => ['type' => 'block'],
                $x->id => ['type' => 'block'],
            ],
        ]);
        $this->_save($otherSiteDraft);

        // Another author publishes a different order
        $this->_publishOtherSiteChange($page, [
            'sortOrder' => [$x->id, $z->id, $y->id],
            'entries' => [
                $x->id => ['type' => 'block'],
                $z->id => ['type' => 'block'],
                $y->id => ['type' => 'block'],
            ],
        ]);

        $page = $this->_applyDraft($draftA);

        self::assertSame(['Z', 'Y', 'X'], $this->_titles($page, $this->_otherSiteId()));
    }

    /**
     * The draft is reordered from each site in turn, so one case fails without the fix whichever site is merged first.
     *
     * @see https://github.com/craftcms/cms/issues/22188
     */
    #[DataProvider('reorderSiteDataProvider')]
    public function testApplyingOutdatedDraftKeepsItsReorderOfSharedBlocks(bool $fromOtherSite): void
    {
        $reorderSiteId = $fromOtherSite ? $this->_otherSiteId() : $this->_primarySiteId();

        $page = new Entry();
        $page->sectionId = $this->section->id;
        $page->typeId = $this->pageEntryType->id;
        $page->siteId = $this->_primarySiteId();
        $page->title = 'Home';
        $page->setFieldValue('sharedBlocks', $this->_newBlocks(['A', 'B']));
        $this->_save($page);
        [$a, $b] = $this->_blocks($page, $reorderSiteId, $this->sharedMatrixField);

        // Reorder the blocks from one site, so the field is only modified for that site
        /** @var Entry $draft */
        $draft = $this->drafts->createDraft($this->_page($page->id, $reorderSiteId), 1, 'Draft');
        $draft->setFieldValue('sharedBlocks', [
            'sortOrder' => [$b->id, $a->id],
            'entries' => [
                $b->id => ['type' => 'block'],
                $a->id => ['type' => 'block'],
            ],
        ]);
        $this->_save($draft);

        // Something else updates the canonical page, so the draft is outdated
        $page->title = 'Home 2';
        $this->_save($page);

        $page = $this->_applyDraft($draft);

        self::assertSame('Home 2', $page->title);
        self::assertSame(['B', 'A'], $this->_titles($page, $this->_primarySiteId(), $this->sharedMatrixField));
        self::assertSame(['B', 'A'], $this->_titles($page, $this->_otherSiteId(), $this->sharedMatrixField));
    }

    public static function reorderSiteDataProvider(): array
    {
        return [
            'primary site' => [false],
            'other site' => [true],
        ];
    }

    /**
     * Creates a page with its own blocks in each site, and a draft that only changes the primary site’s summary.
     *
     * @param string[] $otherSiteTitles
     * @return array{Entry,Entry}
     */
    private function _createPageAndDraft(array $otherSiteTitles): array
    {
        $page = new Entry();
        $page->sectionId = $this->section->id;
        $page->typeId = $this->pageEntryType->id;
        $page->siteId = $this->_primarySiteId();
        $page->title = 'Home';
        $page->setFieldValue('blocks', $this->_newBlocks(['P1', 'P2']));
        $this->_save($page);

        $otherSitePage = $this->_page($page->id, $this->_otherSiteId());
        $otherSitePage->setFieldValue('blocks', $this->_newBlocks($otherSiteTitles));
        $this->_save($otherSitePage);

        /** @var Entry $draftA */
        $draftA = $this->drafts->createDraft($page, 1, 'Draft A');
        $draftA->setFieldValue('summary', 'Summary A');
        $this->_save($draftA);

        return [$page, $draftA];
    }

    private function _publishOtherSiteChange(Entry $page, array $blocks): void
    {
        /** @var Entry $draftB */
        $draftB = $this->drafts->createDraft($this->_page($page->id, $this->_otherSiteId()), 1, 'Draft B');
        $draftB->setFieldValue('blocks', $blocks);
        $this->_save($draftB);
        $this->drafts->applyDraft($draftB);
    }

    private function _applyDraft(Entry $draft): Entry
    {
        /** @var Entry $draft */
        $draft = Entry::find()
            ->id($draft->id)
            ->siteId($this->_primarySiteId())
            ->drafts()
            ->status(null)
            ->one();
        self::assertNotNull($draft);
        return $this->drafts->applyDraft($draft);
    }

    /**
     * @param string[] $titles
     */
    private function _newBlocks(array $titles): array
    {
        $blocks = [];
        foreach (array_values($titles) as $i => $title) {
            $blocks['new' . ($i + 1)] = ['type' => 'block', 'title' => $title];
        }
        return $blocks;
    }

    private function _save(Entry $entry): void
    {
        if (!$this->elements->saveElement($entry)) {
            throw new RuntimeException('Could not save entry: ' . implode(', ', $entry->getFirstErrors()));
        }
    }

    private function _page(int $id, int $siteId): Entry
    {
        /** @var Entry|null $page */
        $page = Entry::find()->id($id)->siteId($siteId)->status(null)->one();
        self::assertNotNull($page);
        return $page;
    }

    /**
     * @return Entry[]
     */
    private function _blocks(Entry $page, int $siteId, ?Matrix $field = null): array
    {
        return Entry::find()
            ->ownerId($page->id)
            ->fieldId(($field ?? $this->matrixField)->id)
            ->siteId($siteId)
            ->status(null)
            ->all();
    }

    /**
     * @return string[]
     */
    private function _titles(Entry $page, int $siteId, ?Matrix $field = null): array
    {
        return array_map(fn (Entry $block): ?string => $block->title, $this->_blocks($page, $siteId, $field));
    }

    private function _makeFieldLayout(FieldInterface ...$fields): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([
            new EntryTitleField(),
            ...array_map(fn (FieldInterface $field): CustomField => new CustomField($field), $fields),
        ]);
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
}
