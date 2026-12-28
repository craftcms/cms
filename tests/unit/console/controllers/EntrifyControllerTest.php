<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Craft;
use craft\base\Event;
use craft\console\controllers\EntrifyController;
use craft\console\controllers\SectionsController;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\Tag;
use craft\events\EntrifyCategoriesEvent;
use craft\events\EntrifyTagsEvent;
use craft\fields\Categories;
use craft\fields\Entries;
use craft\fields\Tags;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\TagGroup;
use craft\services\ProjectConfig;
use craft\test\console\ConsoleTest;
use craft\test\TestSetup;
use yii\console\ExitCode;

/**
 * Tests for the `entrify/categories` and `entrify/tags` commands.
 *
 * @see https://github.com/craftcms/cms/issues/20875
 */
class EntrifyControllerTest extends ConsoleTest
{
    private const SOURCES_PATH = ProjectConfig::PATH_ELEMENT_SOURCES . '.' . Entry::class;

    private EntryType $entryType;

    protected function _before(): void
    {
        parent::_before();

        // Element sources are memoized statically, so forget the ones from earlier tests
        Craft::$app->getElementSources()->refreshSources();

        $this->entryType = new EntryType([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
        ]);
        self::assertTrue(Craft::$app->getEntries()->saveEntryType($this->entryType));

        // `sections/create` only adds an entry type to the new section when it's run interactively,
        // so give it one up front
        Craft::$app->controllerMap['sections'] = [
            'class' => SectionsController::class,
            'entryTypes' => $this->entryType->handle,
        ];

        Craft::$app->getProjectConfig()->set(self::SOURCES_PATH, [
            ['type' => 'native', 'key' => '*'],
            ['type' => 'custom', 'key' => 'custom:restricted', 'label' => 'Restricted', 'userGroups' => ['group-uid']],
            ['type' => 'custom', 'key' => 'custom:hidden', 'label' => 'Hidden', 'userGroups' => false],
            ['type' => 'custom', 'key' => 'custom:open', 'label' => 'Open'],
        ]);
    }

    protected function _after(): void
    {
        $entriesService = Craft::$app->getEntries();
        $section = $entriesService->getSectionByHandle('entrifyTest');
        if ($section) {
            $entriesService->deleteSection($section);
        }
        $entriesService->deleteEntryType($this->entryType);
        Craft::$app->getProjectConfig()->remove(self::SOURCES_PATH);

        parent::_after();
    }

    public function testCategoriesKeepsRestrictedEntrySources(): void
    {
        $group = new CategoryGroup([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
        ]);
        $group->setSiteSettings(array_map(
            fn (int $siteId): CategoryGroup_SiteSettings => new CategoryGroup_SiteSettings(['siteId' => $siteId, 'hasUrls' => false]),
            Craft::$app->getSites()->getAllSiteIds(),
        ));
        self::assertTrue(Craft::$app->getCategories()->saveGroup($group));
        $category = new Category(['groupId' => $group->id, 'title' => 'Category']);
        self::assertTrue(Craft::$app->getElements()->saveElement($category));

        $this->consoleCommand('entrify/categories', [
            $group->handle,
            'author' => TestSetup::USERNAME,
            'interactive' => false,
        ], true)
            ->confirm('Delete the “Entrify Test” category group?', true, true)
            ->exitCode(ExitCode::OK)
            ->run();

        $this->assertEntrySources('Categories', $category->id);
    }

    public function testTagsKeepsRestrictedEntrySources(): void
    {
        $group = new TagGroup([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
        ]);
        self::assertTrue(Craft::$app->getTags()->saveTagGroup($group));
        $tag = new Tag(['groupId' => $group->id, 'title' => 'Tag']);
        self::assertTrue(Craft::$app->getElements()->saveElement($tag));

        $this->consoleCommand('entrify/tags', [
            $group->handle,
            'author' => TestSetup::USERNAME,
            'interactive' => false,
        ], true)
            ->confirm('Delete the “Entrify Test” tag group?', true, true)
            ->exitCode(ExitCode::OK)
            ->run();

        $this->assertEntrySources('Tags', $tag->id);
    }

    public function testTagsEventWithConvertedField(): void
    {
        $group = new TagGroup([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
        ]);
        self::assertTrue(Craft::$app->getTags()->saveTagGroup($group));
        $field = new Tags([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
            'source' => "taggroup:$group->uid",
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($field));
        $path = sprintf('%s.%s', ProjectConfig::PATH_FIELDS, $field->uid);
        $config = Craft::$app->getProjectConfig()->get($path);

        $events = [];
        $handler = function (EntrifyTagsEvent $event) use (&$events): void {
            $events[] = $event;
        };
        Event::on(EntrifyController::class, EntrifyController::EVENT_ENTRIFY_TAGS, $handler);

        try {
            $this->consoleCommand('entrify/tags', [
                $group->handle,
                'author' => TestSetup::USERNAME,
                'interactive' => false,
            ], true)
                ->confirm('Delete the “Entrify Test” tag group?', true, true)
                ->confirm('Convert it to an Entries field?', true, true)
                ->exitCode(ExitCode::OK)
                ->run();
            self::assertSame(Entries::class, Craft::$app->getProjectConfig()->get("$path.type"));
        } finally {
            Event::off(EntrifyController::class, EntrifyController::EVENT_ENTRIFY_TAGS, $handler);
            Craft::$app->getFields()->deleteFieldById($field->id);
        }

        $section = Craft::$app->getEntries()->getSectionByHandle('entrifyTest');
        self::assertCount(1, $events);
        self::assertSame($group->id, $events[0]->tagGroup->id);
        self::assertSame($section->id, $events[0]->section->id);
        self::assertSame($this->entryType->id, $events[0]->entryType->id);
        // The event has the field's config from before it was converted
        self::assertSame([[$path, $config]], $events[0]->fields);
    }

    public function testCategoriesEventWithReadOnlyProjectConfig(): void
    {
        $group = new CategoryGroup([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
        ]);
        $group->setSiteSettings(array_map(
            fn (int $siteId): CategoryGroup_SiteSettings => new CategoryGroup_SiteSettings(['siteId' => $siteId, 'hasUrls' => false]),
            Craft::$app->getSites()->getAllSiteIds(),
        ));
        self::assertTrue(Craft::$app->getCategories()->saveGroup($group));
        $category = new Category(['groupId' => $group->id, 'title' => 'Category']);
        self::assertTrue(Craft::$app->getElements()->saveElement($category));
        $field = new Categories([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
            'source' => "group:$group->uid",
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        // Other environments get the section from project config, then run the command with `allowAdminChanges` disabled
        $section = new Section([
            'name' => 'Entrify Test',
            'handle' => 'entrifyTest',
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => array_map(
                fn (int $siteId): Section_SiteSettings => new Section_SiteSettings(['siteId' => $siteId, 'hasUrls' => false]),
                Craft::$app->getSites()->getAllSiteIds(),
            ),
        ]);
        $section->setEntryTypes([$this->entryType]);
        self::assertTrue(Craft::$app->getEntries()->saveSection($section));

        $events = [];
        $handler = function (EntrifyCategoriesEvent $event) use (&$events): void {
            $events[] = $event;
        };
        Event::on(EntrifyController::class, EntrifyController::EVENT_ENTRIFY_CATEGORIES, $handler);
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->readOnly = true;

        try {
            $this->consoleCommand('entrify/categories', [
                $group->handle,
                'section' => $section->handle,
                'author' => TestSetup::USERNAME,
                'interactive' => false,
            ], true)
                ->confirm("The categories’ structure data will be lost because “Entrify Test” is a Channel section. Are you sure you want to continue?\n", true)
                ->exitCode(ExitCode::OK)
                ->run();
        } finally {
            $projectConfig->readOnly = false;
            Event::off(EntrifyController::class, EntrifyController::EVENT_ENTRIFY_CATEGORIES, $handler);
            Craft::$app->getFields()->deleteField($field);
        }

        self::assertCount(1, $events);
        self::assertSame($group->id, $events[0]->categoryGroup->id);
        self::assertSame($section->id, $events[0]->section->id);
        self::assertSame($this->entryType->id, $events[0]->entryType->id);
        // The Categories field can't be converted while project config is read-only
        self::assertSame([], $events[0]->fields);
    }

    private function assertEntrySources(string $page, int $elementId): void
    {
        // The command created the section and converted the element
        $section = Craft::$app->getEntries()->getSectionByHandle('entrifyTest');
        self::assertNotNull($section);
        self::assertNotNull(Entry::find()->id($elementId)->sectionId($section->id)->status(null)->one());

        $sources = array_column(Craft::$app->getProjectConfig()->get(self::SOURCES_PATH), null, 'key');
        self::assertSame(['group-uid'], $sources['custom:restricted']['userGroups'] ?? null);
        self::assertFalse($sources['custom:hidden']['userGroups'] ?? null);
        self::assertArrayHasKey('custom:open', $sources);
        self::assertSame('Entries', $sources['custom:restricted']['page']);
        self::assertSame($page, $sources["section:$section->uid"]['page'] ?? null);
    }
}
