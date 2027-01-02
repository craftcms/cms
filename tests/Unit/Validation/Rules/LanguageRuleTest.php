<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Validation\Rules\LanguageRule;

beforeEach(function (): void {
    I18N::shouldReceive('getSiteLocaleIds')
        ->andReturn(collect(['nl', 'en-US']))
        ->shouldReceive('translate')
        ->andReturnUsing(fn ($message) => $message)
        ->shouldReceive('getAllLocaleIds')
        ->andReturn(collect(['nl', 'en-US', 'de']));
});

it('validates', function (?string $errorMessage, string $value, bool $onlySiteLangs = true): void {
    $rule = new LanguageRule($onlySiteLangs);

    $error = null;

    $rule->validate('language', $value, function (string $message) use (&$error): void {
        $error = $message;
    });

    expect($error)->toBe($errorMessage);
})->with([
    ['{value} is not a valid site language.', 'nolang'],
    [null, 'en-US'],
    [null, 'nl'],
    ['{value} is not a valid site language.', 'de'],
    [null, 'de', false],
    ['{value} is not a valid site language.', 'nolang', false],
]);

it('can allow parsing environment variables', function (?string $errorMessage, string $value): void {
    putenv("APP_LANGUAGE=$value");
    $rule = new LanguageRule(parseValue: true);
    $error = null;

    $rule->validate('language', '$APP_LANGUAGE', function ($message) use (&$error): void {
        $error = $message;
    });

    expect($error)->toBe($errorMessage);
})->with([
    ['{value} is not a valid site language.', 'nolang'],
    [null, 'en-US'],
]);

it('can pass a custom message', function (): void {
    $rule = new LanguageRule(message: 'This is a custom message');

    $rule->validate('language', 'not-a-language', function ($message): void {
        expect($message)->toBe('This is a custom message');
    });
});
