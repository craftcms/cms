<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy;

use craft\base\ConfigurableComponent;
use craft\base\ConfigurableComponentInterface;
use craft\base\Event as YiiEvent;
use craft\base\FieldInterface;
use craft\base\FieldLayoutElement as LegacyFieldLayoutElement;
use craft\base\Plugin as LegacyPlugin;
use craft\fields\Addresses;
use craft\fields\Assets;
use craft\fields\BaseOptionsField;
use craft\fields\BaseRelationField;
use craft\fields\ButtonGroup;
use craft\fields\Categories;
use craft\fields\Checkboxes;
use craft\fields\Color;
use craft\fields\ContentBlock;
use craft\fields\Country;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Email;
use craft\fields\Entries;
use craft\fields\Icon;
use craft\fields\Json;
use craft\fields\Lightswitch;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\MissingField;
use craft\fields\Money;
use craft\fields\MultiSelect;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\fields\RadioButtons;
use craft\fields\Range;
use craft\fields\Table;
use craft\fields\Tags;
use craft\fields\Time;
use craft\fields\Url;
use craft\fields\Users;
use craft\models\FieldLayout as LegacyFieldLayout;
use craft\models\FieldLayoutForm;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Ui\Controls\Color as ColorControl;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiControlTypes;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiNodeTypes;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Yii2Adapter\Field\Field as LegacyField;
use CraftCms\Yii2Adapter\Ui\Contracts\LegacySettingsComponent as LegacySettingsContract;
use CraftCms\Yii2Adapter\Ui\Controls\LegacyHtmlControl;
use CraftCms\Yii2Adapter\Ui\Enums\LegacyHtmlMode;
use CraftCms\Yii2Adapter\Ui\LegacyHtml;
use CraftCms\Yii2Adapter\Ui\Nodes\LegacyHtmlField;
use DateTime;
use Mockery;
use Override;
use Symfony\Component\DomCrawler\Crawler;

class LegacyHookField extends LegacyField
{
    #[Override]
    public function getInputHtml(mixed $value, ?ElementInterface $element): string
    {
        return sprintf('<input name="%s" value="editable">', $this->handle);
    }

    #[Override]
    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        return '<span data-static>static</span>';
    }
}

class LegacyInlineHookField extends PlainText
{
    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        HtmlStack::js('window.inlineHookLoaded = true;');

        return '<input name="body" value="' . ($inline ? 'Inline editor' : 'Full editor') . '">';
    }
}

class InlineHtmlOverrideField extends PlainText
{
    public function getInlineInputHtml(mixed $value, ?ElementInterface $element): string
    {
        return '<input name="body" value="Plugin inline">';
    }
}

class InlineProtectedHtmlOverrideField extends PlainText
{
    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        return '<input name="body" value="' . ($inline ? 'Plugin inline' : 'Full editor') . '">';
    }
}

class LegacySettingsComponent extends ConfigurableComponent
{
    #[Override]
    public function getSettingsHtml(): string
    {
        return '<input name="apiKey" value="secret">';
    }
}

class LegacySettingsPlugin extends LegacyPlugin
{
    #[Override]
    protected function settingsHtml(): string
    {
        return '<input name="apiKey" value="secret">';
    }
}

function legacyHookLayoutElement(string $uid = 'legacy-element'): LegacyFieldLayoutElement
{
    if (!class_exists(LegacyHookLayoutElement::class, false)) {
        class LegacyHookLayoutElement extends LegacyFieldLayoutElement
        {
            #[Override]
            public function selectorHtml(): string
            {
                return 'Legacy element';
            }

            #[Override]
            public function formHtml(?ElementInterface $element = null, bool $static = false): string
            {
                HtmlStack::css('.legacy-layout { color: red; }');
                $titleId = InputNamespace::namespaceId('title');
                HtmlStack::js("window.legacyLayout = '#{$titleId}';");

                return sprintf(
                    '<input id="title" name="title" value="Draft"><input name="meta[slug]" value="draft"><span data-static="%s"></span>',
                    $static ? 'true' : 'false',
                );
            }
        }
    }

    return new LegacyHookLayoutElement(['uid' => $uid]);
}

it('registers its private UI types', function(): void {
    expect(app(UiNodeTypes::class)->types()->contains(LegacyHtmlField::class))->toBeTrue()
        ->and(app(UiControlTypes::class)->types()->contains(LegacyHtmlControl::class))->toBeTrue();
});

it('captures inline field hooks with their namespace and assets', function(): void {
    $field = new LegacyInlineHookField(['handle' => 'body']);
    $control = $field->uiControl(new FieldContext(
        path: 'body',
        ui: new UiContext(namespace: ['index', 'element-42', 'fields']),
        inline: true,
    ));
    $props = $control->props();
    $input = new Crawler($props['fragment']['html'])->filter('input');

    expect($control)->toBeInstanceOf(LegacyHtmlControl::class)
        ->and($input->attr('name'))->toBe('index[element-42][fields][body]')
        ->and($input->attr('value'))->toBe('Inline editor')
        ->and($props['fragment']['bodyHtml'])->toContain('window.inlineHookLoaded = true;');
});

it('preserves public and protected custom field HTML hooks through inline UI rendering', function(string $type): void {
    $field = new $type(['handle' => 'body', 'uid' => 'inline-field']);
    $layoutElement = Mockery::mock(CustomField::class);
    $layoutElement->shouldReceive('showInForm', 'editable')->andReturn(true);
    $field->layoutElement = $layoutElement;
    $layout = Mockery::mock(FieldLayout::class);
    $layout->shouldReceive('getFieldByUid')->with('inline-field')->andReturn($field);
    $entry = Mockery::mock(Entry::class)->makePartial();
    $entry->shouldReceive('getFieldLayout')->andReturn($layout);
    $entry->shouldReceive('getFieldValue')->with('body')->andReturn('Original');

    $html = InputNamespace::namespaceInputs(
        fn() => $entry->getInlineAttributeInputHtml('field:inline-field'),
        'index[element-42][fields]',
    );
    $payload = json_decode(new Crawler($html)->filter('craft-inline-attribute-ui')->attr('data-payload'), true, flags: JSON_THROW_ON_ERROR);
    $input = new Crawler($payload['nodes'][0]['control']['props']['fragment']['html'])->filter('input');

    expect($input->attr('name'))->toBe('index[element-42][fields][body]')
        ->and($input->attr('value'))->toBe('Plugin inline');
})->with([
    'public hook' => [InlineHtmlOverrideField::class],
    'protected hook' => [InlineProtectedHtmlOverrideField::class],
]);

it('eagerly captures namespaced HTML and assets into a JSON-safe payload', function(): void {
    $component = Mockery::mock(LegacySettingsContract::class);
    $component->expects('getSettingsHtml')->andReturnUsing(function(): string {
        HtmlStack::css('.legacy-field { color: red; }');
        HtmlStack::js("window.legacyField = '#" . InputNamespace::namespaceId('title') . "';");

        return '<input id="title" name="title" value="Draft">';
    });

    $node = app(LegacyHtml::class)->settings(
        component: $component,
        path: '__legacy',
        namespace: 'settings',
    );
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), new UiContext());
    $control = $payload->nodes[0]->control;

    expect($control?->props['namespace'])->toBe('settings')
        ->and($control?->props['fragment']['html'])->toBe('<input id="settings-title" name="settings[title]" value="Draft">')
        ->and($control?->props['fragment']['headHtml'])->toContain('.legacy-field { color: red; }')
        ->and($control?->props['fragment']['bodyHtml'])->toContain("window.legacyField = '#settings-title'")
        ->and($payload->values)->toBe(['__legacy' => ['settings[title]' => 'Draft']])
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->toBeString();
});

it('composes an explicit namespace with the active namespace', function(): void {
    $component = Mockery::mock(LegacySettingsContract::class);
    $component->expects('getSettingsHtml')->andReturnUsing(fn(): string => sprintf(
        '<input id="title" name="title"><script data-namespace="%s"></script>',
        InputNamespace::get(),
    ));

    $node = InputNamespace::with('outer', fn() => app(LegacyHtml::class)->settings(
        component: $component,
        path: '__legacy',
        namespace: 'settings',
    ));
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), new UiContext());
    $html = $payload->nodes[0]->control?->props['fragment']['html'];

    expect($html)->toContain('name="outer[settings][title]"')
        ->and($html)->toContain('id="outer-settings-title"')
        ->and($html)->toContain('data-namespace="outer[settings]"');
});

it('round-trips zero, one, and multiple named roots through a flat map', function(string $html, array $flat, array $expanded): void {
    $legacyHtml = app(LegacyHtml::class);

    expect($legacyHtml->parse($html))->toBe($flat)
        ->and($legacyHtml->expand($flat))->toBe($expanded);
})->with([
    'zero roots' => ['<p>No settings</p>', [], []],
    'one root' => [
        '<input name="settings[apiKey]" value="secret">',
        ['settings[apiKey]' => 'secret'],
        ['settings' => ['apiKey' => 'secret']],
    ],
    'multiple roots and repeated values' => [
        '<input name="settings[apiKey]" value="secret"><input type="checkbox" name="features[]" value="sync" checked><input type="checkbox" name="features[]" value="drafts" checked><input name="ignored" value="no" disabled>',
        ['settings[apiKey]' => 'secret', 'features[]' => ['sync', 'drafts']],
        ['settings' => ['apiKey' => 'secret'], 'features' => ['sync', 'drafts']],
    ],
    'UTF-8 values' => [
        '<input name="title" value="fokusere på"><textarea name="notes">Grüße — 日本</textarea><select name="city"><option selected>Zürich</option></select>',
        ['title' => 'fokusere på', 'notes' => 'Grüße — 日本', 'city' => 'Zürich'],
        ['title' => 'fokusere på', 'notes' => 'Grüße — 日本', 'city' => 'Zürich'],
    ],
]);

it('reads a field’s value from the flat input map its HTML captured', function(array $captured, string $handle, mixed $expected, ?string $paramNamespace = null): void {
    expect(app(LegacyHtml::class)->capturedFieldValue($captured, $handle, $paramNamespace))->toBe($expected);
})->with([
    'a value with nested fields named like the field, at its param namespace' => [
        ['fields[content][blocks][b1][fields][content]' => 'x'],
        'content',
        ['blocks' => ['b1' => ['fields' => ['content' => 'x']]]],
        'fields',
    ],
    'a nested entry’s field at its param namespace' => [
        ['fields[links][entries][abc][fields][links]' => '', 'fields[links][entries][abc][fields][links][]' => ['2', '3']],
        'links',
        ['2', '3'],
        'fields.links.entries.uid:abc.fields',
    ],
    'more selections than max_input_vars' => [
        ['fields[target]' => null, 'fields[target][]' => array_map(strval(...), range(1, 1001))],
        'target',
        array_map(strval(...), range(1, 1001)),
    ],
    'a list with empty values the request made null' => [
        ['fields[options]' => null, 'fields[options][]' => ['a', null]],
        'options',
        ['a', ''],
    ],
    'a value keyed by the field’s handle' => [
        ['fields[width][width]' => '12'],
        'width',
        ['width' => '12'],
    ],
    'a nested field with its Matrix field’s handle' => [
        ['fields[links][entries][abc][fields][links]' => '', 'fields[links][entries][abc][fields][links][]' => ['2', '3']],
        'links',
        ['2', '3'],
    ],
]);

it('reads editable table rows from their UI payload', function(): void {
    $legacyHtml = app(LegacyHtml::class);
    $html = '<input type="hidden" name="fields[hours]" value="">' . FormFields::editableTableHtml([
        'name' => 'fields[hours]',
        'cols' => [
            'day' => ['heading' => '', 'type' => 'heading'],
            'open' => ['heading' => 'Open', 'type' => 'time'],
        ],
        'rows' => [
            2 => ['day' => 'Tuesday', 'open' => ['value' => new DateTime('2026-01-06 08:15')]],
            0 => ['day' => 'Sunday', 'open' => ['value' => null]],
        ],
        'staticRows' => true,
    ]);

    expect($legacyHtml->expand($legacyHtml->parse($html)))
        ->toBe(['fields' => ['hours' => [2 => ['open' => '08:15'], 0 => ['open' => '']]]]);
});

it('maps legacy field modes to their established hooks', function(LegacyHtmlMode $mode, string $expected, ControlMode $controlMode): void {
    $field = new LegacyHookField();
    $element = Mockery::mock(Entry::class);

    $node = app(LegacyHtml::class)->field(
        field: $field,
        value: 'value',
        element: $element,
        path: '__legacy',
        namespace: 'fields[example]',
        mode: $mode,
    );
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), new UiContext());
    $control = $payload->nodes[0]->control;
    $html = $control?->props['fragment']['html'];

    expect($control?->mode)->toBe($controlMode)
        ->and($html)->toContain($expected);

    if ($mode === LegacyHtmlMode::ReadOnly || $mode === LegacyHtmlMode::Disabled) {
        expect(new Crawler($html))->filter('input[disabled]')->toHaveCount(1);
    }
})->with([
    'editable' => [LegacyHtmlMode::Editable, 'editable', ControlMode::Editable],
    'static' => [LegacyHtmlMode::Static, 'data-static', ControlMode::ReadOnly],
    'read-only' => [LegacyHtmlMode::ReadOnly, 'editable', ControlMode::ReadOnly],
    'disabled' => [LegacyHtmlMode::Disabled, 'editable', ControlMode::Disabled],
]);

it('omits null hooks and reports capture failures', function(): void {
    $legacyHtml = app(LegacyHtml::class);

    expect($legacyHtml->capture('__legacy', fn(): null => null))->toBeNull()
        ->and(fn() => $legacyHtml->capture('__legacy', fn(): never => throw new \RuntimeException('plugin failed')))
        ->toThrow(\RuntimeException::class, 'plugin failed');
});

it('implements replacement UI operations through legacy hooks', function(): void {
    $settings = new LegacySettingsComponent()->settingsUi(new UiContext(
        namespace: 'settings',
        mode: ControlMode::ReadOnly,
    ));
    $settingsPayload = app(UiResolver::class)->resolve($settings, new UiContext(namespace: 'settings'));
    $fieldControl = new LegacyHookField(['handle' => 'legacy'])->uiControl(new FieldContext(
        path: ['fields', 'legacy'],
        value: 'value',
        element: Mockery::mock(Entry::class),
        ui: new UiContext(namespace: ['nested', 'block']),
        mode: ControlMode::Disabled,
    ));

    expect($settingsPayload->nodes[0]->control?->mode)->toBe(ControlMode::ReadOnly)
        ->and($settingsPayload->nodes[0]->control?->props['fragment']['html'])
        ->toContain('name="settings[apiKey]"', 'disabled')
        ->and($fieldControl)->toBeInstanceOf(LegacyHtmlControl::class)
        ->and($fieldControl->props()['fragment']['html'])
        ->toContain('name="nested[block][fields][legacy]"', 'disabled');
});

it('wraps legacy plugin settings HTML in a UI', function(ControlMode $mode, bool $disabled): void {
    $context = new UiContext(namespace: 'settings', mode: $mode);
    $ui = new LegacySettingsPlugin('legacy-settings')->settingsUi($context);
    $payload = app(UiResolver::class)->resolve($ui, $context);
    $control = $payload->nodes[0]->control;
    $input = new Crawler($control?->props['fragment']['html']);

    expect($control?->path)->toBe(['settings', '__legacySettings'])
        ->and($control?->mode)->toBe($mode)
        ->and($control?->deltaGroup)->toBe(['settings'])
        ->and($control?->props['expandValues'])->toBeTrue()
        ->and($input->filter('input[name="settings[apiKey]"]'))->toHaveCount(1)
        ->and($input->filter('input[disabled]')->count() === 1)->toBe($disabled);
})->with([
    'editable' => [ControlMode::Editable, false],
    'read-only' => [ControlMode::ReadOnly, true],
]);

it('preserves legacy hooks on public field aliases', function(): void {
    if (!class_exists(LegacyPlainTextField::class, false)) {
        class LegacyPlainTextField extends PlainText
        {
            public function getInputHtml(mixed $value, ?ElementInterface $element): string
            {
                return sprintf('<input name="%s" value="built-in-alias">', $this->handle);
            }
        }
    }

    $field = new LegacyPlainTextField(['handle' => 'legacy']);
    $control = $field->uiControl(new FieldContext(
        path: ['fields', 'legacy'],
        value: 'value',
        element: Mockery::mock(Entry::class),
        ui: new UiContext(),
    ));

    expect(method_exists(ConfigurableComponentInterface::class, 'getSettingsHtml'))->toBeTrue()
        ->and(method_exists(FieldInterface::class, 'getInputHtml'))->toBeTrue()
        ->and(method_exists(PlainText::class, 'getSettingsHtml'))->toBeTrue()
        ->and($control)->toBeInstanceOf(LegacyHtmlControl::class)
        ->and($control->props()['fragment']['html'])->toContain('built-in-alias');
});

it('renders the core control for built-in field subclasses that don’t render their own input', function(): void {
    $context = fn(bool $inline = false): FieldContext => new FieldContext(path: ['fields', 'body'], ui: new UiContext(), inline: $inline);

    expect(new class(['handle' => 'tone']) extends Color {
    }->uiControl($context()))->toBeInstanceOf(ColorControl::class)
        ->and(new InlineHtmlOverrideField(['handle' => 'body'])->uiControl($context()))->not->toBeInstanceOf(LegacyHtmlControl::class)
        ->and(new InlineHtmlOverrideField(['handle' => 'body'])->uiControl($context(true)))->toBeInstanceOf(LegacyHtmlControl::class);
});

it('preserves legacy hooks on each built-in field alias', function(string $fieldClass): void {
    expect(method_exists($fieldClass, 'getSettingsHtml'))->toBeTrue()
        ->and(method_exists($fieldClass, 'getInputHtml'))->toBeTrue()
        ->and(method_exists($fieldClass, 'getStaticHtml'))->toBeTrue();
})->with([
    'addresses' => Addresses::class,
    'assets' => Assets::class,
    'base options field' => BaseOptionsField::class,
    'base relation field' => BaseRelationField::class,
    'button group' => ButtonGroup::class,
    'categories' => Categories::class,
    'checkboxes' => Checkboxes::class,
    'color' => Color::class,
    'content block' => ContentBlock::class,
    'country' => Country::class,
    'date' => Date::class,
    'dropdown' => Dropdown::class,
    'email' => Email::class,
    'entries' => Entries::class,
    'icon' => Icon::class,
    'json' => Json::class,
    'lightswitch' => Lightswitch::class,
    'link' => Link::class,
    'matrix' => Matrix::class,
    'missing field' => MissingField::class,
    'money' => Money::class,
    'multi-select' => MultiSelect::class,
    'number' => Number::class,
    'plain text' => PlainText::class,
    'radio buttons' => RadioButtons::class,
    'range' => Range::class,
    'table' => Table::class,
    'tags' => Tags::class,
    'time' => Time::class,
    'url' => Url::class,
    'users' => Users::class,
]);

it('preserves nullable settings and renderer-native static output on built-in aliases', function(string $viewMode): void {
    expect(new MissingField()->settingsUi())->toBeNull()
        ->and(new MissingField()->getSettingsHtml())->toBeNull();

    $entry = new Entry();
    $entryType = new EntryType(['name' => 'Block', 'handle' => 'block']);
    $html = new Matrix([
        'handle' => 'matrix',
        'viewMode' => $viewMode,
        'entryTypes' => [$entryType],
    ])->getStaticHtml(null, $entry);

    expect($html)->toContain('Entries can only be created after the entry has been saved.')
        ->not->toContain('data-ui-matrix-add');
})->with([
    'cards' => Matrix::VIEW_MODE_CARDS,
    'cards grid' => Matrix::VIEW_MODE_CARDS_GRID,
]);

it('preserves FieldLayout createForm on its public alias', function(): void {
    $layout = LegacyFieldLayout::make(Entry::class);

    expect(LegacyFieldLayout::hasMacro('createForm'))->toBeTrue()
        ->and($layout->createForm())->toBeInstanceOf(FieldLayoutForm::class);
});

it('renders the same captured fragment through PHP and restores its assets to the page stack', function(): void {
    $node = app(LegacyHtml::class)->capture(
        path: '__legacy',
        hook: function(): string {
            HtmlStack::html('<meta name="legacy-head">', Position::Head);
            HtmlStack::html('<script>window.legacyBody = true</script>', Position::BodyEnd);

            return '<input name="settings[value]" value="rendered">';
        },
    );
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), new UiContext());
    $html = app(UiHtmlRenderer::class)->render($payload);

    expect($html)->toContain('name="settings[value]"')
        ->and(HtmlStack::headHtml())->toContain('name="legacy-head"')
        ->and(HtmlStack::bodyHtml())->toContain('window.legacyBody = true');
});

it('compiles legacy FieldLayout elements into namespaced multi-root HTML islands', function(): void {
    $layoutElement = legacyHookLayoutElement();
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn(FieldLayoutTab $tab): FieldLayoutTab => $tab->add($layoutElement));
    $layout->getTabs()[0]->uid = 'content-tab';
    $config = $layout->getConfig();

    $payload = app(FieldLayoutCompiler::class)->compile(
        $layout,
        context: new UiContext(
            namespace: ['nested', 'block'],
            errors: ['__legacyFieldLayout.legacy-element.title' => 'Title is invalid.'],
            refreshable: true,
        ),
    );
    $control = $payload->nodes[0]->children[0]->control;
    $html = $control?->props['fragment']['html'];
    $fragment = new Crawler($html);

    expect($payload->refreshable)->toBeTrue()
        ->and($control?->path)->toBe(['nested', 'block', '__legacyFieldLayout', 'legacy-element'])
        ->and($fragment->filter('#nested-block-title'))->toHaveCount(1)
        ->and($fragment->filter('input[name="nested[block][title]"]')->attr('value'))->toBe('Draft')
        ->and($fragment->filter('input[name="nested[block][meta][slug]"]')->attr('value'))->toBe('draft')
        ->and($control?->props['fragment']['headHtml'])->toContain('.legacy-layout { color: red; }')
        ->and($control?->props['fragment']['bodyHtml'])->toContain("window.legacyLayout = '#nested-block-title'")
        ->and($payload->errors)->toBe([[
            'path' => ['nested', 'block', '__legacyFieldLayout', 'legacy-element'],
            'messages' => ['Title is invalid.'],
            'source' => ['nested', 'block', '__legacyFieldLayout', 'legacy-element', 'title'],
        ]])
        ->and($layoutElement->uid)->toBe('legacy-element')
        ->and($layout->getConfig())->toBe($config)
        ->and($payload->values)->toBe([
            'nested' => [
                'block' => [
                    '__legacyFieldLayout' => [
                        'legacy-element' => [
                            'nested[block][title]' => 'Draft',
                            'nested[block][meta][slug]' => 'draft',
                        ],
                    ],
                ],
            ],
        ]);

    $rendered = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($rendered->filter('input[name="nested[block][title]"]'))->toHaveCount(1)
        ->and($rendered->filter('input[name="nested[block][meta][slug]"]'))->toHaveCount(1)
        ->and($rendered->filter('[aria-invalid="true"] .error-list')->text())->toContain('Title is invalid.');
});

it('maps UI modes onto legacy FieldLayout HTML', function(ControlMode $mode, bool $static): void {
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn(FieldLayoutTab $tab): FieldLayoutTab => $tab->add(legacyHookLayoutElement()));
    $layout->getTabs()[0]->uid = 'content-tab';

    $payload = app(FieldLayoutCompiler::class)->compile(
        $layout,
        context: new UiContext(mode: $mode),
    );
    $control = $payload->nodes[0]->children[0]->control;

    expect($control?->mode)->toBe($mode)
        ->and($control?->props['fragment']['html'])->toContain(sprintf(
            'data-static="%s"',
            $static ? 'true' : 'false',
        ));

    if ($mode === ControlMode::Disabled) {
        expect(new Crawler($control?->props['fragment']['html']))
            ->filter('input[disabled]')->toHaveCount(2);
    }
})->with([
    'editable' => [ControlMode::Editable, false],
    'read-only' => [ControlMode::ReadOnly, true],
    'disabled' => [ControlMode::Disabled, true],
]);

it('translates legacy FieldLayout tab order and static mode mutations', function(): void {
    $layout = FieldLayout::make(Entry::class)
        ->tab('First', fn(FieldLayoutTab $tab): FieldLayoutTab => $tab->add(legacyHookLayoutElement('first-element')))
        ->tab('Second', fn(FieldLayoutTab $tab): FieldLayoutTab => $tab->add(legacyHookLayoutElement('second-element')));
    $layout->getTabs()[0]->uid = 'first-tab';
    $layout->getTabs()[1]->uid = 'second-tab';

    $dispatches = 0;
    YiiEvent::on(LegacyFieldLayout::class, LegacyFieldLayout::EVENT_CREATE_FORM, function($event) use (&$dispatches): void {
        $dispatches++;
        $event->tabs = array_reverse($event->tabs);
        $event->tabs[] = new FieldLayoutTab([
            'layout' => $event->sender,
            'name' => 'Added',
            'elements' => [legacyHookLayoutElement('added-element')],
        ]);
        $event->static = true;
    });

    try {
        $payload = app(FieldLayoutCompiler::class)->compile($layout);
    } finally {
        YiiEvent::off(LegacyFieldLayout::class, LegacyFieldLayout::EVENT_CREATE_FORM);
    }

    expect(array_column($payload->nodes, 'uid'))->toBe(['second-tab', 'first-tab', 'yii2-adapter:event-tab:2'])
        ->and($dispatches)->toBe(1)
        ->and($payload->nodes[2]->component)->toBe('craft:tab')
        ->and($payload->nodes[0]->children[0]->control?->mode)->toBe(ControlMode::ReadOnly)
        ->and($payload->nodes[0]->children[0]->control?->props['fragment']['html'])->toContain('data-static="true"')
        ->and($payload->nodes[2]->children[0]->control?->path)->toBe(['__legacyFieldLayout', 'added-element']);
});

it('rejects legacy mutations of removed FieldLayout renderer bookkeeping', function(): void {
    $layout = FieldLayout::make(Entry::class)
        ->tab('Content', fn(FieldLayoutTab $tab): FieldLayoutTab => $tab->add(legacyHookLayoutElement()));
    $layout->getTabs()[0]->uid = 'content-tab';

    YiiEvent::on(LegacyFieldLayout::class, LegacyFieldLayout::EVENT_CREATE_FORM, function($event): void {
        $event->form->tabIdPrefix = 'plugin';
    });

    try {
        expect(fn() => app(FieldLayoutCompiler::class)->compile($layout))
            ->toThrow(\RuntimeException::class, 'form.tabIdPrefix');
    } finally {
        YiiEvent::off(LegacyFieldLayout::class, LegacyFieldLayout::EVENT_CREATE_FORM);
    }
});
