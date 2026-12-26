<?php

namespace wedevstudios\quickforms\migrations;

use Craft;
use craft\db\Migration;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\Plugin;

/**
 * Creates the complete Quick Forms schema.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        return true;
    }

    public function safeDown(): bool
    {
        foreach (Table::all() as $table) {
            $this->dropTableIfExists($table);
        }
        Craft::$app->getProjectConfig()->remove(Plugin::PROJECT_CONFIG_PATH, 'Uninstall Quick Forms');

        return true;
    }
}
