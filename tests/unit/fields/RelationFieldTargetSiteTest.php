<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use RuntimeException;

/**
 * Tests which site relation fields load their elements in.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class RelationFieldTargetSiteTest extends TestCase
{
    private Entries $field;
    private EntryType $entryType;
    private Section $section;
    private Site $secondSite;
    private Site $originalSite;
    /** @var FieldLayoutTab[] */
    private array $originalUserLayoutTabs;
    private int $userId;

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

        $sitesService = Craft::$app->getSites();
        $this->originalSite = $sitesService->getCurrentSite();
        $this->secondSite = $sitesService->getSiteByHandle('testSite1');

        $this->field = new Entries(['name' => 'My Entries', 'handle' => 'myEntries']);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save the field.');
        }

        $userLayout = Craft::$app->getFields()->getLayoutByType(User::class);
        $this->originalUserLayoutTabs = $userLayout->getTabs();
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $userLayout]);
        $tab->setElements([new CustomField($this->field)]);
        $userLayout->setTabs([$tab]);
        if (!Craft::$app->getFields()->saveLayout($userLayout)) {
            throw new RuntimeException('Could not save the user field layout.');
        }

        $entryLayout = new FieldLayout(['type' => Entry::class]);
        $entryTab = new FieldLayoutTab(['name' => 'Content', 'layout' => $entryLayout]);
        $entryTab->setElements([new EntryTitleField()]);
        $entryLayout->setTabs([$entryTab]);
        $this->entryType = new EntryType(['name' => 'Target Site', 'handle' => 'targetSite']);
        $this->entryType->setFieldLayout($entryLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save the entry type.');
        }

        $this->section = new Section([
            'name' => 'Target Site',
            'handle' => 'targetSite',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
        $this->section->setSiteSettings([
            new Section_SiteSettings(['siteId' => $sitesService->getPrimarySite()->id, 'hasUrls' => false]),
            new Section_SiteSettings(['siteId' => $this->secondSite->id, 'hasUrls' => false]),
        ]);
        if (!Craft::$app->getEntries()->saveSection($this->section)) {
            throw new RuntimeException('Could not save the section.');
        }

        $entry = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Primary title',
        ]);
        $this->_saveElement($entry);

        $secondSiteEntry = Entry::find()->id($entry->id)->siteId($this->secondSite->id)->status(null)->one();
        $secondSiteEntry->title = 'Second title';
        $this->_saveElement($secondSiteEntry);

        $user = User::find()->admin()->one();
        $user->setFieldValue('myEntries', [$entry->id]);
        $this->_saveElement($user);
        $this->userId = $user->id;
    }

    protected function _after(): void
    {
        Craft::$app->getSites()->setCurrentSite($this->originalSite);
        Craft::$app->getEntries()->deleteSection($this->section);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);
        $userLayout = Craft::$app->getFields()->getLayoutByType(User::class);
        $userLayout->setTabs($this->originalUserLayoutTabs);
        Craft::$app->getFields()->saveLayout($userLayout);

        parent::_after();
    }

    /**
     * @dataProvider eagerLoadDataProvider
     */
    public function testNonLocalizedSourcesRelateElementsFromTheCurrentSite(bool $eagerLoad): void
    {
        Craft::$app->getSites()->setCurrentSite($this->secondSite);

        $query = User::find()->id($this->userId);
        if ($eagerLoad) {
            $query->with('myEntries');
        }

        $user = $query->one();
        self::assertInstanceOf(User::class, $user);
        self::assertSame('Second title', $user->getFieldValue('myEntries')->one()?->title);
    }

    public static function eagerLoadDataProvider(): array
    {
        return [
            'lazy' => [false],
            'eager' => [true],
        ];
    }

    private function _saveElement(ElementInterface $element): void
    {
        if (!Craft::$app->getElements()->saveElement($element)) {
            throw new RuntimeException('Could not save element: ' . implode(', ', $element->getFirstErrors()));
        }
    }
}
