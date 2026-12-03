<?php

namespace craft\migrations;

use Craft;
use craft\db\Migration;
use craft\enums\CmsEdition;
use craft\services\ProjectConfig;

/**
 * m261203_000000_access_mcp_and_graphql_permissions migration.
 */
class m261203_000000_access_mcp_and_graphql_permissions extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Don't make the same changes twice
        $schemaVersion = $projectConfig->get(ProjectConfig::PATH_SCHEMA_VERSION, true);
        if (version_compare($schemaVersion, '5.13.0.3', '>=')) {
            return true;
        }

        // The Team group can exist in the database before it's in the project config
        if (Craft::$app->edition === CmsEdition::Team) {
            $teamGroup = Craft::$app->getUserGroups()->getTeamGroup();
            if ($projectConfig->get(ProjectConfig::PATH_USER_GROUPS . ".$teamGroup->uid.name") === null) {
                Craft::$app->getUserGroups()->saveGroup($teamGroup, false);
            }
        }

        // Every group could use the authenticated MCP server and GraphQL API before these permissions existed
        foreach ($projectConfig->get(ProjectConfig::PATH_USER_GROUPS) ?? [] as $uid => $group) {
            $permissions = array_values(array_unique([
                ...($group['permissions'] ?? []),
                'accessgraphql',
                'accessmcp',
            ]));
            sort($permissions);
            $projectConfig->set(ProjectConfig::PATH_USER_GROUPS . ".$uid.permissions", $permissions);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261203_000000_access_mcp_and_graphql_permissions cannot be reverted.\n";
        return false;
    }
}
