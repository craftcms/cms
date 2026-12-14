<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Codeception\Stub;
use Craft;
use craft\console\controllers\SectionsController;
use craft\elements\GlobalSet;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\Section;
use craft\models\TagGroup;
use craft\test\TestCase;
use yii\console\ExitCode;

/**
 * Tests for the `sections/create` command.
 */
class SectionsControllerTest extends TestCase
{
    private const HANDLE = 'sectionsTest';

    protected function _after(): void
    {
        $entriesService = Craft::$app->getEntries();
        $section = $entriesService->getSectionByHandle(self::HANDLE);
        if ($section) {
            $entryTypes = $section->getEntryTypes();
            $entriesService->deleteSection($section);
            foreach ($entryTypes as $entryType) {
                $entriesService->deleteEntryType($entryType);
            }
        }

        $categoryGroup = Craft::$app->getCategories()->getGroupByHandle(self::HANDLE);
        if ($categoryGroup) {
            Craft::$app->getCategories()->deleteGroup($categoryGroup);
        }

        $tagGroup = Craft::$app->getTags()->getTagGroupByHandle(self::HANDLE);
        if ($tagGroup) {
            Craft::$app->getTags()->deleteTagGroup($tagGroup);
        }

        $globalSet = Craft::$app->getGlobals()->getSetByHandle(self::HANDLE);
        if ($globalSet) {
            Craft::$app->getGlobals()->deleteSet($globalSet);
        }

        parent::_after();
    }

    public function testCreateNonInteractive(): void
    {
        self::assertSame(ExitCode::OK, $this->runCreate([
            'name' => 'Sections Tests',
            'handle' => self::HANDLE,
        ]));

        $section = $this->assertSectionHasNewEntryType(Section::TYPE_CHANNEL);
        self::assertSame('Sections Test', $section->getEntryTypes()[0]->name);
    }

    public function testCreateFromCategoryGroupNonInteractive(): void
    {
        $group = new CategoryGroup([
            'name' => 'Sections Test',
            'handle' => self::HANDLE,
        ]);
        $group->setSiteSettings(array_map(
            fn(int $siteId): CategoryGroup_SiteSettings => new CategoryGroup_SiteSettings(['siteId' => $siteId, 'hasUrls' => false]),
            Craft::$app->getSites()->getAllSiteIds(),
        ));
        self::assertTrue(Craft::$app->getCategories()->saveGroup($group));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromCategoryGroup' => self::HANDLE,
        ]));

        $this->assertSectionHasNewEntryType(Section::TYPE_STRUCTURE);
    }

    public function testCreateFromTagGroupNonInteractive(): void
    {
        $group = new TagGroup([
            'name' => 'Sections Test',
            'handle' => self::HANDLE,
        ]);
        self::assertTrue(Craft::$app->getTags()->saveTagGroup($group));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromTagGroup' => self::HANDLE,
        ]));

        $this->assertSectionHasNewEntryType(Section::TYPE_CHANNEL);
    }

    public function testCreateFromGlobalSetNonInteractive(): void
    {
        $globalSet = new GlobalSet([
            'name' => 'Sections Test',
            'handle' => self::HANDLE,
        ]);
        self::assertTrue(Craft::$app->getGlobals()->saveSet($globalSet));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromGlobalSet' => self::HANDLE,
        ]));

        $section = $this->assertSectionHasNewEntryType(Section::TYPE_SINGLE);
        self::assertFalse($section->getEntryTypes()[0]->showStatusField);
    }

    private function runCreate(array $params): int
    {
        // Only silence output, so prompts fall back to their non-interactive defaults
        $controller = Stub::construct(SectionsController::class, ['sections', Craft::$app], [
            'stdout' => fn() => 0,
            'stderr' => fn() => 0,
        ]);
        $controller->interactive = false;
        return $controller->run('create', $params);
    }

    private function assertSectionHasNewEntryType(string $type): Section
    {
        $section = Craft::$app->getEntries()->getSectionByHandle(self::HANDLE);
        self::assertNotNull($section);
        self::assertSame($type, $section->type);

        $entryTypes = $section->getEntryTypes();
        self::assertCount(1, $entryTypes);
        self::assertNotNull($entryTypes[0]->id);
        self::assertSame(self::HANDLE, $entryTypes[0]->handle);

        return $section;
    }
}
