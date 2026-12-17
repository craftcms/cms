<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Conditions;

use CraftCms\Cms\Condition\BaseMultiSelectConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\HintableConditionRuleTrait;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Fields;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Override;

use function CraftCms\Cms\t;

/**
 * Field condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 *
 * @since 6.0.0
 */
class FieldConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    use HintableConditionRuleTrait;

    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        if (! $condition instanceof EntryCondition) {
            return false;
        }

        return true;
    }

    #[Override]
    protected bool $includeEmptyOperators = true;

    public function getLabel(): string
    {
        return t('Field');
    }

    protected function options(): array
    {
        return $this->nestedEntryFields()
            ->keyBy(fn (ElementContainerFieldInterface $field): ?string => $field->uid)
            ->map(
                fn (ElementContainerFieldInterface $field): string => $field->getUiLabel().($this->showLabelHint() ? " ($field->handle)" : '')
            )
            ->all();
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        if ($this->operator === self::OPERATOR_NOT_EMPTY) {
            $fieldIds = $this->nestedEntryFields()->pluck('id')->all();

            if ($fieldIds === []) {
                // applyFieldId() treats an empty list as “not in a field”.
                $query->whereRaw('0 = 1');

                return;
            }
        } elseif ($this->operator === self::OPERATOR_EMPTY) {
            $fieldIds = false;
        } else {
            $fieldsService = app(Fields::class);
            $fieldIds = $this->paramIds(Table::FIELDS, fn ($uid) => $fieldsService->getFieldByUid($uid)->id ?? null);
        }

        if ($this->operator === self::OPERATOR_NOT_IN && $fieldIds !== null) {
            // Entries outside any field aren’t in the selected fields either.
            $query->where(function (Builder $query) use ($fieldIds, $elementQuery): void {
                EntryQuery::applyFieldId($query, $fieldIds, $elementQuery);
                $query->orWhereNull(EntryQuery::getFieldIdColumn());
            });

            return;
        }

        EntryQuery::applyFieldId($query, $fieldIds, $elementQuery);
    }

    public function matchElement(ElementInterface $element): bool
    {
        /** @var Entry $element */
        return match ($this->operator) {
            self::OPERATOR_NOT_EMPTY => $element->getField() !== null,
            self::OPERATOR_EMPTY => $element->getField() === null,
            default => $this->matchValue($element->getField()?->uid),
        };
    }

    /**
     * @return Collection<int, ElementContainerFieldInterface>
     */
    private function nestedEntryFields(): Collection
    {
        $fieldsService = app(Fields::class);

        return $fieldsService->getNestedEntryFieldTypes()
            ->map(fn (string $class) => $fieldsService->getFieldsByType($class))
            ->flatten(1);
    }
}
