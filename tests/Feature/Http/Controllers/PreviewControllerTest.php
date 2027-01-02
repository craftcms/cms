<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\SessionAuth;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementPreviewTargetsResolving;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Http\Controllers\PreviewController;
use CraftCms\Cms\Http\ElementPreview;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\RouteToken\Model\RouteToken;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs($this->user = User::find()->one());

    $this->entry = Entry::factory()->create();

    SessionAuth::authorize("previewElement:{$this->entry->id}");
});

it('can create a token', function (): void {
    expect(RouteToken::count())->toBe(0);

    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
    ])->assertOk();

    expect(RouteToken::count())->toBe(1);
});

test('elementType is required', function (): void {
    postJson(action([PreviewController::class, 'createToken']), [
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
    ])->assertJsonValidationErrorFor('elementType');
});

test('siteId is required', function (): void {
    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'canonicalId' => $this->entry->id,
    ])->assertJsonValidationErrorFor('siteId');
});

test('canonicalId is required without sourceId', function (): void {
    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
    ])->assertJsonValidationErrorFor('sourceId');

    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'sourceId' => $this->entry->id,
    ])->assertOk();
});

it('redirects to a URL with the pre-generated token', function (): void {
    $token = Str::random(32);
    $redirect = "https://headless.test/preview?uri=foo&token=$token";

    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt("preview:$token:{$this->user->id}"),
        'redirect' => $redirect,
    ])->assertRedirect($redirect);
});

it('redirects from the element editor’s preview links', function (): void {
    Event::listen(function (ElementPreviewTargetsResolving $event): void {
        $event->previewTargets = [['label' => 'Preview', 'url' => 'https://headless.test/preview']];
    });

    $entry = Elements::getElementById($this->entry->id, CraftCms\Cms\Entry\Elements\Entry::class);
    $entry->enabled = false;

    $url = new ElementPreview($entry)->links()[0]['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

    get(action([PreviewController::class, 'createToken'], $params))->assertRedirect($params['redirect']);
    expect(RouteToken::count())->toBe(1);
});

it('rejects redirects to URLs without the pre-generated token', function (bool $withToken): void {
    get(action([PreviewController::class, 'createToken'], array_filter([
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => $withToken ? Crypt::encrypt('preview:'.Str::random(32).":{$this->user->id}") : null,
        'redirect' => 'https://example.test/away',
    ])))->assertBadRequest();

    expect(RouteToken::count())->toBe(0);
})->with([
    'without a pre-generated token' => false,
    'with a pre-generated token' => true,
]);

it('rejects pre-generated tokens signed for another user', function (): void {
    postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt('preview:'.Str::random(32).':'.($this->user->id + 1)),
    ])->assertBadRequest();

    expect(RouteToken::count())->toBe(0);
});

it('rejects other encrypted values as pre-generated tokens', function (): void {
    // Such as a 32-character URL encrypted for a front-end form's redirect input
    $url = 'https://example.test/thanks-done';

    get(action([PreviewController::class, 'createToken'], [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt($url),
        'redirect' => 'https://example.test/away?token='.urlencode($url),
    ]))->assertBadRequest();

    expect(RouteToken::count())->toBe(0);
});

test('preview token targets are not directly routable', function (): void {
    get(ActionRoute::uriForSegments(['preview', 'preview'], false))
        ->assertNotFound();
});

test('it can preview elements', function (): void {
    $token = postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
    ])->json('token');

    $entryId = $this->entry->id;
    Route::get('/', function () use ($entryId): string {
        $entry = Elements::getElementById($entryId, CraftCms\Cms\Entry\Elements\Entry::class);

        return $entry?->previewing ? 'previewing' : 'not previewing';
    });

    get('/?token='.$token)
        ->assertOk()
        ->assertSee('previewing')
        ->assertDontSee('not previewing');
});

it('accepts token params from the query string', function (): void {
    $token = Str::random(32);

    get(action([PreviewController::class, 'createToken'], [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt("preview:$token:{$this->user->id}"),
        'redirect' => "https://example.com?token=$token",
    ]))->assertRedirect("https://example.com?token=$token");
});

it('ignores params that are not part of the token', function (): void {
    $token = Str::random(32);

    get(action([PreviewController::class, 'createToken'], [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt("preview:$token:{$this->user->id}"),
        'redirect' => "https://example.com?token=$token",
        // Control panel URLs carry this; it isn't a token property.
        'site' => 'default',
    ]))->assertRedirect("https://example.com?token=$token");
});

it('reuses a pre-generated token that already exists', function (): void {
    $params = [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt('preview:'.($token = Str::random(32)).":{$this->user->id}"),
    ];

    postJson(action([PreviewController::class, 'createToken']), $params)
        ->assertOk()
        ->assertJson(['token' => $token]);

    get(action([PreviewController::class, 'createToken'], [...$params, 'redirect' => "https://example.com?token=$token"]))
        ->assertRedirect("https://example.com?token=$token");

    expect(RouteToken::count())->toBe(1);
});

it('reuses a pre-generated token that another request created after it looked', function (): void {
    $params = [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt('preview:'.($token = Str::random(32)).":{$this->user->id}"),
    ];

    postJson(action([PreviewController::class, 'createToken']), $params)->assertOk();
    $row = RouteToken::where('token', $token)->firstOrFail()->getAttributes();
    RouteToken::where('token', $token)->delete();

    // Another request creates the token right after this one finds it missing
    $competed = false;
    DB::listen(function (QueryExecuted $query) use (&$competed, $row): void {
        if (! $competed && str_contains($query->sql, 'routetokens') && str_starts_with($query->sql, 'select')) {
            $competed = true;
            DB::table(Table::ROUTETOKENS)->insert(Arr::except($row, 'id'));
        }
    });

    postJson(action([PreviewController::class, 'createToken']), $params)
        ->assertOk()
        ->assertJson(['token' => $token]);

    expect(RouteToken::where('token', $token)->count())->toBe(1);
});

it('keeps a reused token alive, and recreates it once it has expired', function (): void {
    $params = [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt('preview:'.($token = Str::random(32)).":{$this->user->id}"),
    ];

    postJson(action([PreviewController::class, 'createToken']), $params)->assertOk();
    RouteToken::where('token', $token)->update(['expiryDate' => now()->addMinute()]);

    postJson(action([PreviewController::class, 'createToken']), $params)->assertOk();
    expect(RouteToken::where('token', $token)->value('expiryDate'))
        ->toBeGreaterThan(now()->addHour());

    // Expired tokens are deleted once anything resolves a token.
    RouteToken::where('token', $token)->delete();

    postJson(action([PreviewController::class, 'createToken']), $params)
        ->assertOk()
        ->assertJson(['token' => $token]);
    expect(RouteToken::where('token', $token)->count())->toBe(1);
});

it('rejects a pre-generated token that routes somewhere else', function (): void {
    $other = Entry::factory()->create();
    SessionAuth::authorize("previewElement:{$other->id}");

    $params = [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
        'previewToken' => Crypt::encrypt('preview:'.Str::random(32).":{$this->user->id}"),
    ];

    postJson(action([PreviewController::class, 'createToken']), $params)->assertOk();
    postJson(action([PreviewController::class, 'createToken']), [...$params, 'canonicalId' => $other->id])
        ->assertBadRequest();
});

it('treats requests with a preview token as previews, without a preview param', function (): void {
    $token = postJson(action([PreviewController::class, 'createToken']), [
        'elementType' => CraftCms\Cms\Entry\Elements\Entry::class,
        'siteId' => Site::firstOrFail()->id,
        'canonicalId' => $this->entry->id,
    ])->json('token');

    Route::get('/', fn () => request()->isPreview() ? 'is preview' : 'not preview');

    get('/?token='.$token)
        ->assertOk()
        ->assertSee('is preview');
});
