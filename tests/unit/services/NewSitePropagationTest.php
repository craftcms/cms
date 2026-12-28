<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\base\Field;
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
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests the content an element gets when it’s first propagated to a new site.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class NewSitePropagationTest extends TestCase
{
    private PlainText $textField;
    private EntryType $blockEntryType;
    private Matrix $matrixField;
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

        $this->textField = new PlainText();
        $this->textField->name = 'Text';
        $this->textField->handle = 'newSiteText';
        $this->textField->translationMethod = Field::TRANSLATION_METHOD_LANGUAGE;
        if (!$fieldsService->saveField($this->textField)) {
            throw new RuntimeException('Could not save text field.');
        }

        $this->blockEntryType = $this->_createEntryType('newSiteBlock', new CustomField($this->textField));

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Blocks';
        $this->matrixField->handle = 'newSiteBlocks';
        $this->matrixField->propagationMethod = PropagationMethod::All;
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        if (!$fieldsService->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->entryType = $this->_createEntryType('newSitePage', new CustomField($this->textField), new CustomField($this->matrixField));

        $this->section = new Section();
        $this->section->name = 'New Site Propagation';
        $this->section->handle = 'newSitePropagation';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->propagationMethod = PropagationMethod::Custom;
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => true,
            'uriFormat' => '{newSiteText}/{slug}',
        ]), [$this->_siteId(), $this->_siteId('testSite2'), $this->_siteId('testSite3')]));
        if (!$entriesService->saveSection($this->section)) {
            throw new RuntimeException('Could not save section: ' . implode(', ', $this->section->getFirstErrors()));
        }
    }

    
    protected function _after(): void
    {
        $entriesService = Craft::$app->getEntries();
        $entriesService->deleteSection($this->section);
        $entriesService->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        $entriesService->deleteEntryType($this->blockEntryType);
        Craft::$app->getFields()->deleteField($this->textField);
        parent::_after();
    }

    /**
     * @see https://github.com/craftcms/cms/issues/6455
     */
    public function testNewSiteGetsTranslatableContentFromSiteWithSameTranslationKey(): void
    {
        $elementsService = Craft::$app->getElements();
        $primarySiteId = $this->_siteId();
        $dutchSiteId = $this->_siteId('testSite2');
        $otherDutchSiteId = $this->_siteId('testSite3');

        // Save the entry in the primary site (en-US) and testSite2 (nl)
        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'siteId' => $primarySiteId,
            'title' => 'English',
            'slug' => 'english',
        ]);
        $entry->setEnabledForSite([$primarySiteId => true, $dutchSiteId => true]);
        $entry->setFieldValue('newSiteText', 'English');
        $entry->setFieldValue('newSiteBlocks', [
            'new1' => ['type' => 'newSiteBlock', 'title' => 'Block', 'fields' => ['newSiteText' => 'English block']],
        ]);
        self::assertTrue($elementsService->saveElement($entry));

        // Translate it into Dutch on testSite2
        $dutchEntry = Entry::find()->id($entry->id)->siteId($dutchSiteId)->status(null)->one();
        $dutchEntry->title = 'Dutch';
        $dutchEntry->slug = 'dutch';
        $dutchEntry->setFieldValue('newSiteText', 'Dutch');
        self::assertTrue($elementsService->saveElement($dutchEntry));
        $dutchBlock = Entry::find()->ownerId($entry->id)->siteId($dutchSiteId)->status(null)->one();
        $dutchBlock->setFieldValue('newSiteText', 'Dutch block');
        self::assertTrue($elementsService->saveElement($dutchBlock));

        // Add testSite3 (also nl) while editing the primary site
        $entry = Entry::find()->id($entry->id)->siteId($primarySiteId)->status(null)->one();
        $entry->setEnabledForSite([$primarySiteId => true, $dutchSiteId => true, $otherDutchSiteId => true]);
        self::assertTrue($elementsService->saveElement($entry));

        $newEntry = Entry::find()->id($entry->id)->siteId($otherDutchSiteId)->status(null)->one();
        self::assertNotNull($newEntry);
        self::assertSame('Dutch', $newEntry->title);
        self::assertSame('dutch', $newEntry->slug);
        self::assertSame('Dutch/dutch', $newEntry->uri);
        self::assertSame('Dutch', $newEntry->getFieldValue('newSiteText'));
        $newBlock = $newEntry->getFieldValue('newSiteBlocks')->status(null)->one();
        self::assertSame('Dutch block', $newBlock->getFieldValue('newSiteText'));

        // The primary site keeps its own content
        $entry = Entry::find()->id($entry->id)->siteId($primarySiteId)->status(null)->one();
        self::assertSame('English', $entry->title);
        self::assertSame('english', $entry->slug);
        self::assertSame('English/english', $entry->uri);
        self::assertSame('English', $entry->getFieldValue('newSiteText'));
        self::assertSame('English block', $entry->getFieldValue('newSiteBlocks')->status(null)->one()->getFieldValue('newSiteText'));
    }

    private function _createEntryType(string $handle, CustomField ...$fields): EntryType
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), ...$fields]);
        $fieldLayout->setTabs([$tab]);

        $entryType = new EntryType();
        $entryType->name = $handle;
        $entryType->handle = $handle;
        $entryType->titleTranslationMethod = Field::TRANSLATION_METHOD_LANGUAGE;
        $entryType->slugTranslationMethod = Field::TRANSLATION_METHOD_LANGUAGE;
        $entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($entryType)) {
            throw new RuntimeException("Could not save entry type $handle.");
        }

        return $entryType;
    }

    private function _siteId(?string $handle = null): int
    {
        $sitesService = Craft::$app->getSites();
        $site = $handle ? $sitesService->getSiteByHandle($handle) : $sitesService->getPrimarySite();

        return (int)$site->id;
    }
}
