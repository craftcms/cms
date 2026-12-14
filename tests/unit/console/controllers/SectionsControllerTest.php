<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Codeception\Stub;
use Craft;
use craft\base\ElementInterface;
use craft\console\controllers\SectionsController;
use craft\elements\Category;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\FieldLayout;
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

    private PlainText $field;

    protected function _before(): void
    {
        parent::_before();

        $this->field = new PlainText([
            'name' => 'Sections Test Field',
            'handle' => 'sectionsTestField',
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($this->field));
    }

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

        Craft::$app->getFields()->deleteField($this->field);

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
        $group->setFieldLayout($this->sourceFieldLayout(Category::class));
        self::assertTrue(Craft::$app->getCategories()->saveGroup($group));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromCategoryGroup' => self::HANDLE,
        ]));

        $this->assertSectionHasNewEntryType(Section::TYPE_STRUCTURE, true);
    }

    public function testCreateFromTagGroupNonInteractive(): void
    {
        $group = new TagGroup([
            'name' => 'Sections Test',
            'handle' => self::HANDLE,
        ]);
        $group->setFieldLayout($this->sourceFieldLayout(Tag::class));
        self::assertTrue(Craft::$app->getTags()->saveTagGroup($group));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromTagGroup' => self::HANDLE,
        ]));

        $this->assertSectionHasNewEntryType(Section::TYPE_CHANNEL, true);
    }

    public function testCreateFromGlobalSetNonInteractive(): void
    {
        $globalSet = new GlobalSet([
            'name' => 'Sections Test',
            'handle' => self::HANDLE,
        ]);
        $globalSet->setFieldLayout($this->sourceFieldLayout(GlobalSet::class));
        self::assertTrue(Craft::$app->getGlobals()->saveSet($globalSet));

        self::assertSame(ExitCode::OK, $this->runCreate([
            'fromGlobalSet' => self::HANDLE,
        ]));

        $section = $this->assertSectionHasNewEntryType(Section::TYPE_SINGLE, true);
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

    /**
     * @param class-string<ElementInterface> $elementType
     */
    private function sourceFieldLayout(string $elementType): FieldLayout
    {
        return new FieldLayout([
            'type' => $elementType,
            'tabs' => [['name' => 'Content', 'elements' => [new CustomField($this->field)]]],
        ]);
    }

    private function assertSectionHasNewEntryType(string $type, bool $hasSourceField = false): Section
    {
        $section = Craft::$app->getEntries()->getSectionByHandle(self::HANDLE);
        self::assertNotNull($section);
        self::assertSame($type, $section->type);

        $entryTypes = $section->getEntryTypes();
        self::assertCount(1, $entryTypes);
        self::assertNotNull($entryTypes[0]->id);
        self::assertSame(self::HANDLE, $entryTypes[0]->handle);

        $fieldLayout = $entryTypes[0]->getFieldLayout();
        if ($hasSourceField) {
            self::assertSame($this->field->id, $fieldLayout->getFieldByHandle($this->field->handle)?->id);
        } else {
            self::assertEmpty($fieldLayout->getCustomFields());
        }

        return $section;
    }
}
