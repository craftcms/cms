<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

use CraftCms\Cms\Edition;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\UserGroups;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/**
 * Where admins' dashboard customizations are kept, and which ones a user's
 * dashboard builds on.
 *
 * They're in project config, so they travel with the rest of a site's
 * structure: a default dashboard, which customizes Craft's default widgets,
 * and at most one dashboard for each user group, kept under the group's UID,
 * which customizes the default one. A user in several groups gets the first
 * of theirs, in the order admins put them in.
 *
 * @phpstan-import-type DashboardDiff from DashboardCustomizer
 *
 * @phpstan-type GroupDashboard array{userGroup: UserGroup, sortOrder: int, dashboard: DashboardDiff}
 *
 * @since 6.0.0
 */
#[Singleton]
class CustomDashboards
{
    private const string PATH_DEFAULT = ProjectConfig::PATH_DASHBOARD.'.default';

    private const string PATH_GROUPS = ProjectConfig::PATH_DASHBOARD.'.groups';

    public function __construct(
        private readonly ProjectConfig $projectConfig,
        private readonly UserGroups $userGroups,
    ) {}

    /** @return DashboardDiff */
    public function getDefault(): array
    {
        return $this->dashboard($this->projectConfig->get(self::PATH_DEFAULT));
    }

    /** @param DashboardDiff $dashboard */
    public function saveDefault(array $dashboard): void
    {
        if ($dashboard === []) {
            $this->projectConfig->remove(self::PATH_DEFAULT, 'Reset the default dashboard');

            return;
        }

        $this->projectConfig->set(self::PATH_DEFAULT, $dashboard, 'Save the default dashboard');
    }

    /**
     * The user groups' dashboards, in the order they're matched in. Any whose
     * group has since been deleted are left out.
     *
     * @return Collection<int, GroupDashboard>
     */
    public function getGroupDashboards(): Collection
    {
        $dashboards = $this->projectConfig->get(self::PATH_GROUPS);
        $groups = $this->userGroups->getAllGroups()->keyBy('uid');

        return collect(is_array($dashboards) ? $dashboards : [])
            ->map(fn (mixed $dashboard, string $groupUid): ?array => ($group = $groups->get($groupUid)) === null ? null : [
                'userGroup' => $group,
                'sortOrder' => (int) ($dashboard['sortOrder'] ?? 0),
                'dashboard' => $this->dashboard($dashboard['dashboard'] ?? null),
            ])
            ->filter()
            ->sortBy('sortOrder')
            ->values();
    }

    /** @return GroupDashboard|null */
    public function getGroupDashboard(string $groupUid): ?array
    {
        return $this->getGroupDashboards()->first(fn (array $dashboard): bool => $dashboard['userGroup']->uid === $groupUid);
    }

    /** @param DashboardDiff $dashboard */
    public function saveGroupDashboard(UserGroup $group, array $dashboard): void
    {
        $sortOrder = $this->getGroupDashboard((string) $group->uid)['sortOrder']
            ?? ($this->getGroupDashboards()->max('sortOrder') ?? 0) + 1;

        $this->projectConfig->set(sprintf('%s.%s', self::PATH_GROUPS, $group->uid), array_filter([
            'sortOrder' => $sortOrder,
            'dashboard' => $dashboard,
        ], fn (int|float|array $value): bool => $value !== []), "Save the dashboard for “{$group->name}”");
    }

    public function deleteGroupDashboard(string $groupUid): void
    {
        $this->projectConfig->remove(sprintf('%s.%s', self::PATH_GROUPS, $groupUid), 'Delete a dashboard');
    }

    /** @param list<string> $groupUids The dashboards’ user group UIDs, in their new order */
    public function reorderGroupDashboards(array $groupUids): void
    {
        $saved = $this->getGroupDashboards()->map(fn (array $dashboard) => $dashboard['userGroup']->uid)->all();

        foreach (array_values(array_intersect($groupUids, $saved)) as $i => $groupUid) {
            $this->projectConfig->set(sprintf('%s.%s.sortOrder', self::PATH_GROUPS, $groupUid), $i + 1, 'Reorder dashboards');
        }
    }

    /**
     * The customizations a user's dashboard builds on, from the bottom layer
     * up: the default dashboard, then the first one for a group they're in
     * (Craft Pro and up).
     *
     * @return list<DashboardDiff>
     */
    public function layersFor(?CraftUser $user): array
    {
        $group = $this->groupDashboardsFor($user)->first();

        return $group === null ? [$this->getDefault()] : [$this->getDefault(), $group['dashboard']];
    }

    /**
     * The dashboards of the user groups a user is in (Craft Pro and up), in
     * the order they're matched in.
     *
     * @return Collection<int, GroupDashboard>
     */
    public function groupDashboardsFor(?CraftUser $user): Collection
    {
        if ($user === null || ! Edition::isAtLeast(Edition::Pro)) {
            return collect();
        }

        $groupUids = array_map(fn (UserGroup $group): ?string => $group->uid, $user->asElement()->getGroups());

        return $this->getGroupDashboards()
            ->filter(fn (array $dashboard): bool => in_array($dashboard['userGroup']->uid, $groupUids, true))
            ->values();
    }

    /**
     * A customization as project config has it.
     *
     * @return DashboardDiff
     */
    private function dashboard(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
