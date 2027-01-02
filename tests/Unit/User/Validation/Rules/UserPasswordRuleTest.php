<?php

declare(strict_types=1);

use CraftCms\Cms\Providers\AppServiceProvider;
use CraftCms\Cms\User\Validation\Rules\UserPasswordRule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

it('keeps application password defaults aligned with the user password rule', function (): void {
    expect(AppServiceProvider::$minPasswordLength)->toBe(UserPasswordRule::MIN_PASSWORD_LENGTH)
        ->and(AppServiceProvider::$maxPasswordLength)->toBe(UserPasswordRule::MAX_PASSWORD_LENGTH);
});

it('validates against the application password length defaults', function (string $password, bool $expected): void {
    $rule = new UserPasswordRule;
    $valid = true;

    $rule->validate('newPassword', $password, function () use (&$valid): void {
        $valid = false;
    });

    expect($valid)->toBe($expected);
})->with([
    'empty values are ignored by this rule' => ['', true],
    'below minimum' => ['1234567', false],
    'minimum length' => ['12345678', true],
    'maximum length' => [str_repeat('a', UserPasswordRule::MAX_PASSWORD_LENGTH), true],
    'above maximum' => [str_repeat('a', UserPasswordRule::MAX_PASSWORD_LENGTH + 1), false],
]);

it('names the field in its error messages', function (UserPasswordRule $rule, string $password, string $message): void {
    $validator = Validator::make(['newPassword' => $password], ['newPassword' => [$rule]], [], ['newPassword' => 'New Password']);

    expect($validator->errors()->first('newPassword'))->toBe($message);
})->with([
    'too short' => fn () => [new UserPasswordRule, 'short', 'New Password should contain at least 8 characters.'],
    'too long' => fn () => [new UserPasswordRule(max: 10), 'much-too-long', 'New Password should contain at most 10 characters.'],
    'same as current' => fn () => [
        new UserPasswordRule(forceDifferent: true, currentPassword: Hash::make('old-password')),
        'old-password',
        'New Password must be set to a new password.',
    ],
]);
