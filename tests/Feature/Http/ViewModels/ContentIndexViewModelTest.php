<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Events\ElementAuthorizing;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\ElementHtmlAttributesResolving;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\ElementTypeIndexViewModel;
use CraftCms\Cms\Http\ViewModels\EntryIndexViewModel;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;

it('rechecks entry permissions when rendering the same row again', function (): void {
    actingAs(User::findOne());
    $type = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($type)->create();
    Section::factory()->withEntryTypes($type)->create();
    $entry = Entry::factory()->forSection($section)->forEntryType($type)->createElement();
    $url = route('craft.cp.content.index', ['page' => 'entries', 'viewMode' => 'table']);
    $index = new EntryIndexViewModel(ElementIndexRequest::create($url)->setContainer(app()), 'entries', $section->handle);

    $row = $index->data()[0];
    $chip = new Crawler($row['title'])->filter('craft-chip');
    expect($row['id'])->toBe($entry->id)
        ->and($row['inlineEditable'])->toBeTrue()
        ->and($row['capabilities']['movable'])->toBeTrue()
        ->and($chip->attr('data-movable'))->not->toBeNull()
        ->and($chip->attr('data-savable'))->not->toBeNull()
        ->and($chip->attr('data-cp-url'))->toBe($entry->getCpEditUrl());

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($entry): void {
        if ($event->element->id === $entry->id && in_array($event->ability, ['save', 'move'], true)) {
            $event->deny();
        }
    });

    $row = $index->data()[0];
    $chip = new Crawler($row['title'])->filter('craft-chip');
    expect($row)->not->toHaveKey('inlineEditable')
        ->and($row['capabilities']['movable'])->toBeFalse()
        ->and($chip->attr('data-movable'))->toBeNull()
        ->and($chip->attr('data-savable'))->toBeNull()
        ->and($chip->filter('cplink')->attr('href'))->toBe($row['cpEditUrl']);

    Event::listen(ElementHtmlAttributesResolving::class, function (ElementHtmlAttributesResolving $event) use ($entry): void {
        if ($event->element->id === $entry->id) {
            $event->htmlAttributes['data']['movable'] = true;
        }
    });

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($entry): void {
        if ($event->element->id === $entry->id && $event->ability === 'view') {
            $event->deny();
        }
    });

    $row = $index->data()[0];
    $chip = new Crawler($row['title'])->filter('craft-chip');
    expect($row['cpEditUrl'])->toBeNull()
        ->and($row['capabilities']['movable'])->toBeFalse()
        ->and($chip->attr('data-movable'))->not->toBeNull()
        ->and($chip->attr('data-cp-url'))->toBeNull()
        ->and($chip->filter('cplink'))->toHaveCount(0);
});

it('lists statuses defined with a label and color in the status menu by their label and color', function (): void {
    actingAs(User::findOne());

    $options = collect(new ElementTypeIndexViewModel(
        TestCustomStatusesElement::class,
        ElementIndexRequest::create('/admin/test')->setContainer(app()),
    )->statusOptions())->keyBy('value');

    expect($options['archived'])->toBe(['label' => 'Archived', 'value' => 'archived', 'color' => 'red'])
        ->and($options['enabled'])->toBe(['label' => 'Enabled', 'value' => 'enabled']);
});

it('reloads every prop on a filter change except those marked as unaffected by filters', function (): void {
    actingAs(User::findOne());

    $filterProps = new TestFilterPropsIndexViewModel(
        TestCustomStatusesElement::class,
        ElementIndexRequest::create('/admin/test')->setContainer(app()),
    )->filterProps();

    expect($filterProps)->toContain('data', 'pagination', 'actions', 'search', 'status', 'queue', 'pluginProp')
        ->and(array_intersect($filterProps, ['sourceNavItems', 'crumbs', 'sites', 'exporters', 'title', 'filterProps']))->toBe([]);
});

class TestFilterPropsIndexViewModel extends ElementTypeIndexViewModel
{
    public function pluginProp(): string
    {
        return '';
    }

    public function title(): string
    {
        return 'Overridden';
    }
}

class TestCustomStatusesElement extends Element
{
    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            'enabled' => 'Enabled',
            'archived' => ['label' => 'Archived', 'color' => Color::Red],
        ];
    }
}
