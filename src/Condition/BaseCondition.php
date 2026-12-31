<?php

declare(strict_types=1);

namespace CraftCms\Cms\Condition;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Condition\Concerns\LegacyConstants;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Condition\Events\ConditionRulesResolving;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface;
use CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
abstract class BaseCondition extends Component implements ConditionInterface, ProjectConfigCompatible
{
    use LegacyConstants;

    /**
     * @var string The condition builder container tag name
     */
    public string $mainTag = 'form';

    /**
     * @var string|null The ID of the condition builder
     */
    public ?string $id = null;

    /**
     * @var string The root input name of the condition builder
     */
    public string $name = 'condition';

    /**
     * @var bool Whether the condition rules should be sortable
     */
    public bool $sortable = true;

    /**
     * @var bool Whether the condition will be stored in the project config
     */
    public bool $forProjectConfig = false;

    /**
     * @var string|null The “Add a rule” button label.
     */
    public ?string $addRuleLabel = null;

    /**
     * @var array<string, mixed> The condition’s portable config
     */
    public array $config {
        get => $this->getConfig();
    }

    /**
     * @var ConditionGroupInterface The rules this condition is configured with.
     */
    public ConditionGroupInterface $conditionRules {
        /** @param ConditionGroupInterface|array{operator: string, rules: array{class: string}|array{type: string}}|array<ConditionRuleInterface|array{class: string}|array{type: string}|string> $value */
        set(ConditionGroupInterface|array $value) {
            $this->conditionRules = $this->normalizeConditionRules($value);
        }
    }

    /**
     * @var ConditionRuleInterface[]|null The selectable condition rules for this condition.
     *
     * @see getSelectableConditionRules()
     */
    private ?array $_selectableConditionRules = null;

    /**
     * @var list<string|array{class: string}>|null The selectable condition rule types, once {@see ConditionRulesResolving} handlers have modified them.
     *
     * @see selectableConditionRuleTypes()
     */
    private ?array $_selectableConditionRuleTypes = null;

    /** @param  array<string, mixed>  $config */
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $this->id ??= 'condition'.mt_rand();

        $this->addRuleLabel ??= t('Add a rule');

        if (! isset($this->conditionRules)) {
            $this->setConditionRules([]);
        }
    }

    public function createConditionRule(array|string $config): ConditionRuleInterface
    {
        if (is_string($config)) {
            $config = ['class' => $config];
        }

        // Set the condition before anything else
        $config = ['condition' => $this] + $config;

        return Conditions::createConditionRule($config);
    }

    final public function getSelectableConditionRules(): array
    {
        $this->_selectableConditionRules ??= Collection::make($this->selectableConditionRuleTypes())
            ->keyBy(fn ($type): string|false => is_string($type) ? $type : Json::encode($type))
            ->map(fn ($type): ConditionRuleInterface => $this->createConditionRule($type))
            ->filter(fn (ConditionRuleInterface $rule): bool => $this->isConditionRuleSelectable($rule))
            ->all();

        return $this->_selectableConditionRules;
    }

    /**
     * Returns the selectable rule types, as {@see selectableConditionRules()} defines them and
     * {@see ConditionRulesResolving} handlers modify them.
     *
     * @return list<string|array{class: string}>
     */
    private function selectableConditionRuleTypes(): array
    {
        return $this->_selectableConditionRuleTypes ??= $this->resolveSelectableConditionRuleTypes();
    }

    /**
     * Resolves the selectable rule types, without caching them.
     *
     * @return list<string|array{class: string}>
     */
    protected function resolveSelectableConditionRuleTypes(): array
    {
        event($event = new ConditionRulesResolving(
            condition: $this,
            conditionRules: $this->selectableConditionRules(),
        ));

        return array_values($event->conditionRules);
    }

    /**
     * Returns the selectable rule types that a rule must be among to be valid.
     *
     * Conditions can leave out types that can't apply to the rule, when resolving them all is costly.
     *
     * @return list<string|array{class: string}>
     */
    protected function selectableConditionRuleTypesFor(ConditionRuleInterface $rule): array
    {
        return $this->selectableConditionRuleTypes();
    }

    /**
     * Returns the selectable rules for this condition.
     *
     * Conditions should override this method instead of {@see getSelectableConditionRules()}
     * so {@see ConditionRulesResolving} handlers can modify the class-defined rules.
     *
     * Rules should be defined as either the class name or an array with a `class` key set to the class name.
     *
     * @return string[]|array{class:string}[]
     */
    abstract protected function selectableConditionRules(): array;

    /**
     * Returns whether the given rule should be selectable by the condition builder.
     *
     * @param  ConditionRuleInterface  $rule  The rule in question
     */
    protected function isConditionRuleSelectable(ConditionRuleInterface $rule): bool
    {
        if (! $rule::isSelectable() || ! $rule::isSelectableForCondition($this)) {
            return false;
        }

        if ($this->forProjectConfig && ! $rule::supportsProjectConfig()) {
            return false;
        }

        return true;
    }

    public function getConditionRules(): ConditionGroupInterface
    {
        return $this->conditionRules;
    }

    public function setConditionRules(ConditionGroupInterface|array $rules): void
    {
        $this->conditionRules = $rules;
    }

    private bool $loadingBuilderRules = false;

    /**
     * @internal
     *
     * @param  array<mixed>  $rules
     */
    public function setBuilderRules(array $rules): void
    {
        $this->loadingBuilderRules = true;
        try {
            $this->setConditionRules($rules);
        } finally {
            $this->loadingBuilderRules = false;
        }
    }

    /** @param ConditionGroupInterface|array{operator: string, rules: array{class: string}|array{type: string}}|array<ConditionRuleInterface|array{class: string}|array{type: string}|string> $rules */
    protected function normalizeConditionRules(ConditionGroupInterface|array $rules): ConditionGroupInterface
    {
        if ($rules instanceof ConditionGroupInterface) {
            $rules->setCondition($this);

            return $rules;
        }

        $group = static::createGroup();
        $operator = strtolower($rules['operator'] ?? 'and');
        $group->operator = GroupOperator::tryFrom($operator)
            ?? throw new InvalidArgumentException("Invalid condition group operator: $operator");
        $group->setCondition($this);

        $projectConfig = app(ProjectConfig::class);

        foreach ($rules['rules'] ?? (isset($rules['operator']) ? [] : $rules) as $rule) {
            if ($rule instanceof ConditionGroupInterface || (is_array($rule) && ! isset($rule['class']) && ! isset($rule['type']) && isset($rule['rules']))) {
                $group->addRule($this->normalizeConditionRules($rule));

                continue;
            }

            $fieldUid = is_array($rule) ? ($rule['fieldUid'] ?? null) : null;
            if (! $rule instanceof ConditionRuleInterface) {
                try {
                    $rule = $this->createConditionRule($rule);
                } catch (InvalidArgumentException $e) {
                    Log::warning("Invalid condition rule: {$e->getMessage()}");

                    continue;
                }
            }

            if (
                ! $projectConfig->isApplyingExternalChanges &&
                ! $this->validateConfiguredRule($rule) &&
                ! $this->isMissingBuilderField($rule, $fieldUid)
            ) {
                throw new InvalidArgumentException('Invalid condition rule');
            }

            $group->addRule($rule);
        }

        // Which rules are selectable can depend on the rules already configured.
        $this->resetSelectableConditionRules();

        return $group;
    }

    private function isMissingBuilderField(ConditionRuleInterface $rule, mixed $fieldUid): bool
    {
        if (! $this->loadingBuilderRules || ! $this instanceof ElementCondition) {
            return false;
        }

        if (! Str::isUuid($fieldUid) || ! $this->isConditionRuleSelectable($rule)) {
            return false;
        }

        if ($rule instanceof FieldConditionRuleInterface) {
            return ! isset($this->getCustomFieldsByUid()[$rule->getFieldUid()]);
        }

        if ($rule instanceof GeneratedFieldConditionRule) {
            return array_all($this->getFieldLayouts(), fn (FieldLayout $layout): bool => ! in_array($rule->fieldUid, array_column($layout->getGeneratedFields(), 'uid'), true));
        }

        return false;
    }

    /** @internal */
    protected function validateConfiguredRule(ConditionRuleInterface $rule): bool
    {
        return $this->validateConditionRule($rule);
    }

    public function addConditionRule(ConditionRuleInterface $rule): void
    {
        // Don't validate the rule when we're applying project config changes.
        // The rule type might depend on something that hasn't been added yet.
        if (! app(ProjectConfig::class)->isApplyingExternalChanges && ! $this->validateConditionRule($rule)) {
            throw new InvalidArgumentException('Invalid condition rule');
        }

        $this->conditionRules->addRule($rule);
        $this->resetSelectableConditionRules();
    }

    /** @internal */
    public function resetSelectableConditionRules(): void
    {
        $this->_selectableConditionRules = null;
        $this->_selectableConditionRuleTypes = null;
    }

    /**
     * Ensures that a rule can be added to this condition.
     */
    protected function validateConditionRule(ConditionRuleInterface $rule): bool
    {
        if (! $rule->isSelectable()) {
            return false;
        }

        // Creating every selectable rule can be costly, with one for each custom field in the condition's field
        // layouts, so start with the selectable types of the rule's class. Creating one confirms the container still
        // resolves it to that class. The rule itself is checked for selectability, as saved rules can be selectable
        // when new ones aren't, such as Site rules with values on single-site installs. Anything else is checked
        // against all the selectable rules.
        foreach ($this->selectableConditionRuleTypesFor($rule) as $type) {
            $typeClass = is_string($type) ? $type : ($type['class'] ?? null);
            if ($typeClass !== $rule::class) {
                continue;
            }

            if ($this->createConditionRule($type)::class === $rule::class && $this->isConditionRuleSelectable($rule)) {
                return true;
            }
        }

        return array_any($this->getSelectableConditionRules(), fn (ConditionRuleInterface $selectableRule): bool => $rule::class === $selectableRule::class);
    }

    /** @internal */
    protected function hasConditionRuleType(ConditionRuleInterface $rule): bool
    {
        $typeClasses = array_map(
            fn (string|array $type): string => is_string($type) ? $type : ($type['class'] ?? ''),
            $this->selectableConditionRuleTypesFor($rule),
        );

        return in_array($rule::class, $typeClasses, true);
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'conditionRules' => ['nullable'],
            'forProjectConfig' => ['boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function getBuilderConfig(): array
    {
        return $this->config();
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return array_merge($this->config(), [
            'class' => static::class,
            'conditionRules' => $this->conditionRules->getConfig(),
        ]);
    }

    /**
     * Returns the base config that should be maintained by the builder and included in the condition’s portable config.
     *
     * @return array<string, mixed>
     */
    protected function config(): array
    {
        return [];
    }
}
