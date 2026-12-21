<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Export;

use CraftCms\Cms\Address\Addresses as AddressesService;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\UserQuery;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports users, optionally from one user group.
 *
 * Only the columns declared here and in the users' field layout are exported, so attributes such as password hashes
 * and tokens never are.
 *
 * @since 6.0.0
 */
class UserExportSource extends ElementExportSource
{
    /**
     * @var string|null The UID of the user group to export users from.
     */
    public protected(set) ?string $group = null;

    #[Override]
    public static function targetClass(): string
    {
        return User::class;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Users');
    }

    #[Override]
    protected static function settingNames(): array
    {
        return [...parent::settingNames(), 'group'];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [...parent::getSettingsRules(), 'group' => ['nullable', 'string']];
    }

    /**
     * Sets the user group by handle, ID or UID.
     */
    public function group(string|int|null $group): self
    {
        $this->group = $group === null || $group === ''
            ? null
            : (UserGroups::resolveGroup($group) ?? throw new InvalidArgumentException("No user group found for “{$group}”."))->uid;

        return $this;
    }

    #[Override]
    protected function scopeSettingsUi(): array
    {
        $groups = UserGroups::getAllGroups();

        if ($groups->isEmpty()) {
            return [];
        }

        return [
            Field::make(t('User Group'), Choice::make('group')
                ->options($groups
                    ->map(fn ($group): array => ['label' => t($group->name, category: 'site'), 'value' => $group->uid])
                    ->values()
                    ->all())
                ->placeholder(t('All users'))),
        ];
    }

    #[Override]
    public function scope(): array
    {
        return ['group' => $this->group !== null ? UserGroups::getGroupByUid($this->group)?->handle : null];
    }

    #[Override]
    protected function scopeQuery(ElementQueryInterface $query): ElementQueryInterface
    {
        /** @var UserQuery $query */
        if ($this->group !== null) {
            $query->group(UserGroups::getGroupByUid($this->group)?->handle);
        }

        return $query;
    }

    #[Override]
    protected function fieldLayouts(): array
    {
        return $this->fieldLayouts ?? [Users::getFieldLayout()];
    }

    /**
     * Raw rows also hold a user's unverified email and last login IP, which no column exports.
     */
    #[Override]
    public function sensitiveDataKeys(): array
    {
        $keys = parent::sensitiveDataKeys();

        if (in_array('email', $keys, true)) {
            array_push($keys, 'unverifiedEmail', 'lastLoginAttemptIp');
        }

        return $keys;
    }

    #[Override]
    protected function typeColumns(): array
    {
        return [
            ExportColumn::make('username', t('Username'))->importAs('username'),
            // the user field layout's Email and Full Name fields decide whether these are sensitive data; these marks
            // are for a layout without a Full Name field
            ExportColumn::make('email', t('Email'))->importAs('email')->sensitive(),
            ExportColumn::make('firstName', t('First Name'))->importAs('firstName')->sensitive(),
            ExportColumn::make('lastName', t('Last Name'))->importAs('lastName')->sensitive(),
            ExportColumn::make(
                'groups',
                t('Groups'),
                fn (User $user): array => array_map(fn (UserGroup $group): ?string => $group->handle, array_values($user->getGroups())),
            ),
            ExportColumn::make('admin', t('Admin')),
            ExportColumn::make('lastLoginDate', t('Last Login')),
            ExportColumn::make('addresses', t('Addresses'), fn (User $user, array $settings): array => Addresses::exportAddresses($user->getAddresses(), ExportColumn::masksSensitiveData($settings), ExportColumn::isCraftFormat($settings), $settings))
                ->with([['path' => 'addresses', 'criteria' => ['status' => null]]])
                ->nestedLayouts([['label' => t('Addresses'), 'layout' => app(AddressesService::class)->getFieldLayout()]])
                ->masksNested(self::layoutHasSensitiveData(app(AddressesService::class)->getFieldLayout())),
        ];
    }
}
