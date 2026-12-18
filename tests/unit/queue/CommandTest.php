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
use craft\queue\Command;
use craft\queue\Queue;
use craft\test\TestCase;
use ReflectionMethod;
use RuntimeException;
use yii\db\Transaction;

/**
 * Tests the parent worker's connection while a job runs in a child process.
 */
class CommandTest extends TestCase
{
    #[DataProvider('workerConnectionProvider')]
    public function testWorkerConnection(bool $isolated, bool $inTransaction, bool $shouldClose): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getTransaction')->willReturn($inTransaction ? new Transaction() : null);
        $db->expects($shouldClose ? self::once() : self::never())->method('close');

        $queue = $this->createMock(Queue::class);
        $queue->db = $db;
        // Stop Yii as it builds the child command, before it launches another process.
        $queue->method('getWorkerPid')->willThrowException(new RuntimeException('Preparing child process'));
        $command = new Command('queue', Craft::$app, ['queue' => $queue, 'isolated' => $isolated]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Preparing child process');
        (new ReflectionMethod($command, 'handleMessage'))->invoke($command, '1', 'job', 300, 1);
    }

    public static function workerConnectionProvider(): array
    {
        return [
            'idle connection' => [false, false, true],
            'command mutex' => [true, false, false],
            'active transaction' => [false, true, false],
        ];
    }
}
