<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Components\Button;
use CraftCms\Cms\Cp\Enums\ButtonVariant;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Settings\EntryTypesController;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withHeaders;

beforeEach(function (): void {
    actingAs(User::find()->one());

    EntryType::factory()->create();
});

function editUrl(): string
{
    return action([EntryTypesController::class, 'edit'], [EntryType::first()->id]);
}

/**
 * A slideout request is any request a CP screen sees as JSON — the convention
 * Craft 5 established and Craft 6 inherited. What changes is the wire format:
 * the Vue client sends `X-Inertia` and gets an Inertia page, the legacy jQuery
 * client doesn't and gets the flat HTML payload.
 */
it('renders a full page when nothing marks the request as a slideout', function (): void {
    get(editUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/entry-types/Edit')
            ->where('screen.mode', 'page'));
});

it('loads screen assets with the initial document', function (): void {
    get(editUrl())
        ->assertOk()
        ->assertSee('/legacy/animationblocker/dist/AnimationBlocker.js', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->missing('headHtml')
            ->missing('bodyHtml'));
});

/**
 * `assertInertia()` isn't usable here: it reads the `page` view data, which
 * only exists on the blade-rendered response. A slideout is always an XHR
 * request, so the page object arrives as the JSON body instead.
 */
function slideoutResponse(): TestResponse
{
    return withHeaders([
        'X-Inertia' => 'true',
        'X-Craft-Container-Id' => 'slideout-1',
    ])->getJson(editUrl());
}

it('renders an Inertia page for a Vue slideout request', function (): void {
    $response = slideoutResponse()->assertOk()->assertHeader('X-Inertia', 'true');

    expect($response->json())
        ->toHaveKeys(['component', 'props', 'url', 'version'])
        // Same component as the full page — that's the whole point.
        ->and($response->json('component'))->toBe('settings/entry-types/Edit')
        ->and($response->json('props.screen.mode'))->toBe('slideout')
        ->and($response->json('props.screen.containerId'))->toBe('slideout-1')
        ->and($response->json('props.screen.namespace'))->toBeString()
        // The blade root view never renders for an XHR response, so the
        // screen's assets have to travel as props.
        ->and($response->json('props'))->toHaveKeys(['headHtml', 'bodyHtml']);
});

it('omits full-page chrome from a slideout', function (): void {
    expect(slideoutResponse()->assertOk()->json('props'))
        ->not->toHaveKey('crumbs')
        ->not->toHaveKey('subnav')
        ->not->toHaveKey('sidebar')
        ->not->toHaveKey('contextMenu');
});

/**
 * The legacy `Craft.CpScreenSlideout` reads these keys directly. Every one of
 * them is load-bearing for the jQuery slideout stack, so this pins the payload
 * shape rather than just spot-checking it.
 */
it('still returns the legacy flat payload when the client is not Inertia', function (): void {
    $response = withHeaders(['X-Craft-Container-Id' => 'slideout-1'])
        ->getJson(editUrl())
        ->assertOk();

    expect(array_keys($response->json()))->toBe([
        'editUrl',
        'namespace',
        'title',
        'notice',
        'tabs',
        'bodyClass',
        'formAttributes',
        'action',
        'extraToolbarItems',
        'submitButtonLabel',
        'actionMenu',
        'content',
        'inertiaPage',
        'inertiaProps',
        'sidebar',
        'errorSummary',
        'headHtml',
        'bodyHtml',
        'deltaNames',
        'initialDeltaValues',
    ]);
});

it('renders the legacy slideout action menu as a craft-action-menu', function (): void {
    $screen = new CpScreenResponse;
    $screen->actionMenuItems(function (): array {
        $id = InputNamespace::namespaceId('action-test');
        HtmlStack::js("document.getElementById('$id').onclick = () => {};");

        return [['id' => 'action-test', 'label' => 'Test action']];
    });
    $request = Request::create('/', server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CRAFT_CONTAINER_ID' => 'slideout-1',
    ]);

    $data = $screen->toResponse($request)->getData(true);
    $id = "{$data['namespace']}-action-test";

    expect($data['actionMenu'])->toStartWith('<craft-action-menu')
        ->not->toContain('menu--disclosure')
        ->toContain('id="'.$id.'"')
        ->and($data['bodyHtml'])->toContain($id);
});

it('gives each slideout its own input namespace', function (): void {
    $namespaceFor = fn (string $containerId) => withHeaders([
        'X-Craft-Container-Id' => $containerId,
    ])->getJson(editUrl())->json('namespace');

    expect($namespaceFor('slideout-1'))->not->toBe($namespaceFor('slideout-2'));
});

it('resolves matching action menu props and HTML once per render', function (): void {
    $calls = 0;
    $prepared = false;
    $screen = new CpScreenResponse;
    $screen->inertiaPage('settings/entry-types/Edit')
        ->prepareScreen(function () use (&$prepared): void {
            $prepared = true;
        })
        ->actionMenuItems(function () use (&$calls, &$prepared): array {
            expect($prepared)->toBeTrue();
            $calls++;
            $id = 'action-'.Str::random(10);
            HtmlStack::js("document.getElementById('$id').onclick = () => {};");

            return [['id' => $id, 'label' => 'Test action']];
        });
    $request = Request::create('/', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html']);

    foreach ([1, 2] as $render) {
        $props = $screen->toResponse($request)->getData(true)['props'];
        $id = $props['actionMenuItems'][0]['id'];
        expect($calls)->toBe($render)
            ->and($props['actionMenu'])->toContain('id="'.$id.'"')
            ->and($props['bodyHtml'])->toContain($id);
    }
});

it('sends the primary action to a full page and a slideout alike', function (array $server): void {
    $screen = new CpScreenResponse;
    $screen->inertiaPage('settings/entry-types/Edit')
        ->primaryAction(Button::make()->label('Apply')->variant(ButtonVariant::Fill));

    $html = $screen->toResponse(Request::create('/', server: $server))->getData(true)['props']['primaryAction'];

    expect($html)->toStartWith('<craft-button')
        ->toContain('type="submit"')
        ->toContain('variant="fill"')
        ->toContain('Apply');
})->with([
    'full page' => [['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html']],
    'slideout' => [[
        'HTTP_X_INERTIA' => 'true',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CRAFT_CONTAINER_ID' => 'slideout-1',
    ]],
]);

function slideoutEditUrlFor(CpScreenResponse $screen, string $url, string $method = 'GET'): ?string
{
    $request = Request::create($url, $method, server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CRAFT_CONTAINER_ID' => 'slideout-1',
    ]);

    return $screen->toResponse($request)->getData(true)['props']['screen']['editUrl'];
}

it('links a slideout to its own URL when the screen sets no edit URL', function (): void {
    $url = Url::cpUrl('settings/things/new', ['foo' => 'bar']);

    expect(slideoutEditUrlFor(new CpScreenResponse, $url))->toBe($url);
});

it('prefers the screen’s own edit URL', function (): void {
    $screen = (new CpScreenResponse)->editUrl('settings/things/5');

    expect(slideoutEditUrlFor($screen, Url::cpUrl('settings/things/new')))
        ->toBe(Url::cpUrl('settings/things/5'));
});

it('gives no edit URL to a slideout that isn’t a standalone page', function (string $url, string $method): void {
    expect(slideoutEditUrlFor(new CpScreenResponse, $url, $method))->toBeNull();
})->with([
    'CP action URL' => [fn () => Url::cpUrl(Cms::config()->routing->actionTrigger.'/elements/edit', ['elementId' => 1]), 'GET'],
    'POST' => [fn () => Url::cpUrl('settings/things/new'), 'POST'],
]);

it('gives the legacy slideout the same fallback', function (): void {
    $url = Url::cpUrl('settings/things/new');
    $request = Request::create($url, server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CRAFT_CONTAINER_ID' => 'slideout-1',
    ]);

    expect((new CpScreenResponse)->toResponse($request)->getData(true)['editUrl'])->toBe($url);
});
