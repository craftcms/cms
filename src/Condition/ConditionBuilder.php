<?php

declare(strict_types=1);

namespace CraftCms\Cms\Condition;

use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface;
use CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class ConditionBuilder
{
    public function __construct(private Conditions $conditions, private UiResolver $uiResolver) {}

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $config
     */
    public function createCondition(array $value, array $config): ConditionInterface
    {
        $condition = $this->conditions->createCondition([
            ...$value,
            ...$config,
            'conditionRules' => [],
        ]);

        $condition->setBuilderRules($value['conditionRules'] ?? []);

        return $condition;
    }

    public function resolve(ConditionInterface $condition, bool $editable = true): ConditionBuilderPayload
    {
        $rules = [];
        foreach ($this->rules($condition->getConditionRules()) as $rule) {
            $rules[$rule->uid] = $this->resolveRule($rule, $editable);
        }

        $types = [];
        $seenLabelsByGroup = [];
        foreach ($condition->getSelectableConditionRules() as $value => $rule) {
            try {
                $label = $rule->getLabel();
            } catch (Throwable) {
                continue;
            }

            $hint = $rule->getLabelHint();
            $group = $rule->getGroupLabel();
            $groupKey = $group ?? '';
            $key = $label.($hint !== null ? " - $hint" : '');

            // Skip rule types that are indistinguishable from one another within the same group.
            if (isset($seenLabelsByGroup[$groupKey][$key])) {
                continue;
            }
            $seenLabelsByGroup[$groupKey][$key] = true;

            $types[] = [
                'value' => (string) $value,
                'label' => $label,
                'hint' => $hint,
                'showHint' => $rule->showLabelHint(),
                'group' => $group,
            ];
        }

        // Same order as Collection::sortBy(['group', 'label', 'hint']), without a data_get() per comparison
        usort($types, fn (array $a, array $b): int => [$a['group'], $a['label'], $a['hint']] <=> [$b['group'], $b['label'], $b['hint']]);

        return new ConditionBuilderPayload(
            config: [
                ...$condition->getBuilderConfig(),
                'class' => $condition::class,
                'forProjectConfig' => $condition->forProjectConfig,
            ],
            value: $condition->getConfig(),
            rules: $rules,
            ruleTypes: $types,
            addRuleLabel: $condition->addRuleLabel,
        );
    }

    public function resolveRule(ConditionRuleInterface $rule, bool $editable = true): ConditionRulePayload
    {
        $context = new UiContext(
            namespace: ['_conditionRules', $rule->uid],
            mode: $editable ? ControlMode::Editable : ControlMode::Disabled,
            refreshable: true,
        );

        try {
            $label = $rule->getLabel();
        } catch (RuntimeException $e) {
            if (! $rule instanceof FieldConditionRuleInterface && ! $rule instanceof GeneratedFieldConditionRule) {
                throw $e;
            }

            return new ConditionRulePayload(
                config: $rule->getConfig(),
                label: t('Missing'),
                hint: null,
                showHint: false,
                ui: $this->uiResolver->resolve(Ui::make(), $context),
            );
        }

        return new ConditionRulePayload(
            config: $rule->getConfig(),
            label: $label,
            hint: $rule->getLabelHint(),
            showHint: $rule->showLabelHint(),
            ui: $this->uiResolver->resolve($rule->getUi($context), $context),
        );
    }

    /** @return iterable<ConditionRuleInterface> */
    private function rules(ConditionGroupInterface $group): iterable
    {
        foreach ($group->getRules() as $rule) {
            if ($rule instanceof ConditionGroupInterface) {
                yield from $this->rules($rule);
            } elseif ($rule instanceof ConditionRuleInterface) {
                yield $rule;
            }
        }
    }
}
