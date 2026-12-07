<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Craft;
use craft\console\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\User;
use craft\events\DeleteElementEvent;
use craft\events\ElementEvent;
use craft\services\Elements;
use craft\test\TestCase;
use yii\base\Event;
use yii\console\ExitCode;

class ElementsControllerTest extends TestCase
{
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
        $beforeListener = function(DeleteElementEvent $event) use (&$hardDeleting): void {
            if ($event->hardDelete) {
                $hardDeleting[] = $event->element->id;
            }
        };
        $afterListener = function(ElementEvent $event) use (&$deleted): void {
            $deleted[] = $event->element->id;
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $beforeListener);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $afterListener);

        try {
            $controller = new ElementsController('elements', Craft::$app, ['interactive' => false]);
            ob_start();
            try {
                $exitCode = $controller->actionDeleteAllOfType(User::class);
            } finally {
                ob_end_clean();
            }
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, $beforeListener);
            Event::off(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $afterListener);
        }

        $exists = fn(int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertFalse($exists($user->id));
        self::assertFalse($exists($address->id));
        self::assertContains($user->id, $hardDeleting);
        self::assertContains($user->id, $deleted);
        self::assertContains($address->id, $deleted);
    }
}
