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
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Site');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['site', 'siteId'];
    }

    /**
     */
    protected function options(): array
    {
        return array_map(fn(Site $site): array => [
            'label' => $site->getUiLabel(),
            'value' => $site->uid,
        ], Craft::$app->getSites()->getEditableSites());
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $sites = Craft::$app->getSites();
        $query->siteId($this->paramValue(fn($uid) => $sites->getSiteByUid($uid, true)->id ?? null));
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getSite()->uid);
    }
}
