<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\log;

use craft\log\ContextProcessor;
use craft\log\MonologTarget;
use craft\test\TestCase;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;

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
        $_SERVER['HTTP_X_CRAFT_AUTHORIZATION'] = 'Bearer access-token';
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer access-token';
        $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer access-token';
        $_SERVER['REDIRECT_STATUS'] = '200';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1';
        try {
            $processor = new ContextProcessor(vars: ['_SERVER'], maskVars: (new MonologTarget(['name' => 'test']))->maskVars);
            $record = $processor(new LogRecord(new DateTimeImmutable(), 'test', Level::Error, 'Message'));
        } finally {
            $_SERVER = $server;
        }

        self::assertSame('***', $record->context['vars']['_SERVER']['HTTP_AUTHORIZATION']);
        self::assertSame('***', $record->context['vars']['_SERVER']['HTTP_X_CRAFT_AUTHORIZATION']);
        self::assertSame('***', $record->context['vars']['_SERVER']['REDIRECT_HTTP_AUTHORIZATION']);
        self::assertSame('***', $record->context['vars']['_SERVER']['REDIRECT_REDIRECT_HTTP_AUTHORIZATION']);
        self::assertSame('200', $record->context['vars']['_SERVER']['REDIRECT_STATUS']);
        self::assertSame('203.0.113.1', $record->context['vars']['_SERVER']['HTTP_X_FORWARDED_FOR']);
    }
}
