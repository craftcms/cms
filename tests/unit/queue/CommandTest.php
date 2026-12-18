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
    public function testWorkerConnections(bool $isolated, bool $inTransaction, bool $closeDb, bool $closeMutexDb): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getTransaction')->willReturn($inTransaction ? new Transaction() : null);
        $db->expects($closeDb ? self::once() : self::never())->method('close');

        $mutexDb = $this->createMock(Connection::class);
        $mutexDb->expects($closeMutexDb ? self::once() : self::never())->method('close');
        $dbMutex = $this->createMock(MysqlMutex::class);
        $dbMutex->db = $mutexDb;
        $mutex = new Mutex(['mutex' => $dbMutex]);

        $queue = $this->createMock(Queue::class);
        $queue->db = $db;
        $queue->mutex = $mutex;
        // Stop Yii as it builds the child command, before it launches another process.
        $queue->method('getWorkerPid')->willThrowException(new RuntimeException('Preparing child process'));
        $command = new Command('queue', Craft::$app, ['queue' => $queue, 'isolated' => $isolated]);

        // The --isolated lock is held by the app's mutex
        $appMutex = Craft::$app->getMutex();
        Craft::$app->set('mutex', $mutex);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Preparing child process');
            (new ReflectionMethod($command, 'handleMessage'))->invoke($command, '1', 'job', 300, 1);
        } finally {
            Craft::$app->set('mutex', $appMutex);
        }
    }

    public static function workerConnectionProvider(): array
    {
        return [
            'idle connections' => [false, false, true, true],
            'command mutex' => [true, false, true, false],
            'active transaction' => [false, true, false, true],
        ];
    }
}
