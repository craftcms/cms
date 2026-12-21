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
        'instructionsPosition' => 'after',
        'tip' => 'Default tip.',
        'warning' => 'Default warning.',
    ]);
}

it('falls back to the field’s default instructions position, tip and warning', function () {
    $props = customFieldNodeProps(new CustomField(fieldWithDefaults()));

    expect($props['instructionsPosition'])->toBe('after')
        ->and($props['tip'])->toBe('Default tip.')
        ->and($props['warning'])->toBe('Default warning.');
});

it('lets the layout element override the field’s default instructions position, tip and warning', function () {
    $element = new CustomField(fieldWithDefaults());
    $element->instructionsPosition = 'before';
    $element->tip = 'Overridden tip.';
    $element->warning = 'Overridden warning.';

    $props = customFieldNodeProps($element);

    // `before` is the node's own default, so it isn't sent.
    expect($props)->not->toHaveKey('instructionsPosition')
        ->and($props['tip'])->toBe('Overridden tip.')
        ->and($props['warning'])->toBe('Overridden warning.');
});

it('labels the layout element’s blank instructions position with the field’s default', function (?string $stored, string $expected) {
    $element = new CustomField(fieldWithDefaults(), ['instructionsPosition' => $stored]);
    $context = new UiContext(namespace: 'settings');
    $html = app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve($element->settingsUi($context), $context));

    expect(new Crawler($html)->filter('select[name="settings[instructionsPosition]"] option[selected]')->text())
        ->toBe($expected);
})->with([
    'nothing stored' => [null, 'Default (After the input)'],
    'blank stored' => ['', 'Default (After the input)'],
    'before stored' => ['before', 'Before the input'],
]);
