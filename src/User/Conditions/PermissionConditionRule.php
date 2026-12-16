<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Conditions;

use CraftCms\Cms\Condition\BaseSelectConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\UserQuery;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\User\Data\PermissionGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Override;

use function CraftCms\Cms\t;

/**
 * Matches users who have a permission, directly or through a user group. Admins have every permission, so in editions
 * without user permissions, it matches the admins.
 *
 * It’s selectable in every edition, so notification types can use it in their default recipient conditions.
 *
 * @since 6.0.0
 */
class PermissionConditionRule extends BaseSelectConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public static function isSelectableForCondition(ConditionInterface $condition): bool
    {
        return $condition instanceof UserCondition;
    }

    public function getLabel(): string
    {
        return t('Permission');
    }

    /**
     * Lists every permission, nested ones included, labelled with the heading of the group it’s in.
     */
    protected function options(): array
    {
        $options = [];
        $add = function (Collection $permissions, string $heading) use (&$add, &$options): void {
            foreach ($permissions as $permission) {
                /** @var Permission $permission */
                $options[$permission->key] = "{$heading}: {$permission->label}";
                $add($permission->nested, $heading);
            }
        };

        foreach (app(UserPermissions::class)->getAllPermissions() as $group) {
            /** @var PermissionGroup $group */
            $add($group->permissions, $group->heading);
        }

        return $options;
    }

    /**
     * Uses a searchable combobox, since there are many permissions and their labels are too long for a select to fit
     * beside the rule picker.
     */
    #[Override]
    protected function inputNodes(): array
    {
        return [Field::make($this->getLabel(), Combobox::make('value')
            ->options($this->uiOptions($this->options()))
            ->requireOptionMatch()
            ->showAllOnEmpty()
            ->value($this->value))];
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        UserQuery::applyCan($query, $this->value);
    }

    public function matchElement(ElementInterface $element): bool
    {
        /** @var User $element */
        return $element->admin
            || ($element->id !== null && app(UserPermissions::class)->doesUserHavePermission($element->id, $this->value));
    }
}
