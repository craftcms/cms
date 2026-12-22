<?php

declare(strict_types=1);

use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

function customFieldNodeProps(CustomField $element): array
{
    return $element->uiNode(new FieldLayoutElementContext(null, new UiContext, ControlMode::Editable))->props();
}

function fieldWithDefaults(): PlainText
{
    return new PlainText([
        'id' => 1,
        'uid' => 'field-uid',
        'handle' => 'body',
        'name' => 'Body',
        'tip' => 'Default tip.',
        'tipStyle' => 'plain',
        'warning' => 'Default warning.',
    ]);
}

it('falls back to the field’s default tip, tip style and warning', function () {
    $props = customFieldNodeProps(new CustomField(fieldWithDefaults()));

    expect($props['tip'])->toBe('Default tip.')
        ->and($props['tipStyle'])->toBe('plain')
        ->and($props['warning'])->toBe('Default warning.');
});

it('lets the layout element override the field’s default tip, tip style and warning', function () {
    $element = new CustomField(fieldWithDefaults());
    $element->tip = 'Overridden tip.';
    $element->tipStyle = 'info';
    $element->warning = 'Overridden warning.';

    $props = customFieldNodeProps($element);

    // `info` is the node's own default, so it isn't sent.
    expect($props['tip'])->toBe('Overridden tip.')
        ->and($props)->not->toHaveKey('tipStyle')
        ->and($props['warning'])->toBe('Overridden warning.');
});

it('labels the layout element’s blank tip style with the field’s default', function (?string $stored, string $expected) {
    $element = new CustomField(fieldWithDefaults(), ['tipStyle' => $stored]);
    $context = new UiContext(namespace: 'settings');
    $html = app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($element->settingsUi($context), $context));

    expect(new Crawler($html)->filter('select[name="settings[tipStyle]"] option[selected]')->text())
        ->toBe($expected);
})->with([
    'nothing stored' => [null, 'Default (Plain)'],
    'blank stored' => ['', 'Default (Plain)'],
    'info stored' => ['info', 'Info'],
]);

it('ignores and drops saved instructions positions', function () {
    $element = new CustomField(fieldWithDefaults(), ['instructions' => 'Some instructions.', 'instructionsPosition' => 'after']);

    expect(customFieldNodeProps($element))->not->toHaveKey('instructionsPosition')
        ->and($element->toArray())->not->toHaveKey('instructionsPosition');
});
