<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Conditions;

use CraftCms\Cms\Condition\BaseMultiSelectConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\FieldLayoutConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\HintableConditionRuleTrait;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\Sections;
use Illuminate\Database\Query\Builder;
use Override;

use function CraftCms\Cms\t;

/**
 * Entry section condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 *
 * @since 6.0.0
 */
class SectionConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface, FieldLayoutConditionRuleInterface
{
    use HintableConditionRuleTrait;

    #[Override]
    protected bool $reloadOnOperatorChange = true;

    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        if (! $condition instanceof EntryCondition) {
            return false;
        }

        // Exclude from section sources
        if (isset($condition->sourceKey) && str_starts_with($condition->sourceKey, 'section:')) {
            return false;
        }

        return true;
    }

    public function getLabel(): string
    {
        return t('Section');
    }

    /** @return string[] */
    #[Override]
    protected function operators(): array
    {
        return [
            ...parent::operators(),
            self::OPERATOR_NOT_EMPTY,
        ];
    }

    protected function options(): array
    {
        return Sections::getAllSections()
            ->keyBy('uid')
            ->map(fn (Section $section): string => $section->name.($this->showLabelHint() ? " ($section->handle)" : ''))
            ->all();
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        $sectionIds = $this->sectionIds();

        // Unlike EntryQuery::applySectionId(), this leaves the query’s structure settings alone,
        // since other rules in an “or” group can match entries in other sections.
        if ($sectionIds !== null) {
            $query->whereIn('entries.sectionId', $sectionIds);
        }
    }

    public function modifyFieldLayoutQuery(ElementQueryInterface $elementQuery): bool
    {
        $sectionIds = $this->sectionIds();

        if ($sectionIds !== null && $elementQuery instanceof EntryQuery) {
            $elementQuery->sectionId($sectionIds);
        }

        return $sectionIds !== [];
    }

    /** @return int[]|null */
    private function sectionIds(): ?array
    {
        return $this->paramIds(Table::SECTIONS, fn ($uid): ?int => Sections::getSectionByUid($uid)->id ?? null);
    }

    public function matchElement(ElementInterface $element): bool
    {
        if ($this->operator !== self::OPERATOR_NOT_EMPTY && $this->getValues() === []) {
            return true;
        }

        /** @var Entry $element */
        $section = $element->getSection();

        // The query only lists entries in sections, so sectionless entries, such as nested ones, don't match.
        return $section !== null && $this->matchValue($section->uid);
    }
}
