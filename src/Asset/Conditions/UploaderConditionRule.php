<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Conditions;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Condition\BaseElementSelectConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Database\Query\Builder;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UploaderConditionRule extends BaseElementSelectConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        if (! $condition instanceof AssetCondition) {
            return false;
        }

        return true;
    }

    public function getLabel(): string
    {
        return t('Uploaded By');
    }

    protected function elementType(): string
    {
        return User::class;
    }

    /** @return array{assetUploaders: true} */
    protected function criteria(): array
    {
        return [
            'assetUploaders' => true,
        ];
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        AssetQuery::applyUploaderId($query, $this->getElementId());
    }

    public function matchElement(ElementInterface $element): bool
    {
        $uploaderId = $this->getElementId();

        // Only one uploader can be selected, so only the first ID counts, as in `modifyQuery()`
        /** @var Asset $element */
        return $uploaderId === null || $element->uploaderId === $uploaderId;
    }
}
