<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\Data\ColorData;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Symfony\Component\DomCrawler\Crawler;

it('defaults the GraphQL mode to full data for new fields only', function (): void {
    expect(new Color()->fullGraphqlData)->toBeTrue()
        ->and(new Color(['id' => 1])->fullGraphqlData)->toBeFalse()
        ->and(new Color(['id' => 1, 'graphqlMode' => 'full'])->fullGraphqlData)->toBeTrue()
        ->and(Fields::createField(['type' => Color::class, 'graphqlMode' => 'hex'])->fullGraphqlData)->toBeFalse();
});

it('returns hex strings in hex-only GraphQL mode', function (): void {
    expect(new Color(['fullGraphqlData' => false])->getContentGqlType())->toBe(Type::string());
});

it('returns full color data in full GraphQL mode', function (): void {
    $schema = new Schema([
        'query' => new ObjectType([
            'name' => 'Query',
            'fields' => [
                'color' => [
                    'type' => new Color()->getContentGqlType(),
                    'resolve' => fn () => new ColorData('#0000ff80', 'Blue'),
                ],
            ],
        ]),
    ]);

    $result = GraphQL::executeQuery($schema, <<<'GQL'
{
  color {
    hex
    opaqueHex: hex(withAlpha: false)
    label
    red
    blue
    alpha
    hue
    rgba
    rgbChannels
    hsla
    oklch
    contrastColor
    contrastRatio(with: "#ffffff")
  }
}
GQL)->toArray();

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['color'])->toMatchArray([
            'hex' => '#0000ff80',
            'opaqueHex' => '#0000ff',
            'label' => 'Blue',
            'red' => 0,
            'blue' => 255,
            'alpha' => 0.5,
            'hue' => 240,
            'rgba' => 'rgba(0,0,255,0.5)',
            'rgbChannels' => '0 0 255',
            'hsla' => 'hsla(240,100%,50%,0.5)',
            'oklch' => 'oklch(45.2% 0.3132 264.05 / 0.5)',
            'contrastColor' => '#ffffff',
        ])
        ->and($result['data']['color']['contrastRatio'])->toEqualWithDelta(8.59, 0.005);
});

it('returns HSL data for achromatic colors in GraphQL', function (string $hex, int $lightness): void {
    $schema = new Schema([
        'query' => new ObjectType([
            'name' => 'Query',
            'fields' => [
                'color' => [
                    'type' => new Color()->getContentGqlType(),
                    'resolve' => fn () => new ColorData($hex),
                ],
            ],
        ]),
    ]);

    $result = GraphQL::executeQuery($schema, '{ color { hue saturation lightness hsl hsla } }')->toArray();

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['color'])->toBe([
            'hue' => 0,
            'saturation' => 0,
            'lightness' => $lightness,
            'hsl' => "hsl(0,0%,$lightness%)",
            'hsla' => "hsla(0,0%,$lightness%,1)",
        ]);
})->with([
    'gray' => ['#808080', 50],
    'black' => ['#000000', 0],
    'white' => ['#ffffff', 100],
]);

it('offers opacity in the color picker only when custom alpha is allowed', function (): void {
    $field = new Color(['allowCustomColors' => true, 'allowCustomAlpha' => true]);
    $control = $field->uiControl(new FieldContext('color', $field->normalizeValue('#ff000080', null)));

    expect($control->props()['alpha'] ?? false)->toBeTrue()
        ->and($control->getValue())->toBe('#ff000080')
        ->and($control->inputSchema()['pattern'])->toBe('^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$');

    $field->allowCustomAlpha = false;
    $control = $field->uiControl(new FieldContext('color'));

    expect($control->props()['alpha'] ?? false)->toBeFalse()
        ->and($control->inputSchema()['pattern'])->toBe('^#[0-9a-fA-F]{6}$');
});

it('picks the color from the palette when custom colors aren’t allowed', function (): void {
    $field = new Color([
        'allowCustomColors' => false,
        'palette' => [['color' => '#E5422B', 'label' => 'Craft red'], ['color' => '#2563eb', 'label' => '']],
    ]);
    $control = $field->uiControl(new FieldContext('color', 'E5422B'));
    $context = new UiContext(namespace: 'fields', values: ['fields' => ['color' => 'E5422B']], errors: ['color' => ['Color is invalid.']]);
    $payload = app(UiResolver::class)->resolve(Ui::make([UiField::make('Color', $control)]), $context);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $select = $crawler->filter('craft-select-color');

    expect($control->props())->toMatchArray(['custom' => false, 'presetLabels' => ['#e5422b' => 'Craft red']])
        ->and($control->inputSchema())->toBe(['type' => 'string', 'enum' => ['#e5422b', '#2563eb']])
        ->and($select->attr('colors'))->toBe('["#e5422b","#2563eb"]')
        ->and($select->attr('labels'))->toBe('{"#e5422b":"Craft red"}')
        ->and($select->attr('value'))->toBe('#e5422b')
        ->and($select->attr('invalid'))->not->toBeNull()
        ->and($crawler->filter('craft-input-color'))->toHaveCount(0);
});

it('offers a custom color beside the palette when custom colors are allowed', function (?string $value, string $selected): void {
    $field = new Color(['allowCustomColors' => true, 'palette' => [['color' => '#e5422b', 'label' => 'Craft red']]]);
    $control = $field->uiControl(new FieldContext('color', $value));
    $context = new UiContext(namespace: 'fields', values: ['fields' => ['color' => $value]]);
    $payload = app(UiResolver::class)->resolve(Ui::make([UiField::make('Color', $control)]), $context);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $select = $crawler->filter('craft-select-color');
    $input = $crawler->filter('craft-input-color');

    expect($select->attr('allow-custom'))->not->toBeNull()
        ->and($select->attr('name'))->toBe('fields[color][color]')
        ->and($select->attr('value'))->toBe($selected)
        // "Custom…" reveals the custom color, as a field toggle.
        ->and($select->attr('class'))->toContain('fieldtoggle')
        ->and($select->attr('data-target-prefix').'__custom__')->toBe('#'.$input->attr('id'))
        ->and($input->attr('slot'))->toBe('after')
        ->and(str_contains((string) $input->attr('class'), 'hidden'))->toBe($selected !== '__custom__')
        ->and($input->filter('input')->attr('name'))->toBe('fields[color][custom]')
        // Only a custom color fills it, so it can't post a color the select has moved on from.
        ->and($input->filter('input')->attr('value'))->toBe($selected === '__custom__' ? $value : null)
        ->and($field->normalizeValue(['color' => $selected, 'custom' => $input->filter('input')->attr('value')], null)?->getHex())->toBe($value);
})->with([
    'a palette color' => ['#e5422b', '#e5422b'],
    'another color' => ['#123456', '__custom__'],
    'no color' => [null, '__blank__'],
]);

it('normalizes translucent palette colors', function (): void {
    $field = new Color(['palette' => [['color' => 'F008', 'label' => 'Red'], ['color' => '#00FF00FF', 'label' => 'Green']]]);

    expect(array_column($field->palette, 'color'))->toBe(['#ff000088', '#00ff00'])
        ->and($field->normalizeValue('#ff000088', null)->label)->toBe('Red');
});

it('accepts palettes converted from presets', function (): void {
    $field = new Color(['validateHandleUniqueness' => false, 'name' => 'Color', 'handle' => 'color', 'presets' => ['#ff0000', '#00ff00'], 'defaultColor' => '#00ff00']);

    expect($field->validate())->toBeTrue()
        ->and($field->palette)->toBe([
            ['color' => '#ff0000', 'label' => null, 'default' => false],
            ['color' => '#00ff00', 'label' => null, 'default' => true],
        ]);
});

it('shows the custom opacity setting only when custom colors are allowed', function (bool $allowCustomColors): void {
    app()->instance(GqlSettings::class, new GqlSettings(['enabled' => true]));
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve(new Color(['allowCustomColors' => $allowCustomColors])->settingsUi($context), $context);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter('[name="settings[allowCustomAlpha]"]')->count() > 0)->toBe($allowCustomColors)
        ->and($crawler->filter('[name="settings[graphqlMode]"]')->count())->toBeGreaterThan(0);
})->with([true, false]);

it('names the palette color in its errors', function (): void {
    $field = new Color(['validateHandleUniqueness' => false, 'name' => 'Brand', 'handle' => 'brand', 'palette' => [['color' => 'not-a-color', 'label' => 'Broken']]]);

    $field->validate();

    expect($field->errors()->first('palette.0.color'))->toBe('Color is invalid.');
});
