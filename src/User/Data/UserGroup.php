<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Data;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Contracts\Actionable;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Component\Contracts\Describable;
use CraftCms\Cms\Component\Contracts\Grippable;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Validation\Rule;
use Override;
use Stringable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UserGroup extends Component implements Actionable, Chippable, CpEditable, Describable, Grippable, Stringable
{
    #[AllowedInSandbox]
    public ?int $id = null;

    #[AllowedInSandbox]
    public ?string $name = null;

    #[AllowedInSandbox]
    public ?string $handle = null;

    #[AllowedInSandbox]
    public ?string $description = null;

    public ?string $uid = null;

    public static function get(int|string $id): ?self
    {
        return UserGroups::getGroupById($id);
    }

    public function getUiLabel(): string
    {
        return t($this->name, category: 'site');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHandle(): ?string
    {
        return $this->handle;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getCpEditUrl(): ?string
    {
        if (! $this->id || ! currentUser()?->isAdmin()) {
            return null;
        }

        return Url::cpUrl("settings/users/groups/$this->id");
    }

    public function getActionMenuItems(): array
    {
        $items = [];

        if (
            $this->id &&
            currentUser()?->isAdmin() &&
            Cms::config()->allowAdminChanges
        ) {
            $items[] = [
                'id' => sprintf('action-edit-%s', mt_rand()),
                'icon' => 'gear',
                'label' => t('User group settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:open-slideout',
                    'detail' => ['url' => Url::cpUrl("settings/users/groups/$this->id")],
                ],
            ];
        }

        return $items;
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255', Rule::unique(Table::USERGROUPS, 'name')->ignore($this->id)],
            'handle' => ['required', 'string', 'max:255', new HandleRule(reservedWords: [
                'admins',
                'all',
                'credentialed',
                'dateCreated',
                'dateUpdated',
                'id',
                'inactive',
                'new',
                'title',
                'uid',
            ]), Rule::unique(Table::USERGROUPS, 'handle')->ignore($this->id)],
        ];
    }

    /**
     * Use the translated group name as the string representation.
     */
    public function __toString(): string
    {
        return t($this->name, category: 'site') ?: self::class;
    }

    /**
     * Returns whether the group has permission to perform a given action.
     */
    public function can(string $permission): bool
    {
        if ($this->id) {
            return UserPermissions::doesGroupHavePermission($this->id, $permission);
        }

        return false;
    }

    /**
     * Returns the user group’s config.
     *
     * @param  bool  $withPermissions  Whether permissions should be included
     */
    /** @return array<string, string|string[]|null> */
    public function getConfig(bool $withPermissions = true): array
    {
        $config = [
            'name' => $this->name,
            'handle' => $this->handle,
            'description' => $this->description ?: null,
        ];

        if ($withPermissions && $this->id) {
            $config['permissions'] = UserPermissions::getPermissionsByGroupId($this->id)->sort()->values()->all();
        }

        return $config;
    }
}
