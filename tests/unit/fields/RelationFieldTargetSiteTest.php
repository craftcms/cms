<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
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
    private int $entryId;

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
        $entryTab->setElements([new EntryTitleField(), new CustomField($this->field)]);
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
        $this->entryId = $entry->id;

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

    #[DataProvider('eagerLoadDataProvider')]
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

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    #[DataProvider('eagerlyDataProvider')]
    public function testEagerlyRelatesElementsFromEachSourceElementsSite(callable $modify, array $expected): void
    {
        $sourceId = $this->_createSource();
        $primarySite = Craft::$app->getSites()->getPrimarySite();

        $titles = array_map(
            fn (Entry $entry) => $modify($entry->getFieldValue('myEntries'), $primarySite, $this->secondSite)->one()?->title,
            $this->_entryInAllSites($sourceId),
        );

        self::assertSame($expected, $titles);
    }

    public static function eagerlyDataProvider(): array
    {
        return [
            'eagerly()' => [
                fn ($query) => $query->eagerly(),
                ['Primary title', 'Second title'],
            ],
            'eagerly() with an alias' => [
                fn ($query) => $query->eagerly('relatedInEachSite'),
                ['Primary title', 'Second title'],
            ],
            'language(null)' => [
                fn ($query) => $query->eagerly()->language(null),
                ['Primary title', 'Second title'],
            ],
            'siteId() of the first source element’s site' => [
                fn ($query, $primarySite) => $query->eagerly()->siteId($primarySite->id),
                ['Primary title', 'Primary title'],
            ],
            'siteId() of another site' => [
                fn ($query, $primarySite, $secondSite) => $query->eagerly()->siteId($secondSite->id),
                ['Second title', 'Second title'],
            ],
            'site() of the first source element’s site' => [
                fn ($query, $primarySite) => $query->eagerly()->site($primarySite),
                ['Primary title', 'Primary title'],
            ],
            'siteId property set to another site' => [
                function ($query, $primarySite, $secondSite) {
                    $query->eagerly()->siteId = $secondSite->id;
                    return $query;
                },
                ['Second title', 'Second title'],
            ],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    public function testEagerlyCountsRelatedElementsInEachSourceElementsSite(): void
    {
        $sourceId = $this->_createSource();
        $secondSiteEntry = Entry::find()->id($this->entryId)->siteId($this->secondSite->id)->status(null)->one();
        $secondSiteEntry->enabledForSite = false;
        $this->_saveElement($secondSiteEntry);

        self::assertSame([1, 0], array_map(
            fn (Entry $entry) => $entry->getFieldValue('myEntries')->eagerly()->count(),
            $this->_entryInAllSites($sourceId),
        ));
        self::assertSame([true, false], array_map(
            fn (Entry $entry) => $entry->getFieldValue('myEntries')->eagerly()->exists(),
            $this->_entryInAllSites($sourceId),
        ));
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22046
     */
    public function testEagerlyKeepsTheTargetSiteForEverySourceElement(): void
    {
        $sourceId = $this->_createSource();
        // Set it on the field instance the entry type's field layout holds, which the entries use
        /** @var Entries $field */
        $field = Craft::$app->getEntries()->getEntryTypeById($this->entryType->id)->getFieldLayout()->getFieldByHandle('myEntries');
        $field->targetSiteId = $this->secondSite->uid;

        self::assertSame(['Second title', 'Second title'], array_map(
            fn (Entry $entry) => $entry->getFieldValue('myEntries')->eagerly()->one()?->title,
            $this->_entryInAllSites($sourceId),
        ));
    }

    private function _createSource(): int
    {
        $source = new Entry([
            'sectionId' => $this->section->id,
            'typeId' => $this->entryType->id,
            'title' => 'Source',
        ]);
        $source->setFieldValue('myEntries', [$this->entryId]);
        $this->_saveElement($source);

        return $source->id;
    }

    /**
     * @return Entry[]
     */
    private function _entryInAllSites(int $id): array
    {
        return Entry::find()->id($id)->site('*')->orderBy('elements_sites.siteId')->all();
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
