<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\base\Element;
use craft\base\Field;
use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Applying a draft must not replace an invalid title in another enabled site with a placeholder.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class ApplyDraftOtherSiteTitleTest extends TestCase
{
    private EntryType $entryType;
    private Section $section;

    /**
     * @inheritdoc
     */
    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();
        $entriesService = Craft::$app->getEntries();

        $this->entryType = new EntryType();
        $this->entryType->name = 'Article';
        $this->entryType->handle = 'article';
        $this->entryType->titleTranslationMethod = Field::TRANSLATION_METHOD_SITE;
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField()]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!$entriesService->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Articles';
        $this->section->handle = 'articles';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings(array_map(fn(int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'enabledByDefault' => true,
            'hasUrls' => false,
        ]), [$this->_primarySiteId(), $this->_otherSiteId()]));
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        parent::_after();
    }

    public function testApplyingDraftRejectsBlankTitleInOtherSite(): void
    {
        $elementsService = Craft::$app->getElements();

        $entry = new Entry();
        $entry->sectionId = $this->section->id;
        $entry->typeId = $this->entryType->id;
        $entry->siteId = $this->_primarySiteId();
        $entry->title = 'Live title';
        self::assertTrue($elementsService->saveElement($entry));

        $otherSiteEntry = Entry::find()->id($entry->id)->siteId($this->_otherSiteId())->status(null)->one();
        $otherSiteEntry->title = 'Titre en direct';
        self::assertTrue($elementsService->saveElement($otherSiteEntry));

        /** @var Entry $draft */
        $draft = Craft::$app->getDrafts()->createDraft($entry, 1, 'Draft');
        // Drafts are saved without requiring a title, as the element editor saves them
        $otherSiteDraft = Entry::find()->draftId($draft->draftId)->siteId($this->_otherSiteId())->status(null)->one();
        $otherSiteDraft->title = '';
        $otherSiteDraft->setScenario(Element::SCENARIO_ESSENTIALS);
        self::assertTrue($elementsService->saveElement($otherSiteDraft));

        // As `elements/apply-draft` validates the draft across sites before applying it
        $draft = Entry::find()->draftId($draft->draftId)->siteId($this->_primarySiteId())->status(null)->one();
        $draft->setScenario(Element::SCENARIO_LIVE);
        $draft->applyingDraft = true;

        self::assertFalse($elementsService->saveElement($draft, crossSiteValidate: true));

        $otherSiteEntry = Entry::find()->id($entry->id)->siteId($this->_otherSiteId())->status(null)->one();
        self::assertSame('Titre en direct', $otherSiteEntry->title);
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
