<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Notification;

test('leaves a user that isn’t activated pending, with an activation URL', function (): void {
    $this->artisan('craft:users:create', [
        '--email' => 'jane@example.test',
        '--username' => 'jane',
        '--password' => 'Secret-12345',
        '--admin' => '0',
        '--activate' => '0',
    ])
        ->expectsConfirmation('Send an activation email now?', 'no')
        ->expectsOutputToContain('Activation URL for “jane”')
        ->assertSuccessful();

    expect(User::where('username', 'jane')->first())
        ->active->toBeFalse()
        ->pending->toBeTrue();
});

test('refuses to create a user with a taken username or email', function (array $options, string $error): void {
    $this->artisan('craft:users:create', [
        '--email' => 'jane@example.test',
        '--username' => 'jane',
        '--password' => 'Secret-12345',
        '--admin' => '0',
        '--activate' => '1',
        '--no-interaction' => true,
    ])->assertSuccessful();

    $userCount = User::count();

    $this->artisan('craft:users:create', [
        ...$options,
        '--admin' => '0',
        '--activate' => '1',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain($error)
        ->assertFailed();

    expect(User::count())->toBe($userCount);
})->with([
    'taken email' => [
        ['--email' => 'jane@example.test', '--username' => 'john', '--password' => 'Secret-12345'],
        'The Email has already been taken.',
    ],
    'taken username' => [
        ['--email' => 'john@example.test', '--username' => 'jane', '--password' => 'Secret-12345'],
        'The Username has already been taken.',
    ],
    'taken email and username without a password' => [
        ['--email' => 'jane@example.test', '--username' => 'jane', '--password' => ''],
        'has already been taken.',
    ],
]);

test('does not send an activation email in a non-interactive run unless asked to', function (): void {
    Notification::fake();

    $this->artisan('craft:users:create', [
        '--email' => 'jane@example.test',
        '--username' => 'jane',
        '--admin' => '0',
        '--activate' => '0',
        '--no-interaction' => true,
    ]);

    Notification::assertNothingSent();
});

test('fails when it cannot output the activation URL', function (): void {
    Users::partialMock()->shouldReceive('getUserById')->andReturnNull();

    $this->artisan('craft:users:create', [
        '--email' => 'jane@example.test',
        '--username' => 'jane',
        '--admin' => '0',
        '--activate' => '0',
        '--no-interaction' => true,
    ])->assertFailed();

    expect(User::where('username', 'jane')->exists())->toBeTrue();
});
