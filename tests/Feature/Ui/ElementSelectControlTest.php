<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Events\ThumbUrlResolving;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Event;
use Symfony\Component\DomCrawler\Crawler;

it('selects thumbnail modes for each relationship presentation', function (string $viewMode, string $key, string $mode, int $size) {
    $asset = AssetModel::factory()->createElement();
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) {
        $event->url = '/thumbnail.jpg';
    });

    $element = ElementSelect::make('related')->elementType($asset::class)->viewMode($viewMode)
        ->props([$asset->id])['elements'][0];

    expect($element[$key])->toContainTag('craft-thumbnail', ['mode' => $mode, 'sizes' => "calc({$size}rem/16)"]);
    if ($key === 'cardThumbHtml') {
        expect($element['cardContentHtml'])->not->toContainTag('craft-thumbnail')
            ->and($element)->not->toHaveKey('thumbHtml');
    } else {
        expect($element)->not->toHaveKeys(['cardHeaderHtml', 'cardContentHtml', 'cardThumbHtml']);
    }
})->with([
    'list' => ['list', 'thumbHtml', 'fit', 26],
    'inline list' => ['list-inline', 'thumbHtml', 'fit', 26],
    'tiles' => ['thumbs', 'thumbHtml', 'fit', 120],
    'cards' => ['cards', 'cardThumbHtml', 'fit', 120],
    'card grid' => ['cards-grid', 'cardThumbHtml', 'fit', 120],
]);

it('resolves and renders ordered element relationships', function () {
    $first = Entry::factory()->title('First entry')->create();
    $second = Entry::factory()->title('Second entry')->create();
    $ui = Ui::make([
        Field::make('Related entries',
            ElementSelect::make('related')
                ->elementType(EntryElement::class)
                ->selectionLabel('Add an entry'),
        ),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext(
        namespace: 'settings',
        values: ['settings' => ['related' => [$second->id, $first->id]]],
        errors: ['related' => ['Choose valid entries.']],
    ));
    $control = $payload->nodes[0]->control;
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($control->component)->toBe('craft:element-select')
        // Identity only; the payload also carries what the chip's own action
        // menu needs (`url`, `canEdit`, `canCopy`, …), covered separately.
        ->and(array_map(
            fn (array $element): array => array_intersect_key($element, array_flip(['id', 'label', 'siteId'])),
            $control->props['elements'],
        ))->toBe([
            ['id' => $second->id, 'label' => 'Second entry', 'siteId' => 1],
            ['id' => $first->id, 'label' => 'First entry', 'siteId' => 1],
        ])
        ->and($crawler->filter('craft-chip')->each(
            fn (Crawler $chip): ?string => $chip->filter('input')->attr('value'),
        ))->toBe([(string) $second->id, (string) $first->id])
        ->and($crawler->filter('input[name="settings[related][]"]'))->toHaveCount(2)
        ->and($crawler->filter('craft-entry-select-input'))->toHaveCount(1)
        ->and($crawler->text())->toContain('Choose valid entries.');
});

it('displays element relationships without submitting them in non-editable modes', function (ControlMode $mode) {
    $entry = Entry::factory()->title('Related entry')->create();
    $ui = Ui::make([
        Field::make()->control(ElementSelect::make('related')->elementType(EntryElement::class)),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext(
        namespace: 'settings',
        values: ['settings' => ['related' => [$entry->id]]],
        mode: $mode,
    ));
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter('craft-chip'))->toHaveCount(1)
        ->and($crawler->filter('input[name], select[name], textarea[name]'))->toHaveCount(0)
        ->and($crawler->filter('.add'))->toHaveCount(0);
})->with([
    'read-only' => ControlMode::ReadOnly,
    'disabled' => ControlMode::Disabled,
]);

it('keeps current values when picker criteria change', function () {
    $entry = Entry::factory()->title('Existing entry')->create();
    $ui = Ui::make([
        Field::make()->control(
            ElementSelect::make('related')
                ->elementType(EntryElement::class)
                ->criteria(['id' => 999999]),
        ),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext(
        namespace: 'settings',
        values: ['settings' => ['related' => [$entry->id]]],
    ));
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($payload->nodes[0]->control->props['elements'][0]['id'])->toBe($entry->id)
        ->and($crawler->filter("input[value=\"{$entry->id}\"]"))->toHaveCount(1);
});

it('resolves non-empty modern relationship values', function (Closure $createElement) {
    $element = $createElement();
    $ui = Ui::make([
        Field::make()->control(
            ElementSelect::make('related')->elementType($element::class),
        ),
    ]);
    $payload = app(UiResolver::class)->resolve($ui, new UiContext(
        namespace: 'settings',
        values: ['settings' => ['related' => [$element->getId()]]],
    ));

    expect($payload->nodes[0]->control->props['elements'][0]['id'])->toBe($element->getId());
})->with([
    'assets' => fn () => AssetModel::factory()->createElement(['filename' => 'document.pdf', 'kind' => 'pdf']),
    'entries' => fn (): ElementInterface|array|null => EntryElement::find()->id(Entry::factory()->create()->id)->one(),
    'users' => fn () => UserModel::factory()->createElement(),
]);

/**
 * The control's props are serialized to the client, so the resolver rejects
 * anything that isn't a JSON-safe scalar or array. The action descriptors are
 * the easiest place to trip that: an enum case reads naturally in PHP but is an
 * object by the time it gets here.
 */
it('resolves JSON-safe props for every element type', function (Closure $createElement) {
    $this->actingAs(UserModel::first());
    $element = $createElement();
    $ui = Ui::make([
        Field::make()->control(
            ElementSelect::make('related')->elementType($element::class),
        ),
    ]);

    $payload = app(UiResolver::class)->resolve($ui, new UiContext(
        namespace: 'settings',
        values: ['settings' => ['related' => [$element->getId()]]],
    ));

    expect(json_encode($payload->nodes[0]->control->props, JSON_THROW_ON_ERROR))->toBeString();
})->with([
    'assets' => fn () => AssetModel::factory()->createElement(['filename' => 'document.pdf', 'kind' => 'pdf']),
    'entries' => fn (): ElementInterface|array|null => EntryElement::find()->id(Entry::factory()->create()->id)->one(),
    'users' => fn () => UserModel::factory()->createElement(),
]);

it('renders a scalar element selection without changing list selection semantics', function (bool $single) {
    $entry = Entry::factory()->createElement();
    $control = ElementSelect::make('replacement')->elementType(EntryElement::class)->limit(1);
    if ($single) {
        $control->single();
    }

    $value = $single ? $entry->id : [$entry->id];
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Replacement', $control),
    ]), new UiContext(values: ['replacement' => $value]));
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $settings = json_decode($crawler->filter('craft-entry-select-input')->attr('settings'), true);
    $name = $single ? 'replacement' : 'replacement[]';

    expect($payload->values['replacement'])->toBe($value)
        ->and($settings['single'])->toBe($single)
        ->and($settings['limit'])->toBe(1)
        ->and($crawler->filter('craft-field > [slot="input"] craft-entry-select-input'))->toHaveCount(1)
        ->and($crawler->filter("craft-chip input[name=\"{$name}\"]")->attr('value'))->toBe((string) $entry->id);
})->with([false, true]);

it('gives each chip its element’s edit screen', function () {
    $asset = AssetModel::factory()->createElement();

    $element = ElementSelect::make('related')->elementType($asset::class)
        ->props([$asset->id])['elements'][0];

    expect($element['cpEditUrl'])->toBe($asset->getCpEditUrl())
        ->and($element['cpEditUrl'])->not->toBeNull();
});

it('gives each chip its element’s color', function () {
    $entryType = EntryTypeModel::factory()->create(['color' => 'violet']);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    EntryTypes::refreshEntryTypes();
    Sections::refreshSections();
    $entry = Entry::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $asset = AssetModel::factory()->createElement();

    $entryElement = ElementSelect::make('related')->elementType(EntryElement::class)
        ->props([$entry->id])['elements'][0];
    $assetElement = ElementSelect::make('related')->elementType($asset::class)
        ->props([$asset->id])['elements'][0];

    expect($entryElement['color'])->toBe('violet')
        ->and($assetElement['color'])->toBeNull();
});

it('shows statuses on relation cards unless the element has none to show', function (bool $showStatusField) {
    $entryType = EntryTypeModel::factory()->create(['showStatusField' => $showStatusField]);
    $section = Section::factory()->withEntryTypes($entryType)->create();
    EntryTypes::refreshEntryTypes();
    Sections::refreshSections();
    $entry = Entry::factory()->forSection($section)->forEntryType($entryType)->createElement();
    $asset = AssetModel::factory()->createElement();

    $entryCard = ElementSelect::make('related')->elementType(EntryElement::class)->viewMode('cards')
        ->props([$entry->id])['elements'][0]['cardContentHtml'];
    $assetCard = ElementSelect::make('related')->elementType($asset::class)->viewMode('cards')
        ->props([$asset->id])['elements'][0]['cardContentHtml'];

    if ($showStatusField) {
        expect($entryCard)->toContainTag('craft-badge', ['fill' => 'live'])->toContain('>Live</craft-badge>');
    } else {
        expect($entryCard)->not->toContain('<craft-badge');
    }
    // Assets have no statuses.
    expect($assetCard)->not->toContain('<craft-badge');
})->with([
    'Status field shown' => true,
    'Status field hidden' => false,
]);
