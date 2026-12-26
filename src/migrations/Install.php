<?php

namespace wedevstudios\quickforms\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table as CraftTable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\Plugin;

/**
 * Creates the complete Quick Forms schema.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Table::FORMS, [
            'id' => $this->primaryKey(),
            'handle' => $this->string(64)->notNull(),
            'name' => $this->string(255)->notNull(),
            'groupName' => $this->string(255),
            'status' => $this->string(20)->notNull()->defaultValue('enabled'),
            // The whole form; see services\Documents.
            'document' => $this->json()->notNull(),
            'schemaVersion' => $this->smallInteger()->notNull(),
            // The number of the version that the document is.
            'version' => $this->integer()->notNull()->defaultValue(1),
            'dateDeleted' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FORMS, ['uid'], true);
        $this->createIndex(null, Table::FORMS, ['handle']);
        $this->createIndex(null, Table::FORMS, ['dateDeleted']);

        $this->createTable(Table::FORM_VERSIONS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            'num' => $this->integer()->notNull(),
            'document' => $this->json()->notNull(),
            'authorId' => $this->integer(),
            // Where the change came from: cp, console, import, restore, duplicate.
            'source' => $this->string(20)->notNull(),
            'note' => $this->string(255),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::FORM_VERSIONS, ['formId', 'num'], true);
        $this->addForeignKey(null, Table::FORM_VERSIONS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::FORM_VERSIONS, ['authorId'], CraftTable::USERS, ['id'], 'SET NULL');

        $this->createTable(Table::TRANSLATIONS, [
            'id' => $this->primaryKey(),
            'formId' => $this->integer()->notNull(),
            // Either a site, for text that one site shows, or a language, for every site in it.
            'siteId' => $this->integer(),
            'language' => $this->string(12),
            // A UID in the form and a property, such as `…uid….label` or `…uid….options.yes`.
            'textKey' => $this->string(300)->notNull(),
            'text' => $this->text()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::TRANSLATIONS, ['formId', 'language']);
        $this->createIndex(null, Table::TRANSLATIONS, ['formId', 'siteId']);
        $this->addForeignKey(null, Table::TRANSLATIONS, ['formId'], Table::FORMS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::TRANSLATIONS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE');

        Plugin::getInstance()->getStatuses()->installDefaults();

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
