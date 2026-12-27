<?php

declare(strict_types=1);

use craft\log\ContextProcessor;
use craft\log\MonologTarget;
use CraftCms\Yii2Adapter\Log\LogTarget;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;
use yii\log\Target;

it('dispatches legacy log messages to configured targets', function(): void {
    CapturingLegacyLogTarget::$exportedMessages = [];
    Craft::$app->getLog()->targets['custom-module'] = new CapturingLegacyLogTarget([
        'categories' => ['custom-module'],
        'logVars' => [],
    ]);

    Craft::info('included', 'custom-module');
    Craft::info('excluded', 'other-module');

    app()->terminate();

    expect(CapturingLegacyLogTarget::$exportedMessages)
        ->toHaveCount(1)
        ->and(CapturingLegacyLogTarget::$exportedMessages[0][0])->toBe('included')
        ->and(CapturingLegacyLogTarget::$exportedMessages[0][2])->toBe('custom-module');
});

it('forwards legacy log messages to Laravel without legacy default targets', function(): void {
    Log::spy();

    expect(Craft::$app->getLog()->targets)
        ->toHaveCount(1)
        ->and(array_values(Craft::$app->getLog()->targets)[0])->toBeInstanceOf(LogTarget::class);

    Craft::info('forwarded', 'custom-module');

    app()->terminate();

    Log::shouldHaveReceived('log')
        ->withArgs(fn(string $level, string $message, array $context): bool => $level === 'info'
            && $message === 'forwarded'
            && $context['category'] === 'custom-module')
        ->atLeast()
        ->once();
});

it('masks authorization headers in Monolog request context', function(): void {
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

    expect($record->context['vars']['_SERVER'])
        ->HTTP_AUTHORIZATION->toBe('***')
        ->HTTP_X_CRAFT_AUTHORIZATION->toBe('***')
        ->REDIRECT_HTTP_AUTHORIZATION->toBe('***')
        ->REDIRECT_REDIRECT_HTTP_AUTHORIZATION->toBe('***')
        ->REDIRECT_STATUS->toBe('200')
        ->HTTP_X_FORWARDED_FOR->toBe('203.0.113.1');
});

class CapturingLegacyLogTarget extends Target
{
    public static array $exportedMessages = [];

    public function export(): void
    {
        self::$exportedMessages = array_merge(self::$exportedMessages, $this->messages);
    }
}
