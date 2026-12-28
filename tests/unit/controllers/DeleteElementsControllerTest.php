<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\DeleteElementsController;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;

/**
 * Unit tests for DeleteElementsController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.10.0
 */
class DeleteElementsControllerTest extends TestCase
{
    private EntryType $entryType;
    private Section $section;
    private ?string $originalRequestMethod = null;

    public function testRestoringElementsDeletedWithDescendantsKeepsTheStructure(): void
    {
        $elementsService = Craft::$app->getElements();
        $entries = [];
        $parentId = null;

        foreach (['parent', 'child', 'grandchild'] as $slug) {
            $entry = new Entry([
                'sectionId' => $this->section->id,
                'typeId' => $this->entryType->id,
                'title' => $slug,
                'slug' => $slug,
            ]);
            $entry->setParentId($parentId);
            self::assertTrue($elementsService->saveElement($entry), implode(', ', $entry->getFirstErrors()));
            $entries[$slug] = $entry;
            $parentId = $entry->id;
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'elementType' => Entry::class,
            'elementIds' => [$entries['parent']->id],
            'withDescendants' => true,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new DeleteElementsController('delete-elements', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('delete')));
        $response = $controller->actionDelete();
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        foreach ($entries as $entry) {
            $trashed = Entry::find()->id($entry->id)->status(null)->trashed()->one();
            self::assertNotNull($trashed);
            self::assertTrue($elementsService->restoreElement($trashed));
        }

        $levels = [];
        foreach ($entries as $slug => $entry) {
            $levels[$slug] = Entry::find()->id($entry->id)->status(null)->one()->level;
        }

        self::assertSame([
            'parent' => 1,
            'child' => 2,
            'grandchild' => 3,
        ], $levels);
    }

    protected function _before(): void
    {
        parent::_before();

        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $this->entryType = new EntryType([
            'name' => 'Test Delete Descendants',
            'handle' => 'testDeleteDescendants',
        ]);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->section = new Section([
            'name' => 'Test Delete Descendants',
            'handle' => 'testDeleteDescendants',
            'type' => Section::TYPE_STRUCTURE,
        ]);
        $this->section->setEntryTypes([$this->entryType]);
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
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }
}
