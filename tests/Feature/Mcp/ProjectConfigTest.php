<?php

declare(strict_types=1);

use CraftCms\Cms\Mcp\Capabilities\ProjectConfig as ProjectConfigCapability;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Json;

it('reads and writes project config through MCP', function () {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set('mcpTest', ['value' => 'configured']);

    $capability = app(ProjectConfigCapability::class);
    $written = $capability->write(force: true);
    $current = $capability->get('mcpTest');
    $external = $capability->get('mcpTest', external: true);
    $status = $capability->status('mcpTest')['status'];

    expect($written)->toBe([
        'written' => true,
        'forced' => true,
        'hadFileWriteIssues' => false,
    ])
        ->and($current['value'])->toBe(['value' => 'configured'])
        ->and($external['value'])->toBe(['value' => 'configured'])
        ->and($status)->toMatchArray([
            'path' => 'mcpTest',
            'externalConfigExists' => true,
            'changesPending' => false,
            'hadFileWriteIssues' => false,
            'schemaVersionsCompatible' => true,
        ]);
});

it('redacts credentials, including environment variable references', function () {
    app(ProjectConfig::class)->set('plugins.mcpTest', [
        'licenseKey' => 'ABCD-1234',
        'settings' => ['apiKey' => 'sk_live_123', 'secretToken' => '$MCP_TEST_TOKEN', 'region' => 'us-east-1'],
    ]);

    $capability = app(ProjectConfigCapability::class);

    expect($capability->get('plugins.mcpTest')['value'])->toEqualCanonicalizing([
        'licenseKey' => '•••••••••',
        'settings' => ['apiKey' => '•••••••••••', 'secretToken' => '•••••••••••••••', 'region' => 'us-east-1'],
    ])
        ->and($capability->get('plugins.mcpTest.settings.apiKey')['value'])->toBe('•••••••••••')
        ->and(Json::encode($capability->status()['status']['appliedChanges']))
        ->not->toContain('sk_live_123')
        ->not->toContain('ABCD-1234')
        ->not->toContain('MCP_TEST_TOKEN');
});

it('redacts notification channel settings their type says hold credentials', function () {
    app(ChannelTypes::class)->extend(
        handle: 'mcpWebhook',
        label: 'Webhook',
        channel: 'mcpWebhook',
        settings: ['url' => 'Webhook URL'],
        message: fn (NotificationMessage $message): string => $message->title,
    );
    $projectConfig = app(ProjectConfig::class);
    $capability = app(ProjectConfigCapability::class);
    $capability->write(force: true);
    $projectConfig->set('notifications.channels.opsSlack', [
        'name' => 'Ops Slack',
        'type' => 'mcpWebhook',
        'settings' => ['url' => 'https://hooks.slack.com/services/T000/B000/secret'],
    ]);

    expect($capability->get('notifications.channels.opsSlack.settings.url')['value'])->toBe(str_repeat('•', 49))
        ->and(Json::encode([
            $capability->get(),
            $capability->get('notifications'),
            $capability->status()['status'],
            $capability->diff(),
            $capability->diff(invert: true),
        ]))->not->toContain('hooks.slack.com')
        ->and($capability->diff()['diff'])->toContain('opsSlack');
});

it('shows rotated channel credentials as changed, and redacts past values by the type they were saved with', function () {
    app(ChannelTypes::class)->extend(
        handle: 'mcpWebhook',
        label: 'Webhook',
        channel: 'mcpWebhook',
        settings: ['url' => 'Webhook URL', 'chatId' => 'Chat ID'],
        message: fn (NotificationMessage $message): string => $message->title,
    );
    $projectConfig = app(ProjectConfig::class);
    $capability = app(ProjectConfigCapability::class);
    $projectConfig->set('notifications.channels.opsSlack', [
        'name' => 'Ops Slack',
        'type' => 'mcpWebhook',
        'settings' => ['url' => 'https://hooks.slack.com/services/T000/B000/secret', 'chatId' => '123456789'],
    ]);
    $capability->write(force: true);
    $projectConfig->set('notifications.channels.opsSlack.settings.url', 'https://hooks.slack.com/services/T000/B000/rotate');

    $diff = $capability->diff()['diff'];

    expect($diff)->toMatch('/^- +•{49}$/mu')
        ->toMatch('/^\+ +•{49}$/mu')
        ->not->toContain('hooks.slack.com')
        ->not->toContain('123456789');

    $projectConfig->set('notifications.channels.opsSlack', [
        'name' => 'Ops',
        'type' => 'emailAddresses',
        'settings' => ['addresses' => 'ops@example.com'],
    ]);

    expect(Json::encode($capability->status()['status']['appliedChanges']))
        ->not->toContain('hooks.slack.com')
        ->toContain('ops@example.com');
});
