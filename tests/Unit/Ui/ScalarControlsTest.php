<?php

declare(strict_types=1);

use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Color;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\Combobox\CreateOption as ComboboxCreateOption;
use CraftCms\Cms\Ui\Controls\Date;
use CraftCms\Cms\Ui\Controls\DateTime;
use CraftCms\Cms\Ui\Controls\Money;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Range;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Controls\Time;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

function scalarControlsUi(): Ui
{
    return Ui::make([
        Field::make('Summary',
            Textarea::make('summary')->rows(4)->maxLength(120)->placeholder('<write>'),
        ),
        Field::make('Retry duration', Text::make('retryDuration')
            ->inputMode('numeric')
            ->maxLength(4)
            ->autofocus()
            ->autocomplete('one-time-code')
            ->autocorrect(false)
            ->autocapitalize(false)
            ->size(6)
            ->dir('rtl'),
        ),
        Field::make('Choice',
            Choice::make('choice')->options([
                ['label' => '<None>', 'value' => ''],
                ['label' => 'One', 'value' => 'one'],
                ['label' => 'Enabled', 'value' => true],
            ]),
        )->required(),
        Field::make('Tags',
            Choice::make('tags')->multiple()->options([
                ['label' => 'Alpha', 'value' => 'a'],
                ['label' => 'Beta', 'value' => 'b'],
            ]),
        )->required(),
        Field::make('Number', Number::make('number')->min(0)->max(10)->step(0.5)),
        Field::make('Range', Range::make('range')->min(1)->max(5)->step(1)->suffix('pts')),
        Field::make('Date', Date::make('date')->min('2026-01-01')->max('2026-12-31')),
        Field::make('Date and time',
            DateTime::make('datetime')->showTime()->showTimeZone()->minuteIncrement(15)->fullWidth(),
        ),
        Field::make('Time', Time::make('time')->step(60)),
        Field::make('Color', Color::make('color')),
        Field::make('Money',
            Money::make('price')->currency('EUR')->locale('nl_BE')->min(0),
        ),
    ]);
}

function scalarControlsCrawler(ControlMode $mode = ControlMode::Editable): Crawler
{
    $payload = app(UiResolver::class)->resolve(scalarControlsUi(), new UiContext(
        namespace: 'settings',
        values: ['settings' => [
            'summary' => '<script>alert(1)</script>',
            'retryDuration' => '60',
            'choice' => true,
            'tags' => [],
            'number' => '',
            'range' => 3,
            'date' => '2026-08-04',
            'datetime' => ['date' => '2026-08-04', 'time' => '14:30', 'timezone' => 'Europe/Brussels'],
            'time' => '14:30',
            'color' => 'ff0000',
            'price' => ['value' => '12,50', 'locale' => 'nl_BE'],
        ]],
        errors: ['number' => ['Enter a number.']],
        mode: $mode,
    ));

    return new Crawler(app(UiHtmlRenderer::class)->render($payload));
}

it('resolves and renders scalar and choice Controls with canonical values', function (): void {
    $crawler = scalarControlsCrawler();

    expect($crawler->filter('textarea[name="settings[summary]"]')->text())->toBe('<script>alert(1)</script>')
        ->and($crawler->filter('textarea[rows="4"][maxlength="120"][placeholder="<write>"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input[inputmode="numeric"][width="auto"] input[name="settings[retryDuration]"][inputmode="numeric"][maxlength="4"][autocomplete="one-time-code"][autocorrect="off"][autocapitalize="none"][size="6"][dir="rtl"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-select select[name="settings[choice]"][required] option[value="1"][selected]'))->toHaveCount(1)
        ->and($crawler->filter('input[type="hidden"][name="settings[tags]"][value=""]'))->toHaveCount(1)
        ->and($crawler->filter('craft-checkbox-group craft-checkbox input[type="checkbox"][name="settings[tags][]"]'))->toHaveCount(2)
        ->and($crawler->filter('[role="group"][aria-required="true"]'))->toHaveCount(1)
        ->and($crawler->filter('input[type="number"][name="settings[number]"][value=""][min="0"][max="10"][step="0.5"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input[width] input[name="settings[number]"]'))->toHaveCount(0)
        ->and($crawler->filter('input[type="number"][aria-invalid="true"]'))->toHaveCount(1)
        ->and($crawler->filter('.range-group input[type="range"][value="3"]'))->toHaveCount(1)
        ->and($crawler->filter('.range-group input[type="number"][value="3"][min="1"][max="5"]:not([name])'))->toHaveCount(1)
        ->and($crawler->filter('.range-group')->text())->toContain('pts')
        ->and($crawler->filter('input[type="date"][value="2026-08-04"][min="2026-01-01"][max="2026-12-31"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input-date-time[width="full"] input[type="date"][name="settings[datetime][date]"][value="2026-08-04"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input-date-time input[type="time"][name="settings[datetime][time]"][value="14:30"][step="900"]'))->toHaveCount(1)
        ->and($crawler->filter('input[name="settings[datetime][timezone]"][value="Europe/Brussels"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input-date-time input[type="hidden"][name="settings[datetime][locale]"]'))->toHaveCount(1)
        ->and($crawler->filter('input[type="time"][value="14:30"][step="60"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input-color input[value="ff0000"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-input-money input[name="settings[price][value]"][value="12,50"]'))->toHaveCount(1)
        ->and($crawler->filter('input[type="hidden"][name="settings[price][locale]"][value="nl_BE"]'))->toHaveCount(1)
        ->and($crawler->html())->not->toContain('<script>');
});

it('uses the current formatting locale when money does not declare one', function (): void {
    expect(Money::make('price')->props()['locale'])->toBe(I18N::getFormattingLocale()->id);
});

it('sizes the range number input to fit its longest value', function (int|float $min, int|float $max, int|float $step, int $size): void {
    expect(Range::make('range')->min($min)->max($max)->step($step)->props()['size'])->toBe($size);
})->with([
    'whole numbers' => [0, 10, 1, 2],
    'decimal step' => [0, 100, 0.5, 5],
    'negative minimum' => [-1000, 10, 1, 5],
    'negative decimal minimum' => [-50, 10, 0.25, 6],
]);

it('serializes choice presentations', function (): void {
    expect(Choice::make('choice')->presentation(ChoicePresentation::Buttons)->props()['presentation'])->toBe('buttons')
        ->and(Choice::make('choice')->multiple()->props()['presentation'])->toBe('checkboxes');
});

it('serializes text input behavior', function (): void {
    expect(Text::make('name')
        ->autofocus()
        ->selectOnFocus()
        ->autocomplete(false)
        ->autocorrect(false)
        ->autocapitalize(false)
        ->size(12)
        ->dir('rtl')
        ->props())->toMatchArray([
            'autofocus' => true,
            'selectOnFocus' => true,
            'autocomplete' => false,
            'autocorrect' => false,
            'autocapitalize' => false,
            'size' => 12,
            'dir' => 'rtl',
        ]);
});

it('serializes field notice markdown as HTML', function (): void {
    $payload = app(UiResolver::class)->resolve(
        Ui::make([
            Field::make('Name', Text::make('name'))
                ->tip('Read the [docs](https://craftcms.com).')
                ->warning('Use **care**.'),
        ]),
        new UiContext,
    );

    $tip = new Crawler($payload->nodes[0]->props['tipHtml']);
    $warning = new Crawler($payload->nodes[0]->props['warningHtml']);

    expect($tip->filter('a')->text())->toBe('docs')
        ->and($tip->filter('a')->attr('href'))->toBe('https://craftcms.com')
        ->and($warning->filter('strong')->text())->toBe('care');
});

it('resolves and renders hidden values', function (): void {
    $payload = app(UiResolver::class)->resolve(
        Ui::make([HiddenField::make('siteId')]),
        new UiContext(values: ['siteId' => 42]),
    );
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($payload->values)->toBe(['siteId' => 42])
        ->and($crawler->filter('input[type="hidden"][name="siteId"][value="42"]'))->toHaveCount(1);
});

it('renders combobox options through the web component', function (): void {
    $payload = app(UiResolver::class)->resolve(
        Ui::make([Field::make()->control(Combobox::make('path')
            ->limit(10)
            ->clearable()
            ->requireOptionMatch()
            ->showAllOnEmpty()
            ->dir('rtl')
            ->options([
                ['type' => 'optgroup', 'label' => 'Aliases', 'options' => [
                    ['label' => '<Root>', 'value' => '@root'],
                ]],
            ]))]),
        new UiContext(namespace: 'settings', values: ['settings' => ['path' => '@root']]),
    );
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    $combobox = $crawler->filter('craft-combobox[name="settings[path]"][value="@root"]');

    expect($combobox)->toHaveCount(1)
        ->and($combobox->attr('limit'))->toBe('10')
        ->and($combobox->attr('clearable'))->not->toBeNull()
        ->and($combobox->attr('require-option-match'))->not->toBeNull()
        ->and($combobox->attr('show-all-on-empty'))->not->toBeNull()
        ->and($combobox->attr('dir'))->toBe('rtl')
        ->and(json_decode((string) $combobox->attr('options'), true))->toBe([
            ['type' => 'optgroup', 'label' => 'Aliases', 'options' => [
                ['label' => '<Root>', 'value' => '@root'],
            ]],
        ]);
});

it('serializes and validates combobox behavior', function (): void {
    expect(Combobox::make('path')
        ->limit(25)
        ->clearable()
        ->requireOptionMatch()
        ->showAllOnEmpty()
        ->dir('rtl')
        ->props())->toMatchArray([
            'limit' => 25,
            'clearable' => true,
            'requireOptionMatch' => true,
            'showAllOnEmpty' => true,
            'dir' => 'rtl',
        ])
        ->and(fn () => Combobox::make('path')->limit(0))->toThrow(InvalidArgumentException::class);
});

it('allows selecting more combobox options than its limit lists', function (): void {
    $control = Combobox::make('colors')
        ->multiple()
        ->requireOptionMatch()
        ->limit(2)
        ->options([
            ['label' => 'Red', 'value' => 'red'],
            ['label' => 'Green', 'value' => 'green'],
            ['label' => 'Blue', 'value' => 'blue'],
        ]);

    expect($control->inputSchema())->toBe([
        'type' => 'array',
        'items' => ['oneOf' => [
            ['const' => 'red', 'title' => 'Red'],
            ['const' => 'green', 'title' => 'Green'],
            ['const' => 'blue', 'title' => 'Blue'],
        ]],
    ]);
});

it('renders a create option in an ordinary combobox', function (): void {
    $payload = app(UiResolver::class)->resolve(
        Ui::make([Field::make()->control(Combobox::make('category')->options([
            ['label' => 'Existing', 'value' => 42],
            new ComboboxCreateOption('Create category', '/categories/new', 'category'),
        ]))]),
        new UiContext(values: ['category' => '42']),
    );
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $options = json_decode((string) $crawler->filter('craft-combobox')->attr('options'), true);

    expect($options)->toBe([
        ['label' => 'Existing', 'value' => '42'],
        ['label' => 'Create category', 'value' => '__add__', 'data' => [
            'create' => [
                'url' => '/categories/new',
                'resultKey' => 'category',
                'labelField' => 'name',
                'valueField' => 'id',
            ],
        ]],
    ]);
});

it('renders single-choice buttons as radios, naming an icon-only option by its icon', function (): void {
    $crawler = renderChoice(
        Choice::make('choice')
            ->options([
                ['label' => 'Sort ascending', 'icon' => 'asc', 'value' => 'asc'],
                ['label' => 'Descending', 'value' => 'desc'],
            ])
            ->presentation(ChoicePresentation::Buttons),
        'asc',
    );
    $radios = $crawler->filter('craft-radio-group[appearance="button-group"] craft-radio');
    $icon = $radios->eq(0)->filter('label[slot="label"] craft-icon');

    expect($radios)->toHaveCount(2)
        ->and($radios->eq(0)->filter('input[type="radio"]')->attr('checked'))->not->toBeNull()
        ->and($icon->attr('name'))->toBe('arrow-down-short-wide')
        ->and($icon->attr('label'))->toBe('Sort ascending')
        ->and($radios->eq(0)->attr('title'))->toBe('Sort ascending')
        ->and(trim($radios->eq(1)->filter('label[slot="label"]')->text()))->toBe('Descending')
        ->and($radios->eq(1)->attr('title'))->toBeNull();
});

it('renders an icon-only choice button with an accessible name and no label', function (): void {
    $crawler = renderChoice(
        Choice::make('choice')
            ->options([
                ['label' => 'Sort ascending', 'icon' => 'asc', 'value' => 'asc'],
                ['label' => 'Display as cards', 'icon' => 'custom-icons/element-cards', 'value' => 'cards'],
            ])
            ->multiple()
            ->presentation(ChoicePresentation::Buttons),
        ['asc'],
    );
    $buttons = $crawler->filter('craft-button');

    // The legacy alias and the family-prefixed custom icon both survive as a
    // name the web component can resolve.
    expect($buttons->eq(0)->attr('icon'))->toBe('arrow-down-short-wide')
        ->and($buttons->eq(1)->attr('icon'))->toBe('custom-icons/element-cards')
        // No slotted label: `<craft-button>` only stays square while empty.
        ->and(trim($buttons->eq(0)->html()))->toBe('')
        ->and($buttons->eq(0)->attr('aria-label'))->toBe('Sort ascending')
        ->and($buttons->eq(1)->attr('aria-label'))->toBe('Display as cards');
});

it('renders choice presentations through CP components', function (ChoicePresentation $presentation, bool $multiple, string $group, string $option, int $expectedOptions = 2): void {
    $choice = Choice::make('choice')
        ->options([
            ['label' => 'One', 'value' => 'one'],
            ['label' => 'Two', 'value' => 'two'],
        ])
        ->multiple($multiple)
        ->presentation($presentation);
    $payload = app(UiResolver::class)->resolve(
        Ui::make([Field::make()->control($choice)]),
        new UiContext(namespace: 'settings', values: ['settings' => ['choice' => $multiple ? ['one'] : 'one']]),
    );
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter($group))->toHaveCount(1)
        ->and($crawler->filter($option))->toHaveCount($expectedOptions);
})->with([
    // Three: an optional single select also gets a blank, so "unset" is
    // representable rather than showing the first option by default.
    'select' => [ChoicePresentation::Select, false, 'craft-select', 'craft-select option', 3],
    'checkboxes' => [ChoicePresentation::Checkboxes, true, 'craft-checkbox-group', 'craft-checkbox'],
    'radios' => [ChoicePresentation::Radios, false, 'craft-radio-group', 'craft-radio'],
    'buttons' => [ChoicePresentation::Buttons, false, 'craft-radio-group[appearance="button-group"]', 'craft-radio'],
    'multiple buttons' => [ChoicePresentation::Buttons, true, 'craft-button-group[multiple]', 'craft-button'],
]);

function renderChoice(Choice $choice, mixed $value): Crawler
{
    $payload = app(UiResolver::class)->resolve(
        Ui::make([Field::make()->control($choice)]),
        new UiContext(namespace: 'settings', values: ['settings' => ['choice' => $value]]),
    );

    return new Crawler(app(UiHtmlRenderer::class)->render($payload));
}

it('only serializes sortable when set', function (): void {
    expect(Choice::make('choice')->multiple()->props())
        ->not->toHaveKey('sortable')
        ->and(Choice::make('choice')->sortable()->props())->toMatchArray([
            'sortable' => true,
            'multiple' => true,
            'presentation' => 'checkboxes',
        ]);
});

it('implies a multi-select checkbox list for an All option', function (): void {
    expect(Choice::make('choice')->allOption()->props())->toMatchArray([
        'multiple' => true,
        'presentation' => 'checkboxes',
        'allValue' => Choice::ALL_VALUE,
    ]);
});

it('allows reordering alongside an All option', function (): void {
    expect(Choice::make('choice')->allOption()->sortable()->props())->toMatchArray([
        'sortable' => true,
        'allLabel' => 'All',
        'presentation' => 'checkboxes',
    ]);
});

it('keeps the add-menu presentation when made sortable', function (): void {
    expect(Choice::make('choice')->presentation(ChoicePresentation::AddMenu)->sortable()->props())->toMatchArray([
        'sortable' => true,
        'multiple' => true,
        'presentation' => 'add-menu',
    ]);
});

it('renders sortable choices selected-first in a checkbox select', function (): void {
    $crawler = renderChoice(
        Choice::make('choice')
            ->options([
                ['label' => 'One', 'value' => 'one'],
                ['label' => 'Two', 'value' => 'two'],
                ['label' => 'Three', 'value' => 'three'],
            ])
            ->sortable(),
        ['three', 'two'],
    );
    $values = $crawler->filter('craft-checkbox-select[sortable] input[type="checkbox"]')
        ->each(fn (Crawler $node) => $node->attr('value'));

    expect($values)->toBe(['three', 'two', 'one']);
});

it('uses scalar and choice Controls in built-in field settings', function (): void {
    $payload = app(UiResolver::class)->resolve(new PlainText()->settingsUi(), new UiContext(namespace: 'settings'));
    $components = collect($payload->nodes)
        ->flatMap(fn ($node) => $node->children === null ? [$node] : [$node, ...$node->children])
        ->map(fn ($node) => $node->control?->component)
        ->filter();

    expect($components)->toContain('craft:choice', 'craft:number');
});

it('displays scalar and choice values without submitting them in non-editable modes', function (ControlMode $mode): void {
    $crawler = scalarControlsCrawler($mode);

    expect($crawler->filter('[name]'))->toHaveCount(0)
        ->and($crawler->filter('textarea')->text())->toBe('<script>alert(1)</script>')
        ->and($crawler->filter('select option[value="1"][selected]'))->toHaveCount(1)
        ->and($crawler->filter('.range-group input[type="range"][value="3"]'))->toHaveCount(1)
        ->and($crawler->filter('.range-group input[type="number"][value="3"][min="1"][max="5"]:not([name])'))->toHaveCount(1)
        ->and($crawler->filter('.range-group')->text())->toContain('pts')
        ->and($crawler->filter('input[type="date"][value="2026-08-04"]'))->toHaveCount(2)
        ->and($crawler->filter('input[value="Europe/Brussels"]'))->toHaveCount(1)
        ->and($crawler->filter('input[type="time"][value="14:30"]'))->toHaveCount(2)
        ->and($crawler->filter('craft-input-color input[value="ff0000"]'))->toHaveCount(1)
        ->and($crawler->filter('input[value="12,50"]'))->toHaveCount(1);
})->with([
    'read-only' => ControlMode::ReadOnly,
    'disabled' => ControlMode::Disabled,
]);

it('writes Color presets as hex colors, picking a bare one by its value', function (): void {
    $control = Color::make('color')
        ->presets(['FF0000', 'f00', '#00ff00ff', 'transparent', 'red', ''])
        ->presetLabels(['FF0000' => 'Red'])
        ->value('ff0000');
    $payload = app(UiResolver::class)->resolve(Ui::make([Field::make('Color', $control)]), new UiContext(namespace: 'settings'));
    $select = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('craft-select-color');

    expect($control->props())->toMatchArray([
        'presets' => ['#ff0000', '#00ff00', 'transparent'],
        'presetLabels' => ['#ff0000' => 'Red'],
    ])
        ->and($select->attr('colors'))->toBe('["#ff0000","#00ff00","transparent"]')
        ->and($select->attr('value'))->toBe('#ff0000');
});
