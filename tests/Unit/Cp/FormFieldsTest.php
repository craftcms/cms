<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Addresses;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Address\Validation\AddressRules;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Twig\Exceptions\TemplateLoaderException;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Markup;

#[Ruleset(AddressRules::class)]
class TestAddressForFormFields extends Address
{
    #[Override]
    public function getFieldLayout(): FieldLayout
    {
        return app(Addresses::class)->getFieldLayout();
    }
}

describe('fieldHtml', function (): void {
    it('renders the field container and optional label', function (): void {
        $html = FormFields::fieldHtml('<input>');
        $labelHtml = FormFields::fieldHtml('<input>', ['label' => 'Label', 'id' => 'id']);
        $blankLabelHtml = FormFields::fieldHtml('<input>', ['label' => '__blank__']);

        expect($html)->toContain('<craft-field class="field"')
            ->and($html)->toContain('orientation="ltr"')
            ->and($html)->toContain('<input slot="input">')
            ->and($labelHtml)->toContain('label="Label"')
            ->and($labelHtml)->toContain('id="id-field"')
            ->and($blankLabelHtml)->not->toContain('label=');
    });

    it('renders markup input', function (): void {
        $html = FormFields::fieldHtml(new Markup('<input name="title">', 'UTF-8'));

        expect($html)->toContain('<input name="title" slot="input">');
    });

    it('supports fieldsets with grouped label semantics', function (): void {
        $html = FormFields::fieldHtml('<input>', ['fieldset' => true, 'label' => 'Label']);

        expect($html)->toContain(' fieldset')
            ->and($html)->toContain('label="Label"');
    });

    it('renders instructions, tip, warning, and errors', function (): void {
        $withInstructions = FormFields::fieldHtml('<input>', [
            'instructions' => '**Test**',
        ]);
        $withTip = FormFields::fieldHtml('<input>', [
            'tip' => '**Test**',
        ]);
        $withWarning = FormFields::fieldHtml('<input>', [
            'warning' => '**Test**',
        ]);
        $withErrors = FormFields::fieldHtml('<input>', [
            'errors' => ['Very bad', 'Very, very bad'],
        ]);

        expect($withInstructions)->toContain('slot="help-text"')
            ->and($withInstructions)->toContain('<p><strong>Test</strong></p>')
            ->and($withTip)->toContain('slot="tip"')
            ->and($withTip)->toContain('<strong>Test</strong>')
            ->and($withWarning)->toContain('slot="warning"')
            ->and($withErrors)->toContain(' has-errors')
            ->and($withErrors)->toContain('slot="feedback"')
            ->and($withErrors)->toContain('class="error-list"')
            ->and($withErrors)->toContain('<li>Very bad</li>');
    });

    it('renders markup warnings', function (): void {
        $html = FormFields::fieldHtml('<input>', [
            'warning' => new Markup('Config warning', 'UTF-8'),
        ]);

        expect($html)->toContain('slot="warning"')
            ->and($html)->toContain('Config warning');
    });

    it('throws for invalid template paths', function (): void {
        expect(fn () => FormFields::fieldHtml('template:invalid/template.twig', []))
            ->toThrow(TemplateLoaderException::class);
    });
});

describe('elementSelectFieldHtml', function (): void {
    it('projects the selector and preserves the empty submission value', function (bool $useCustomElement): void {
        $html = FormFields::elementSelectFieldHtml([
            'id' => 'featured-entries',
            'name' => 'featuredEntryIds',
            'elementType' => Entry::class,
            'label' => 'Featured entries',
            'selectionLabel' => 'Add an entry',
            'registerJs' => false,
            'useCustomElement' => $useCustomElement,
        ]);

        $crawler = new Crawler($html);
        $input = $crawler->filter('craft-field > [slot="input"]');

        expect($input->filter('craft-button')->text())->toBe('Add an entry')
            ->and($input->filter('input[type="hidden"][name="featuredEntryIds"][value=""]'))->toHaveCount(1);
    })->with([false, true]);

    it('boots through a custom element rather than an inline script', function (string $elementType, ?string $jsClass, string $element, ?string $inputClass): void {
        $html = FormFields::elementSelectHtml([
            'id' => 'related',
            'name' => 'relatedIds',
            'elementType' => $elementType,
            'jsClass' => $jsClass,
        ]);

        $input = new Crawler($html)->filter($element);

        expect($input)->toHaveCount(1)
            ->and($input->attr('input-class'))->toBe($inputClass)
            ->and(json_decode((string) $input->attr('settings'), true)['name'])->toBe('relatedIds')
            ->and($html)->not->toContain('<script');
    })->with([
        'entries' => [Entry::class, null, 'craft-entry-select-input', null],
        'assets' => [Asset::class, null, 'craft-asset-select-input', null],
        'other element types' => [Address::class, null, 'craft-element-select-input', null],
        'core jsClass' => [Entry::class, 'Craft.EntrySelectInput', 'craft-entry-select-input', null],
        'plugin jsClass' => [Entry::class, 'MyPlugin.SelectInput', 'craft-entry-select-input', 'MyPlugin.SelectInput'],
    ]);

    it('renders a plain container when disabled', function (): void {
        $html = FormFields::elementSelectHtml([
            'id' => 'related',
            'elementType' => Entry::class,
            'disabled' => true,
        ]);

        expect($html)->not->toContain('craft-element-select-input')
            ->and($html)->toContainTag('div', ['id' => 'related']);
    });
});

describe('customSelectFieldHtml', function (): void {
    it('renders the legacy config as a rich select in the field', function (): void {
        $html = FormFields::customSelectFieldHtml([
            'id' => 'entryType',
            'name' => 'typeId',
            'label' => 'Entry Type',
            'attribute' => 'typeId',
            'value' => 2,
            'options' => [
                ['label' => 'Article', 'value' => 1, 'icon' => 'newspaper', 'iconColor' => Color::Blue],
                ['labelHtml' => '<em>News</em>', 'value' => 2],
            ],
        ]);

        $crawler = new Crawler($html);
        $select = $crawler->filter('craft-field[data-attribute="typeId"] > craft-select-rich#entryType[slot="input"][name="typeId"]');

        expect($select)->toHaveCount(1)
            ->and($select->filter('craft-option[value="1"] craft-icon[name="newspaper"][data-color="blue"]'))->toHaveCount(1)
            ->and($select->filter('craft-option[selected][value="2"] em')->text())->toBe('News');
    });

    it('checks nothing for an empty value and disables the select', function (): void {
        $html = FormFields::customSelectHtml([
            'name' => 'typeId',
            'value' => '',
            'disabled' => true,
            'options' => [['label' => 'Article', 'value' => 1]],
        ]);

        expect($html)->toContainTag('craft-select-rich', ['disabled' => true])
            ->and($html)->not->toContain(' selected');
    });
});

describe('checkboxFieldHtml', function (): void {
    it('slots the checkbox host, not its always-post hidden input', function (): void {
        $html = FormFields::checkboxFieldHtml([
            'id' => 'cb',
            'name' => 'enabled',
            'checkboxLabel' => 'Agree',
        ]);

        expect($html)->toContainTag('craft-checkbox', ['slot' => 'input'])
            ->and($html)->toContainTag('input', ['type' => 'hidden', 'name' => 'enabled', 'slot' => false])
            ->and($html)->toContainTag('label', ['slot' => 'label', 'for' => 'cb']);
    });
});

describe('dateTimeHtml', function (): void {
    it('renders native inputs and owns the form metadata', function (): void {
        $html = app(TemplateManager::class)->renderString(
            '{{ craft.cp.dateTime(_context)|raw }}',
            [
                'id' => 'starts-at',
                'name' => 'startsAt',
                'value' => new DateTimeImmutable('2026-08-05 12:30:00', new DateTimeZone('Europe/Brussels')),
                'timeZone' => false,
                'minuteIncrement' => 15,
            ],
            TemplateMode::Cp,
        );

        expect($html)->toContainTag('craft-input-date-time', ['name' => 'startsAt'])
            ->and($html)->toContainTag('craft-input-date', ['name' => 'startsAt[date]'])
            ->and($html)->toContainTag('input', ['type' => 'date', 'name' => 'startsAt[date]', 'value' => '2026-08-05'])
            ->and($html)->toContainTag('craft-input-time', ['name' => 'startsAt[time]', 'minute-increment' => '15'])
            ->and($html)->toContainTag('input', ['type' => 'time', 'name' => 'startsAt[time]', 'value' => '12:30', 'step' => '900'])
            ->and($html)->toContainTag('input', ['type' => 'hidden', 'name' => 'startsAt[locale]'])
            ->and($html)->toContainTag('input', ['type' => 'hidden', 'name' => 'startsAt[timezone]', 'value' => 'Europe/Brussels']);
    });
});

describe('dateHtml and timeHtml', function (): void {
    it('keeps the value and name, and adds no second input', function (string $method, string $tag, string $type, string $value): void {
        $html = app(TemplateManager::class)->renderString(
            "{{ craft.cp.{$method}(_context)|raw }}",
            [
                'id' => 'starts-at',
                'name' => 'startsAt',
                'value' => new DateTimeImmutable('2026-08-05 12:30:00', new DateTimeZone('Europe/Brussels')),
                'timeZone' => false,
            ],
            TemplateMode::Cp,
        );

        $crawler = new Crawler($html);

        expect($html)->toContainTag($tag, ['name' => "startsAt[{$type}]"])
            ->and($html)->toContainTag('input', ['type' => $type, 'name' => "startsAt[{$type}]", 'value' => $value])
            ->and($crawler->filter('input[type="date"], input[type="time"]'))->toHaveCount(1);
    })->with([
        'date' => ['date', 'craft-input-date', 'date', '2026-08-05'],
        'time' => ['time', 'craft-input-time', 'time', '12:30'],
    ]);

    it('passes inputAttributes through to the input', function (): void {
        $html = app(TemplateManager::class)->renderString(
            '{{ craft.cp.date(_context)|raw }}',
            [
                'id' => 'starts-at',
                'name' => 'startsAt',
                'inputAttributes' => ['data' => ['target' => 'picker']],
            ],
            TemplateMode::Cp,
        );

        expect($html)->toContainTag('input', ['type' => 'date', 'data-target' => 'picker']);
    });

    it('omits the locale and timezone params when asked to', function (): void {
        $html = app(TemplateManager::class)->renderString(
            '{{ craft.cp.date(_context)|raw }}',
            [
                'id' => 'starts-at',
                'name' => 'startsAt',
                'outputLocaleParam' => false,
                'outputTzParam' => false,
            ],
            TemplateMode::Cp,
        );

        expect($html)->not->toContain('startsAt[locale]')
            ->and($html)->not->toContain('startsAt[timezone]');
    });
});

describe('config deprecations', function (): void {
    it('logs a deprecation for unsupported legacy config keys', function (string $method, array $config, string $needle): void {
        $logged = false;

        $mock = Mockery::mock(Deprecator::class);
        $mock->shouldReceive('log')
            ->once()
            ->withArgs(function (string $key, string $message) use (&$logged, $needle): bool {
                $logged = true;

                return str_contains($message, $needle);
            });
        app()->scoped(Deprecator::class, fn () => $mock);

        FormFields::$method($config);

        expect($logged)->toBeTrue();
    })->with([
        'lightswitch descriptionId' => ['lightswitchFromConfig', ['descriptionId' => 'custom'], 'descriptionId'],
        'button spinner' => ['buttonFromConfig', ['label' => 'Save', 'spinner' => true], 'spinner'],
    ]);

    it('logs nothing for faithfully mapped configs', function (): void {
        $mock = Mockery::mock(Deprecator::class);
        $mock->shouldNotReceive('log');
        app()->scoped(Deprecator::class, fn () => $mock);

        FormFields::lightswitchFromConfig(['id' => 'ls', 'on' => true, 'label' => 'Enabled']);
        FormFields::buttonFromConfig(['label' => 'Save', 'type' => 'submit', 'busyMessage' => 'Saving…']);
        FormFields::checkboxFromConfig(['id' => 'cb', 'label' => 'Agree', 'checked' => true]);
        FormFields::buttonGroupFromConfig(['options' => [['label' => 'A', 'value' => 'a']], 'static' => true]);

        expect(true)->toBeTrue();
    });
});

describe('editable tables', function (): void {
    it('preserves keyed legacy cells, per-cell choices, and submitted metadata', function (bool $twig, bool $static): void {
        $config = [
            'id' => 'sites',
            'name' => 'settings[sites]',
            'label' => 'Sites',
            'static' => $static,
            'includeRowId' => true,
            'cols' => [
                'heading' => ['type' => 'heading', 'heading' => 'Site'],
                'uri' => ['type' => 'singleline', 'heading' => 'URI', 'code' => true],
                'choice' => ['type' => 'select', 'heading' => 'Choice', 'options' => ['default' => 'Default']],
                'enabled' => ['type' => 'checkbox', 'heading' => 'Enabled', 'value' => 'yes'],
            ],
            'rows' => ['primary' => [
                'heading' => '<strong>Primary</strong>',
                'uri' => ['value' => 'articles/{slug}', 'hasErrors' => true],
                'choice' => ['value' => 'override', 'options' => ['override' => 'Override']],
                'enabled' => false,
                'rowId' => 'stable-row',
                'hiddenInputs' => ['token' => 'retained'],
            ]],
        ];
        $html = $twig
            ? app(TemplateManager::class)->renderString('{{ craft.cp.editableTable(config)|raw }}', ['config' => $config], TemplateMode::Cp)
            : FormFields::editableTableFieldHtml($config);
        $input = new Crawler($html);
        $payload = json_decode($input->filter('craft-table-ui')->attr('data-payload'), true, flags: JSON_THROW_ON_ERROR);
        $control = $payload['nodes'][0]['control'];
        $row = $payload['values']['settings']['sites']['primary'];
        $cells = collect($control['uis'][0]['nodes'])->keyBy(fn (array $node): string => end($node['control']['path']));

        expect($row)->toMatchArray([
            'uri' => 'articles/{slug}', 'choice' => 'override', 'enabled' => false,
            'rowId' => 'stable-row', 'token' => 'retained',
        ])
            ->and($control['mode'])->toBe($static ? 'readOnly' : 'editable')
            ->and($control['props']['errors']['primary']['uri'])->toBeTrue()
            ->and($cells['choice']['control']['props']['options'])->toBe([['label' => 'Override', 'value' => 'override']])
            ->and($cells['enabled']['control']['props']['checkedValue'])->toBe('yes')
            ->and($cells['token']['control']['path'])->toBe(['settings', 'sites', 'primary', 'token']);
    })->with([
        'PHP editable' => [false, false],
        'Twig editable' => [true, false],
        'PHP static' => [false, true],
        'Twig static' => [true, true],
    ]);
});

describe('field helper methods', function (): void {
    it('renders expected markers', function (string $needle, string $method, array $config = []): void {
        $html = FormFields::$method($config);

        expect($html)->toContain($needle);
    })->with([
        ['type="checkbox"', 'checkboxFieldHtml'],
        ['color-input', 'colorFieldHtml'],
        ['editable', 'editableTableFieldHtml', ['name' => 'test']],
        ['lightswitch', 'lightswitchFieldHtml'],
        ['<craft-input-password', 'passwordFieldHtml'],
        ['<craft-select', 'selectFieldHtml'],
        ['<craft-input-money', 'moneyFieldHtml', ['name' => 'price']],
        ['<craft-icon-picker', 'iconPickerFieldHtml', ['name' => 'icon']],
        ['<craft-combobox', 'colorSelectFieldHtml', ['name' => 'color']],
        ['type="text"', 'textFieldHtml'],
        ['slot="suffix"', 'textFieldHtml', ['unit' => 'Test unit']],
        ['>Test unit</div>', 'textFieldHtml', ['unit' => 'Test unit']],
        ['<textarea', 'textareaFieldHtml'],
    ]);

    it('maps text expander triggers onto text fields', function (): void {
        $html = FormFields::textFieldHtml([
            'id' => 'path',
            'name' => 'path',
            'textExpanderTriggers' => [[
                'trigger' => '$',
                'boundary' => 'start',
                'options' => [['label' => '$BASE_PATH', 'value' => '$BASE_PATH']],
            ]],
        ]);

        expect($html)->toContainTag('craft-text-expander', ['for' => 'path']);
    });
});

describe('addressFieldsHtml', function (): void {
    it('renders required markers from the live address ruleset', function (): void {
        $address = new TestAddressForFormFields(['countryCode' => 'US']);
        $originalScenario = $address->ruleset->getScenario();

        $html = FormFields::addressFieldsHtml($address);

        expect((bool) preg_match('/<craft-field[^>]*data-attribute="addressLine1"[^>]*\brequired\b/', $html))->toBeTrue()
            ->and((bool) preg_match('/<craft-field[^>]*data-attribute="sortingCode"[^>]*\brequired\b/', $html))->toBeFalse()
            ->and($address->ruleset->getScenario())->toBe($originalScenario);
    });
});

describe('selectizeHtml', function (): void {
    it('maps a boolean value onto the boolean option values', function (): void {
        // Legacy configs hand booleans straight through, and the combobox only
        // takes an option value.
        expect(FormFields::selectizeHtml([
            'name' => 'enabled',
            'value' => true,
            'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']],
        ]))->toContain(' value="1"')
            ->and(FormFields::selectizeHtml([
                'name' => 'enabled',
                'value' => false,
                'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']],
            ]))->toContain(' value="0"');
    });

    it('casts a numeric value to its option value', function (): void {
        expect(FormFields::selectizeHtml([
            'name' => 'limit',
            'value' => 25,
            'options' => [['value' => '25', 'label' => '25']],
        ]))->toContain(' value="25"');
    });

    it('keeps the native multiple select, which posts an array', function (): void {
        $html = FormFields::selectizeHtml([
            'name' => 'values',
            'values' => ['live', 'pending'],
            'options' => [
                ['value' => 'live', 'label' => 'Live'],
                ['value' => 'pending', 'label' => 'Pending'],
                ['value' => 'expired', 'label' => 'Expired'],
            ],
            'multi' => true,
        ]);

        // `values[]` is the name legacy condition rules post under, and it has
        // to be on the control whether or not anything is selected.
        expect($html)->toContain('name="values[]"')
            ->and($html)->toContain('<option value="live" selected>')
            ->and($html)->toContain('<option value="pending" selected>')
            ->and($html)->not->toContain('<option value="expired" selected>')
            ->and($html)->not->toContain('<craft-combobox');
    });

    it('colors option status dots by their status', function (): void {
        $html = FormFields::selectizeHtml([
            'name' => 'enabled',
            'value' => '1',
            'options' => [
                ['value' => '1', 'label' => 'Yes', 'data' => ['status' => 'enabled']],
                ['value' => '0', 'label' => 'No', 'data' => ['status' => 'white']],
                ['value' => '2', 'label' => 'Maybe', 'data' => ['status' => 'success']],
            ],
        ]);

        expect(html_entity_decode($html))->toContain('"indicator":{"fill":"enabled"}')
            ->and(html_entity_decode($html))->toContain('"indicator":{"fill":"white"}')
            ->and(html_entity_decode($html))->toContain('"indicator":{"fill":"success"}');
    });

    it('renders a single select as a combobox', function (): void {
        $html = FormFields::selectizeHtml([
            'name' => 'status',
            'value' => 'live',
            'options' => [['value' => 'live', 'label' => 'Live']],
        ]);

        expect($html)->toContain('<craft-combobox')
            ->and($html)->toContain('name="status"');
    });
});

describe('selectHtml', function (): void {
    it('renders a craft-select with legacy toggle and container attributes', function (): void {
        $html = FormFields::selectHtml([
            'id' => 'type',
            'name' => 'type',
            'value' => 'b',
            'options' => [['optgroup' => 'Group'], 'a' => 'A', 'b' => 'B'],
            'toggle' => true,
            'targetPrefix' => 'type-',
            'containerAttributes' => ['data-foo' => 'bar'],
        ]);

        expect($html)
            ->toContainTag('craft-select', ['name' => 'type', 'data-foo' => 'bar'])
            ->toContainTag('select', ['id' => 'type', 'class' => 'form-control fieldtoggle', 'data-target-prefix' => 'type-'])
            ->toContainTag('optgroup', ['label' => 'Group'])
            ->toContainTag('option', ['value' => 'b', 'selected' => true]);
    });
});

describe('moneyInputHtml', function (): void {
    it('renders a craft-input-money that posts the value and locale', function (): void {
        $html = FormFields::moneyInputHtml([
            'id' => 'price',
            'name' => 'price',
            'value' => '12.50',
            'currency' => 'EUR',
            'decimals' => 2,
            'showClear' => false,
        ]);

        expect($html)
            ->toContainTag('craft-input-money', ['currency' => 'EUR', 'decimals' => '2', 'clearable' => 'false'])
            ->toContainTag('input', ['name' => 'price[value]', 'value' => '12.50'])
            ->toContainTag('input', ['type' => 'hidden', 'name' => 'price[locale]']);
    });
});

describe('colorSelectHtml', function (): void {
    it('lists the named palette with a blank option by default', function (): void {
        $html = html_entity_decode(FormFields::colorSelectHtml(['name' => 'color']));

        expect($html)
            ->toContain(' value="__blank__"')
            ->toContain('"value":"__blank__"')
            ->toContain('"value":"rose"')
            ->not->toContain('"value":"gray"');
    });

    it('selects the value of a Color enum', function (): void {
        expect(FormFields::colorSelectHtml(['name' => 'color', 'value' => Color::Teal, 'withBlankOption' => false]))
            ->toContain(' value="teal"');
    });
});

describe('timeZoneHtml', function (): void {
    it('lists every time zone', function (): void {
        $html = html_entity_decode(FormFields::timeZoneHtml(['name' => 'tz', 'value' => 'Europe/Brussels']));

        expect($html)
            ->toContain(' value="Europe/Brussels"')
            ->toContain('"value":"America\\/New_York"');
    });
});

describe('iconPickerHtml', function (): void {
    it('maps static onto the disabled state', function (): void {
        expect(FormFields::iconPickerHtml(['name' => 'icon', 'value' => 'star', 'static' => true]))
            ->toContainTag('craft-icon-picker', ['name' => 'icon', 'value' => 'star', 'disabled' => true]);
    });

    it('passes the allowed icon sets', function (): void {
        expect(FormFields::iconPickerHtml(['name' => 'icon', 'sets' => ['fontawesome', 'custom']]))
            ->toContainTag('craft-icon-picker', ['sets' => '["fontawesome","custom"]'])
            ->and(FormFields::iconPickerHtml(['name' => 'icon']))->not->toContain(' sets=');
    });
});

describe('multiSelectHtml', function (): void {
    it('posts an array and an empty value when nothing is selected', function (): void {
        $html = FormFields::multiSelectHtml([
            'id' => 'ms',
            'name' => 'colors',
            'values' => ['orange'],
            'options' => [
                ['optgroup' => 'Warm'],
                ['label' => 'Red', 'value' => 'red'],
                ['label' => 'Orange', 'value' => 'orange'],
                ['optgroup' => 'Cool'],
                ['label' => 'Blue', 'value' => 'blue'],
            ],
            'class' => 'selectize',
        ]);

        expect($html)
            ->toContainTag('input', ['type' => 'hidden', 'name' => 'colors', 'value' => ''])
            ->toContainTag('div', ['class' => 'selectize multiselect'])
            ->toContainTag('select', ['id' => 'ms', 'name' => 'colors[]', 'multiple' => true])
            ->toContainTag('optgroup', ['label' => 'Warm'])
            ->toContainTag('optgroup', ['label' => 'Cool'])
            ->toContainTag('option', ['value' => 'orange', 'selected' => true])
            ->toContainTag('option', ['value' => 'red', 'selected' => false]);
    });
});

describe('rangeHtml', function (): void {
    it('pairs the slider with a number input and syncs them', function (): void {
        $html = FormFields::rangeHtml([
            'id' => 'r',
            'name' => 'amount',
            'min' => 0,
            'max' => 10,
            'step' => 2,
            'value' => 4,
            'suffix' => '%',
            'labelId' => 'r-label',
        ]);

        expect($html)
            ->toContainTag('input', [
                'type' => 'range',
                'id' => 'r',
                'name' => 'amount',
                'value' => '4',
                'step' => '2',
                'aria-labelledby' => 'r-label',
                'aria-describedby' => 'r-desc',
            ])
            ->toContainTag('input', ['type' => 'number', 'id' => 'r-num', 'value' => '4'])
            ->and(HtmlStack::bodyHtml())->toContain('document.getElementById("r")');
    });
});
