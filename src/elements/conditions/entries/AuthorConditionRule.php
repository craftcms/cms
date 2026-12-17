<?php

namespace craft\elements\conditions\entries;

use Craft;
use craft\base\conditions\BaseElementSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\User;

/**
 * Author condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class AuthorConditionRule extends BaseElementSelectConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Author');
    }

    /**
     */
    protected function elementType(): string
    {
        return User::class;
    }

    /**
     */
    protected function criteria(): ?array
    {
        return [
            'authors' => true,
        ];
    }

    /**
     */
    protected function allowMultiple(): bool
    {
        return true;
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['author', 'authorId'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var EntryQuery $query */
        $query->authorId($this->getElementIds());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        /** @var Entry $element */
        return $this->matchValue($element->getAuthorId());
    }
}
