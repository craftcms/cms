<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use Illuminate\Mail\Mailer;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

/** @param array<string, mixed> $config */
function notificationConfig(array $config): void
{
    app(ProjectConfig::class)->set(ProjectConfig::PATH_NOTIFICATIONS, $config);
    app()->forgetScopedInstances();
}

/** @return array<string, mixed> */
function savedNotificationConfig(): array
{
    return app(ProjectConfig::class)->get(ProjectConfig::PATH_NOTIFICATIONS) ?? [];
}

function opsChannel(string $addresses = 'ops@example.com'): array
{
    return ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => $addresses]];
}

it('saves one notification’s settings, ignoring recipients for personal types and keeping the other types', function (): void {
    notificationConfig([
        'channels' => ['ops' => opsChannel()],
        'types' => ['plugin:gone' => ['enabled' => false, 'channels' => ['ops'], 'recipients' => null]],
    ]);

    post(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:mention']), [
        'enabled' => '0', 'channels' => ['email'], 'recipients' => ['admins'],
    ])->assertSessionHasNoErrors()->assertRedirect();

    app()->forgetScopedInstances();

    post(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:releaseFailed']), [
        'enabled' => '1', 'channels' => ['cp', 'ops'], 'recipients' => ['admins'],
    ])->assertSessionHasNoErrors();

    expect(savedNotificationConfig()['types'])
        ->toMatchArray([
            'craft:mention' => ['enabled' => false, 'channels' => ['email'], 'recipients' => null],
            'craft:releaseFailed' => ['enabled' => true, 'channels' => ['cp', 'ops'], 'recipients' => ['admins']],
            'plugin:gone' => ['enabled' => false, 'channels' => ['ops'], 'recipients' => null],
        ]);
});

it('reports a channel deleted while a notification was being edited as a channels error', function (): void {
    post(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:releaseFailed']), [
        'enabled' => '1', 'channels' => ['cp', 'deletedChannel'], 'recipients' => [],
    ])->assertSessionHasErrors(['channels.1']);

    postJson(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:releaseFailed']), [
        'enabled' => '1', 'channels' => ['cp', 'deletedChannel'], 'recipients' => [],
    ])->assertUnprocessable()->assertJsonValidationErrors(['channels.1']);

    expect(savedNotificationConfig()['types'] ?? [])->not->toHaveKey('craft:releaseFailed');
});

it('lists each notification with a summary of where it goes', function (): void {
    notificationConfig([
        'channels' => ['ops' => opsChannel()],
        'types' => ['craft:releaseFailed' => ['enabled' => false, 'channels' => ['ops', 'cp'], 'recipients' => ['admins']]],
    ]);

    get(route('craft.cp.settings.notifications.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/notifications/Index')
            ->where('notifications', fn ($notifications): bool => collect($notifications)->contains(fn (array $notification): bool => $notification['handle'] === 'craft:releaseFailed'
                && $notification['enabled'] === false
                && $notification['recipients'] === 'Admins'
                && array_column($notification['channels'], 'label') === ['Control panel', 'Ops']
                && $notification['editUrl'] === route('craft.cp.settings.notifications.edit', ['typeHandle' => 'craft:releaseFailed']))));

    get(route('craft.cp.settings.notifications.edit', ['typeHandle' => 'craft:releaseFailed']))->assertOk();
    get(route('craft.cp.settings.notifications.edit', ['typeHandle' => 'plugin:missing']))->assertNotFound();
});

it('creates a channel, and a renamed handle keeps the types that route to it', function (): void {
    post(route('craft.cp.settings.notifications.channels.store'), [
        'name' => 'Ops',
        'handle' => 'ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'ops@example.com'],
    ])->assertSessionHasNoErrors()->assertRedirect(route('craft.cp.settings.notifications.channels.index'));

    expect(savedNotificationConfig()['channels'])->toEqual([
        'ops' => ['name' => 'Ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com']],
    ]);

    notificationConfig([
        ...savedNotificationConfig(),
        'types' => ['craft:releaseFailed' => ['enabled' => true, 'channels' => ['cp', 'ops'], 'recipients' => null]],
    ]);

    post(route('craft.cp.settings.notifications.channels.store'), [
        'originalHandle' => 'ops',
        'name' => 'On-call',
        'handle' => 'onCall',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'oncall@example.com'],
    ])->assertSessionHasNoErrors();

    $config = savedNotificationConfig();

    expect(array_keys($config['channels']))->toBe(['onCall'])
        ->and($config['types']['craft:releaseFailed']['channels'])->toBe(['cp', 'onCall']);
});

it('saves other settings while a channel’s type is no longer registered, or its environment variable isn’t set', function (): void {
    notificationConfig(['channels' => [
        'gone' => ['name' => 'Gone', 'type' => 'uninstalledPlugin'],
        'unsetEnv' => ['name' => 'Unset', 'type' => 'emailAddresses', 'settings' => ['addresses' => '$SETTINGS_SCREENS_UNSET_ADDRESSES']],
    ]]);

    post(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:releaseFailed']), [
        'enabled' => '1', 'channels' => ['cp'], 'recipients' => [],
    ])->assertSessionHasNoErrors();

    post(route('craft.cp.settings.notifications.channels.store'), [
        'name' => 'Ops',
        'handle' => 'ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'ops@example.com'],
    ])->assertSessionHasNoErrors();

    expect(savedNotificationConfig()['types']['craft:releaseFailed']['channels'])->toBe(['cp'])
        ->and(array_keys(savedNotificationConfig()['channels']))->toEqualCanonicalizing(['gone', 'unsetEnv', 'ops']);
});

it('doesn’t create a channel with the New Channel screen’s handle', function (): void {
    post(route('craft.cp.settings.notifications.channels.store'), [
        'name' => 'New',
        'handle' => 'new',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'ops@example.com'],
    ])->assertSessionHasErrors(['handle']);

    expect(savedNotificationConfig()['channels'] ?? [])->toBe([]);
});

it('reports the channel’s own setting errors along with the form’s', function (): void {
    notificationConfig(['channels' => ['ops' => opsChannel()]]);

    post(route('craft.cp.settings.notifications.channels.store'), [
        'name' => 'Ops',
        'handle' => 'ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'not-an-email'],
    ])->assertSessionHasErrors(['handle', 'settings.addresses']);

    expect(savedNotificationConfig()['channels'])->toEqual(['ops' => opsChannel()]);
});

it('sends a test with unsaved settings and returns to the form with them', function (): void {
    notificationConfig(['channels' => ['ops' => opsChannel()]]);
    $editUrl = route('craft.cp.settings.notifications.channels.edit', ['channelHandle' => 'ops']);

    from($editUrl)->post(route('craft.cp.settings.notifications.channels.test'), [
        'originalHandle' => 'ops',
        'name' => 'Ops',
        'handle' => 'ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'unsaved@example.com'],
        'redirect' => 'settings/notifications',
    ])->assertSessionHasNoErrors()
        ->assertRedirect($editUrl)
        ->assertSessionHasInput('settings', ['addresses' => 'unsaved@example.com']);

    $messages = app(Mailer::class)->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('unsaved@example.com')
        ->and(savedNotificationConfig()['channels'])->toEqual(['ops' => opsChannel()]);
});

it('answers a test sent from the form with JSON, leaving its values unflashed', function (): void {
    notificationConfig(['channels' => ['ops' => opsChannel()]]);

    postJson(route('craft.cp.settings.notifications.channels.test'), [
        'originalHandle' => 'ops',
        'name' => 'Ops',
        'handle' => 'ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'unsaved@example.com'],
    ])->assertOk()
        ->assertJsonPath('message', 'Test notification sent.')
        ->assertSessionMissing('_old_input');

    expect(app(Mailer::class)->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('deletes a channel and stops routing types to it', function (): void {
    notificationConfig([
        'channels' => ['ops' => opsChannel()],
        'types' => ['craft:releaseFailed' => ['enabled' => true, 'channels' => ['cp', 'ops'], 'recipients' => null]],
    ]);

    delete(route('craft.cp.settings.notifications.channels.destroy', ['channelHandle' => 'ops']))
        ->assertSessionHasNoErrors();

    $config = savedNotificationConfig();

    expect($config['channels'] ?? [])->toBe([])
        ->and($config['types']['craft:releaseFailed']['channels'])->toBe(['cp']);
});

it('keeps a type with every channel removed off all channels, rather than back on its defaults', function (): void {
    post(route('craft.cp.settings.notifications.store', ['typeHandle' => 'craft:mention']), [
        'enabled' => '1', 'channels' => [''],
    ])->assertSessionHasNoErrors();

    app()->forgetScopedInstances();

    expect(app(Notifications::class)->channels(MentionNotificationType::class))->toBe([]);
});

it('switches a notification off from its card without changing where it goes', function (): void {
    notificationConfig(['types' => ['craft:releaseFailed' => ['enabled' => true, 'channels' => ['email'], 'recipients' => ['admins']]]]);

    post(route('craft.cp.settings.notifications.status', ['typeHandle' => 'craft:releaseFailed']), ['enabled' => '0'])
        ->assertSessionHasNoErrors();
    app()->forgetScopedInstances();

    // A type with nothing saved yet keeps its default channels rather than losing them all
    post(route('craft.cp.settings.notifications.status', ['typeHandle' => 'craft:mention']), ['enabled' => '0'])
        ->assertSessionHasNoErrors();

    expect(savedNotificationConfig()['types'])->toMatchArray([
        'craft:releaseFailed' => ['enabled' => false, 'channels' => ['email'], 'recipients' => ['admins']],
        'craft:mention' => ['enabled' => false, 'channels' => ['cp', 'email'], 'recipients' => null],
    ]);
});

it('lists the email messages a notification uses, the way the System Messages utility does', function (): void {
    Edition::set(Edition::Pro);

    $messageKeys = function (string $url, string $uid): array {
        $keys = [];

        get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use ($uid, &$keys): void {
            $node = collect($page->toArray()['props']['ui']['nodes'] ?? [])->firstWhere('uid', $uid);
            $keys = array_column($node['props']['messages'] ?? [], 'key');
        });

        return $keys;
    };
    $notificationMessages = fn (string $typeHandle): array => $messageKeys(
        route('craft.cp.settings.notifications.edit', ['typeHandle' => $typeHandle]),
        'notification-system-messages',
    );

    expect($notificationMessages('craft:releaseFailed'))->toBe(['cp_notification'])
        ->and($notificationMessages('craft:workflowChangesRequested'))->toBe(['workflow_changes_requested'])
        ->and($messageKeys(route('craft.cp.utilities.show', ['id' => 'system-messages']), 'system-messages'))
        ->toContain('cp_notification', 'comment_mention', 'forgot_password');
});

it('shows each notification’s system message on the Notifications page in Craft Pro', function (): void {
    $summaryMessageKeys = function (): array {
        $keys = [];

        get(route('craft.cp.settings.notifications.index'))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
            $keys = collect($page->toArray()['props']['notifications'])
                ->mapWithKeys(fn (array $summary): array => [$summary['handle'] => $summary['systemMessage']['key'] ?? null])
                ->all();
        });

        return $keys;
    };

    Edition::set(Edition::Pro);

    expect($summaryMessageKeys())->toMatchArray([
        'craft:mention' => 'comment_mention',
        'craft:workflowApproved' => 'workflow_approved',
        'craft:releaseFailed' => 'cp_notification',
    ]);

    // System messages can only be edited in Craft Pro
    Edition::set(Edition::Solo);

    expect(array_filter($summaryMessageKeys()))->toBe([]);
});
