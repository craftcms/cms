<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Conditions\GroupConditionRule;
use CraftCms\Cms\User\Conditions\PermissionConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\Models\UserGroup;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    $this->tool = fn (string $name, array $arguments = []): TestResponse => McpRequest::send($this, 'tools/call', [
        'name' => $name,
        'arguments' => $arguments,
    ])->assertOk();
    $this->operate = fn (string $operation, string $type, array $arguments = []): array => ($this->tool)("configuration_$operation", ['type' => $type, ...$arguments])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');
    $this->fails = fn (string $operation, string $type, array $arguments = []): string => ($this->tool)("configuration_$operation", ['type' => $type, ...$arguments])
        ->assertJsonPath('result.isError', true)
        ->json('result.content.0.text');
});

function savedNotifications(): array
{
    app(ProjectConfig::class)->reset();

    return app(ProjectConfig::class)->get(ProjectConfig::PATH_NOTIFICATIONS) ?? [];
}

it('creates, renames, and deletes notification channels, keeping the notifications routed to them', function (): void {
    ($this->operate)('create', 'notification-channels', ['attributes' => [
        'name' => 'Ops', 'handle' => 'ops', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com'],
    ]]);
    ($this->operate)('update', 'notifications', ['identifier' => ['handle' => 'craft:releaseFailed'], 'attributes' => ['channels' => ['cp', 'ops']]]);

    $renamed = ($this->operate)('update', 'notification-channels', ['identifier' => ['handle' => 'ops'], 'attributes' => ['handle' => 'oncall']]);

    expect($renamed['item'])->toMatchArray([
        'handle' => 'oncall',
        'name' => 'Ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'ops@example.com'],
        'usedBy' => ['craft:releaseFailed'],
    ])
        ->and(savedNotifications()['types']['craft:releaseFailed']['channels'])->toBe(['cp', 'oncall'])
        ->and(($this->fails)('update', 'notification-channels', ['identifier' => ['handle' => 'oncall'], 'attributes' => ['settings' => ['addresses' => 'not an email']]]))
        ->not->toBe('');

    expect(($this->operate)('delete', 'notification-channels', ['identifier' => ['handle' => 'oncall']]))->toBe(['type' => 'notification-channels', 'deleted' => true])
        ->and(savedNotifications()['channels'] ?? [])->toBe([])
        ->and(savedNotifications()['types']['craft:releaseFailed']['channels'])->toBe(['cp']);
});

it('redacts the channel settings their type says hold credentials, and keeps them when sent back redacted', function (): void {
    app(ChannelTypes::class)->extend(
        handle: 'mcpWebhook',
        label: 'Webhook',
        channel: 'mcpWebhook',
        settings: ['url' => 'Webhook URL'],
        message: fn (NotificationMessage $message): string => $message->title,
    );
    $url = 'https://hooks.slack.com/services/T000/B000/secret';

    $created = ($this->operate)('create', 'notification-channels', ['attributes' => [
        'name' => 'Ops Slack', 'handle' => 'opsSlack', 'type' => 'mcpWebhook', 'settings' => ['url' => $url],
    ]]);
    $listed = ($this->operate)('list', 'notification-channels');

    expect($created['item']['settings']['url'])->toBe(str_repeat('•', mb_strlen($url)))
        ->and(json_encode($listed))->not->toContain('hooks.slack.com');

    ($this->operate)('update', 'notification-channels', ['identifier' => ['handle' => 'opsSlack'], 'attributes' => [
        'name' => 'Ops', 'settings' => $created['item']['settings'],
    ]]);
    ($this->operate)('create', 'notification-channels', ['attributes' => [
        'name' => 'Ops inbox', 'handle' => 'opsInbox', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com'],
    ]]);

    expect(savedNotifications()['channels']['opsSlack']['settings']['url'])->toBe($url)
        ->and(($this->operate)('get', 'notification-channels', ['identifier' => ['handle' => 'opsInbox']])['item']['settings'])
        ->toBe(['addresses' => 'ops@example.com']);
});

it('refuses channels with unknown types or reserved handles', function (): void {
    expect(($this->fails)('create', 'notification-channels', ['attributes' => [
        'name' => 'Telegram', 'handle' => 'telegram', 'type' => 'telegram', 'settings' => ['chatId' => '123'],
    ]]))->toContain('Unknown channel type [telegram]')
        ->and(($this->fails)('create', 'notification-channels', ['attributes' => [
            'name' => 'Id', 'handle' => 'id', 'type' => 'emailAddresses', 'settings' => ['addresses' => 'ops@example.com'],
        ]]))->toContain('[id] isn’t a valid channel handle')
        ->and(savedNotifications()['channels'] ?? [])->toBe([]);
});

it('routes notifications, keeping omitted settings and refusing what their kind doesn’t allow', function (): void {
    $editors = UserGroup::factory()->create(['handle' => 'editors']);
    $groupRule = ['class' => GroupConditionRule::class, 'values' => [$editors->uid]];

    $default = ($this->operate)('get', 'notifications', ['identifier' => ['handle' => 'craft:releaseFailed']])['item'];
    $updated = ($this->operate)('update', 'notifications', [
        'identifier' => ['handle' => 'craft:releaseFailed'],
        'attributes' => ['recipientCondition' => ['conditionRules' => [$groupRule]]],
    ])['item'];
    $disabled = ($this->operate)('update', 'notifications', [
        'identifier' => ['handle' => 'craft:releaseFailed'],
        'attributes' => ['enabled' => '$SEND_RELEASE_FAILURES'],
    ])['item'];
    $restored = ($this->operate)('update', 'notifications', [
        'identifier' => ['handle' => 'craft:releaseFailed'],
        'attributes' => ['recipientCondition' => ['conditionRules' => []]],
    ])['item'];

    expect($default)->toMatchArray(['siteWide' => true, 'enabled' => true, 'recipientCondition' => null])
        ->and($default['defaultRecipientCondition']['conditionRules']['rules'][0])->toMatchArray(['class' => PermissionConditionRule::class, 'value' => 'manageReleases'])
        ->and($updated['channels'])->toBe($default['channels'])
        ->and($updated['recipientCondition']['conditionRules']['rules'][0])->toMatchArray($groupRule)
        // Omitting recipientCondition keeps it
        ->and($disabled)->toMatchArray(['enabled' => '$SEND_RELEASE_FAILURES', 'recipientCondition' => $updated['recipientCondition']])
        ->and($restored['recipientCondition'])->toBeNull();

    expect(($this->fails)('update', 'notifications', ['identifier' => ['handle' => 'craft:mention'], 'attributes' => ['recipientCondition' => ['conditionRules' => [$groupRule]]]]))
        ->toBe('The [craft:mention] notification chooses its own recipients.')
        ->and(($this->fails)('create', 'notifications', ['attributes' => ['enabled' => true]]))
        ->toBe('The notifications configuration type doesn’t support create.');

    $conditionSchema = ($this->tool)('condition_schema', ['context' => 'notification-recipients'])->json('result.structuredContent');

    expect($conditionSchema['conditionClass'])->toBe(UserCondition::class)
        ->and(array_column($conditionSchema['rules'], 'class'))->toContain(GroupConditionRule::class, PermissionConditionRule::class);

    $schema = ($this->tool)('configuration_schema', ['type' => 'notifications'])->json('result.structuredContent');

    expect(array_column($schema['operations'], 'operation'))->toBe(['list', 'get', 'update']);
});

it('describes notification channel types and their settings', function (): void {
    $types = ($this->tool)('component_types_list', ['kind' => 'notification-channel'])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent.types');
    $described = ($this->tool)('component_types_get', ['kind' => 'notification-channel', 'type' => 'emailAddresses'])
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect($types)->toContain(['type' => 'emailAddresses', 'name' => 'Email addresses'])
        ->and($described['settingsSchema']['properties'])->toHaveKey('addresses');
});
