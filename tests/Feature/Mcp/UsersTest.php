<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);

    $this->call = function (User $actor, string $tool, array $arguments, array $scopes = ['mcp:write']): TestResponse {
        Passport::actingAs($actor, $scopes, 'craft-mcp');

        return McpRequest::send($this, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertOk();
    };
});

it('only lets admins set a user’s photo ID', function (): void {
    $manager = User::factory()->withPermissions(['accessCp', 'accessMcp', 'viewUsers', 'editUsers', 'registerUsers'])->create(['admin' => false]);

    // Saving a user moves their photo into the user photo volume, so the asset must not be chosen freely
    ($this->call)($manager, 'elements_create', [
        'type' => 'users',
        'attributes' => ['username' => 'mcp-photo-create', 'email' => 'mcp-photo-create@example.com', 'photoId' => 1],
    ])
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.text', 'You are not authorized to set restricted user attributes: photoId.');
    expect(UserElement::find()->username('mcp-photo-create')->status(null)->one())->toBeNull();

    ($this->call)($manager, 'elements_create', [
        'type' => 'users',
        'attributes' => ['username' => 'mcp-photo-none', 'email' => 'mcp-photo-none@example.com', 'firstName' => 'Bob'],
    ])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.element.firstName', 'Bob');

    $admin = User::factory()->create(['admin' => true]);
    ($this->call)($admin, 'elements_create', [
        'type' => 'users',
        'attributes' => ['username' => 'mcp-photo-admin', 'email' => 'mcp-photo-admin@example.com', 'photoId' => null],
    ], ['mcp:admin'])
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.element.photoId', null);
});
