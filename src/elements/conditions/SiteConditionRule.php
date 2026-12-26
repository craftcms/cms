<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\models\Site;

/**
 * Site condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class SiteConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    public function getLabel(): string
    {
        return Craft::t('app', 'Site');
    }

    public function getExclusiveQueryParams(): array
    {
        return ['site', 'siteId'];
    }

    protected function options(): array
    {
        return array_map(fn (Site $site): array => [
            'label' => $site->getUiLabel(),
            'value' => $site->uid,
        ], Craft::$app->getSites()->getEditableSites());
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        if (!$this->getValues()) {
            return;
        }

        $sites = Craft::$app->getSites()->getAllSites($this->operator === self::OPERATOR_IN ? true : null);
        $siteIds = [];
        foreach ($sites as $site) {
            if ($this->matchValue($site->uid)) {
                $siteIds[] = $site->id;
            }
        }

        if ($siteIds === []) {
            $query->andWhere(['in', 'elements.id', []]);
            return;
        }

        $query->siteId($siteIds);
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getSite()->uid);
    }
}
