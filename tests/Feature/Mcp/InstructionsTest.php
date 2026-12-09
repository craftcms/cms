<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\McpConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions;
use CraftCms\Cms\Mcp\Events\CollectingServerInstructions;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

it('keeps startup instructions brief and delivers full guidance through the admin info tool only', function (Closure $config): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    $siteInstructions = 'Preserve legal notices.'.str_repeat(' Keep required attribution.', 100);
    Cms::config()->mcp($config($siteInstructions));

    Event::listen(CollectingAdminInstructions::class, function (CollectingAdminInstructions $event): void {
        $event->instructions[] = 'Use reviews.list before changing a product.';
        $event->instructions[] = '  ';
    });
    Event::listen(CollectingAdminInstructions::class, function (CollectingAdminInstructions $event): void {
        $event->instructions[] = 'Use reviews.submit to request approval.';
    });

    $brief = McpRequest::send($this, 'server/discover')->assertOk()->json('result.instructions');
    expect(strlen($brief))->toBeLessThanOrEqual(2048)
        ->and($brief)->toContain('info_get')
        ->not->toContain('Preserve legal notices.', 'reviews.list', 'reviews.submit');

    $instructions = McpRequest::send($this, 'tools/call', ['name' => 'info_get'])
        ->assertOk()->assertJsonPath('result.isError', false)
        ->json('result.structuredContent.instructions');

    expect($instructions)->toContain('hardDelete', 'elements_schema')
        ->toEndWith("$siteInstructions\n\nUse reviews.list before changing a product.\n\nUse reviews.submit to request approval.");

    $route = '/_test/public-instructions';
    app()->instance(Settings::class, new Settings(['publicEnabled' => true, 'publicRoute' => $route]));
    app(RouteRegistrar::class)->register();

    $publicInstructions = $this->postJson($route, McpRequest::payload('server/discover'), McpRequest::headers('server/discover'))
        ->assertOk()
        ->json('result.instructions');

    expect($publicInstructions)->toContain('craft_context_get')
        ->not->toContain('Preserve legal notices.', 'reviews.list', 'reviews.submit');

    Route::getCurrentRoute()->flushController();
    $this->postJson($route, McpRequest::payload('tools/call', ['name' => 'info_get']), McpRequest::headers('tools/call', 'info_get'))
        ->assertBadRequest()->assertJsonPath('error.message', 'Tool not found: "info_get".');
})->with([
    'array config' => [fn (string $instructions): array => ['instructions' => $instructions]],
    'JSON config' => [fn (string $instructions): string => Json::encode(['instructions' => $instructions])],
    'fluent config' => [fn (string $instructions): McpConfig => McpConfig::create()->instructions($instructions)],
]);

it('includes registered plugin element references in the admin info guidance', function (): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

    $type = new class extends Entry
    {
        public static function refHandle(): string
        {
            return 'product';
        }
    };
    app(ElementTypes::class)->register($type::class);

    $instructions = McpRequest::send($this, 'tools/call', ['name' => 'info_get'])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.instructions');

    expect($instructions)->toContain('hardDelete', 'product: `'.$type::class.'`');
});

it('tells clients which features need a higher Craft edition', function (Edition $edition, bool $listed): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
    Edition::set($edition);

    $instructions = McpRequest::send($this, 'tools/call', ['name' => 'info_get'])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.instructions');

    if ($listed) {
        expect($instructions)->toContain('This site runs Craft Team.', '- Releases (Craft Pro): releases_*', '- Editorial workflows (Craft Pro)');
    } else {
        expect($instructions)->not->toContain('need a higher edition');
    }
})->with([
    'Team' => [Edition::Team, true],
    'Pro' => [Edition::Pro, false],
]);

it('adds plugin guidance to the startup instructions, and points users to info_get, or to guidance_get without control panel access', function (bool $accessCp): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $user = User::query()->firstOrFail();
    $user->admin = false;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, $accessCp ? ['accessCp', 'accessMcp'] : ['accessMcp']);
    Passport::actingAs($user, ['mcp:read'], 'craft-mcp');

    Event::listen(CollectingServerInstructions::class, function (CollectingServerInstructions $event): void {
        $event->instructions[] = 'Use reviews.list to find product reviews.';
    });

    $brief = McpRequest::send($this, 'server/discover')->assertOk()->json('result.instructions');

    expect($brief)->toEndWith("\n\nUse reviews.list to find product reviews.");
    $accessCp
        ? expect($brief)->toContain('info_get')->not->toContain('guidance_get')
        : expect($brief)->toContain('guidance_get')->not->toContain('info_get');
})->with(['with control panel access' => true, 'without control panel access' => false]);

it('sends the configured server instructions to every user when they connect, before plugin additions', function (bool $accessCp): void {
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    $user = User::query()->firstOrFail();
    $user->admin = false;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, $accessCp ? ['accessCp', 'accessMcp'] : ['accessMcp']);
    Passport::actingAs($user, ['mcp:read'], 'craft-mcp');
    Cms::config()->mcp(McpConfig::create()
        ->instructions('Internal editorial notes.')
        ->serverInstructions(' Content is in Norwegian. '));

    Event::listen(CollectingServerInstructions::class, function (CollectingServerInstructions $event): void {
        $event->instructions[] = 'Start with account.get.';
    });

    expect(McpRequest::send($this, 'server/discover')->assertOk()->json('result.instructions'))
        ->toEndWith("authorization.\n\nContent is in Norwegian.\n\nStart with account.get.")
        ->not->toContain('Internal editorial notes.');
})->with(['with control panel access' => true, 'without control panel access' => false]);
