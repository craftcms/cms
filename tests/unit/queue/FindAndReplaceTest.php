<?php

namespace crafttests\unit\queue;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\IndexKeywordsEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\App;
use craft\mutex\Mutex;
use craft\queue\jobs\FindAndReplace;
use craft\queue\Queue as DatabaseQueue;
use craft\services\Search;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use PDO;
use RuntimeException;
use yii\queue\sync\Queue;

class FindAndReplaceTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testRefreshesCachedEntriesAndSearchResults(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        Craft::$app->getSearch()->indexElementAttributes($entry);
        $cachedTitle = fn () => Entry::find()->id($entry->id)->cache()->one()->title;
        $matches = fn (string $title): bool => Entry::find()->id($entry->id)->search("title::\"$title\"")->exists();
        self::assertSame('Theories of life', $cachedTitle());
        self::assertTrue($matches('Theories of life'));

        $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
        $job->execute(new Queue());

        self::assertFalse($matches('Theories of life'));
        self::assertTrue($matches('Origins of life'));
        self::assertSame('Origins of life', $cachedTitle());
    }

    public function testRefreshesTrashedEntries(): void
    {
        $entry = Entry::find()->trashed()->title('Deleted today')->one();
        $cachedTitle = fn () => Entry::find()->trashed()->id($entry->id)->cache()->one()->title;
        self::assertSame('Deleted today', $cachedTitle());

        $job = new FindAndReplace(['find' => 'Deleted today', 'replace' => 'Removed today']);
        $job->execute(new Queue());

        self::assertSame('Removed today', $cachedTitle());
        self::assertTrue(Entry::find()->trashed()->id($entry->id)->search('title::"Removed today"')->exists());
    }

    public function testYieldsBetweenReplacementsWhenIndexingUsesUpTheBatchTime(): void
    {
        $queue = new Queue();
        $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
        $search = Craft::$app->getSearch();
        $listener = static function () use ($job): void {
            $job->ttr = 0;
        };
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        try {
            $job->execute($queue);
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        }

        self::assertTrue(Entry::find()->search('title::"Origins of life"')->exists());
        self::assertTrue(Entry::find()->title('Theories of life multi-author')->exists());

        $queue->run();
        self::assertTrue(Entry::find()->title('Origins of life multi-author')->exists());
    }

    public function testReleasingTheJobDuringIndexingRollsBackTheBatch(): void
    {
        $db = Craft::$app->getDb();
        $mutex = Craft::$app->getMutex();
        $other = clone $db;
        // The reservation needs to be visible outside Codeception's transaction.
        $db->getTransaction()->rollBack();
        $other->pdo = new PDO($db->dsn, $db->username, $db->password);
        $config = App::dbMutexConfig();
        Craft::$app->set('mutex', new Mutex(['mutex' => ['db' => $db] + $config]));
        $queue = new DatabaseQueue(['channel' => 'replace']);
        $queue->on(DatabaseQueue::EVENT_AFTER_ERROR, static fn ($event): never => throw $event->error);
        $otherQueue = new DatabaseQueue(['channel' => 'replace', 'db' => $other, 'mutex' => ['db' => $other] + $config]);
        $search = Craft::$app->getSearch();
        $entry = Entry::find()->title('Theories of life')->one();
        $key = "searchindex:$entry->id:$entry->siteId";
        $id = $queue->push(new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']));
        $released = false;
        $listener = static function (IndexKeywordsEvent $event) use ($otherQueue, $id, $key, &$released): void {
            if (!$released) {
                self::assertSame('Origins of life', $event->element->title);
                self::assertTrue($otherQueue->isReserved($id));
                self::assertFalse($otherQueue->mutex->acquire($key));
                $otherQueue->release($id);
                self::assertFalse($otherQueue->isReserved($id));
                $released = true;
            }
        };
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        try {
            $queue->executeJob($id);
            self::assertTrue($released);
            self::assertTrue($otherQueue->mutex->acquire($key));
            $otherQueue->mutex->release($key);
            self::assertSame('Theories of life', (new Query())
                ->select('title')
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $entry->id])
                ->scalar($other));
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
            Craft::$app->set('mutex', $mutex);
            $otherQueue->release($id);
            $other->close();
        }
    }

    public function testRollsBackWhenAnotherWorkerIsIndexingTheEntry(): void
    {
        $entry = Entry::find()->title('Theories of life multi-author')->one();
        $mutex = Craft::$app->getMutex();
        $key = "searchindex:$entry->id:$entry->siteId";
        self::assertTrue($mutex->acquire($key));
        try {
            $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
            $job->execute(new Queue());
        } catch (RuntimeException $e) {
            self::assertStringContainsString($key, $e->getMessage());
        } finally {
            $mutex->release($key);
        }

        self::assertSame('Theories of life multi-author', Entry::findOne($entry->id)->title);
        self::assertTrue(Entry::find()->title('Theories of life')->exists());
    }

    public function testIndexingFailureRollsBackReplacement(): void
    {
        $entry = Entry::find()->title('Theories of life')->one();
        $search = Craft::$app->getSearch();
        $search->indexElementAttributes($entry);
        $fail = static fn (): never => throw new RuntimeException('Indexing failed');
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $fail);
        try {
            $job = new FindAndReplace(['find' => 'Theories of life', 'replace' => 'Origins of life']);
            $job->execute(new Queue());
            self::fail('Expected indexing to fail.');
        } catch (RuntimeException $e) {
            self::assertSame('Indexing failed', $e->getMessage());
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $fail);
        }

        self::assertSame('Theories of life', Entry::findOne($entry->id)->title);
        self::assertTrue(Entry::find()->id($entry->id)->search('title::"Theories of life"')->exists());
    }

    public function testReleasingDuringOwnerIndexingRollsBackAndStopsTheNextBatch(): void
    {
        $owner = $this->createMatrixOwner();
        $queue = new DatabaseQueue(['channel' => 'replace-matrix']);
        $queue->on(DatabaseQueue::EVENT_AFTER_ERROR, static fn ($event): never => throw $event->error);
        $id = $queue->push(new FindAndReplace(['find' => 'Sunflower', 'replace' => 'Bluebell', 'batchSize' => 1]));
        $released = false;
        $listener = static function (IndexKeywordsEvent $event) use ($owner, $queue, $id, &$released): void {
            if (!$released && $event->element->id === $owner->id) {
                self::assertTrue($queue->isReserved($id));
                $queue->release($id);
                $released = true;
            }
        };
        $search = Craft::$app->getSearch();
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        try {
            $queue->executeJob($id);
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        }

        self::assertTrue($released);
        self::assertFalse($queue->getHasWaitingJobs());
        self::assertSame(['Sunflower', 'Sunflower seeds'], Entry::findOne($owner->id)->getFieldValue('matrixCardsField')->select('title')->column());
    }

    private function createMatrixOwner(): Entry
    {
        $owner = new Entry(['sectionId' => 1013, 'typeId' => 1013, 'authorId' => 1, 'title' => 'Flowers']);
        $owner->setFieldValue('matrixCardsField', [
            'new1' => ['type' => 'withPlainTextAsTitle', 'fields' => ['plainTextField6' => 'Sunflower']],
            'new2' => ['type' => 'withPlainTextAsTitle', 'fields' => ['plainTextField6' => 'Sunflower seeds']],
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));
        $owner = Entry::findOne($owner->id);
        $owner->getFieldLayout()->getFieldByHandle('matrixCardsField')->searchable = true;
        return $owner;
    }

    public function testUpdatesMatrixKeywordsForBothTheEntryAndItsDraft(): void
    {
        $owner = $this->createMatrixOwner();
        $field = $owner->getFieldLayout()->getFieldByHandle('matrixCardsField');
        $layout = Craft::$app->getEntries()->getEntryTypeById(1014)->getFieldLayout();
        $draftField = new CustomField(Craft::$app->getFields()->getFieldById($field->id), ['handle' => 'matrixElementIndexField']);
        $draftField->getField()->searchable = true;
        $layout->setTabs([[
            'name' => 'Content',
            'elements' => [$draftField],
        ]]);
        $draft = Craft::$app->getDrafts()->createDraft($owner);
        $draft->setTypeId(1014);
        self::assertTrue(Craft::$app->getElements()->saveElement($draft));
        $keywords = fn (int $id): string => (string)(new Query())->select('keywords')->from(Table::SEARCHINDEX)
            ->where(['elementId' => $id, 'siteId' => $owner->siteId, 'fieldId' => (string)$field->id])->scalar();
        foreach ([$owner, $draft] as $entry) {
            Craft::$app->getSearch()->indexElementAttributes($entry);
            self::assertStringContainsString('sunflower', $keywords($entry->id));
        }

        $updates = [];
        $listener = static function (IndexKeywordsEvent $event) use ($field, &$updates): void {
            if ($event->fieldId === $field->id) {
                $updates[] = $event->element->id;
            }
        };
        $search = Craft::$app->getSearch();
        $search->on(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        try {
            $job = new FindAndReplace(['find' => 'Sunflower', 'replace' => 'Bluebell']);
            $job->execute(new Queue());
        } finally {
            $search->off(Search::EVENT_BEFORE_INDEX_KEYWORDS, $listener);
        }

        self::assertEqualsCanonicalizing([$owner->id, $draft->id], $updates);
        foreach ([$owner, $draft] as $entry) {
            self::assertStringContainsString('bluebell', $keywords($entry->id));
            self::assertStringNotContainsString('sunflower', $keywords($entry->id));
        }
    }
}
