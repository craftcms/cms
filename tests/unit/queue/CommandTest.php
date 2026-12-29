<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\queue;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Connection;
use craft\mutex\Mutex;
use craft\queue\Command;
use craft\queue\Queue;
use craft\test\TestCase;
use ReflectionMethod;
use RuntimeException;
use yii\db\Transaction;
use yii\mutex\MysqlMutex;

/**
 * Tests the parent worker's connections while a job runs in a child process.
 */
class CommandTest extends TestCase
{
    #[DataProvider('workerConnectionProvider')]
    public function testWorkerConnections(bool $isolated, bool $inTransaction, bool $inAppTransaction, bool $sharedDb, bool $closeDb, bool $closeMutexDb): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getTransaction')->willReturn($inTransaction ? new Transaction() : null);
        $db->expects($closeDb ? self::once() : self::never())->method('close');

        $mutexDb = $this->createMock(Connection::class);
        $mutexDb->expects($closeMutexDb ? self::once() : self::never())->method('close');
        $dbMutex = $this->createMock(MysqlMutex::class);
        $dbMutex->db = $sharedDb ? $db : $mutexDb;
        $mutex = new Mutex(['mutex' => $dbMutex]);

        $queue = $this->createMock(Queue::class);
        $queue->db = $db;
        $queue->mutex = $mutex;
        // Stop Yii as it builds the child command, before it launches another process.
        $queue->method('getWorkerPid')->willThrowException(new RuntimeException('Preparing child process'));
        $command = new Command('queue', Craft::$app, ['queue' => $queue, 'isolated' => $isolated]);

        $appDb = $this->createMock(Connection::class);
        $appDb->method('getTransaction')->willReturn($inAppTransaction ? new Transaction() : null);

        // The --isolated lock is held by the app's mutex
        $appComponents = [Craft::$app->getMutex(), Craft::$app->getDb()];
        Craft::$app->set('mutex', $mutex);
        Craft::$app->set('db', $appDb);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Preparing child process');
            (new ReflectionMethod($command, 'handleMessage'))->invoke($command, '1', 'job', 300, 1);
        } finally {
            Craft::$app->set('mutex', $appComponents[0]);
            Craft::$app->set('db', $appComponents[1]);
        }
    }

    public static function workerConnectionProvider(): array
    {
        return [
            'idle connections' => [false, false, false, false, true, true],
            'command mutex' => [true, false, false, false, true, false],
            'queue transaction' => [false, true, false, false, false, true],
            // Locks taken during the app's transaction are released once it commits
            'app transaction' => [false, false, true, false, true, false],
            'app transaction, queue on mutex connection' => [false, false, true, true, false, false],
        ];
    }
}
