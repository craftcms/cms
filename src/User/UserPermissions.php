<?php

declare(strict_types=1);

namespace CraftCms\Cms\User;

use Closure;
use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Edition\Exceptions\WrongEditionException;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\User\Data\PermissionGroup;
use CraftCms\Cms\User\Data\UserGroup as UserGroupData;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Events\UserGroupPermissionsSaved;
use CraftCms\Cms\User\Events\UserPermissionsSaved;
use CraftCms\Cms\User\Models\UserPermission;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\ProjectConfig as ProjectConfigUtility;
use CraftCms\Cms\Utility\Utility;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Manages user permissions and registers additional permission groups.
 *
 * ```php
 * public function boot(UserPermissions $userPermissions): void
 * {
 *     $userPermissions->registerPermissionGroup('plugin:my-plugin', fn () => new PermissionGroup(
 *         handle: 'plugin:my-plugin',
 *         heading: 'My Plugin',
 *         permissions: collect([new Permission('manageMyPlugin', 'Manage My Plugin')]),
 *     ));
 * }
 * ```
 *
 * @since 6.0.0
 */
#[Scoped]
class UserPermissions
{
    /** The ID {@see actingAsGroup()} gives its stand-in, which no saved user can have. */
    private const int GROUP_STAND_IN_ID = -1;

    /**
     * @var Collection<int, Collection<int, string>>
     */
    private Collection $permissionsByGroupId;

    /**
     * @var Collection<int, Collection<int, string>>
     */
    private Collection $permissionsByUserId;

    /**
     * @var array<int, array<string, true>> Users’ permissions, indexed by user ID and lowercase permission name
     */
    private array $permissionMapsByUserId = [];

    public function __construct(
        private readonly PermissionGroupCatalog $permissionGroupCatalog,
    ) {}

    /** @param Closure(): (PermissionGroup|null) $factory */
    public function registerPermissionGroup(string $handle, Closure $factory): void
    {
        $this->permissionGroupCatalog->register($handle, $factory);
    }

    public function removePermissionGroups(string ...$handles): void
    {
        $this->permissionGroupCatalog->remove(...$handles);
    }

    /**
     * Returns all of the known permissions, divided into groups.
     *
     * Each group will have two keys:
     *
     * - `heading` – The human-facing heading text for the group
     * - `permissions` – An array of permissions for the group
     *
     * Each item of the `permissions` array will have a key set to the permission name
     * (e.g. `accessSiteWhenSystemIsOff`), and a value set to an array with the following keys:
     *
     * - `label` – The human-facing permission label
     * - `info` _(optional)_ – Informational text about the permission
     * - `warning` _(optional)_ – Warning text about the permission
     * - `nested` _(optional)_ – An array of nested permissions, which can only be assigned if the parent
     *   permission is assigned.
     *
     * @return Collection<int, PermissionGroup>
     */
    public function getAllPermissions(): Collection
    {
        $permissions = new Collection;

        $this->generalPermissions($permissions);
        $this->userPermissions($permissions);
        $this->sitePermissions($permissions);
        $this->entryPermissions($permissions);
        $this->releasePermissions($permissions);
        $this->volumePermissions($permissions);
        $this->utilityPermissions($permissions);
        $this->importPermissions($permissions);
        $this->exportPermissions($permissions);
        $this->aiPermissions($permissions);

        return $this->permissionGroupCatalog->apply($permissions);
    }

    /**
     * Returns the permissions that the current user is allowed to assign to another user.
     *
     * See [[getAllPermissions()]] for an explanation of what will be returned.
     *
     * @param  User|null  $user  The recipient of the permissions. If set, their current permissions will be included as well.
     * @return Collection<int, PermissionGroup>
     */
    public function getAssignablePermissions(?User $user = null): Collection
    {
        $currentUser = currentUser();

        if (($currentUser !== null && $currentUser->isAdmin()) || ($user !== null && $user->admin)) {
            return $this->getAllPermissions();
        }

        return $this->getAllPermissions()->map(function (PermissionGroup $group) use ($user): ?PermissionGroup {
            $group->permissions = $this->filterUnassignablePermissions($group->permissions, $user);

            if ($group->permissions->isEmpty()) {
                return null;
            }

            return $group;
        })->filter();
    }

    /**
     * Returns all of a given user group's permissions.
     *
     * @return Collection<int, string>
     */
    public function getPermissionsByGroupId(int $groupId): Collection
    {
        $this->permissionsByGroupId ??= collect();

        return $this->permissionsByGroupId->getOrPut(
            $groupId,
            fn () => $this->createUserPermissionsQuery()
                ->join(Table::USERPERMISSIONS_USERGROUPS.' as p_g', 'p_g.permissionId', 'p.id')
                ->where('p_g.groupId', $groupId)
                ->pluck('p.name')
                ->pipe(fn (Collection $permissions): Collection => collect($this->canonicalPermissionNames($permissions->all()))),
        );
    }

    /**
     * Returns all of the group permissions a given user has.
     *
     * @return Collection<int, string>
     */
    public function getGroupPermissionsByUserId(int $userId): Collection
    {
        if (Edition::get() === Edition::Team) {
            $group = UserGroups::getTeamGroup();

            return $this->getPermissionsByGroupId($group->id);
        }

        return collect($this->canonicalPermissionNames($this->storedGroupPermissionsByUserId($userId)));
    }

    /**
     * The names of the group permissions a given user has, as they're stored.
     *
     * @return string[]
     */
    private function storedGroupPermissionsByUserId(int $userId): array
    {
        $query = $this->createUserPermissionsQuery()
            ->join(Table::USERPERMISSIONS_USERGROUPS.' as p_g', 'p_g.permissionId', 'p.id');

        if (Edition::get() === Edition::Team) {
            $query->where('p_g.groupId', UserGroups::getTeamGroup()->id);
        } else {
            $query
                ->join(Table::USERGROUPS_USERS.' as g_u', 'g_u.groupId', 'p_g.groupId')
                ->where('g_u.userId', $userId);
        }

        return $query->pluck('p.name')->all();
    }

    /**
     * Runs a callback as a stand-in user who has exactly a group's permissions,
     * isn't an admin, and is in no other group, such as to see what a group's
     * members get. The signed-in user is put back afterward.
     *
     * Nothing is saved: the stand-in's permissions are only remembered for as
     * long as the callback runs.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function actingAsGroup(UserGroupData $group, Closure $callback): mixed
    {
        $standIn = new User;
        $standIn->id = self::GROUP_STAND_IN_ID;
        $standIn->admin = false;
        $standIn->setGroups([$group]);

        $guard = craftAuth();
        $user = $guard->user();

        $this->permissionsByUserId ??= collect();
        $this->permissionsByUserId[$standIn->id] = $this->getPermissionsByGroupId((int) $group->id);

        try {
            $guard->setUser($standIn);

            return $callback();
        } finally {
            unset($this->permissionsByUserId[$standIn->id], $this->permissionMapsByUserId[$standIn->id]);

            if ($user !== null) {
                $guard->setUser($user);
            } else {
                $guard->forgetUser();
            }
        }
    }

    /**
     * Returns whether a given user group has a given permission.
     */
    public function doesGroupHavePermission(int $groupId, string $checkPermission): bool
    {
        return $this->getPermissionsByGroupId($groupId)
            ->contains(fn (string $permission): bool => strcasecmp($permission, $checkPermission) === 0);
    }

    /**
     * Saves new permissions for a user group.
     *
     * @throws WrongEditionException if this is called from Craft Solo edition
     */
    /** @param string[] $permissions */
    public function saveGroupPermissions(int $groupId, array $permissions): bool
    {
        Edition::require(Edition::Team);

        // Filter out any orphaned permissions, keeping stored ones that aren't registered right now
        $permissions = [
            ...$this->filterOrphanedPermissions($permissions),
            ...$this->storedUnregisteredPermissions($permissions, $this->getPermissionsByGroupId($groupId)->all()),
        ];

        // Sort ascending
        sort($permissions);

        $group = UserGroups::getGroupById($groupId);
        $groupPath = ProjectConfig::PATH_USER_GROUPS.'.'.$group->uid;
        $projectConfig = app(ProjectConfig::class);

        // The Team group can exist in the database before it's in the project config
        if ($projectConfig->get("$groupPath.name") === null) {
            UserGroups::saveGroup($group, false);
        }

        $projectConfig->set(
            path: "$groupPath.permissions",
            value: $permissions,
            message: "Update permissions for user group “{$group->handle}”",
        );

        event(new UserGroupPermissionsSaved($groupId, $permissions));

        return true;
    }

    /**
     * Returns all of a given user’s permissions.
     *
     *
     * @return Collection<int, string>
     */
    public function getPermissionsByUserId(int $userId): Collection
    {
        $this->permissionsByUserId ??= collect();

        return $this->permissionsByUserId->getOrPut(
            $userId,
            // Canonicalized together, so the list of all permissions is only built once
            fn (): Collection => collect($this->canonicalPermissionNames($this->storedPermissionsByUserId($userId))),
        );
    }

    /**
     * Returns permissions assigned directly to a user, including those also inherited from groups.
     *
     * @return Collection<int, string>
     */
    public function getDirectPermissionsByUserId(int $userId): Collection
    {
        if (Edition::get()->value < Edition::Pro->value) {
            return collect();
        }

        return collect($this->canonicalPermissionNames($this->storedDirectPermissionsByUserId($userId)));
    }

    /**
     * The names of the permissions assigned directly to a given user, as they're stored.
     *
     * @return string[]
     */
    private function storedDirectPermissionsByUserId(int $userId): array
    {
        if (Edition::get()->value < Edition::Pro->value) {
            return [];
        }

        return $this->createUserPermissionsQuery()
            ->join(Table::USERPERMISSIONS_USERS.' as p_u', 'p_u.permissionId', 'p.id')
            ->where('p_u.userId', $userId)
            ->pluck('p.name')
            ->all();
    }

    public function validatePermission(string $permission): bool
    {
        return $this->permissionNamesByLowercase()->has(Str::lower($permission));
    }

    /**
     * @param  Collection<int, Permission>  $permissions
     * @return Collection<int, string>
     */
    private function collectPermissionNames(Collection $permissions): Collection
    {
        return $permissions->flatMap(function (Permission $permission) {
            $names = collect([$permission->key]);

            if ($permission->nested->isNotEmpty()) {
                return $names->merge($this->collectPermissionNames($permission->nested));
            }

            return $names;
        });
    }

    /**
     * Returns whether a given user has a given permission.
     */
    public function doesUserHavePermission(int $userId, string $checkPermission): bool
    {
        if (strcasecmp($checkPermission, 'accessCp') === 0 && Edition::get() === Edition::Team) {
            return true;
        }

        return isset($this->permissionMap($userId)[Str::lower($checkPermission)]);
    }

    /**
     * Returns a hash of a user’s permissions, which changes along with them.
     *
     * @internal
     */
    public function permissionsHash(int $userId): string
    {
        $permissions = array_keys($this->permissionMap($userId));
        sort($permissions);

        return md5(implode(',', $permissions));
    }

    /**
     * Returns a user’s permissions, keyed by lowercase name.
     *
     * A permission’s stored name and its canonical name are the same once lowercased, so this doesn’t need the list
     * of all permissions that canonicalizing them takes. Permissions that have already been loaded, or that
     * {@see self::actingAsGroup()} stands in, are used instead.
     *
     * @return array<string, true>
     */
    private function permissionMap(int $userId): array
    {
        return $this->permissionMapsByUserId[$userId] ??= array_fill_keys(
            array_map(Str::lower(...), isset($this->permissionsByUserId[$userId])
                ? $this->permissionsByUserId[$userId]->all()
                : $this->storedPermissionsByUserId($userId)),
            true,
        );
    }

    /**
     * The names of a user’s group and direct permissions, as they’re stored.
     *
     * @return string[]
     */
    private function storedPermissionsByUserId(int $userId): array
    {
        return [
            ...$this->storedGroupPermissionsByUserId($userId),
            ...$this->storedDirectPermissionsByUserId($userId),
        ];
    }

    /**
     * Saves new permissions for a user.
     *
     * @throws WrongEditionException if this is called from Craft Solo edition
     */
    /** @param string[] $permissions */
    public function saveUserPermissions(int $userId, array $permissions): bool
    {
        Edition::require(Edition::Pro);

        $storedPermissions = $this->storedDirectPermissionsByUserId($userId);

        // Delete any existing user permissions
        DB::table(Table::USERPERMISSIONS_USERS)
            ->where('userId', $userId)
            ->delete();

        // Filter out any orphaned permissions
        $groupPermissions = $this->getGroupPermissionsByUserId($userId);
        $permissions = [
            ...$this->filterOrphanedPermissions($permissions, $groupPermissions->all()),
            ...$this->storedUnregisteredPermissions($permissions, $storedPermissions),
        ];

        if (! empty($permissions)) {
            $userPermissionVals = [];

            foreach ($permissions as $permissionName) {
                $permissionModel = $this->getPermissionModelByName($permissionName);
                $userPermissionVals[] = [
                    'permissionId' => $permissionModel->id,
                    'userId' => $userId,
                    'dateCreated' => $now = Query::prepareDateForDb(now()),
                    'dateUpdated' => $now,
                    'uid' => Str::uuid(),
                ];
            }

            // Add the new user permissions
            DB::table(Table::USERPERMISSIONS_USERS)->insert($userPermissionVals);
        }

        // Cache the new permissions
        $this->permissionsByUserId ??= collect();
        $userPermissions = $groupPermissions->merge($permissions)->unique();
        $this->permissionsByUserId[$userId] = $userPermissions;
        unset($this->permissionMapsByUserId[$userId]);

        event(new UserPermissionsSaved($userId, $permissions));

        return true;
    }

    /**
     * Handle any changed group permissions.
     */
    public function handleChangedGroupPermissions(ConfigEvent $event): void
    {
        // Ensure all user groups are ready to roll
        ProjectConfigHelper::ensureAllUserGroupsProcessed();
        $uid = $event->tokenMatches[0];
        $permissions = is_array($event->newValue)
            ? array_values(array_filter($event->newValue, is_string(...)))
            : [];
        $userGroup = UserGroups::getGroupByUid($uid);

        // No group - no permissions to change.
        if (! $userGroup) {
            return;
        }

        // Delete any existing group permissions
        DB::table(Table::USERPERMISSIONS_USERGROUPS)
            ->where('groupId', $userGroup->id)
            ->delete();

        $groupPermissionVals = [];

        if ($permissions) {
            $permissions = $this->canonicalPermissionNames($permissions);
            $now = Query::prepareDateForDb(now());

            foreach ($permissions as $permissionName) {
                $permissionModel = $this->getPermissionModelByName($permissionName);
                $groupPermissionVals[] = [
                    'permissionId' => $permissionModel->id,
                    'groupId' => $userGroup->id,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => Str::uuid(),
                ];
            }

            // Add the new group permissions
            DB::table(Table::USERPERMISSIONS_USERGROUPS)->insert($groupPermissionVals);
        }

        // Update caches
        $this->permissionsByGroupId ??= collect();
        $this->permissionsByGroupId->put($userGroup->id, collect($permissions));
        unset($this->permissionsByUserId);
        $this->permissionMapsByUserId = [];
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function generalPermissions(Collection $permissions): void
    {
        $generalPermissions = collect([
            new Permission(
                key: 'accessSiteWhenSystemIsOff',
                label: t('Access the site when maintenance mode is enabled'),
            ),
        ]);

        $cpPermissions = collect([
            new Permission(
                key: 'accessCpWhenSystemIsOff',
                label: t('Access the control panel when maintenance mode is enabled'),
            ),
            new Permission(
                key: 'performUpdates',
                label: t('Perform Craft CMS and plugin updates'),
            ),
        ]);

        foreach (app(Plugins::class)->getAllPlugins() as $plugin) {
            if ($plugin->hasCpSection) {
                $cpPermissions->add(new Permission(
                    key: "accessPlugin-$plugin->handle",
                    label: t('Access {plugin}', ['plugin' => $plugin->name]),
                ));
            }
        }

        switch (Edition::get()) {
            case Edition::Team:
                $generalPermissions = $generalPermissions->merge($cpPermissions);
                break;
            case Edition::Pro:
            case Edition::Enterprise:
                $generalPermissions->add(new Permission(
                    key: 'accessCp',
                    label: t('Access the control panel'),
                    warning: t('Includes read-only access to user data and most content, via element selector modals and other means.'),
                    nested: $cpPermissions,
                ));
                break;
        }

        $generalPermissions->add(new Permission(
            key: 'accessMcp',
            label: t('Access the authenticated MCP server'),
        ));

        if (app(GqlSettings::class)->enabled) {
            $generalPermissions->add(new Permission(
                key: 'accessGraphql',
                label: t('Access the authenticated GraphQL API'),
                info: t('Lets users query the GraphQL API with access tokens tied to their account. GraphQL tokens aren’t affected.'),
            ));
        }

        $permissions->add(new PermissionGroup(
            handle: 'general',
            heading: t('General'),
            permissions: $generalPermissions,
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function userPermissions(Collection $permissions): void
    {
        $assignGroupPermissions = new Collection;

        if (Edition::get()->value >= Edition::Pro->value) {
            foreach (UserGroups::getAllGroups() as $group) {
                $assignGroupPermissions->add(new Permission(
                    key: "assignUserGroup:$group->uid",
                    label: t('Assign users to “{group}”', [
                        'group' => t($group->name, category: 'site'),
                    ]),
                ));
            }
        }

        $permissions->add(new PermissionGroup(
            handle: 'users',
            heading: t('Users'),
            permissions: collect([
                new Permission(
                    key: 'viewUsers',
                    label: t('View {type}', [
                        'type' => User::pluralLowerDisplayName(),
                    ]),
                    nested: collect([
                        new Permission(
                            key: 'editUsers',
                            label: mb_ucfirst(t('Edit {type}', [
                                'type' => User::pluralLowerDisplayName(),
                            ])),
                            nested: collect([
                                new Permission(key: 'registerUsers', label: t('Register users')),
                                new Permission(
                                    key: 'moderateUsers',
                                    label: t('Moderate users'),
                                    info: t('Includes suspending, unsuspending, and unlocking user accounts.'),
                                ),
                                new Permission(
                                    key: 'administrateUsers',
                                    label: t('Administrate users'),
                                    info: t('Includes activating/deactivating user accounts, resetting passwords, and changing email addresses.'),
                                    warning: Edition::get()->value >= Edition::Pro->value
                                        ? t('Accounts with this permission could use it to escalate their own permissions.')
                                        : null
                                ),
                                new Permission(key: 'impersonateUsers', label: t('Impersonate users')),
                                Edition::get()->value >= Edition::Pro->value
                                    ? new Permission(key: 'assignUserPermissions', label: t('Assign user permissions'))
                                    : null,
                            ])->filter()->merge($assignGroupPermissions),
                        ),
                        new Permission(key: 'deleteUsers', label: t('Delete users')),
                    ])
                ),
            ])
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function sitePermissions(Collection $permissions): void
    {
        if (! Sites::isMultiSite()) {
            return;
        }

        $permissions->add(new PermissionGroup(
            handle: 'sites',
            heading: t('Sites'),
            permissions: Sites::getAllSites(true)->map(fn (Site $site): Permission => new Permission(
                key: "editSite:$site->uid",
                label: t('Edit “{title}”', [
                    'title' => t($site->getName(), category: 'site'),
                ]),
            ))->values(),
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function entryPermissions(Collection $permissions): void
    {
        $sections = Sections::getAllSections();

        if ($sections->isEmpty()) {
            return;
        }

        // Each kind of section's permissions are only labeled once, since the labels don't vary by section
        $templates = [];

        $entryPermissions = $sections->map(function (Section $section) use (&$templates): array {
            if ($section->type === SectionType::Single) {
                $templates['single'] ??= $this->singleSectionPermission();

                return [$section, $this->sectionPermission($templates['single'], $section->uid)];
            }

            $hasCustomPropagation = $section->propagationMethod === PropagationMethod::Custom && Sites::isMultiSite();
            $template = $templates[$hasCustomPropagation ? 'customPropagation' : 'multi'] ??= $this->multiSectionPermission($hasCustomPropagation);

            return [$section, $this->sectionPermission($template, $section->uid)];
        })->map(function (array $result): PermissionGroup {
            /** @var array{Section, Permission} $result */
            [$section, $sectionPermission] = $result;

            return new PermissionGroup(
                handle: "section:$section->uid",
                heading: t('Section - {section}', [
                    'section' => t($section->name, category: 'site'),
                ]),
                permissions: collect([$sectionPermission]),
            );
        });

        $permissions->push(...$entryPermissions);
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function releasePermissions(Collection $permissions): void
    {
        if (! Edition::get()->supportsReleases()) {
            return;
        }

        $permissions->add(new PermissionGroup(
            handle: 'releases',
            heading: t('Releases'),
            permissions: collect([
                new Permission(
                    key: 'manageReleases',
                    label: t('Manage releases'),
                    nested: collect([
                        new Permission(
                            key: 'publishReleases',
                            label: t('Publish releases'),
                            info: t('Allows scheduling and publishing every draft in a release, regardless of content permissions.'),
                        ),
                    ]),
                ),
            ]),
        ));
    }

    private function singleSectionPermission(): Permission
    {
        $type = Entry::lowerDisplayName();

        return new Permission(
            key: 'viewEntries:{uid}',
            label: mb_ucfirst(t('View {type}', ['type' => $type])),
            nested: collect([
                new Permission(
                    key: 'saveEntries:{uid}',
                    label: mb_ucfirst(t('Save {type}', ['type' => $type])),
                ),
                new Permission(
                    key: 'viewPeerEntryDrafts:{uid}',
                    label: mb_ucfirst(t('View other users’ {type}', [
                        'type' => t('drafts'),
                    ])),
                    nested: collect([
                        new Permission(
                            key: 'savePeerEntryDrafts:{uid}',
                            label: mb_ucfirst(t('Save other users’ {type}', [
                                'type' => t('drafts'),
                            ])),
                        ),
                        new Permission(
                            key: 'deletePeerEntryDrafts:{uid}',
                            label: t('Delete other users’ {type}', [
                                'type' => t('drafts'),
                            ]),
                        ),
                    ])
                ),
            ])
        );
    }

    private function multiSectionPermission(bool $hasCustomPropagation): Permission
    {
        $pluralType = Entry::pluralLowerDisplayName();

        return new Permission(
            key: 'viewEntries:{uid}',
            label: mb_ucfirst(t('View {type}', ['type' => $pluralType])),
            info: t('Allows viewing existing {type} and creating drafts for them.', [
                'type' => $pluralType,
            ]),
            nested: collect([
                new Permission(
                    key: 'createEntries:{uid}',
                    label: mb_ucfirst(t('Create {type}', ['type' => $pluralType])),
                    info: t('Allows creating drafts of new {type}.', ['type' => $pluralType]),
                ),
                new Permission(
                    key: 'saveEntries:{uid}',
                    label: mb_ucfirst(t('Save {type}', ['type' => $pluralType])),
                    info: t('Allows fully saving canonical {type} (directly or by applying drafts).', [
                        'type' => $pluralType,
                    ]),
                ),
                $hasCustomPropagation ? new Permission(
                    key: 'deleteEntriesForSite:{uid}',
                    label: mb_ucfirst(t('Delete {type} for site', ['type' => $pluralType])),
                    info: t('Allows deleting {type} for individual sites, provided the user has access to them.', [
                        'type' => $pluralType,
                    ]),
                ) : null,
                new Permission(
                    key: 'deleteEntries:{uid}',
                    label: mb_ucfirst(t('Delete {type}', ['type' => $pluralType])),
                    info: t('Allows deleting {type} for all sites.', [
                        'type' => $pluralType,
                    ]),
                ),
                new Permission(
                    key: 'viewPeerEntries:{uid}',
                    label: mb_ucfirst(t('View other users’ {type}', ['type' => $pluralType])),
                    nested: collect([
                        new Permission(
                            key: 'savePeerEntries:{uid}',
                            label: mb_ucfirst(t('Save other users’ {type}', ['type' => $pluralType])),
                            nested: collect([
                                new Permission(
                                    key: 'changeAuthorForPeerEntries:{uid}',
                                    label: t('Change the author of other users’ entries'),
                                ),
                            ]),
                        ),
                        $hasCustomPropagation ? new Permission(
                            key: 'deletePeerEntriesForSite:{uid}',
                            label: t('Delete other users’ {type} for site', ['type' => $pluralType]),
                            info: t('Allows deleting other users’ {type} for individual sites, provided the user has access to them.', [
                                'type' => $pluralType,
                            ]),
                        ) : null,
                        new Permission(
                            key: 'deletePeerEntries:{uid}',
                            label: t('Delete other users’ {type}', ['type' => $pluralType]),
                            info: t('Allows deleting other users’ {type} for all sites.', ['type' => $pluralType]),
                        ),
                    ])->filter(),
                ),
                new Permission(
                    key: 'viewPeerEntryDrafts:{uid}',
                    label: mb_ucfirst(t('View other users’ {type}', [
                        'type' => t('drafts'),
                    ])),
                    nested: collect([
                        new Permission(
                            key: 'savePeerEntryDrafts:{uid}',
                            label: mb_ucfirst(t('Save other users’ {type}', [
                                'type' => t('drafts'),
                            ])),
                        ),
                        new Permission(
                            key: 'deletePeerEntryDrafts:{uid}',
                            label: t('Delete other users’ {type}', [
                                'type' => t('drafts'),
                            ])
                        ),
                    ]),
                ),
            ])->filter(),
        );
    }

    /**
     * Fills in a section permission template’s `{uid}` placeholders.
     */
    private function sectionPermission(Permission $template, string $uid): Permission
    {
        return new Permission(
            key: str_replace('{uid}', $uid, $template->key),
            label: $template->label,
            info: $template->info,
            warning: $template->warning,
            nested: $template->nested->map(fn (Permission $permission): Permission => $this->sectionPermission($permission, $uid)),
        );
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function volumePermissions(Collection $permissions): void
    {
        $volumes = Volumes::getAllVolumes();

        if ($volumes->isEmpty()) {
            return;
        }

        $type = Asset::pluralLowerDisplayName();

        foreach ($volumes as $volume) {
            $permissions->add(new PermissionGroup(
                handle: "volume:$volume->uid",
                heading: t('Volume - {volume}', [
                    'volume' => t($volume->name, category: 'site'),
                ]),
                permissions: collect([
                    new Permission(
                        key: "viewAssets:$volume->uid",
                        label: mb_ucfirst(t('View {type}', ['type' => $type])),
                        nested: collect([
                            new Permission(key: "saveAssets:$volume->uid", label: mb_ucfirst(t('Save {type}', ['type' => $type]))),
                            new Permission(key: "deleteAssets:$volume->uid", label: mb_ucfirst(t('Delete {type}', ['type' => $type]))),
                            new Permission(key: "replaceFiles:$volume->uid", label: t('Replace files')),
                            new Permission(key: "editImages:$volume->uid", label: t('Edit images')),
                            new Permission(
                                key: "viewPeerAssets:$volume->uid",
                                label: t('View assets uploaded by other users'),
                                nested: collect([
                                    new Permission(key: "savePeerAssets:$volume->uid", label: t('Save assets uploaded by other users')),
                                    new Permission(
                                        key: "replacePeerFiles:$volume->uid",
                                        label: t('Replace files uploaded by other users'),
                                        warning: t('When someone replaces a file, the record of who uploaded the file will be updated as well.'),
                                    ),
                                    new Permission(key: "deletePeerAssets:$volume->uid", label: t('Remove files uploaded by other users')),
                                    new Permission(key: "editPeerImages:$volume->uid", label: t('Edit images uploaded by other users')),
                                ])
                            ),
                            new Permission(key: "createFolders:$volume->uid", label: t('Create subfolders')),
                        ]),
                    ),
                ]),
            ));
        }
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function utilityPermissions(Collection $permissions): void
    {
        $permissions->add(new PermissionGroup(
            handle: 'utilities',
            heading: t('Utilities'),
            permissions: app(Utilities::class)->getAllUtilityTypes()->map(function (string $class): ?Permission {
                /** @var class-string<Utility> $class */
                // Admins only
                if (in_array($class::id(), [
                    ProjectConfigUtility::id(),
                ], true)) {
                    return null;
                }

                return new Permission(
                    key: sprintf('utility:%s', $class::id()),
                    label: $class::displayName(),
                );
            })->filter(),
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function importPermissions(Collection $permissions): void
    {
        $permissions->add(new PermissionGroup(
            handle: 'import',
            heading: t('Import'),
            permissions: collect([
                new Permission(
                    key: 'viewImportPlans',
                    label: t('View import plans'),
                    info: t('Allows viewing existing import plans.'),
                    nested: collect([
                        new Permission(
                            key: 'saveImportPlans',
                            label: t('Save import plans'),
                            info: t('Allows creating and saving import plans.'),
                        ),
                        new Permission(
                            key: 'deleteImportPlans',
                            label: t('Delete import plans'),
                            info: t('Allows deleting import plans.'),
                        ),
                        new Permission(
                            key: 'triggerImportPlans',
                            label: t('Run import plans'),
                            info: t('Allows user to run an import plan.'),
                            warning: t('Import plans can create and update elements and other model data, regardless of the user’s other permissions.'),
                        ),
                    ])->filter(),
                ),
            ]),
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function exportPermissions(Collection $permissions): void
    {
        $permissions->add(new PermissionGroup(
            handle: 'export',
            heading: t('Export'),
            permissions: collect([
                new Permission(
                    key: 'viewExportPlans',
                    label: t('View export plans'),
                    info: t('Allows viewing existing export plans.'),
                    nested: collect([
                        new Permission(
                            key: 'saveExportPlans',
                            label: t('Save export plans'),
                            info: t('Allows creating and saving export plans.'),
                        ),
                        new Permission(
                            key: 'deleteExportPlans',
                            label: t('Delete export plans'),
                            info: t('Allows deleting export plans.'),
                        ),
                        new Permission(
                            key: 'triggerExportPlans',
                            label: t('Run export plans'),
                            info: t('Allows running export plans and downloading their files.'),
                            warning: t('People who can run plans can download all the data those plans export.'),
                        ),
                    ]),
                ),
                new Permission(
                    key: 'exportSensitiveData',
                    label: t('Export sensitive data'),
                    info: t('Allows exporting fields that contain sensitive data without masking them, from export plans and element indexes.'),
                ),
            ]),
        ));
    }

    /** @param Collection<int, PermissionGroup> $permissions */
    private function aiPermissions(Collection $permissions): void
    {
        $permissions->add(new PermissionGroup(
            handle: 'ai',
            heading: t('AI'),
            permissions: collect([
                new Permission(key: Assistant::PERMISSION, label: t('Use the AI assistant')),
            ]),
        ));
    }

    /**
     * Filters out any permissions that aren't assignable by the current user.
     *
     * @param  Collection<int, Permission>  $permissions  The original permissions
     * @param  User|null  $user  The recipient of the permissions. If set, their current permissions will be included as well.
     * @return Collection<int, Permission> The filtered permissions
     */
    private function filterUnassignablePermissions(Collection $permissions, ?User $user = null): Collection
    {
        $currentUser = currentUser();

        if (! $currentUser && ! $user) {
            return new Collection;
        }

        return $permissions->map(function (Permission $permission) use ($currentUser, $user): ?Permission {
            if (
                ! ($currentUser !== null && Gate::check($permission->key)) &&
                ! ($user !== null && $user->can($permission->key))
            ) {
                return null;
            }

            if ($permission->nested->isNotEmpty()) {
                $permission->nested = $this->filterUnassignablePermissions($permission->nested, $user);
            }

            return $permission;
        })->filter();
    }

    /**
     * Filters out any orphaned permissions.
     *
     * @param  string[]  $postedPermissions  The posted permissions.
     * @param  string[]  $groupPermissions  Permissions the user is already assigned
     *                                      to via their group, if we’re saving a user’s permissions.
     * @return string[] The permissions we'll actually let them save.
     */
    private function filterOrphanedPermissions(array $postedPermissions, array $groupPermissions = []): array
    {
        $postedPermissions = $this->canonicalPermissionNames($postedPermissions);
        $groupPermissions = $this->canonicalPermissionNames($groupPermissions);
        $filteredPermissions = [];

        if (! empty($postedPermissions)) {
            foreach ($this->getAllPermissions() as $group) {
                $this->findSelectedPermissions(
                    permissionsGroup: $group->permissions,
                    postedPermissions: $postedPermissions,
                    groupPermissions: $groupPermissions,
                    filteredPermissions: $filteredPermissions
                );
            }
        }

        return $filteredPermissions;
    }

    /**
     * Returns the posted permissions that aren’t registered right now but are already stored, such as those of a
     * plugin that only registers its permissions for control panel requests, so saving doesn’t drop them.
     *
     * @param  string[]  $postedPermissions
     * @param  string[]  $storedPermissions
     * @return string[]
     */
    private function storedUnregisteredPermissions(array $postedPermissions, array $storedPermissions): array
    {
        $storedPermissions = array_map(Str::lower(...), $storedPermissions);

        return collect($postedPermissions)
            ->filter(fn (string $permission): bool => ! $this->validatePermission($permission)
                && in_array(Str::lower($permission), $storedPermissions, true))
            ->unique(Str::lower(...))
            ->values()
            ->all();
    }

    /**
     * Iterates through a group of permissions, returning the ones that were selected.
     *
     * @param  Collection<int, Permission>  $permissionsGroup
     * @param  string[]  $postedPermissions
     * @param  string[]  $groupPermissions
     * @param  string[]  $filteredPermissions
     * @return bool Whether any permissions were added to $filteredPermissions
     */
    private function findSelectedPermissions(
        Collection $permissionsGroup,
        array $postedPermissions,
        array $groupPermissions,
        array &$filteredPermissions,
    ): bool {
        $hasAssignedPermissions = false;

        foreach ($permissionsGroup as $permission) {
            $key = $permission->key;

            // Should the user have this permission (either directly or via their group)?
            if (
                ($inPostedPermissions = in_array($key, $postedPermissions, true))
                || in_array($key, $groupPermissions, true)
            ) {
                // First assign any nested permissions
                if ($permission->nested->isNotEmpty()) {
                    $hasAssignedNestedPermissions = $this->findSelectedPermissions(
                        permissionsGroup: $permission->nested,
                        postedPermissions: $postedPermissions,
                        groupPermissions: $groupPermissions,
                        filteredPermissions: $filteredPermissions,
                    );
                } else {
                    $hasAssignedNestedPermissions = false;
                }

                // Were they assigned this permission (or any of its nested permissions) directly?
                if ($inPostedPermissions || $hasAssignedNestedPermissions) {
                    // Assign the permission directly to the user
                    $filteredPermissions[] = $key;
                    $hasAssignedPermissions = true;
                }
            }
        }

        return $hasAssignedPermissions;
    }

    /**
     * Returns a permission record based on its name. If a record doesn't exist, it will be created.
     */
    private function getPermissionModelByName(string $permissionName): UserPermission
    {
        if ($permissionModel = UserPermission::whereIn('name', [$permissionName, Str::lower($permissionName)])->first()) {
            return $permissionModel;
        }

        return UserPermission::firstOrCreate([
            'name' => $permissionName,
        ]);
    }

    /** @return Collection<string, string> */
    private function permissionNamesByLowercase(): Collection
    {
        return $this->getAllPermissions()
            ->flatMap(fn (PermissionGroup $group): Collection => $this->collectPermissionNames($group->permissions))
            ->mapWithKeys(fn (string $permission): array => [Str::lower($permission) => $permission]);
    }

    /**
     * @param  string[]  $permissions
     * @return string[]
     */
    private function canonicalPermissionNames(array $permissions): array
    {
        $permissionNamesByLowercase = $this->permissionNamesByLowercase();

        return array_values(array_unique(array_map(
            fn (string $permission) => $permissionNamesByLowercase->get(Str::lower($permission), $permission),
            $permissions,
        )));
    }

    private function createUserPermissionsQuery(): Builder
    {
        return DB::table(Table::USERPERMISSIONS, 'p')->select(['p.name']);
    }

    /**
     * Resets the internal state
     */
    public function reset(): void
    {
        unset(
            $this->permissionsByGroupId,
            $this->permissionsByUserId,
        );
        $this->permissionMapsByUserId = [];
    }
}
