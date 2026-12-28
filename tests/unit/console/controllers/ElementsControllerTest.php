<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\console\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\DeleteElementEvent;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\helpers\Db;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use yii\base\Event;
use yii\console\ExitCode;

class ElementsControllerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testDeleteAllOfTypeDeletesElementsWithTheirNestedElements(): void
    {
        $elementsService = Craft::$app->getElements();

        $user = new User([
            'username' => 'delete-all-of-type',
            'email' => 'delete-all-of-type@example.com',
        ]);
        self::assertTrue($elementsService->saveElement($user, false));

        $address = new Address([
            'ownerId' => $user->id,
            'title' => 'Home',
            'countryCode' => 'US',
        ]);
        self::assertTrue($elementsService->saveElement($address, false));

        $hardDeleting = [];
        $deleted = [];
        $beforeListener = function (DeleteElementEvent $event) use (&$hardDeleting): void {
            if ($event->hardDelete) {
                $hardDeleting[] = $event->element->id;
            }
        };
        $afterListener = function (ElementEvent $event) use (&$deleted): void {
            $deleted[] = $event->element->id;
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $beforeListener);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $afterListener);

        try {
            $exitCode = $this->deleteAllOfType(User::class);
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $beforeListener);
            Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $afterListener);
        }

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertFalse($exists($user->id));
        self::assertFalse($exists($address->id));
        self::assertContains($user->id, $hardDeleting);
        self::assertContains($user->id, $deleted);
        self::assertContains($address->id, $deleted);
    }

    public function testDeleteAllOfTypeDeletesArchivedAndPartialElements(): void
    {
        $elementsService = Craft::$app->getElements();

        $archivedUser = new User([
            'username' => 'archived-user',
            'email' => 'archived-user@example.com',
        ]);
        self::assertTrue($elementsService->saveElement($archivedUser, false));
        Db::update(Table::ELEMENTS, ['archived' => true], ['id' => $archivedUser->id]);

        Db::insert(Table::ELEMENTS, [
            'type' => User::class,
            'enabled' => true,
            'archived' => false,
        ]);
        $partialId = (int)Craft::$app->getDb()->getLastInsertID(Table::ELEMENTS);

        $deleted = [];
        $listener = function (ElementEvent $event) use (&$deleted): void {
            $deleted[] = $event->element->id;
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $listener);

        try {
            $exitCode = $this->deleteAllOfType(User::class);
        } finally {
            Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $listener);
        }

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertFalse($exists($archivedUser->id));
        self::assertContains($archivedUser->id, $deleted);
        self::assertFalse($exists($partialId));
    }

    public function testDeleteAllOfTypeContinuesPastCanceledDeletions(): void
    {
        $elementsService = Craft::$app->getElements();

        $keptUser = new User([
            'username' => 'kept-user',
            'email' => 'kept-user@example.com',
        ]);
        self::assertTrue($elementsService->saveElement($keptUser, false));

        $deletedUser = new User([
            'username' => 'deleted-user',
            'email' => 'deleted-user@example.com',
        ]);
        self::assertTrue($elementsService->saveElement($deletedUser, false));

        $listener = function (ModelEvent $event) use ($keptUser): void {
            if ($event->sender->id === $keptUser->id) {
                $event->isValid = false;
            }
        };
        Event::on(User::class, User::EVENT_BEFORE_DELETE, $listener);

        try {
            $exitCode = $this->deleteAllOfType(User::class);
        } finally {
            Event::off(User::class, User::EVENT_BEFORE_DELETE, $listener);
        }

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $exitCode);
        self::assertTrue($exists($keptUser->id));
        self::assertFalse($exists($deletedUser->id));
    }

    public function testDeleteAllOfTypeDeletesDraftsBeforeTheirCanonicalElements(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        $draft = Craft::$app->getDrafts()->createDraft($entry, 1, 'Draft');

        $deleted = [];
        $listener = function (ElementEvent $event) use (&$deleted): void {
            $deleted[] = $event->element->id;
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $listener);

        try {
            $exitCode = $this->deleteAllOfType(Entry::class);
        } finally {
            Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $listener);
        }

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertFalse($exists($entry->id));
        self::assertContains($draft->id, $deleted);
        self::assertContains($entry->id, $deleted);
    }

    public function testDeleteAllOfTypeKeepsCanonicalElementsWhoseDraftsCouldNotBeDeleted(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        $draft = Craft::$app->getDrafts()->createDraft($entry, 1, 'Draft');

        $listener = function (ModelEvent $event) use ($draft): void {
            if ($event->sender->id === $draft->id) {
                $event->isValid = false;
            }
        };
        Event::on(Entry::class, Entry::EVENT_BEFORE_DELETE, $listener);

        try {
            $exitCode = $this->deleteAllOfType(Entry::class);
        } finally {
            Event::off(Entry::class, Entry::EVENT_BEFORE_DELETE, $listener);
        }

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $exitCode);
        self::assertTrue($exists($draft->id));
        self::assertTrue($exists($entry->id));
    }

    /**
     * @param class-string<ElementInterface> $type
     */
    private function deleteAllOfType(string $type): int
    {
        $controller = new ElementsController('elements', Craft::$app, ['interactive' => false]);
        ob_start();
        try {
            return $controller->actionDeleteAllOfType($type);
        } finally {
            ob_end_clean();
        }
    }
}
