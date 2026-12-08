<?php

namespace craft\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table;
use craft\services\ProjectConfig;

/**
 * m261207_000000_volume_sites migration.
 */
class m261207_000000_volume_sites extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Existing volumes stay available in all sites (`null`)
        if (!$this->db->columnExists(Table::VOLUMES, 'sites')) {
            $this->addColumn(Table::VOLUMES, 'sites', $this->json()->after('propagationMethod'));
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $muteEvents = $projectConfig->muteEvents;
        $projectConfig->muteEvents = true;

        $volumeConfigs = $projectConfig->get(ProjectConfig::PATH_VOLUMES) ?? [];
        foreach ($volumeConfigs as $uid => $config) {
            if (!isset($config['sites'])) {
                $config['sites'] = '*';
                $projectConfig->set(sprintf('%s.%s', ProjectConfig::PATH_VOLUMES, $uid), $config);
            }
        }

        $projectConfig->muteEvents = $muteEvents;

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropColumn(Table::VOLUMES, 'sites');

        return true;
    }
}
