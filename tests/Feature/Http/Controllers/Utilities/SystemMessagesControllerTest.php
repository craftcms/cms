<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Utilities\SystemMessagesController;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\User\Elements\User;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());

    $this->edition = Edition::get();

    Edition::set(Edition::Pro);
});

afterEach(function (): void {
    Edition::set($this->edition);
});

it('needs authentication for the routes', function (string $method, array $route, array $params = []): void {
    auth()->logout();

    $this->{$method}(action($route, $params))->assertUnauthorized();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);

    actingAs(User::find()->one());

    $this->{$method}(action($route, $params))->assertForbidden();
})->with([
    ['getJson', [SystemMessagesController::class, 'show'], ['key' => 'account_activation']],
    ['postJson', [SystemMessagesController::class, 'store'], ['key' => 'account_activation']],
]);

it('edits a system message in the language asked for', function (): void {
    SystemMessage::create([
        'key' => 'account_activation',
        'language' => 'en-US',
        'subject' => 'Konto aktivieren',
        'body' => 'Hallo {{user.friendlyName}}',
    ]);

    get(action([SystemMessagesController::class, 'show'], [
        'key' => 'account_activation',
        'language' => 'en-US',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Ui')
            ->where('title', 'Edit Message')
            ->where('ui.values.key', 'account_activation')
            ->where('ui.values.language', 'en-US')
            ->where('ui.values.subject', 'Konto aktivieren')
            ->where('ui.values.body', 'Hallo {{user.friendlyName}}')
            ->where('submit.url', action([SystemMessagesController::class, 'store']))
            ->etc()
        );

    get(action([SystemMessagesController::class, 'show'], ['key' => 'verify_new_email']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('ui.values.subject', t('verify_new_email_subject'))
            ->etc()
        );
});

it('404s for an unknown system message', function (): void {
    get(action([SystemMessagesController::class, 'show'], ['key' => 'nope']))->assertNotFound();
});

it('can store a system message', function (): void {
    expect(SystemMessage::count())->toBe(0);

    postJson(action([SystemMessagesController::class, 'store']), [
        'key' => 'account_activation',
        'language' => 'en-US',
        'subject' => 'A subject',
        'body' => 'A body',
    ])->assertOk();

    expect(SystemMessage::count())->toBe(1);
});

it('validates when saving', function (array $data, array $errors): void {
    postJson(action([SystemMessagesController::class, 'store']), $data)
        ->assertJsonValidationErrors($errors);
})->with([
    [
        'data' => [
            'language' => 'en-US',
            'subject' => 'A subject',
            'body' => 'A body',
        ],
        'errors' => ['key'],
    ],
    [
        'data' => [
            'key' => str_repeat('a', 151),
            'language' => 'en-US',
            'subject' => 'A subject',
            'body' => 'A body',
        ],
        'errors' => ['key'],
    ],
    [
        'data' => [
            'key' => 'account_activation',
            'subject' => 'A subject',
            'body' => 'A body',
        ],
        'errors' => ['language'],
    ],
    [
        'data' => [
            'key' => 'account_activation',
            'language' => 'not-a-language',
            'subject' => 'A subject',
            'body' => 'A body',
        ],
        'errors' => ['language'],
    ],
    [
        'data' => [
            'key' => 'account_activation',
            'language' => 'en-US',
            'body' => 'A body',
        ],
        'errors' => ['subject'],
    ],
    [
        'data' => [
            'key' => 'account_activation',
            'subject' => str_repeat('a', 1001),
            'language' => 'en-US',
            'body' => 'A body',
        ],
        'errors' => ['subject'],
    ],
    [
        'data' => [
            'key' => 'account_activation',
            'subject' => 'A subject',
            'language' => 'en-US',
        ],
        'errors' => ['body'],
    ],
]);
