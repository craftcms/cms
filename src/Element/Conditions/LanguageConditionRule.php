<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Conditions;

use CraftCms\Cms\Condition\BaseMultiSelectConditionRule;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class LanguageConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public function getLabel(): string
    {
        return t('Language');
    }

    protected function options(): array
    {
        return I18N::getSiteLocales()
            ->keyBy('id')
            ->map(fn (Locale $locale): string => $locale->getDisplayName(app()->getLocale()))
            ->all();
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        $value = $this->paramValue();

        if ($value === null) {
            return;
        }

        try {
            // Languages are compared as is, and Odia’s is `or`
            $siteIds = ElementQuery::siteIdsFromLanguage(array_map(Query::unescapeParam(...), (array) $value));
        } catch (InvalidArgumentException) {
            // No site uses the selected languages anymore, so the rule matches nothing.
            $siteIds = [];
        }

        ElementQuery::applySiteId($query, $siteIds);
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getLanguage());
    }
}
