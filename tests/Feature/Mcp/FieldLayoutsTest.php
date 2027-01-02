<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\CountryCodeField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LabelField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Mcp\Capabilities\Addresses;
use CraftCms\Cms\Mcp\Capabilities\Elements as ElementCapabilities;
use CraftCms\Cms\Mcp\Capabilities\Users;
use CraftCms\Cms\Mcp\Public\ElementQuery;
use CraftCms\Cms\Mcp\Schema\FieldLayoutConfig;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigPaths;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Models\User;
use Illuminate\Http\Request;

use function Pest\Laravel\actingAs;

it('manages user and address field layouts through their owners', function (): void {
    $userLayout = app(Users::class)->updateFieldLayout([
        'tabs' => [['name' => 'User content', 'elements' => []]],
    ])['fieldLayout'];
    $addressLayout = app(Addresses::class)->updateFieldLayout([
        'tabs' => [['name' => 'Address content', 'elements' => []]],
    ])['fieldLayout'];
    $fetchedUserLayout = app(Users::class)->getFieldLayout()['fieldLayout'];
    $fetchedAddressLayout = app(Addresses::class)->getFieldLayout()['fieldLayout'];
    $userConfig = ProjectConfig::get(sprintf('%s.%s', ProjectConfigPaths::PATH_USER_FIELD_LAYOUTS, $userLayout['uid']));
    $addressConfig = ProjectConfig::get(sprintf('%s.%s', ProjectConfigPaths::PATH_ADDRESS_FIELD_LAYOUTS, $addressLayout['uid']));

    expect($userLayout['config']['tabs'][0]['name'])->toBe('User content')
        ->and($fetchedUserLayout['uid'])->toBe($userLayout['uid'])
        ->and($fetchedUserLayout['config']['tabs'][0]['name'])->toBe('User content')
        ->and($userConfig['tabs'][0]['name'])->toBe('User content')
        ->and($addressLayout['config']['tabs'][0]['name'])->toBe('Address content')
        ->and($fetchedAddressLayout['uid'])->toBe($addressLayout['uid'])
        ->and($fetchedAddressLayout['config']['tabs'][0]['name'])->toBe('Address content')
        ->and($addressConfig['tabs'][0]['name'])->toBe('Address content');
});

it('selects user custom fields while retaining the public account attribute allowlist', function (): void {
    $actor = User::query()->firstOrFail();
    $actor->forceFill(['lastLoginDate' => '2026-10-01 12:00:00', 'invalidLoginCount' => 3])->save();
    actingAs($actor);
    app(Request::class)->setUserResolver(static fn (): User => $actor);
    $field = Field::factory()->create(['handle' => 'profileSummary', 'type' => PlainText::class]);
    Fields::refreshFields();
    $layout = FieldLayout::factory()->forField($field)->create();
    $users = app(Users::class);
    $users->updateFieldLayout($layout->config);
    app(ElementCapabilities::class)->update('users', id: $actor->id, fields: ['profileSummary' => 'A public profile']);

    expect(app(ElementCapabilities::class)->list(McpRequest::context('elements_list'), 'users', ['id' => $actor->id])->structuredContent['elements'][0])->not->toHaveKey('profileSummary')
        ->and(app(ElementCapabilities::class)->list(McpRequest::context('elements_list'), 'users', ['id' => $actor->id], fields: ['profileSummary'])->structuredContent['elements'][0]['profileSummary'])->toBe('A public profile')
        ->and(app(ElementCapabilities::class)->get('users', id: $actor->id)['element']['profileSummary'])->toBe('A public profile');

    app()->instance(Settings::class, new Settings([
        'publicSiteHandles' => [Sites::getPrimarySite()->handle],
        'publicElementTypes' => ['user'],
    ]));
    $user = app(ElementQuery::class)->query('user', ['id' => $actor->id], fields: ['profileSummary', 'admin', 'lastLoginDate', 'invalidLoginCount'])['elements'][0];

    expect($user['profileSummary'])->toBe('A public profile')
        ->and($user)->not->toHaveKeys(['admin', 'lastLoginDate', 'invalidLoginCount']);
});

it('keeps custom field content when a layout update omits layout element UIDs', function (bool $reorderWithExplicitUid): void {
    $actor = User::query()->firstOrFail();
    actingAs($actor);
    app(Request::class)->setUserResolver(static fn (): User => $actor);
    $field = Field::factory()->create(['handle' => 'profileSummary', 'type' => PlainText::class]);
    Fields::refreshFields();
    $first = ['type' => CustomField::class, 'fieldUid' => $field->uid];
    $second = ['type' => CustomField::class, 'fieldUid' => $field->uid, 'handle' => 'secondarySummary'];
    $users = app(Users::class);
    $layout = $users->updateFieldLayout(['tabs' => [['name' => 'Content', 'elements' => [$first, $second]]]])['fieldLayout'];
    app(ElementCapabilities::class)->update('users', id: $actor->id, fields: [
        'profileSummary' => 'First',
        'secondarySummary' => 'Second',
    ]);

    if ($reorderWithExplicitUid) {
        // The UID-less instance comes first, so it must skip the UID the other instance claims.
        $firstUid = array_find($layout['config']['tabs'][0]['elements'], fn (array $element) => ($element['fieldUid'] ?? null) === $field->uid)['uid'];
        $elements = [$second, ['uid' => $firstUid, ...$first]];
    } else {
        $elements = [$first, $second];
    }

    $users->updateFieldLayout(['tabs' => [['name' => 'Content', 'elements' => $elements]]]);
    $user = app(ElementCapabilities::class)->get('users', id: $actor->id)['element'];

    expect($user['profileSummary'])->toBe('First')
        ->and($user['secondarySummary'])->toBe('Second');
})->with([
    'instances in the same order' => [false],
    'reordered, with an explicit UID' => [true],
]);

it('sets field layout tabs’ icons', function (): void {
    $layout = app(Users::class)->updateFieldLayout([
        'tabs' => [
            ['name' => 'Profile', 'icon' => 'user', 'elements' => []],
            ['name' => 'Notes', 'elements' => []],
        ],
    ])['fieldLayout'];
    $fetched = app(Users::class)->getFieldLayout()['fieldLayout'];
    $stored = ProjectConfig::get(sprintf('%s.%s', ProjectConfigPaths::PATH_USER_FIELD_LAYOUTS, $layout['uid']));

    expect($layout['config']['tabs'][0]['icon'])->toBe('user')
        ->and($fetched['config']['tabs'][0]['icon'])->toBe('user')
        ->and($fetched['config']['tabs'][1]['icon'] ?? null)->toBeNull()
        ->and($stored['tabs'][0]['icon'])->toBe('user');
});

it('keeps mandatory native fields in field layout updates', function (): void {
    $layout = app(FieldLayoutConfig::class)->make([
        'tabs' => [['name' => 'Content', 'elements' => [['type' => CountryCodeField::class]]]],
    ], Address::class);

    expect(array_column($layout->getConfig()['tabs'][0]['elements'], 'type'))
        ->toBe([LabelField::class, AddressField::class, CountryCodeField::class]);
});
