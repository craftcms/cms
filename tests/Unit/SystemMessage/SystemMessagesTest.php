<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages;
use Illuminate\Contracts\Foundation\Application;

beforeEach(function () {
    I18N::shouldReceive('getSiteLocaleIds')->andReturn(collect([app()->getLocale()]));
    I18N::shouldReceive('translate')->andReturnUsing(fn (string $message): string => $message);
});

it('resolves registered factories in message-key order and omits removed messages', function () {
    $registry = app(SystemMessages::class);

    $registry->register('custom', fn (): SystemMessage => systemMessage('custom', 'First'));
    $registry->register('after_custom', function (Application $application) {
        expect($application)->toBe(app());

        return systemMessage('after_custom', 'After');
    });
    $registry->register('custom', fn (): SystemMessage => systemMessage('custom', 'Updated'));
    $registry->remove('test_email', 'missing');

    $messages = $registry->messages();
    $keys = $messages->keys()->all();
    $sortedKeys = $keys;
    sort($sortedKeys);

    expect($keys)->toBe($sortedKeys)
        ->toContain('custom', 'after_custom')
        ->not()->toContain('test_email')
        ->and($messages['custom']->heading)->toBe('Updated');
});

it('does not invoke factories during registration', function () {
    $resolved = false;
    $registry = app(SystemMessages::class);

    $registry->register('lazy', fn (): SystemMessage => systemMessage('lazy'));
    $registry->register('lazy', function () use (&$resolved) {
        $resolved = true;

        return systemMessage('lazy');
    });

    expect($resolved)->toBeFalse();
});

it('rejects empty keys immediately', function () {
    $registry = app(SystemMessages::class);

    expect(fn () => $registry->register('', fn (): SystemMessage => systemMessage('message')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->remove(''))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects invalid factory results when resolving', function (string $key, Closure $resolve) {
    $registry = app(SystemMessages::class);
    $registry->register($key, $resolve);

    expect(fn () => $registry->messages())->toThrow(InvalidArgumentException::class);
})->with([
    'invalid result' => ['invalid', fn (): stdClass => new stdClass],
    'mismatched key' => ['expected', fn (): SystemMessage => systemMessage('actual')],
]);

it('lists a message\'s own template variables before the common ones', function () {
    $message = systemMessage('order_shipped');
    $message->variables = [
        'orderNumber' => 'Order number',
        'siteName' => 'Store name',
    ];

    $variables = app(SystemMessages::class)->getTemplateVariables($message);

    expect(array_slice($variables, 0, 2))->toBe([
        'orderNumber' => 'Order number',
        'siteName' => 'Store name',
    ])
        ->and($variables)->toHaveKeys(['fromName', 'systemName']);
});

function systemMessage(string $key, string $heading = 'Heading'): SystemMessage
{
    return new SystemMessage([
        'key' => $key,
        'heading' => $heading,
        'subject' => 'Subject',
        'body' => 'Body',
    ]);
}
