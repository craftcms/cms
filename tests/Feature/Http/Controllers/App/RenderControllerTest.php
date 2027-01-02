<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Data\Volume as VolumeData;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Cp\Enums\Appearance;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Entry\Data\EntryType as EntryTypeData;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Http\Controllers\App\RenderController;
use CraftCms\Cms\Http\Controllers\RelationalFieldsController;
use CraftCms\Cms\Http\Middleware\SendBroadcasts;
use CraftCms\Cms\Markdown\Markdown as MarkdownService;
use CraftCms\Cms\Section\Data\Section as SectionData;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\Fluent\AssertableJson;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

test('render elements validates required payload', function (): void {
    postJson(action([RenderController::class, 'elements']))
        ->assertJsonValidationErrors(['elements']);
});

test('render elements rejects invalid element ids', function (): void {
    postJson(action([RenderController::class, 'elements']), [
        'elements' => [
            [
                'type' => Entry::class,
                'id' => 'not-an-id',
                'siteId' => 1,
                'instances' => [[]],
            ],
        ],
    ])->assertBadRequest();
});

test('render elements returns chip html for entries', function (): void {
    $entry = EntryModel::factory()->create();

    $response = postJson(action([RenderController::class, 'elements']), [
        'elements' => [
            [
                'type' => Entry::class,
                'id' => $entry->id,
                'siteId' => Sites::getPrimarySite()->id,
                'instances' => [
                    'default' => [
                        'ui' => 'chip',
                    ],
                ],
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath("elements.{$entry->id}.default", fn (string $html) => str_contains($html, 'chip') && str_contains($html, (string) $entry->id));
});

test('re-rendered chips keep their appearance', function (): void {
    $entry = EntryModel::factory()->create();
    $element = Entry::find()->id($entry->id)->status(null)->one();

    $chip = new Crawler(app(ElementHtml::class)->elementChipHtml($element, [
        'appearance' => Appearance::Plain->value,
    ]))->filter('craft-chip');

    $response = postJson(action([RenderController::class, 'elements']), [
        'elements' => [
            [
                'type' => Entry::class,
                'id' => $entry->id,
                'siteId' => $chip->attr('data-site-id'),
                'instances' => [Json::decode($chip->attr('data-settings'))],
            ],
        ],
    ])->assertOk();

    expect(new Crawler($response->json("elements.{$entry->id}.0"))->filter('craft-chip')->attr('appearance'))
        ->toBe('plain');
});

test('rendered nested element cards include the nested actions for their owner', function (): void {
    $address = createOwnedAddress();

    postJson(action([RenderController::class, 'elements']), [
        'elements' => [
            [
                'type' => Address::class,
                'id' => $address->id,
                'siteId' => $address->siteId,
                'ownerId' => auth()->id(),
                'instances' => [
                    ['context' => 'field', 'ui' => 'card', 'showActionMenu' => true, 'sortable' => true],
                ],
            ],
        ],
    ])
        ->assertOk()
        ->assertJsonPath(
            "elements.{$address->id}.0",
            fn (string $html) => str_contains($html, 'data-move-forward-action')
                && str_contains($html, 'data-move-backward-action')
                && str_contains($html, 'data-duplicate-action')
                && str_contains($html, 'data-delete-action'),
        );
});

test('client-supplied configs cannot request the nested actions without ownership', function (): void {
    $address = createOwnedAddress();

    postJson(action([RenderController::class, 'elements']), [
        'elements' => [
            [
                'type' => Address::class,
                'id' => $address->id,
                'siteId' => $address->siteId,
                // no ownerId — and an attempt to force the flag from the client
                'instances' => [
                    [
                        'context' => 'field',
                        'ui' => 'card',
                        'showActionMenu' => true,
                        'showNestedActions' => true,
                    ],
                ],
            ],
        ],
    ])
        ->assertOk()
        ->assertJsonPath(
            "elements.{$address->id}.0",
            fn (string $html) => ! str_contains($html, 'data-duplicate-action') && ! str_contains($html, 'data-delete-action'),
        );
});

function createOwnedAddress(): Address
{
    $address = new Address([
        'ownerId' => auth()->id(),
        'title' => 'Home',
        'countryCode' => 'US',
        'addressLine1' => '123 Fake Street',
        'locality' => 'San Francisco',
        'administrativeArea' => 'CA',
        'postalCode' => '94107',
    ]);
    app(Elements::class)->saveElement($address);

    return $address;
}

test('render components validates required payload', function (): void {
    postJson(action([RenderController::class, 'components']))
        ->assertJsonValidationErrors(['components']);
});

test('render components requires a menu ID for menu items', function (): void {
    postJson(action([RenderController::class, 'components']), [
        'components' => [
            ['type' => SectionData::class, 'id' => Section::factory()->create()->getKey(), 'instances' => [[]]],
        ],
        'withMenuItems' => true,
    ])->assertJsonValidationErrors('menuId');
});

test('render components refreshes a field after its type changes', function (): void {
    $field = new PlainText(['name' => 'Summary', 'handle' => 'summary']);
    Fields::saveField($field);

    $html = postJson(action([RenderController::class, 'components']), [
        'components' => [
            ['type' => Number::class, 'id' => $field->id, 'instances' => [[]]],
        ],
    ])->assertOk()->json('components.'.Number::class.'.'.$field->id.'.0');

    $chip = new Crawler($html)->filter('craft-chip');
    expect($chip->attr('data-type'))->toBe(PlainText::class);
});

test('render components skips unresolved component types', function (): void {
    $response = postJson(action([RenderController::class, 'components']), [
        'components' => [
            [
                'type' => SectionData::class,
                'id' => 99999,
                'instances' => [[]],
            ],
        ],
        'withMenuItems' => true,
        'menuId' => 'sections-menu',
    ]);

    $response->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json
            ->where('components', [])
            ->where('menuItems', [])
            ->etc()
        );
});

test('render components returns chip and menu item html for sections', function (array $order): void {
    $sections = collect(['Articles', 'News'])->map(fn (string $name) => Section::factory()->create([
        'name' => $name,
        'handle' => strtolower($name),
    ]));
    $baseComponents = $sections->map(fn (Section $section) => SectionData::get($section->id));
    $instances = [
        ['showHandle' => true, 'overrides' => ['name' => 'Custom label']],
        ['showHandle' => true],
        ['showHandle' => true, 'overrides' => ['id' => 12345]],
    ];
    $orderedInstances = array_map(fn (int $index) => $instances[$index], $order);

    $response = postJson(action([RenderController::class, 'components']), [
        'components' => $sections->map(fn (Section $section) => [
            'type' => SectionData::class,
            'id' => $section->id,
            'instances' => $orderedInstances,
        ])->all(),
        'withMenuItems' => true,
        'menuId' => 'sections-menu',
    ])->assertOk();

    foreach ($sections as $index => $section) {
        foreach ($orderedInstances as $position => $instance) {
            $html = $response->json('components.'.SectionData::class.'.'.$section->id.'.'.$position);
            $chip = new Crawler($html)->filter('craft-chip');
            expect($chip->attr('data-label'))->toBe($instance['overrides']['name'] ?? $section->name);
            expect($chip->attr('data-id'))->toBe((string) $section->id);
        }

        $menu = $response->json('menuItems.'.SectionData::class.'.'.$section->id);
        expect($menu)->toContain($section->name)->not->toContain('Custom label');
        expect($menu)->toContain('data-id="'.$section->id.'"');
        expect($baseComponents[$index]->name)->toBe($section->name);
        expect($baseComponents[$index]->id)->toBe($section->id);
        expect(SectionData::get($section->id))->toBe($baseComponents[$index]);
    }
})->with([
    'label then unmodified then ID' => [[0, 1, 2]],
    'ID then label then unmodified' => [[2, 0, 1]],
]);

test('render components ignores overrides other than the name, handle, and description', function (): void {
    $entryType = EntryType::factory()->create(['icon' => 'house']);

    $html = postJson(action([RenderController::class, 'components']), [
        'components' => [
            [
                'type' => EntryTypeData::class,
                'id' => $entryType->id,
                'instances' => [['overrides' => ['name' => 'Custom label', 'icon' => 'ftp://example.com/icon.svg']]],
            ],
        ],
    ])->assertOk()->json('components.'.EntryTypeData::class.'.'.$entryType->id.'.0');

    $chip = new Crawler($html)->filter('craft-chip');
    expect($chip->attr('data-label'))->toBe('Custom label')
        ->and($chip->filter('craft-icon[slot="icon"]')->attr('name'))->toBe('house');
});

test('render components returns a volume chip', function (): void {
    $id = Volume::factory()->create(['name' => 'Photos'])->getKey();

    $html = postJson(action([RenderController::class, 'components']), [
        'components' => [
            ['type' => VolumeData::class, 'id' => $id, 'instances' => [[]]],
        ],
    ])->assertOk()->json('components.'.VolumeData::class.'.'.$id.'.0');

    $chip = new Crawler($html)->filter('craft-chip');
    expect($chip->attr('data-label'))->toBe('Photos')
        ->and($chip->attr('data-id'))->toBe((string) $id);
});

test('render components rejects types that are not chippable', function (string $type): void {
    postJson(action([RenderController::class, 'components']), [
        'components' => [
            [
                'type' => $type,
                'id' => 'foo',
                'instances' => [[]],
            ],
        ],
    ])->assertBadRequest();
})->with([
    'class with a static get() method' => [Session::class],
    'interface extending Chippable' => [FieldInterface::class],
]);

test('render markdown validates required flavor', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '**bold**',
    ])->assertJsonValidationErrors(['flavor']);
});

test('render markdown rejects invalid flavors', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '**bold**',
        'flavor' => MarkdownService::FLAVOR_PRE_ENCODED,
    ])->assertJsonValidationErrors(['flavor']);
});

test('render markdown returns html using the requested flavor', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => "line one\nline two",
        'flavor' => MarkdownService::FLAVOR_GFM_COMMENT,
    ])->assertExactJson([
        'html' => "<p>line one<br>\nline two</p>\n",
    ]);
});

test('render markdown can return inline-only html', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '**bold**',
        'flavor' => MarkdownService::FLAVOR_GFM,
        'inlineOnly' => true,
    ])->assertExactJson([
        'html' => '<strong>bold</strong>',
    ]);
});

test('render markdown encodes markdown before parsing', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '<b>**bold**</b>',
        'flavor' => MarkdownService::FLAVOR_GFM,
        'encode' => true,
    ])->assertExactJson([
        'html' => "<p>&lt;b&gt;<strong>bold</strong>&lt;/b&gt;</p>\n",
    ]);
});

test('render markdown sanitizes preview html when requested', function (): void {
    HtmlSanitizers::extend('paragraphs-only', new HtmlSanitizer(
        (new HtmlSanitizerConfig)->allowElement('p')
    ));

    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '<p onclick="bad()">Hi</p><h1>Heading</h1>',
        'flavor' => MarkdownService::FLAVOR_GFM,
        'sanitizeHtml' => true,
        'htmlSanitizer' => 'paragraphs-only',
    ])->assertExactJson([
        'html' => "<p>Hi</p>\n",
    ]);
});

test('render markdown uses the field’s html sanitizer settings', function (): void {
    HtmlSanitizers::extend('paragraphs-only', ['allow_elements' => ['p' => []]]);
    $field = new MarkdownField([
        'name' => 'Body',
        'handle' => 'previewBody',
        'htmlSanitizer' => 'paragraphs-only',
        'htmlSanitizerInputLimit' => 30_000,
    ]);
    Fields::saveField($field);
    $markdown = '# Heading'."\n\n".str_repeat("Café\n\n", 2000).'The end';

    $html = postJson(action([RenderController::class, 'markdown']), [
        'markdown' => $markdown,
        'flavor' => MarkdownService::FLAVOR_GFM,
        'sanitizeHtml' => false,
        'fieldId' => $field->id,
    ])->assertOk()->json('html');

    expect($html)->not->toContain('<h1>')
        ->and(str_ends_with($html, "<p>The end</p>\n"))->toBeTrue();
});

test('render markdown sanitizes previews of fields that don’t sanitize when requested', function (): void {
    $field = new MarkdownField([
        'name' => 'Body',
        'handle' => 'unsanitizedBody',
        'sanitizeHtml' => false,
    ]);
    Fields::saveField($field);

    $html = postJson(action([RenderController::class, 'markdown']), [
        'markdown' => '<img src="/x.png" onerror="alert(1)">',
        'flavor' => MarkdownService::FLAVOR_GFM,
        'sanitizeHtml' => true,
        'fieldId' => $field->id,
    ])->assertOk()->json('html');
    $image = new Crawler($html)->filter('img');

    expect($image->count())->toBe(1)
        ->and($image->attr('src'))->toBe('/x.png')
        ->and($image->attr('onerror'))->toBeNull();
});

test('render markdown renders GFM tables', function (): void {
    postJson(action([RenderController::class, 'markdown']), [
        'markdown' => "## Heading\n\n| A | B |\n| - | - |\n| 1 | 2 |",
        'flavor' => MarkdownService::FLAVOR_GFM,
    ])->assertExactJson([
        'html' => "<h2>Heading</h2>\n<table>\n<thead>\n<tr>\n<th>A</th>\n<th>B</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>1</td>\n<td>2</td>\n</tr>\n</tbody>\n</table>\n",
    ]);
});

test('refetching elements leaves messages and broadcasts queued for the next page', function (array $action, Closure $body): void {
    $entry = EntryModel::factory()->create();
    Route::middleware('web')->post('/test-save', function (): RedirectResponse {
        request()->attributes->set('isCpRequest', true);
        Flash::success('Entry saved.');
        session()->broadcastToJs(['event' => 'saveElement', 'id' => 1]);

        return back();
    });
    Route::middleware('web')->get('/test-next-page', fn () => ['messages' => Flash::all(), 'broadcasts' => session()->getBroadcasts()]);

    // Pages refetch an element's chips as soon as they hear it was saved, which can be before the save's redirect lands
    post('/test-save')->assertRedirect();
    // Broadcasting the save from here would refetch the chips, and send it again, as it stays queued
    postJson(action($action), $body($entry->id))->assertOk()->assertHeaderMissing(SendBroadcasts::HEADER);

    get('/test-next-page')
        ->assertJsonPath('messages.0.message', 'Entry saved.')
        ->assertJsonPath('broadcasts', [['event' => 'saveElement', 'id' => 1]]);
})->with([
    'chips rendered by the server' => [[RenderController::class, 'elements'], fn (int $id) => [
        'elements' => [['type' => Entry::class, 'id' => $id, 'siteId' => Sites::getPrimarySite()->id, 'instances' => [[]]]],
    ]],
    'chips drawn by relation fields' => [[RelationalFieldsController::class, 'structuredElements'], fn (int $id) => [
        'elementType' => Entry::class,
        'elementIds' => [$id],
    ]],
]);
