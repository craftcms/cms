<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\log;

use craft\log\ContextProcessor;
use craft\test\TestCase;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use yii\log\Target;

/**
 * Unit tests for the context processor.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class ContextProcessorTest extends TestCase
{
    public function testMasksAuthorizationHeaders(): void
    {
        $server = $_SERVER;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('client-id:client-secret');
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1';
        try {
            $processor = new ContextProcessor(vars: ['_SERVER'], maskVars: (new class() extends Target {
                public function export(): void
                {
                }
            })->maskVars);
            $record = $processor(new LogRecord(new DateTimeImmutable(), 'test', Level::Error, 'Message'));
        } finally {
            $_SERVER = $server;
        }

        self::assertSame('***', $record->context['vars']['_SERVER']['HTTP_AUTHORIZATION']);
        self::assertSame('203.0.113.1', $record->context['vars']['_SERVER']['HTTP_X_FORWARDED_FOR']);
    }
}
