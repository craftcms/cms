<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Edition;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Str;

/**
 * Every user group could use the authenticated MCP server and GraphQL API before
 * the `accessMcp` and `accessGraphql` permissions existed, so existing groups get
 * both.
 */
return new class extends Migration
{
    private const array PERMISSIONS = ['accessGraphql', 'accessMcp'];

    public function up(): void
    {
        $this->changeProjectConfig(function (ProjectConfig $projectConfig): void {
            // Don’t grant them again if the incoming project config already has them from Craft 5.13, or from a
            // Craft 6 beta that recorded schema versions instead of migrations, as admins could have revoked them since.
            $schemaVersion = (string) $projectConfig->get('system.schemaVersion', true);

            if (
                version_compare($schemaVersion, '6.0.0.49', '>=') ||
                (version_compare($schemaVersion, '5.13.0.3', '>=') && version_compare($schemaVersion, '6', '<'))
            ) {
                return;
            }

            // The Team group can exist in the database before it’s in the project config
            if (Edition::get() === Edition::Team) {
                $teamGroup = UserGroups::getTeamGroup();

                if ($projectConfig->get(ProjectConfig::PATH_USER_GROUPS.".$teamGroup->uid.name") === null) {
                    UserGroups::saveGroup($teamGroup, false);
                }
            }

            foreach ($projectConfig->get(ProjectConfig::PATH_USER_GROUPS) ?? [] as $uid => $group) {
                $permissions = is_array($group['permissions'] ?? null) ? $group['permissions'] : [];
                $granted = array_map(Str::lower(...), $permissions);
                $newPermissions = [
                    ...$permissions,
                    ...array_filter(self::PERMISSIONS, fn (string $permission): bool => ! in_array(Str::lower($permission), $granted, true)),
                ];
                sort($newPermissions);

                if ($newPermissions !== $permissions) {
                    $projectConfig->set(
                        ProjectConfig::PATH_USER_GROUPS.".$uid.permissions",
                        $newPermissions,
                        'Grant the authenticated MCP server and GraphQL API permissions',
                    );
                }
            }
        });
    }

    public function down(): void {}
};
