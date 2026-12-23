<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

use CraftCms\Cms\Condition\BaseCondition;
use CraftCms\Cms\Condition\ConditionBuilderRenderer;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use InvalidArgumentException;

/**
 * @since 6.0.0
 */
class ConditionBuilder extends Control
{
    /** @var class-string<ConditionInterface>|null */
    private ?string $conditionClass = null;

    /** @var class-string<ElementInterface>|null */
    private ?string $elementType = null;

    /** @var list<string> */
    private array $queryParams = [];

    private bool $forProjectConfig = false;

    /** @var list<array<string, mixed>> */
    private array $fieldLayouts = [];

    private ?string $addRuleLabel = null;

    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        return self::builderHtml(
            is_array($value) ? $value : [],
            $control->props['conditionClass'],
            $control->props['queryParams'],
            (bool) $control->props['forProjectConfig'],
            $attributes['name'],
            $attributes['name'] === null,
            $control->props['fieldLayouts'] ?? [],
            $control->props['addRuleLabel'] ?? null,
            $control->props['elementType'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  class-string<ConditionInterface>  $conditionClass
     * @param  list<string>  $queryParams
     * @param  list<array<string, mixed>>  $fieldLayouts
     * @param  class-string<ElementInterface>|null  $elementType
     */
    public static function builderHtml(
        array $value,
        string $conditionClass,
        array $queryParams,
        bool $forProjectConfig,
        ?string $name,
        bool $disabled,
        array $fieldLayouts = [],
        ?string $addRuleLabel = null,
        ?string $elementType = null,
    ): string {
        $condition = self::condition($value, $conditionClass, $queryParams, $forProjectConfig, $fieldLayouts, $addRuleLabel, $elementType);
        $condition->mainTag = 'div';
        $condition->name = $name === null ? 'condition' : self::leafName($name);
        $namespace = $name === null ? null : self::parentInputName($name);

        return InputNamespace::namespaceInputs(new ConditionBuilderRenderer($condition, ! $disabled)->render(...), $namespace);
    }

    public function component(): string
    {
        return 'craft:condition-builder';
    }

    /** @param class-string<ConditionInterface> $conditionClass */
    public function conditionClass(string $conditionClass): static
    {
        if (! is_a($conditionClass, ConditionInterface::class, true)) {
            throw new InvalidArgumentException("Condition [{$conditionClass}] must implement ".ConditionInterface::class.'.');
        }

        $this->conditionClass = $conditionClass;

        return $this;
    }

    /** @return class-string<ConditionInterface>|null */
    public function getConditionClass(): ?string
    {
        return $this->conditionClass;
    }

    /** @param class-string<ElementInterface>|null $elementType */
    public function elementType(?string $elementType): static
    {
        $this->elementType = $elementType;

        return $this;
    }

    /** @param list<string> $queryParams */
    public function queryParams(array $queryParams): static
    {
        $this->queryParams = $queryParams;

        return $this;
    }

    public function forProjectConfig(bool $forProjectConfig = true): static
    {
        $this->forProjectConfig = $forProjectConfig;

        return $this;
    }

    /**
     * Field layout configs the condition can offer field-based rules for.
     *
     * @param  list<array<string, mixed>>  $fieldLayouts
     */
    public function fieldLayouts(array $fieldLayouts): static
    {
        $this->fieldLayouts = $fieldLayouts;

        return $this;
    }

    /** Overrides the add-button label, e.g. “Add a filter”. */
    public function addRuleLabel(?string $addRuleLabel): static
    {
        $this->addRuleLabel = $addRuleLabel;

        return $this;
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function emptyValue(): mixed
    {
        return [];
    }

    #[\Override]
    public function inputSchema(): array
    {
        if ($this->conditionClass === null) {
            return [];
        }

        $condition = self::condition([], $this->conditionClass, $this->queryParams, $this->forProjectConfig, $this->fieldLayouts, null, $this->elementType);
        $base = array_filter(
            Arr::except($condition->getConfig(), ['conditionRules']),
            is_scalar(...),
        );

        return [
            'type' => ['object', 'null'],
            'properties' => [
                ...array_map(static fn (mixed $value): array => ['const' => $value], $base),
                'conditionRules' => [
                    'type' => 'object',
                    'properties' => [
                        'operator' => ['enum' => array_map(static fn (GroupOperator $operator): string => $operator->value, GroupOperator::cases()), 'default' => GroupOperator::And->value],
                        'rules' => [
                            'type' => 'array',
                            'description' => 'Rules, each with its class, a uid, and its own settings. A rule can also be a nested group with its own operator and rules.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'class' => ['type' => 'string'],
                                    'uid' => ['type' => 'string', 'format' => 'uuid'],
                                ],
                                'additionalProperties' => true,
                            ],
                        ],
                    ],
                ],
            ],
            'required' => ['class'],
            'additionalProperties' => true,
        ];
    }

    #[\Override]
    public function props(mixed $value = null): array
    {
        if ($this->conditionClass === null) {
            throw new InvalidArgumentException('ConditionBuilder Controls require a condition class.');
        }

        $props = [
            'conditionClass' => $this->conditionClass,
            'queryParams' => $this->queryParams,
            'forProjectConfig' => $this->forProjectConfig,
            'fieldLayouts' => $this->fieldLayouts,
        ];

        if ($this->elementType !== null) {
            $props['elementType'] = $this->elementType;
        }

        // Only emitted when set, so the condition's own default survives.
        if ($this->addRuleLabel !== null) {
            $props['addRuleLabel'] = $this->addRuleLabel;
        }

        $condition = self::condition(is_array($value) ? $value : [], $this->conditionClass, $this->queryParams, $this->forProjectConfig, $this->fieldLayouts, $this->addRuleLabel, $this->elementType);
        $props['builder'] = Json::decode(Json::encode(app(\CraftCms\Cms\Condition\ConditionBuilder::class)->resolve($condition)));

        // Each selectable rule points back to this temporary condition. Release them before building the next control.
        $condition->resetSelectableConditionRules();

        return $props;
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  class-string<ConditionInterface>  $conditionClass
     * @param  list<string>  $queryParams
     * @param  list<array<string, mixed>>  $fieldLayouts
     * @param  class-string<ElementInterface>|null  $elementType
     */
    private static function condition(array $value, string $conditionClass, array $queryParams, bool $forProjectConfig, array $fieldLayouts, ?string $addRuleLabel, ?string $elementType): BaseCondition
    {
        $config = [
            ...$value,
            'class' => $conditionClass,
            'forProjectConfig' => $forProjectConfig,
            'conditionRules' => [],
        ];

        if ($elementType !== null) {
            $config = ['elementType' => $elementType] + $config;
        }

        if ($fieldLayouts !== [] && ! isset($config['fieldLayouts'])) {
            $config['fieldLayouts'] = $fieldLayouts;
        }

        $condition = Conditions::createCondition($config);

        if (! $condition instanceof BaseCondition) {
            throw new InvalidArgumentException("Condition [{$conditionClass}] must extend ".BaseCondition::class.'.');
        }

        if ($addRuleLabel !== null) {
            $condition->addRuleLabel = $addRuleLabel;
        }

        if (property_exists($condition, 'queryParams')) {
            $condition->queryParams = array_values(array_unique([...$condition->queryParams, ...$queryParams]));
        }

        $condition->setConditionRules($value['conditionRules'] ?? []);

        return $condition;
    }
}
