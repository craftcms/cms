<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\i18n\Locale;
use yii\base\InvalidArgumentException;

/**
 * Language condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.5.0
 */
class LanguageConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    public function getLabel(): string
    {
        return Craft::t('app', 'Language');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['site', 'siteId'];
    }

    protected function options(): array
    {
        return ArrayHelper::map(
            Craft::$app->getI18n()->getSiteLocales(),
            fn (Locale $locale): ?string => $locale->id,
            fn (Locale $locale): string => $locale->getDisplayName(Craft::$app->language),
        );
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        $value = $this->paramValue();

        if ($value === null) {
            return;
        }

        try {
            // Languages are compared as is, and Odia’s is `or`
            $query->language(array_map(Db::unescapeParam(...), (array)$value));
        } catch (InvalidArgumentException) {
            // No site uses the selected languages anymore, so the rule matches nothing.
            $query->andWhere(['in', 'elements.id', []]);
        }
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getLanguage());
    }
}
