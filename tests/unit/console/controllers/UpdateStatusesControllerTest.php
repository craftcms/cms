<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Craft;
use craft\console\controllers\UpdateStatusesController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\MultiElementActionEvent;
use craft\helpers\Db;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use DateTime;
use yii\base\Event;

class UpdateStatusesControllerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testEntriesWithoutPostDateArePending(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $staticStatuses = $generalConfig->staticStatuses;
        $generalConfig->staticStatuses = true;

        $storedLive = Entry::find()->title('Theories of life')->one();
        $pastExpiry = Entry::find()->title('With URL 1')->one();

        Db::update(Table::ENTRIES, [
            'postDate' => null,
            'expiryDate' => null,
            'status' => Entry::STATUS_LIVE,
        ], ['id' => $storedLive->id]);
        Db::update(Table::ENTRIES, [
            'postDate' => null,
            'expiryDate' => Db::prepareDateForDb(new DateTime('-1 hour')),
            'status' => Entry::STATUS_PENDING,
        ], ['id' => $pastExpiry->id]);

        $resavedIds = [];
        $listener = function (MultiElementActionEvent $event) use (&$resavedIds): void {
            $resavedIds[] = $event->element->id;
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $listener);

        try {
            $controller = new UpdateStatusesController('update-statuses', Craft::$app, ['interactive' => false]);
            ob_start();
            try {
                $controller->actionIndex();
            } finally {
                ob_end_clean();
            }
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_RESAVE_ELEMENT, $listener);
            $generalConfig->staticStatuses = $staticStatuses;
        }

        $status = fn (int $id) => (new Query())->select('status')->from(Table::ENTRIES)->where(['id' => $id])->scalar();

        self::assertSame(Entry::STATUS_PENDING, $status($storedLive->id));
        self::assertSame(Entry::STATUS_PENDING, $status($pastExpiry->id));
        self::assertContains($storedLive->id, $resavedIds);
        self::assertNotContains($pastExpiry->id, $resavedIds);
    }
}
