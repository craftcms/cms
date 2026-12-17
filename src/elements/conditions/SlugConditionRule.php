<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseTextConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\ElementHelper;

/**
 * Slug condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class SlugConditionRule extends BaseTextConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Slug');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['slug'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->slug($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->slug);
    }

    /**
     */
    protected function isEmpty(mixed $value): bool
    {
        return parent::isEmpty($value) || (is_string($value) && ElementHelper::isTempSlug($value));
    }
}
