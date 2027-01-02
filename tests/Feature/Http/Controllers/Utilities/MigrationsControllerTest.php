<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Http\Controllers\Utilities\MigrationsController;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\Migrations;
use Mockery\MockInterface;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\mock;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('unauthorized users cannot access migrations utility', function (): void {
    Cms::config()->cp->disabledUtilities = [Migrations::id()];

    post(action(MigrationsController::class))
        ->assertForbidden();
});

test('successful migration', function (): void {
    post(action(MigrationsController::class))
        ->assertRedirect(Url::cpUrl('utilities/migrations'))
        ->assertCpMessage('success', 'Applied new migrations successfully.');
});

test('migration handles exceptions', function (): void {
    mock(Migrator::class, function (MockInterface $migrator): void {
        $migrator->expects('track')->with('content')->andReturnSelf();
        $migrator->expects('run')->andThrow(new RuntimeException('Migration failed'));
    });

    post(action(MigrationsController::class))
        ->assertRedirect(Url::cpUrl('utilities/migrations'))
        ->assertCpMessage('error', 'Couldn’t apply new migrations.')
        ->assertNoCpMessages('success');
});

test('a JSON request gets the migration’s outcome in the response', function (): void {
    mock(Migrator::class, function (MockInterface $migrator): void {
        $migrator->expects('track')->with('content')->andReturnSelf();
        $migrator->expects('run')->andThrow(new RuntimeException('Migration failed'));
    });

    postJson(action(MigrationsController::class))->assertBadRequest()
        ->assertJsonPath('message', 'Couldn’t apply new migrations.');
});
