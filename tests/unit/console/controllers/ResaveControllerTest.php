<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\FieldInterface;
use craft\console\controllers\ResaveController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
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
use yii\console\ExitCode;

class ResaveControllerTest extends TestCase
{
    private PlainText $blockTextField;
    private EntryType $blockEntryType;
    private Matrix $matrixField;
    private EntryType $ownerEntryType;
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

        $this->blockTextField = new PlainText();
        $this->blockTextField->name = 'Block Text';
        $this->blockTextField->handle = 'blockText';
        $this->blockTextField->searchable = true;
        if (!Craft::$app->getFields()->saveField($this->blockTextField)) {
            throw new RuntimeException('Could not save block text field.');
        }

        $this->blockEntryType = new EntryType();
        $this->blockEntryType->name = 'Test Block';
        $this->blockEntryType->handle = 'testBlock';
        $this->blockEntryType->hasTitleField = false;
        $this->blockEntryType->titleFormat = '{id}';
        $this->blockEntryType->setFieldLayout($this->_makeFieldLayout($this->blockTextField));
        if (!Craft::$app->getEntries()->saveEntryType($this->blockEntryType)) {
            throw new RuntimeException('Could not save block entry type.');
        }

        $this->matrixField = new Matrix();
        $this->matrixField->name = 'Test Blocks';
        $this->matrixField->handle = 'testBlocks';
        $this->matrixField->searchable = true;
        $this->matrixField->propagationMethod = PropagationMethod::None;
        $this->matrixField->setEntryTypes([$this->blockEntryType]);
        if (!Craft::$app->getFields()->saveField($this->matrixField)) {
            throw new RuntimeException('Could not save Matrix field.');
        }

        $this->ownerEntryType = new EntryType();
        $this->ownerEntryType->name = 'Test Owner';
        $this->ownerEntryType->handle = 'testOwner';
        $this->ownerEntryType->setFieldLayout($this->_makeFieldLayout($this->matrixField));
        if (!Craft::$app->getEntries()->saveEntryType($this->ownerEntryType)) {
            throw new RuntimeException('Could not save owner entry type.');
        }

        $this->section = new Section();
        $this->section->name = 'Test Owners';
        $this->section->handle = 'testOwners';
        $this->section->type = Section::TYPE_CHANNEL;
        $this->section->setEntryTypes([$this->ownerEntryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save section.');
        }
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->ownerEntryType);
        Craft::$app->getFields()->deleteField($this->matrixField);
        Craft::$app->getEntries()->deleteEntryType($this->blockEntryType);
        Craft::$app->getFields()->deleteField($this->blockTextField);
        parent::_after();
    }

    #[DataProvider('addSiteDataProvider')]
    public function testUpdateSearchIndexOnlyIndexesLiveNestedEntriesInOwnerKeywords(bool $addSite): void
    {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        $owner = new Entry();
        $owner->sectionId = $this->section->id;
        $owner->typeId = $this->ownerEntryType->id;
        $owner->siteId = $primarySiteId;
        $owner->title = 'Test Owner';
        $owner->setFieldValue('testBlocks', [
            'new1' => [
                'type' => 'testBlock',
                'fields' => ['blockText' => 'liveword'],
            ],
            'new2' => [
                'type' => 'testBlock',
                'enabled' => false,
                'fields' => ['blockText' => 'disabledword'],
            ],
        ]);
        if (!Craft::$app->getElements()->saveElement($owner)) {
            throw new RuntimeException('Could not save owner entry: ' . implode(', ', $owner->getErrorSummary(true)));
        }

        $liveBlock = Entry::find()->ownerId($owner->id)->fieldId($this->matrixField->id)->one();
        self::assertNotNull($liveBlock);

        if ($addSite) {
            // The resave propagates the owner to the new site, so its nested entries get duplicated there too
            $siteSettings = $this->section->getSiteSettings();
            $siteSettings[] = new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getSiteByHandle('testSite1')->id,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]);
            $this->section->setSiteSettings($siteSettings);
            if (!Craft::$app->getEntries()->saveSection($this->section)) {
                throw new RuntimeException('Could not save section.');
            }
        }

        $controller = new ResaveController('resave', Craft::$app, ['interactive' => false]);
        $exitCode = $controller->runAction('entries', [
            'element-id' => (string)$owner->id,
            'update-search-index' => true,
        ]);
        self::assertSame(ExitCode::OK, $exitCode);

        $keywords = (new Query())
            ->select('keywords')
            ->from(Table::SEARCHINDEX)
            ->where([
                'elementId' => $owner->id,
                'siteId' => $primarySiteId,
                'fieldId' => (string)$this->matrixField->id,
            ])
            ->scalar();

        self::assertSame("$liveBlock->id liveword", trim($keywords));
    }

    public static function addSiteDataProvider(): array
    {
        return [
            'single site' => [false],
            'site added to the owner’s section' => [true],
        ];
    }

    private function _makeFieldLayout(FieldInterface $field): FieldLayout
    {
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new CustomField($field)]);
        $fieldLayout->setTabs([$tab]);
        return $fieldLayout;
    }
}
