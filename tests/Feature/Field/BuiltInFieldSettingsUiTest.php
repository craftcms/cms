<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\ButtonGroup;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Icon;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\RadioButtons;
use CraftCms\Cms\Field\Range;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('resolves and renders built-in field settings UIs', function (string $type): void {
    $field = Fields::createField($type);
    $context = new UiContext(namespace: 'settings', refreshable: true);
    $ui = $field->settingsUi($context);

    expect($ui)->not->toBeNull();

    $payload = app(UiResolver::class)->resolve($ui, $context);

    expect($payload->nodes)->not->toBeEmpty()
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->toBeString()
        ->and(app(UiHtmlRenderer::class)->render($payload))->toBeString();
})->with([
    'addresses' => Addresses::class,
    'assets' => Assets::class,
    'button group' => ButtonGroup::class,
    'checkboxes' => Checkboxes::class,
    'color' => Color::class,
    'content block' => ContentBlock::class,
    'date' => Date::class,
    'dropdown' => Dropdown::class,
    'email' => Email::class,
    'entries' => Entries::class,
    'icon' => Icon::class,
    'lightswitch' => Lightswitch::class,
    'link' => Link::class,
    'markdown' => Markdown::class,
    'matrix' => Matrix::class,
    'money' => Money::class,
    'multi-select' => MultiSelect::class,
    'number' => Number::class,
    'plain text' => PlainText::class,
    'radio buttons' => RadioButtons::class,
    'range' => Range::class,
    'table' => Table::class,
    'time' => Time::class,
    'users' => Users::class,
]);

it('preserves the rel advanced field label markup', function (): void {
    $field = Fields::createField(Link::class);
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $relOption = $crawler->filter('input[value="rel"]')->ancestors()->filter('craft-checkbox')->first();

    expect($relOption->filter('label code')->text())->toBe('rel');
});

it('lists allowed link types and advanced fields in their saved order, and lets them be reordered', function (string $type, array $config, string $path, array $advancedFields): void {
    $field = Fields::createField(['type' => $type, ...$config]);
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $controls = collect(flattenUiNodes(array_map(fn (NodePayload $node): array => $node->jsonSerialize(), $payload->nodes)))
        ->pluck('control')->filter()->keyBy(fn (array $control): string => implode('.', $control['path']));
    $types = $controls["settings.{$path}types"];
    $advanced = $controls["settings.{$path}advancedFields"];

    expect($types['props']['sortable'] ?? false)->toBeTrue()
        ->and(array_slice(array_column($types['props']['options'], 'value'), 0, 3))->toBe(['url', 'tel', 'asset'])
        ->and($advanced['props']['sortable'] ?? false)->toBeTrue()
        ->and(array_column($advanced['props']['options'], 'value'))->toBe($advancedFields);
})->with([
    'link' => [
        Link::class,
        ['types' => ['url', 'tel', 'asset'], 'advancedFields' => ['title', 'urlSuffix']],
        '',
        ['title', 'urlSuffix', 'target', 'class', 'id', 'rel', 'ariaLabel', 'download'],
    ],
    'markdown' => [
        Markdown::class,
        ['linkSettings' => ['types' => ['url', 'tel', 'asset'], 'advancedFields' => ['title', 'urlSuffix']]],
        'linkSettings.',
        ['title', 'urlSuffix'],
    ],
]);

it('submits link settings together at the enclosing settings scope', function (string $type, string $path): void {
    $field = Fields::createField($type);
    $context = new UiContext(namespace: 'settings', refreshable: true);
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $controls = collect(flattenUiNodes(array_map(fn (NodePayload $node): array => $node->jsonSerialize(), $payload->nodes)))
        ->pluck('control')->filter()->keyBy(fn (array $control): string => implode('.', $control['path']));

    expect($controls["settings.{$path}types"]['deltaGroup'])->toBe(['settings'])
        ->and($controls["settings.{$path}showLabelField"]['deltaGroup'])->toBe(['settings'])
        ->and($controls["settings.{$path}advancedFields"]['deltaGroup'])->toBe(['settings'])
        ->and($controls["settings.{$path}typeSettings.url.allowAnchors"]['deltaGroup'])->toBe(['settings']);
})->with([
    'link' => [Link::class, ''],
    'markdown' => [Markdown::class, 'linkSettings.'],
]);

it('leaves out the label field setting when the field does not support it', function (): void {
    $field = new class extends Link
    {
        protected function supportsLinkLabelField(): bool
        {
            return false;
        }
    };
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $paths = collect(flattenUiNodes(array_map(fn (NodePayload $node): array => $node->jsonSerialize(), $payload->nodes)))
        ->pluck('control')->filter()->map(fn (array $control): string => implode('.', $control['path']));

    expect($paths)->toContain('settings.types', 'settings.advancedFields')
        ->not->toContain('settings.showLabelField')
        ->and($field->getRules())->toHaveKeys(['types', 'advancedFields'])
        ->not->toHaveKey('showLabelField');
});
