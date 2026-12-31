<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\QueryParam;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\Conditions\OptionsFieldConditionRule;
use CraftCms\Cms\Field\Contracts\DefaultableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\PreviewableFieldInterface;
use CraftCms\Cms\Field\Data\MultiOptionsFieldData;
use CraftCms\Cms\Field\Data\OptionData;
use CraftCms\Cms\Field\Data\SingleOptionFieldData;
use CraftCms\Cms\Field\Events\InputOptionsResolving;
use CraftCms\Cms\Gql\Arguments\OptionField as OptionFieldArguments;
use CraftCms\Cms\Gql\Resolvers\OptionField as OptionFieldResolver;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Control as BaseControl;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Rules\ColorRule;
use GraphQL\Type\Definition\Type;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;
use Override;

use function CraftCms\Cms\t;

/**
 * BaseOptionsField is the base class for classes representing an options field.
 *
 * @phpstan-import-type ArgumentConfig from \GraphQL\Type\Definition\Argument
 *
 * @phpstan-type Option array{label:string, value:string, default?:bool|string, icon?:string|null, color?:string|null}
 * @phpstan-type Optgroup array{optgroup:string}
 *
 * @since 6.0.0
 */
abstract class BaseOptionsField extends Field implements DefaultableFieldInterface, InputSchemaFieldInterface, MergeableFieldInterface, PreviewableFieldInterface
{
    /**
     * @var bool Whether the field should support multiple selections
     */
    protected static bool $multi = false;

    /**
     * @var bool Whether the field should support optgroups
     */
    protected static bool $optgroups = false;

    /**
     * @var bool Whether field options should include an icon setting
     */
    protected static bool $optionIcons = false;

    /**
     * @var bool Whether field options should include a color setting
     */
    protected static bool $optionColors = false;

    /**
     * @var bool Whether the field should allow adding a custom option
     */
    protected static bool $allowCustomOptions = false;

    /**
     * @since 6.0.0
     */
    public static function supportsOptgroups(): bool
    {
        return static::$optgroups;
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s', static::$multi ? MultiOptionsFieldData::class : SingleOptionFieldData::class);
    }

    #[Override]
    public static function dbType(): string
    {
        return static::$multi ? Query::TYPE_JSON : Query::TYPE_STRING;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        if (! static::$multi) {
            parent::modifyQuery($query, $instances, $value, $elementQuery);

            return;
        }

        $param = QueryParam::parse($value);

        if ($param->values === []) {
            return;
        }

        if ($param->operator === QueryParam::NOT) {
            $param->operator = QueryParam::OR;
            $negate = true;
        } else {
            $negate = false;
        }

        $valueSql = self::valueColumn($instances);

        if ($valueSql === null) {
            return;
        }

        $isEmptyValueParam = fn (mixed $value): bool => is_string($value) &&
            in_array(strtolower($value), [':empty:', ':notempty:', 'not :empty:'], true);

        // Check each field instance's JSON directly. The coalesced value SQL returns a value
        // stored as a single string as plain text, which can't be read as JSON.
        $jsonColumns = array_map(
            fn (self $field): string => "elements_sites.content->{$field->layoutElement->uid}",
            array_filter($instances, fn (self $field): bool => isset($field->layoutElement)),
        );

        $applyConditions = function (Builder $query) use ($param, $valueSql, $jsonColumns, $isEmptyValueParam): void {
            foreach ($param->values as $value) {
                if ($isEmptyValueParam($value)) {
                    $query->whereParam($valueSql, $value, columnType: Query::TYPE_JSON, boolean: $param->operator);

                    continue;
                }

                if (is_string($value)) {
                    $value = Query::unescapeParam($value);
                }

                $query->where(function (Builder $query) use ($jsonColumns, $value): void {
                    // Skip empty instances, so they can't make a negated condition null
                    foreach ($jsonColumns as $column) {
                        $query->orWhere(fn (Builder $query) => $query
                            ->whereNotNull($column)
                            ->whereJsonContains($column, $value));
                    }
                }, boolean: $param->operator);
            }
        };

        if ($negate && Collection::make($param->values)->doesntContain($isEmptyValueParam)) {
            $query->where(function (Builder $query) use ($jsonColumns, $applyConditions): void {
                $query->where(function (Builder $query) use ($jsonColumns): void {
                    foreach ($jsonColumns as $column) {
                        $query->whereNull($column);
                    }
                })->orWhereNot($applyConditions);
            });

            return;
        }

        $query->where($applyConditions, boolean: $negate ? 'and not' : 'and');
    }

    /** @param list<static> $instances */
    private static function valueColumn(array $instances): string|Expression|null
    {
        if (count($instances) === 1 && isset($instances[0]->layoutElement)) {
            return "elements_sites.content->{$instances[0]->layoutElement->uid}";
        }

        return static::valueSql($instances);
    }

    /** @var list<Option|Optgroup> The available options */
    public array $options;

    /**
     * @var bool Whether a custom option is allowed.
     */
    public bool $customOptions = false;

    public function __construct($config = [])
    {
        // Normalize the options
        $options = [];
        if (isset($config['options']) && is_array($config['options'])) {
            foreach ($config['options'] as $key => $option) {
                // Old school?
                if (! is_array($option)) {
                    $options[] = [
                        'label' => $option,
                        'value' => $key,
                        'default' => '',
                    ];
                } elseif (! empty($option['isOptgroup'])) {
                    // isOptgroup will be set if this is a settings request
                    $options[] = [
                        'optgroup' => $option['label'],
                    ];
                } elseif (isset($option['optgroup'])) {
                    $options[] = ['optgroup' => $option['optgroup']];
                } else {
                    unset($option['isOptgroup'], $option['_draftOptgroup']);
                    // Blank cells are posted as null (ConvertEmptyStringsToNull), and null keys don't survive saving
                    $option['label'] = (string) ($option['label'] ?? '');
                    $option['value'] = (string) ($option['value'] ?? '');
                    // The color input posts hex values without a leading #
                    if (is_string($option['color'] ?? null) && $option['color'] !== '') {
                        $option['color'] = ColorRule::normalizeColor($option['color']);
                    }
                    $options[] = $option;
                }
            }
        }
        $config['options'] = $options;

        // remove unused settings
        unset($config['multi'], $config['optgroups'], $config['columnType']);

        if (! static::$allowCustomOptions) {
            unset($config['customOptions']);
        }

        parent::__construct($config);
    }

    #[Override]
    public function settingsAttributes(): array
    {
        $attributes = parent::settingsAttributes();
        $attributes[] = 'options';
        $attributes[] = 'customOptions';

        return $attributes;
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'options' => ['array'],
        ]);
    }

    public function afterValidate(?Validator $validator = null): void
    {
        $labels = [];
        $values = [];
        $hasDuplicateLabels = false;
        $hasDuplicateValues = false;
        $hasInvalidColors = false;
        $optgroup = '__root__';

        foreach ($this->options as $option) {
            // Ignore optgroups
            if (array_key_exists('optgroup', $option)) {
                $optgroup = $option['optgroup'];

                continue;
            }

            $label = (string) $option['label'];
            $value = (string) $option['value'];

            if (isset($labels[$optgroup][$label])) {
                $option['label'] = [
                    'value' => $label,
                    'hasErrors' => true,
                ];
                $hasDuplicateLabels = true;
            }

            if (isset($values[$value])) {
                $option['value'] = [
                    'value' => $value,
                    'hasErrors' => true,
                ];
                $hasDuplicateValues = true;
            }

            $labels[$optgroup][$label] = $values[$value] = true;

            if (static::$optionColors && ! empty($option['color'])) {
                $option['color'] = ColorRule::normalizeColor($option['color']);

                $colorValidator = ValidatorFacade::make(
                    data: ['color' => $option['color']],
                    rules: ['color' => new ColorRule],
                );

                if ($colorValidator->fails()) {
                    $hasInvalidColors = true;
                    $option['color'] = [
                        'value' => $option['color'],
                        'hasErrors' => true,
                    ];
                }
            }
        }

        if ($hasDuplicateLabels) {
            $validator->errors()->add('options', t('All option labels must be unique.'));
        }

        if ($hasDuplicateValues) {
            $validator->errors()->add('options', t('All option values must be unique.'));
        }

        if ($hasInvalidColors) {
            $validator->errors()->add('options', t('All color values must be valid.'));
        }
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $columns = [];
        if (static::supportsOptgroups()) {
            $columns['isOptgroup'] = [
                'heading' => t('Optgroup?'),
                'type' => 'checkbox',
                'class' => 'thin',
                'toggle' => ['!value', '!icon', '!color', '!default'],
            ];
        }
        $columns['label'] = [
            'heading' => t('Option Label'),
            'type' => 'singleline',
            'autopopulate' => 'value',
        ];
        $columns['value'] = [
            'heading' => t('Value'),
            'type' => 'singleline',
            'class' => 'code',
        ];
        if (static::$optionIcons) {
            $columns['icon'] = ['heading' => t('Icon'), 'type' => 'icon', 'class' => 'thin'];
        }
        if (static::$optionColors) {
            $columns['color'] = ['heading' => t('Color'), 'type' => 'color', 'class' => 'thin'];
        }
        $columns['default'] = [
            'heading' => t('Default?'),
            'type' => 'checkbox',
            'radioMode' => ! static::$multi,
            'class' => 'thin centered',
        ];

        $rows = array_map(function (array $option): array {
            if (isset($option['optgroup'])) {
                $option['isOptgroup'] = true;
                $option['label'] = Arr::pull($option, 'optgroup');
            }

            return $option;
        }, $this->options ?: [['label' => '', 'value' => '']]);

        return Ui::make([
            UiField::make($this->optionsSettingLabel())
                ->instructions(t('Define the available options.'))
                ->control(Table::make('options')
                    ->columns($columns)
                    ->allowAdd()
                    ->allowDelete()
                    ->allowReorder()
                    ->value($rows)),
        ])->when(
            static::$allowCustomOptions,
            fn (Ui $ui): Ui => $ui->add(
                UiField::make(t('Allow custom options'))
                    ->control(Lightswitch::make('customOptions')->value($this->customOptions)),
            ),
        );
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $options = [];
        $group = null;

        foreach ($this->translatedOptions(true, $context->value, $context->element) as $option) {
            if (isset($option['optgroup'])) {
                $group = $option['optgroup'];

                continue;
            }

            $options[] = Arr::whereNotNull([
                ...Arr::only($option, ['label', 'value', 'disabled', 'icon', 'color', 'custom']),
                'group' => $group,
            ]);
        }

        return Choice::make($context->path)
            ->options($options)
            ->multiple(static::$multi)
            ->presentation($this->uiPresentation())
            ->allowCustom(static::$allowCustomOptions && $this->customOptions)
            ->value($this->encodeValue($context->value));
    }

    /**
     * Returns the field's options for a combobox, with each optgroup's options nested in it.
     *
     * @return list<array<string, mixed>>
     */
    protected function comboboxOptions(FieldContext $context): array
    {
        $options = [];
        $group = null;

        foreach ($this->translatedOptions(true, $context->value, $context->element) as $option) {
            if (isset($option['optgroup'])) {
                if ($group !== null) {
                    $options[] = $group;
                }

                $group = ['type' => 'optgroup', 'label' => $option['optgroup'], 'options' => []];

                continue;
            }

            $data = match (true) {
                isset($option['icon']) => array_filter(['icon' => $option['icon'], 'color' => $option['color'] ?? null]),
                isset($option['color']) => ['indicator' => ['fill' => $option['color']]],
                default => null,
            };

            $comboboxOption = array_filter([
                'label' => $option['label'],
                'value' => $option['value'],
                'data' => $data,
            ], fn (mixed $value): bool => $value !== null);

            if ($group !== null) {
                $group['options'][] = $comboboxOption;
            } else {
                $options[] = $comboboxOption;
            }
        }

        if ($group !== null) {
            $options[] = $group;
        }

        return $options;
    }

    protected function uiPresentation(): ChoicePresentation
    {
        return static::$multi ? ChoicePresentation::Checkboxes : ChoicePresentation::Select;
    }

    /** @return list<string>|string|null */
    #[Override]
    public function getDefaultValue(): array|string|null
    {
        return $this->defaultValue();
    }

    #[Override]
    public function normalizeValueForImport(mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): mixed
    {
        return static::$multi ? $importer->listValue($value) : $value;
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof MultiOptionsFieldData || $value instanceof SingleOptionFieldData) {
            return $value;
        }

        if (is_string($value) && (
            str_starts_with($value, '[') ||
            str_starts_with($value, '{')
        )) {
            $value = Json::decodeIfJson($value);
        } elseif ($value === '' && static::$multi) {
            $value = [];
        } elseif (is_string($value) && strtolower($value) === '__blank__') {
            $value = '';
        } elseif ($value === null && $this->isFresh($element)) {
            $value = $this->defaultValue();
        }

        // Normalize to an array of strings
        $selectedValues = [];
        foreach ((array) $value as $val) {
            $val = (string) $val;
            if (str_starts_with($val, 'base64:')) {
                $val = base64_decode(Str::chopStart($val, 'base64:'));
            }
            $selectedValues[] = $val;
        }

        $selectedBlankOption = false;
        /** @var OptionData[] $options */
        $options = [];
        $optionValues = [];
        foreach ($this->options() as $option) {
            if (! isset($option['optgroup'])) {
                $selected = $this->isOptionSelected($option, $value, $selectedValues, $selectedBlankOption);
                $options[] = new OptionData(
                    $option['label'],
                    $option['value'],
                    $selected,
                    true,
                    $option['icon'] ?? null,
                    $option['color'] ?? null,
                );
                $optionValues[] = (string) $option['value'];
            }
        }

        if (static::$multi) {
            // Convert the value to a MultiOptionsFieldData object
            $selectedOptions = [];
            foreach ($selectedValues as $selectedValue) {
                $index = array_search($selectedValue, $optionValues, true);
                $valid = $index !== false;
                $label = $valid ? $options[$index]->label : null;
                $icon = $valid ? $options[$index]->icon : null;
                $color = $valid ? $options[$index]->color : null;
                $selectedOptions[] = new OptionData($label, $selectedValue, true, $valid, $icon, $color);
            }
            $value = new MultiOptionsFieldData($selectedOptions);
        } elseif ($selectedValues !== []) {
            // Convert the value to a SingleOptionFieldData object
            $selectedValue = reset($selectedValues);
            $index = array_search($selectedValue, $optionValues, true);
            $valid = $index !== false;
            $label = $valid ? $options[$index]->label : null;
            $icon = $valid ? $options[$index]->icon : null;
            $color = $valid ? $options[$index]->color : null;
            $value = new SingleOptionFieldData($label, $selectedValue, true, $valid, $icon, $color);
        } else {
            $value = new SingleOptionFieldData(null, null, true, false);
        }

        $value->setOptions($options);

        return $value;
    }

    /**
     * Check if given option should be marked as selected.
     *
     * @param  Option  $option
     * @param  list<string>  $selectedValues
     */
    protected function isOptionSelected(array $option, mixed $value, array &$selectedValues, bool &$selectedBlankOption): bool
    {
        return in_array($option['value'], $selectedValues, true);
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof MultiOptionsFieldData) {
            $serialized = [];
            // Build the list out in the original option order
            foreach ($value->getOptions() as $option) {
                if ($option->selected) {
                    $serialized[] = $option->value;
                }
            }

            if ($this->customOptions) {
                foreach ($value as $option) {
                    /** @var OptionData $option */
                    if (! $option->valid && $option->value !== null && $option->value !== '') {
                        $serialized[] = $option->value;
                    }
                }
            }

            // return null if there are no selected options
            // (see https://github.com/craftcms/cms/pull/19019)
            return $serialized ?: null;
        }

        return parent::serializeValue($value, $element);
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        $keywords = [];

        if (static::$multi) {
            /** @var MultiOptionsFieldData|OptionData[] $value */
            foreach ($value as $option) {
                $keywords[] = $option->value;
                $keywords[] = $option->label;
            }
        } else {
            /** @var SingleOptionFieldData $value */
            if ($value->value !== null) {
                $keywords[] = $value->value;
                $keywords[] = $value->label;
            }
        }

        return implode(' ', $keywords);
    }

    public function getElementConditionRuleType(): array|string
    {
        return OptionsFieldConditionRule::class;
    }

    /** @return list<\Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        // Custom options are, by definition, not among the field's options
        if ($this->customOptions) {
            return [];
        }

        return [
            function ($attribute, $value, $fail) use ($element): void {
                if ($this->isValueEmpty($value, $element)) {
                    return;
                }

                $options = $value instanceof MultiOptionsFieldData ? $value : [$value];

                if (Collection::make($options)->contains(fn (OptionData $option): bool => ! $option->valid)) {
                    $fail(t('{attribute} is invalid.', [
                        'attribute' => ':attribute',
                    ]));
                }
            },
        ];
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        if ($value instanceof MultiOptionsFieldData) {
            return count($value) === 0;
        }

        return $value->value === null || $value->value === '';
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if (static::$multi) {
            /** @var MultiOptionsFieldData $value */
            $labels = [];

            foreach ($value as $option) {
                /** @var OptionData $option */
                if (! $this->isValueEmpty($option, $element)) {
                    // Custom values have no label
                    $labels[] = Html::encode($option->label
                        ? t((string) $option->label, category: 'site')
                        : (string) $option->value);
                }
            }

            return implode(', ', $labels);
        }

        /** @var SingleOptionFieldData $value */
        if (! $this->isValueEmpty($value, $element)) {
            $parts = [];
            if (isset($value->icon)) {
                $parts[] = Html::tag('div', Icons::svg($value->icon), [
                    'class' => ['cp-icon', 'small'],
                    'style' => array_filter([
                        'color' => $value->color,
                    ]),
                ]);
            } elseif (isset($value->color)) {
                $parts[] = Html::tag('craft-indicator', '', ['fill' => $value->color]);
            }
            // Custom values have no label
            $parts[] = Html::tag('div', Html::encode($value->label
                ? t((string) $value->label, category: 'site')
                : (string) $value->value
            ));

            return Html::beginTag('div', ['class' => ['flex', 'flex-inline', 'items-center', 'gap-sm']])
                .implode('', $parts)
                .Html::endTag('div');
        }

        return '';
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        $options = array_values(array_filter($this->options, fn (array $option): bool => ! empty($option['value'])));

        if ($options === []) {
            return t('Option Label');
        }

        $labels[] = $options[0]['label'];

        if (static::$multi) {
            $labels[] = array_pop($options)['label'];
        }

        $labels = array_map(Html::encode(...), $labels);

        return implode(', ', $labels);
    }

    /**
     * Returns whether the field type supports storing multiple selected options.
     *
     * @see multi
     */
    public function getIsMultiOptionsField(): bool
    {
        return static::$multi;
    }

    /**
     * @return array{
     *     name:string|null,
     *     type:Type,
     *     args:array<string, ArgumentConfig>,
     *     resolve:string,
     * }
     */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => static::$multi ? Type::listOf(Type::string()) : Type::string(),
            'args' => OptionFieldArguments::getArguments(),
            'resolve' => OptionFieldResolver::class.'::resolve',
        ];
    }

    /** @return Type|array{name:string, type:Type, description:string} */
    #[Override]
    public function getContentGqlMutationArgumentType(): Type|array
    {
        $values = [];

        foreach ($this->options as $option) {
            if (! isset($option['optgroup'])) {
                $values[] = '“'.$option['value'].'”';
            }
        }

        return [
            'name' => $this->handle,
            'type' => static::$multi ? Type::listOf(Type::string()) : Type::string(),
            'description' => implode("\n\n", array_filter([
                $this->instructions,
                t('The allowed values are [{values}]', ['values' => implode(', ', $values)]),
            ])),
        ];
    }

    /**
     * Returns the label for the Options setting.
     */
    protected function optionsSettingLabel(): string
    {
        return t('Options');
    }

    /**
     * Returns the available options (and optgroups) for the field.
     *
     * Each option should be defined as a nested array with the following keys:
     *
     * - `label` – The option label
     * - `value`– The option value
     *
     * To define an optgroup, add an array with an `optgroup` key, set to the label of the optgroup.
     *
     * ```php
     * [
     *   ['label' => 'Foo', 'value' => 'foo'],
     *   ['label' => 'Bar', 'value' => 'bar'],
     *   ['optgroup' => 'Fruit']
     *   ['label' => 'Apple', 'value' => 'apple'],
     *   ['label' => 'Orange', 'value' => 'orange'],
     *   ['label' => 'Banana', 'value' => 'banana'],
     * ]
     * ```
     *
     * @return list<Option|Optgroup>
     */
    protected function options(): array
    {
        return $this->options ?? [];
    }

    /**
     * Returns the field options, with labels run through t().
     *
     * @param  bool  $encode  Whether the option values should be base64-encoded
     * @param  mixed  $value  The field’s value. This will either be the [[normalizeValue()|normalized value]],
     *                        raw POST data (i.e. if there was a validation error), or null
     * @param  ElementInterface|null  $element  The element the field is associated with, if there is one
     * @return list<array{optgroup:string}|array{label:string|null, value:string|list<string>, color?:string|null, icon?:string|null, custom?:true}>
     */
    protected function translatedOptions(bool $encode = false, mixed $value = null, ?ElementInterface $element = null): array
    {
        $options = $this->options();
        $translatedOptions = [];

        event($event = new InputOptionsResolving(
            field: $this,
            options: $options,
            value: $value,
            element: $element,
        ));

        foreach ($event->options as $option) {
            if (isset($option['optgroup'])) {
                $translatedOptions[] = [
                    'optgroup' => t($option['optgroup'], category: 'site'),
                ];
            } else {
                $translatedOptions[] = [
                    'label' => t($option['label'], category: 'site'),
                    'value' => $encode ? $this->encodeValue($option['value']) : $option['value'],
                    'color' => static::$optionColors && ! empty($option['color']) ? $option['color'] : null,
                    'icon' => static::$optionIcons && (! empty($option['icon']) || ($option['icon'] ?? null) === '0') ? $option['icon'] : null,
                ];
            }
        }

        if ($this->customOptions) {
            $selectedOptions = $value instanceof MultiOptionsFieldData ? $value : [$value];
            foreach ($selectedOptions as $option) {
                /** @var OptionData $option */
                // An empty value isn't a custom option
                if (! $option->valid && $option->value !== null && $option->value !== '') {
                    $translatedOptions[] = [
                        'label' => $option->value,
                        'value' => $option->value,
                        'custom' => true,
                    ];
                }
            }
        }

        return $translatedOptions;
    }

    /** @return string|list<string>|null Base64-encodes a value. */
    protected function encodeValue(OptionData|MultiOptionsFieldData|string|null $value): string|array|null
    {
        if ($value instanceof MultiOptionsFieldData) {
            /** @var OptionData[] $options */
            $options = (array) $value;

            return array_map($this->encodeValue(...), $options);
        }

        if ($value instanceof OptionData) {
            if (! $value->valid) {
                return $value->value;
            }

            $value = $value->value;
        }

        if ($value === null || $value === '') {
            return $value;
        }

        return sprintf('base64:%s', base64_encode($value));
    }

    /**
     * Returns the default field value.
     *
     * @return string[]|string|null
     */
    protected function defaultValue(): array|string|null
    {
        if (static::$multi) {
            $defaultValues = [];

            foreach ($this->options() as $option) {
                if (! empty($option['default'])) {
                    $defaultValues[] = $option['value'];
                }
            }

            return $defaultValues;
        }

        foreach ($this->options() as $option) {
            if (! empty($option['default'])) {
                return $option['value'];
            }
        }

        return null;
    }

    /**
     * Returns whether the default option should be selected in place of the given value,
     * because the value is empty or doesn’t match an option (and isn’t a custom option).
     */
    protected function selectsDefaultInstead(mixed $value): bool
    {
        $default = $this->defaultValue();

        if (! $value instanceof SingleOptionFieldData || $value->valid || $default === null) {
            return false;
        }

        if ($value->value === null || $value->value === '') {
            // A blank default option is already selected for an empty value
            return $default !== '';
        }

        return ! $this->customOptions;
    }

    /**
     * Returns the control that `$control` makes for the field, showing the default option in place of an
     * empty or invalid value per {@see selectsDefaultInstead()}. The client then submits the default with
     * the next save, even if the author doesn't touch the field.
     *
     * @param  callable(FieldContext): Control  $control
     */
    protected function controlWithDefaultInstead(FieldContext $context, callable $control): Control
    {
        // Previews and read-only views show what's stored, as nothing there gets saved
        if (
            $context->ui->preview ||
            $context->mode !== ControlMode::Editable ||
            $context->ui->mode !== ControlMode::Editable ||
            ! $this->selectsDefaultInstead($context->value)
        ) {
            return $control($context);
        }

        $result = $control(new FieldContext(
            $context->path,
            // Encoded, so option values such as `[1,2]` aren't read as serialized input
            $this->normalizeValue($this->encodeValue($this->defaultValue()), null),
            $context->element,
            $context->ui,
            $context->mode,
            $context->inline,
        ));

        if ($result instanceof BaseControl) {
            /** @var SingleOptionFieldData $value */
            $value = $context->value;
            $result->initialValue($value->value);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        $values = array_values(array_map(
            static fn (array $option): string => (string) $option['value'],
            array_filter($this->options, static fn (array $option): bool => isset($option['value'])),
        ));
        $itemSchema = ['type' => 'string'];

        if (! $this->customOptions && $values !== []) {
            $itemSchema['enum'] = $values;
        }

        return $this->getIsMultiOptionsField()
            ? ['type' => 'array', 'items' => $itemSchema]
            : $itemSchema;
    }
}
