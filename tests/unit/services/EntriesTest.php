<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\Queue;
use craft\services\Entries;
use craft\test\TestCase;
use craft\web\twig\GlobalsExtension;
use craft\web\View;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\UserFixture;
use RuntimeException;
use UnitTester;

/**
 * Unit tests for the Entries service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class EntriesTest extends TestCase
{
    protected UnitTester $tester;

    protected Entries $entries;

    protected Entry $entryA;

    protected Entry $entryB;

    protected User $userA;

    protected User $userB;

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
        ];
    }

    public function testValidatingASingleFromTheControlPanelKeepsSiteGlobals(): void
    {
        $original = Craft::$app->getView();
        $view = new View();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        Craft::$app->set('view', $view);
        try {
            $settings = new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'hasUrls' => true,
                'uriFormat' => 'about/{{ "team" }}',
            ]);
            $settings->setSection(new Section(['type' => Section::TYPE_SINGLE]));
            self::assertTrue($settings->validate());
            self::assertSame(View::TEMPLATE_MODE_CP, $view->getTemplateMode());
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            self::assertTrue($view->getTwig()->hasExtension(GlobalsExtension::class));
        } finally {
            Craft::$app->set('view', $original);
        }
    }

    public function testSingleUriUsesTheSelectedEntryTypeAndSlug(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $type = $this->entries->getEntryTypeById(1000);
        $about = $this->_makeSection('about', Section::TYPE_SINGLE, $type, [$siteId => 'about/test1']);
        try {
            $taken = $this->_makeSection('taken', Section::TYPE_SINGLE, $type, [$siteId => 'about/test1/team']);
            $otherSiteId = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
            $team = $this->_makeSection('team', Section::TYPE_SINGLE, $type, [
                $siteId => 'about/{type.handle}/{slug}',
                $otherSiteId => 'sites/{{ object.getSupportedSites()|length }}/{{ slug == "team--2" ? "about/team--2" : "bad uri" }}',
            ]);
            self::assertSame('about/test1/team--2', Entry::find()->sectionId($team->id)->one()->uri);
            self::assertSame('sites/2/about/team--2', Entry::find()->sectionId($team->id)->siteId($otherSiteId)->one()->uri);
        } finally {
            $this->entries->deleteSection($about);
            if (isset($taken)) {
                $this->entries->deleteSection($taken);
            }
            if (isset($team)) {
                $this->entries->deleteSection($team);
            }
        }
    }

    public function testSingleUriUsesPluginOverride(): void
    {
        $elements = Craft::$app->getElements();
        $handler = static function (\craft\events\ElementEvent $event): void {
            if ($event->element instanceof Entry && $event->element->getSection()?->handle === 'team') {
                $event->element->uri = 'about/team';
                $event->handled = true;
            }
        };
        $elements->on($elements::EVENT_SET_ELEMENT_URI, $handler);
        try {
            $siteId = Craft::$app->getSites()->getPrimarySite()->id;
            $section = $this->_makeSection('team', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteId => '{{ "bad uri" }}']);
            self::assertSame('about/team', Entry::find()->sectionId($section->id)->one()->uri);
        } finally {
            $elements->off($elements::EVENT_SET_ELEMENT_URI, $handler);
            if (isset($section)) {
                $this->entries->deleteSection($section);
            }
        }
    }

    public function testSingleConversionUsesTheRetainedEntry(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $keep = $this->entries->getEntryTypeById(1000);
        $remove = $this->entries->getEntryTypeById(1003);
        $section = $this->_makeSection('team', Section::TYPE_CHANNEL, $keep, [$siteId => '{slug}']);
        try {
            $section->enableVersioning = false;
            $section->setEntryTypes([$keep, $remove]);
            self::assertTrue($this->entries->saveSection($section));
            $this->_makeEntry($section, $remove, 'other', $siteId);
            $entry = $this->_makeEntry($section, $keep, 'team', $siteId);
            $entry->postDate = new \DateTime('-1 day');
            $this->tester->saveElement($entry);
            Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, ['slug' => null], ['elementId' => $entry->id])->execute();
            $section->type = Section::TYPE_SINGLE;
            $section->setEntryTypes([$keep]);
            $section->setSiteSettings([new Section_SiteSettings([
                'siteId' => $siteId,
                'hasUrls' => true,
                'uriFormat' => '{{ slug == "team" ? "about/team" : "bad uri" }}',
            ])]);
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame('about/team', $this->_uri($entry->id, $siteId));
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleConversionChecksRestoredUriWithoutRestoringEntryOnFailure(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $type = $this->entries->getEntryTypeById(1000);
        $section = $this->_makeSection('team', Section::TYPE_CHANNEL, $type, [$siteId => '{slug}']);
        try {
            $entry = $this->_makeEntry($section, $type, 'team', $siteId);
            $this->tester->deleteElement($entry, false);
            $config = Craft::$app->getProjectConfig()->get();
            $section->type = Section::TYPE_SINGLE;
            $section->getSiteSettings()[$siteId]->uriFormat = '{{ object.trashed or object.dateDeleted ? "team" : "bad uri" }}';
            self::assertFalse($this->entries->saveSection($section));
            self::assertTrue($section->getSiteSettings()[$siteId]->hasErrors('uriFormat'));
            self::assertSame($config, Craft::$app->getProjectConfig()->get());
            self::assertTrue(Entry::find()->id($entry->id)->trashed()->status(null)->exists());
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleConversionChecksAllSites(): void
    {
        $primary = Craft::$app->getSites()->getPrimarySite()->id;
        $other = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $type = $this->entries->getEntryTypeById(1000);
        $section = $this->_makeSection('team', Section::TYPE_CHANNEL, $type, [$primary => '{slug}', $other => null], PropagationMethod::None);
        try {
            $config = Craft::$app->getProjectConfig()->get();
            $section->type = Section::TYPE_SINGLE;
            $section->getSiteSettings()[$primary]->uriFormat = '{{ object.getSupportedSites()|length == 1 ? "team" : "bad uri" }}';
            self::assertFalse($this->entries->saveSection($section));
            self::assertTrue($section->getSiteSettings()[$primary]->hasErrors('uriFormat'));
            self::assertSame($config, Craft::$app->getProjectConfig()->get());
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testStructureConversionUsesTheNewestEntry(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $type = $this->entries->getEntryTypeById(1000);
        $section = $this->_makeSection('team', Section::TYPE_STRUCTURE, $type, [$siteId => '{slug}']);
        try {
            $section->enableVersioning = false;
            self::assertTrue($this->entries->saveSection($section));
            $first = $this->_makeEntry($section, $type, 'first', $siteId);
            $first->postDate = new \DateTime('-1 day');
            $this->tester->saveElement($first);
            $latest = $this->_makeEntry($section, $type, 'latest', $siteId, $first->id);
            self::assertSame($first->id, Entry::find()->sectionId($section->id)->one()->id);
            $section = clone $this->entries->getSectionById($section->id);
            $section->type = Section::TYPE_SINGLE;
            $section->setSiteSettings([new Section_SiteSettings([
                'siteId' => $siteId,
                'hasUrls' => true,
                'uriFormat' => '{{ slug == "latest" and not section.structureId ? "team" : "bad uri" }}',
            ])]);
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame('team', $this->_uri($latest->id, $siteId));
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleUriUsesReplacementEntryType(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [
            $siteId => '{{ type.handle == "test1" ? "team" : "bad uri" }}',
        ]);
        try {
            $section->setEntryTypes([1003]);
            $config = Craft::$app->getProjectConfig()->get();
            self::assertFalse($this->entries->saveSection($section));
            self::assertSame($config, Craft::$app->getProjectConfig()->get());
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleUriHasRoomForNumericId(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $prefix = str_repeat('a', 244) . '/';
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteId => $prefix . '{id}']);
        try {
            $entry = Entry::find()->sectionId($section->id)->one();
            self::assertSame($prefix . $entry->id, $entry->uri);
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleSavesWithGeneratedTitleInUri(): void
    {
        $type = new EntryType(['name' => 'Team', 'handle' => 'team', 'titleFormat' => 'staff']);
        self::assertTrue($this->entries->saveEntryType($type));
        $section = new Section(['name' => 'Our Team', 'handle' => 'ourTeam', 'type' => Section::TYPE_SINGLE]);
        $section->setEntryTypes([$type]);
        $section->setSiteSettings([new Section_SiteSettings([
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => '{title}/{slug}',
        ])]);
        try {
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame('staff/Our--Team', Entry::find()->sectionId($section->id)->one()->uri);
        } finally {
            if ($section->id) {
                $this->entries->deleteSection($section);
            }
            $this->entries->deleteEntryType($type);
        }
    }

    public function testSingleUriUsesTitleBeforeLocalization(): void
    {
        $primary = Craft::$app->getSites()->getPrimarySite()->id;
        $other = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $type = new EntryType(['name' => 'Team', 'handle' => 'team', 'titleFormat' => 'site-{siteId}']);
        self::assertTrue($this->entries->saveEntryType($type));
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $type, [
            $primary => null,
            $other => "{{ title == 'site-$primary' ? title : 'bad uri' }}",
        ]);
        try {
            $entry = Entry::find()->sectionId($section->id)->siteId($other)->one();
            self::assertSame("site-$other", $entry->title);
            self::assertSame("site-$primary", $entry->uri);
        } finally {
            $this->entries->deleteSection($section);
            $this->entries->deleteEntryType($type);
        }
    }

    public function testSingleUriUsesGeneratedTitle(): void
    {
        $type = clone $this->entries->getEntryTypeById(1000);
        $type->hasTitleField = false;
        $type->titleFormat = 'Our Team';
        $section = new Section(['name' => 'Team', 'type' => Section::TYPE_SINGLE]);
        $section->setEntryTypes([$type]);
        $settings = new Section_SiteSettings([
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => '{title}',
        ]);
        $section->setSiteSettings([$settings]);
        self::assertFalse($settings->validate());
        self::assertTrue($settings->hasErrors('uriFormat'));

        $type->hasTitleField = true;
        $section->name = ' Team ';
        $settings->uriFormat = 'about/{title}/page';
        self::assertTrue($settings->validate());

        $type->hasTitleField = false;
        $type->titleFormat = str_repeat('Team', 64);
        $settings->uriFormat = 'team';
        self::assertFalse($settings->validate());
        self::assertTrue($settings->hasErrors('uriFormat'));
        $withoutUrls = new Section_SiteSettings(['siteId' => $settings->siteId, 'hasUrls' => false]);
        $withoutUrls->setSection($section);
        self::assertFalse($withoutUrls->validate());
        $type->titleFormat = '{{ 1 + }}';
        $language = Craft::$app->language;
        $locale = Craft::$app->getLocale();
        $formattingLocale = Craft::$app->getFormattingLocale();
        try {
            Craft::$app->language = 'fr';
            self::assertFalse($settings->validate());
            self::assertSame('fr', Craft::$app->language);
            self::assertSame($locale, Craft::$app->getLocale());
            self::assertSame($formattingLocale, Craft::$app->getFormattingLocale());
        } finally {
            Craft::$app->language = $language;
            Craft::$app->set('locale', $locale);
            Craft::$app->set('formattingLocale', $formattingLocale);
        }
    }

    public function testSingleUriHasNoRoomForSlug(): void
    {
        $section = new Section(['name' => 'Team', 'type' => Section::TYPE_SINGLE]);
        $section->setEntryTypes([1000]);
        $settings = new Section_SiteSettings([
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'hasUrls' => true,
            'uriFormat' => str_repeat('a', 255) . '/{slug}',
        ]);
        $section->setSiteSettings([$settings]);
        self::assertFalse($settings->validate());
        self::assertSame('Could not generate a unique URI based on the URI format.', $settings->getFirstError('uriFormat'));
    }

    public function testSingleIgnoresRetainedUriWhenUrlsAreDisabled(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteId => 'team']);
        try {
            $settings = $section->getSiteSettings()[$siteId];
            $settings->hasUrls = false;
            $settings->uriFormat = '{{ "bad uri" }}';
            self::assertTrue($this->entries->saveSection($section));
            self::assertNull(Entry::find()->sectionId($section->id)->one()->uri);
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public function testSingleSharesPrimaryTitleAndSlugAfterTypeChange(): void
    {
        $other = Craft::$app->getSites()->getPrimarySite()->id;
        $primary = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $type = new EntryType(['name' => 'Local', 'handle' => 'localTeam', 'slugTranslationMethod' => 'language', 'titleTranslationMethod' => 'site']);
        $shared = new EntryType(['name' => 'Shared', 'handle' => 'sharedTeam', 'slugTranslationMethod' => 'none', 'titleTranslationMethod' => 'none']);
        foreach ([$type, $shared] as $entryType) {
            $entryType->getFieldLayout()->setTabs([['name' => 'Content', 'elements' => [new EntryTitleField()]]]);
            self::assertTrue($this->entries->saveEntryType($entryType));
        }
        $section = $this->_makeSection('ourTeam', Section::TYPE_SINGLE, $type, [$other => 'team']);
        try {
            Craft::$app->getDb()->createCommand()->update(Table::SITES, ['primary' => false], ['id' => $other])->execute();
            Craft::$app->getDb()->createCommand()->update(Table::SITES, ['primary' => true], ['id' => $primary])->execute();
            Craft::$app->getSites()->refreshSites();
            $localized = $section->getSiteSettings()[$other];
            $section->setSiteSettings([$localized, new Section_SiteSettings(['siteId' => $primary])]);
            self::assertTrue($this->entries->saveSection($section));
            $entry = Entry::find()->sectionId($section->id)->siteId($primary)->one();
            Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS_SITES, [
                'title' => 'Team',
                'slug' => 'team',
            ], ['elementId' => $entry->id, 'siteId' => $primary])->execute();
            $section->setEntryTypes([$shared]);
            $section->getSiteSettings()[$other]->uriFormat = '{{ slug == "team" and title == "Team" ? "shared" : "bad uri" }}';
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame('team', Entry::find()->id($entry->id)->siteId($other)->one()->slug);
        } finally {
            Craft::$app->getDb()->createCommand()->update(Table::SITES, ['primary' => false], ['id' => $primary])->execute();
            Craft::$app->getDb()->createCommand()->update(Table::SITES, ['primary' => true], ['id' => $other])->execute();
            Craft::$app->getSites()->refreshSites();
            $this->entries->deleteSection($section);
            $this->entries->deleteEntryType($type);
            $this->entries->deleteEntryType($shared);
        }
    }

    public static function singleSlugProvider(): array
    {
        return [
            'new site' => [false],
            'shared slug' => [true],
        ];
    }

    /**
     * @dataProvider singleSlugProvider
     */
    public function testSingleUriUsesPendingSlug(bool $existing): void
    {
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $type = new EntryType([
            'name' => 'Team',
            'handle' => 'team',
            'slugTranslationMethod' => $existing ? 'none' : 'site',
            'titleFormat' => '{slug}',
            'titleTranslationMethod' => 'none',
        ]);
        self::assertTrue($this->entries->saveEntryType($type));
        $formats = [$siteA => 'team/slug'];
        if ($existing) {
            $formats[$siteB] = 'team/slug';
        }
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $type, $formats);
        try {
            $taken = $this->_makeSection('taken', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteA => 'about/team']);
            $section->name = 'About Us';
            $section->getSiteSettings()[$siteA]->uriFormat = 'about/{slug}';
            $section->setSiteSettings([...$section->getSiteSettings(), new Section_SiteSettings([
                'siteId' => $siteB,
                'hasUrls' => true,
                'uriFormat' => '{{ slug == "team" ? "about/team" : "bad uri" }}',
            ])]);
            self::assertFalse($section->validate());
            self::assertTrue($section->getSiteSettings()[$siteB]->hasErrors('uriFormat'));
            $section->getSiteSettings()[$siteB]->uriFormat = '{{ slug == "team--2" and title == slug ? "about/team" : "bad uri" }}';
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame('about/team', Entry::find()->sectionId($section->id)->siteId($siteB)->one()->uri);
        } finally {
            $this->entries->deleteSection($section);
            if (isset($taken)) {
                $this->entries->deleteSection($taken);
            }
            $this->entries->deleteEntryType($type);
        }
    }

    public function testSingleCollisionWithTitleBasedUri(): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $type = new EntryType(['name' => 'Team', 'handle' => 'team', 'titleFormat' => '{{ slug == "team" ? "team" : "bad uri" }}']);
        self::assertTrue($this->entries->saveEntryType($type));
        $section = $this->_makeSection('team', Section::TYPE_SINGLE, $type, [$siteId => 'original']);
        $taken = $this->_makeSection('taken', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteId => 'team/team']);
        try {
            $section->getSiteSettings()[$siteId]->uriFormat = '{title}/{slug}';
            $config = Craft::$app->getProjectConfig()->get();
            self::assertFalse($this->entries->saveSection($section));
            self::assertSame($config, Craft::$app->getProjectConfig()->get());
        } finally {
            $this->entries->deleteSection($section);
            $this->entries->deleteSection($taken);
            $this->entries->deleteEntryType($type);
        }
    }

    public static function invalidSectionDataProvider(): array
    {
        return [
            'missing entry type' => ['about/{type.handle}', [], 'entryTypes'],
            'invalid site' => ['about', [1000], 'siteSettings.*', 999999],
            'invalid URI' => ['about us', [1000], 'siteSettings.*'],
            'overlong rendered URI' => ['{{ "' . str_repeat('a', 256) . '" }}', [1000], 'siteSettings.*'],
            'space before a tag' => ['about us/{slug}', [1000], 'siteSettings.*'],
            'unmatched brace' => ['about us{', [1000], 'siteSettings.*'],
            'invalid expression' => ['{{ 1 + }}', [1000], 'siteSettings.*'],
            'rendered space' => ['{{ "about us" }}', [1000], 'siteSettings.*'],
            'rendered collision' => ['{{ "about/team" }}', [1000], 'siteSettings.*'],
            'taken URI' => ['/about//team/', [1000], 'siteSettings.*'],
            'archived entry' => ['/about//team/', [1000], 'siteSettings.*', null, true],
            'duplicate entry type' => ['about-us', [1000, 1000], 'entryTypes'],
        ];
    }

    /**
     * @dataProvider invalidSectionDataProvider
     */
    public function testInvalidSectionLeavesProjectConfigUnchanged(string $uri, array $entryTypes, string $attribute, ?int $invalidSiteId = null, bool $archived = false): void
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = new Section([
            'name' => 'About Us',
            'handle' => 'aboutUs',
            'type' => Section::TYPE_SINGLE,
        ]);
        $section->setEntryTypes($entryTypes);
        $section->setSiteSettings([new Section_SiteSettings([
            'siteId' => $invalidSiteId ?? $siteId,
            'hasUrls' => true,
            'uriFormat' => $uri,
        ])]);

        $team = $this->_makeSection('team', Section::TYPE_SINGLE, $this->entries->getEntryTypeById(1000), [$siteId => 'about/{{ "team" }}']);
        try {
            if ($archived) {
                $entry = Entry::find()->sectionId($team->id)->one();
                Craft::$app->getDb()->createCommand()->update(Table::ELEMENTS, ['archived' => true], ['id' => $entry->id])->execute();
            }
            $projectConfig = Craft::$app->getProjectConfig();
            $config = $projectConfig->get();
            self::assertFalse($this->entries->saveSection($section));
            self::assertTrue($section->hasErrors($attribute));
            self::assertSame($config, $projectConfig->get());
        } finally {
            $this->entries->deleteSection($team);
        }
    }

    /**
     * @throws \Throwable
     */
    public function testReassignEntries(): void
    {
        $count = $this->entries->reassignEntries($this->userA->id, $this->userB->id);
        self::assertSame(1, $count);

        /** @var Entry $reassignedEntry */
        $reassignedEntry = Entry::find()->id($this->entryA->id)->one();
        self::assertSame($this->userB->id, $reassignedEntry->getAuthorId());

        // The entry that already belonged to the new author should be untouched.
        /** @var Entry $untouchedEntry */
        $untouchedEntry = Entry::find()->id($this->entryB->id)->one();
        self::assertSame($this->userB->id, $untouchedEntry->getAuthorId());
    }

    /**
     * @throws \Throwable
     */
    public function testSaveAuthorsAvoidsDeletingMissingRows(): void
    {
        $entry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Authors Test',
            'authorId' => $this->userA->id,
        ]);

        $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($entry));
        $entryId = $entry->id;
        self::assertNotNull($entryId);

        self::assertSame(['INSERT'], $commands);
        self::assertSame([
            [$this->userA->id, 1],
        ], $this->_savedAuthors($entryId));

        $entry->authorId = $this->userB->id;
        $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($entry));

        self::assertSame(['DELETE', 'INSERT'], $commands);
        self::assertSame([
            [$this->userB->id, 1],
        ], $this->_savedAuthors($entryId));

        $section = $entry->getSection();
        self::assertNotNull($section);
        $oldMinAuthors = $section->minAuthors;
        $section->minAuthors = 0;
        $authorlessEntry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Without Authors Test',
            'authorIds' => [],
        ]);

        try {
            $commands = $this->_captureAuthorWriteCommands(fn () => $this->tester->saveElement($authorlessEntry));
        } finally {
            $section->minAuthors = $oldMinAuthors;
        }
        $authorlessEntryId = $authorlessEntry->id;
        self::assertNotNull($authorlessEntryId);

        self::assertSame([], $commands);
        self::assertSame([], $this->_savedAuthors($authorlessEntryId));
    }

    /**
     * @throws \Throwable
     */
    public function testRevisionsRecordOnlyChangedEntryAttributes(): void
    {
        $revisionAttributes = fn (Entry $entry): array => (new Query())
            ->select(['c.attribute'])
            ->from(['c' => Table::CHANGEDATTRIBUTES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[c.elementId]]')
            ->where(['e.canonicalId' => $entry->id])
            ->andWhere(['not', ['e.revisionId' => null]])
            ->column();

        $entry = new Entry([
            'sectionId' => 1004,
            'typeId' => 1004,
            'title' => 'Revision Changes Test',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($entry);

        // A new record’s columns, such as `id`, `sectionId` and `status`, are all dirty, but nobody changed them
        self::assertSame([], $revisionAttributes($entry));

        // Revisions are only created when the entry’s `dateUpdated` second has changed
        sleep(1);

        // Moving the post date into the future also changes the stored status, which isn’t an attribute
        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->postDate = (new \DateTime())->modify('+1 week');
        $this->tester->saveElement($entry);

        self::assertSame(['postDate'], $revisionAttributes($entry));
    }

    /**
     * @see https://github.com/craftcms/cms/issues/21634
     * @throws \Throwable
     */
    public function testMergingCanonicalChangesKeepsTheDraftId(): void
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->entryA, $this->userA->id);

        // Reverting to a revision saved by an older Craft version could record `id` as changed on the canonical entry
        Craft::$app->getDb()->createCommand()
            ->upsert(Table::CHANGEDATTRIBUTES, [
                'elementId' => $this->entryA->id,
                'siteId' => $this->entryA->siteId,
                'attribute' => 'id',
                'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
                'propagated' => false,
            ])
            ->execute();

        $draft = Entry::find()->draftId($draft->draftId)->status(null)->one();
        Craft::$app->getElements()->mergeCanonicalChanges($draft);

        self::assertNotSame($this->entryA->id, $draft->id);
        self::assertTrue(Entry::find()->id($this->entryA->id)->status(null)->exists());
    }

    /**
     * @throws \Throwable
     */
    public function testChangedAuthorsAreOnlyRecordedOnTheSaveThatChangesThem(): void
    {
        /** @var Entry $entry */
        $entry = Entry::find()->id($this->entryA->id)->one();
        $authorsChanged = fn () => (new Query())
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $entry->id, 'attribute' => 'authorIds'])
            ->exists();

        $entry->setAuthorIds([$this->userB->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());

        Craft::$app->getDb()->createCommand()
            ->delete(Table::CHANGEDATTRIBUTES, ['elementId' => $entry->id])
            ->execute();
        $this->tester->saveElement($entry);
        self::assertFalse($authorsChanged());

        $entry->setAuthorIds([$this->userA->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());
    }

    /**
     * @throws \Throwable
     */
    public function testMoveEntryOutOfStructureUpdatesChildUris(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $structureSection = $this->_makeSection('moveStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteId => "{parent.uri ?? 'pages'}/{slug}",
        ]);
        $channel = $this->_makeSection('moveChannel', Section::TYPE_CHANNEL, $entryType, [$siteId => null]);

        try {
            $parent = $this->_makeEntry($structureSection, $entryType, 'parent', $siteId);
            $child = $this->_makeEntry($structureSection, $entryType, 'child', $siteId, $parent->id);
            $this->_runQueue();

            self::assertSame('pages/parent/child', $this->_uri($child->id, $siteId));

            $this->entries->moveEntryToSection(Entry::find()->id($parent->id)->one(), $channel);
            $this->_runQueue();

            /** @var Entry $movedChild */
            $movedChild = Entry::find()->id($child->id)->one();
            self::assertSame(1, $movedChild->level);
            self::assertSame('pages/child', $this->_uri($child->id, $siteId));
        } finally {
            $this->entries->deleteSection($structureSection);
            $this->entries->deleteSection($channel);
        }
    }

    /**
     * @throws \Throwable
     */
    public function testMoveEntryOutOfStructureUpdatesChildUrisInEachSite(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $structureSection = $this->_makeSection('moveStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteA => '{slug}',
            $siteB => "{parent.uri ?? 'pages'}/{slug}",
        ], PropagationMethod::Custom);
        $channel = $this->_makeSection('moveChannel', Section::TYPE_CHANNEL, $entryType, [$siteA => null, $siteB => null]);

        try {
            $parent = $this->_makeEntry($structureSection, $entryType, 'parent', $siteA, null, [$siteA, $siteB]);
            $child = $this->_makeEntry($structureSection, $entryType, 'child', $siteA, $parent->id, [$siteA, $siteB]);
            $grandchild = $this->_makeEntry($structureSection, $entryType, 'grandchild', $siteA, $child->id, [$siteA, $siteB]);
            $siteBChild = $this->_makeEntry($structureSection, $entryType, 'site-b-child', $siteB, $parent->id);
            $this->_runQueue();

            self::assertSame('pages/parent/child/grandchild', $this->_uri($grandchild->id, $siteB));
            self::assertSame('pages/parent/site-b-child', $this->_uri($siteBChild->id, $siteB));

            $this->entries->moveEntryToSection(Entry::find()->id($parent->id)->siteId($siteA)->one(), $channel);
            $this->_runQueue();

            // The child's URI doesn't change in site A, but its descendants' URIs still change in site B
            self::assertSame('child', $this->_uri($child->id, $siteA));
            self::assertSame('pages/child', $this->_uri($child->id, $siteB));
            self::assertSame('pages/child/grandchild', $this->_uri($grandchild->id, $siteB));
            // Children that don't exist in the moved entry's site are updated too
            self::assertSame('pages/site-b-child', $this->_uri($siteBChild->id, $siteB));
        } finally {
            $this->entries->deleteSection($structureSection);
            $this->entries->deleteSection($channel);
        }
    }

    public function testSplittingStructureEntriesAcrossSitesKeepsParentUris(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteA = Craft::$app->getSites()->getPrimarySite()->id;
        $siteB = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;
        $section = $this->_makeSection('splitStructure', Section::TYPE_STRUCTURE, $entryType, [
            $siteA => '{parent.uri}/{slug}',
            $siteB => '{parent.uri}/{slug}',
        ]);

        try {
            $this->_makeEntry($section, $entryType, 'first', $siteA);
            $parent = $this->_makeEntry($section, $entryType, 'parent', $siteA);
            $child = $this->_makeEntry($section, $entryType, 'child', $siteA, $parent->id);
            $this->_runQueue();
            self::assertSame('parent/child', $this->_uri($child->id, $siteA));

            $section = $this->entries->getSectionById($section->id);
            $section->propagationMethod = PropagationMethod::None;
            self::assertTrue($this->entries->saveSection($section));
            self::assertSame($section->structureId, $this->entries->getSectionById($section->id)->structureId);
            $this->_runQueue();

            $copy = Entry::find()->sectionId($section->id)->siteId($siteB)->slug('child')->one();
            self::assertNotSame($child->id, $copy->id);
            self::assertSame('parent/child', $this->_uri($child->id, $siteA));
            self::assertSame('parent/child', $copy->uri);
        } finally {
            $this->entries->deleteSection($section);
        }
    }

    public static function restoreNestingDataProvider(): array
    {
        return [
            'enabled parent' => [true],
            'disabled parent' => [false],
        ];
    }

    /**
     * @dataProvider restoreNestingDataProvider
     * @throws \Throwable
     */
    public function testRestoringADeletedStructureSectionKeepsItsNesting(bool $parentEnabled): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $section = $this->_makeSection('restoreStructure', Section::TYPE_STRUCTURE, $entryType, [$siteId => '{slug}']);

        try {
            $about = $this->_makeEntry($section, $entryType, 'about', $siteId);
            $contact = $this->_makeEntry($section, $entryType, 'contact', $siteId);
            $pricing = $this->_makeEntry($section, $entryType, 'pricing', $siteId, $about->id);
            if (!$parentEnabled) {
                Db::update(Table::ELEMENTS, ['enabled' => false], ['id' => $about->id]);
            }
            $projectConfig = Craft::$app->getProjectConfig();
            $config = $projectConfig->get("sections.$section->uid");

            $this->entries->deleteSection($section);
            $projectConfig->set("sections.$section->uid", $config);

            $restored = Entry::find()->sectionId($section->id)->status(null)->all();
            self::assertSame(
                [[$about->id, 1], [$pricing->id, 2], [$contact->id, 1]],
                array_map(fn (Entry $entry): array => [$entry->id, $entry->level], $restored),
            );
        } finally {
            $this->entries->deleteSectionById($section->id);
        }
    }

    private function _runQueue(): void
    {
        /** @var Queue $queue */
        $queue = Craft::$app->getQueue();
        $queue->run();
    }

    private function _uri(int $elementId, int $siteId): string|false|null
    {
        return (new Query())
            ->select('uri')
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementId, 'siteId' => $siteId])
            ->scalar();
    }

    /**
     * @param array<int,string|null> $uriFormats URI formats indexed by site ID, or `null` for sites without URLs
     */
    private function _makeSection(
        string $handle,
        string $type,
        EntryType $entryType,
        array $uriFormats,
        PropagationMethod $propagationMethod = PropagationMethod::All,
    ): Section {
        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => $type,
            'propagationMethod' => $propagationMethod,
        ]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings(array_map(fn (int $siteId): Section_SiteSettings => new Section_SiteSettings([
            'siteId' => $siteId,
            'hasUrls' => $uriFormats[$siteId] !== null,
            'uriFormat' => $uriFormats[$siteId],
        ]), array_keys($uriFormats)));

        if (!$this->entries->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    /**
     * @param int[] $siteIds The sites the entry should exist in, besides `$siteId`
     */
    private function _makeEntry(
        Section $section,
        EntryType $entryType,
        string $slug,
        int $siteId,
        ?int $parentId = null,
        array $siteIds = [],
    ): Entry {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'siteId' => $siteId,
            'title' => $slug,
            'slug' => $slug,
        ]);

        if ($siteIds !== []) {
            $entry->setEnabledForSite(array_fill_keys($siteIds, true));
        }

        if ($parentId) {
            $entry->setParentId($parentId);
        }

        $this->tester->saveElement($entry);

        return $entry;
    }

    /**
     * @param callable(): mixed $callback
     * @return string[]
     */
    private function _captureAuthorWriteCommands(callable $callback): array
    {
        $db = Craft::$app->getDb();
        $oldCommandClass = $db->commandClass;
        $db->commandClass = RecordingCommand::class;
        RecordingCommand::startRecording();

        try {
            $callback();
        } finally {
            $db->commandClass = $oldCommandClass;
        }

        $commands = [];

        foreach (RecordingCommand::stopRecording() as $sql) {
            $sql = ltrim($sql);
            if (
                str_contains($sql, 'entries_authors') &&
                preg_match('/^(DELETE|INSERT)\b/i', $sql, $matches)
            ) {
                $commands[] = strtoupper($matches[1]);
            }
        }

        return $commands;
    }

    /**
     * @return int[][]
     */
    private function _savedAuthors(int $entryId): array
    {
        $rows = (new Query())
            ->select(['authorId', 'sortOrder'])
            ->from(Table::ENTRIES_AUTHORS)
            ->where(['entryId' => $entryId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->all();

        return array_map(
            fn (array $row): array => [(int)$row['authorId'], (int)$row['sortOrder']],
            $rows,
        );
    }

    protected function _before(): void
    {
        parent::_before();

        $this->entries = Craft::$app->getEntries();

        $this->userA = User::find()->username('user2')->one();
        $this->userB = User::find()->username('user3')->one();

        $this->entryA = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test A',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($this->entryA);

        $this->entryB = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test B',
            'authorId' => $this->userB->id,
        ]);
        $this->tester->saveElement($this->entryB);
    }

    protected function _after(): void
    {
        $this->tester->deleteElement($this->entryA);
        $this->tester->deleteElement($this->entryB);

        parent::_after();
    }
}
