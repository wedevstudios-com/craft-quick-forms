<?php

use craft\db\Query;
use craft\events\PluginEvent;
use craft\services\Plugins;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\SeedProducts;

it('is installed, with its control panel section and permissions', function() {
    $plugin = Craft::$app->getPlugins()->getPlugin(Plugin::HANDLE);
    expect($plugin)->toBeInstanceOf(Plugin::class)
        ->and($plugin->hasCpSection)->toBeTrue();
    $headings = array_column(Craft::$app->getUserPermissions()->getAllPermissions(), 'heading');
    expect(array_count_values($headings)['Quick Forms'] ?? 0)->toBe(1);
});

it('uninstalls and installs again cleanly', function() {
    // Schema changes can't run inside the test transaction on MySQL and MariaDB.
    $this->withoutTransaction();
    $plugins = Craft::$app->getPlugins();

    expect($plugins->uninstallPlugin(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->isPluginInstalled(Plugin::HANDLE))->toBeFalse()
        ->and(Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH))->toBeNull()
        ->and(quickFormsTables())->toBe([]);

    expect($plugins->installPlugin(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->isPluginInstalled(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->getPlugin(Plugin::HANDLE))->toBeInstanceOf(Plugin::class);

    // The new instance replaced the old one's class-level handlers instead of adding to them.
    $headings = array_column(Craft::$app->getUserPermissions()->getAllPermissions(), 'heading');
    expect(array_count_values($headings)['Quick Forms'] ?? 0)->toBe(1);
});

it('keeps its foreign keys when another plugin is uninstalled', function() {
    // A plugin that dropped other plugins' foreign keys on any uninstall once left personal data behind for two years.
    $this->withoutTransaction();
    $plugins = Craft::$app->getPlugins();
    $before = quickFormsForeignKeys();
    expect(count($before))->toBeGreaterThan(30);

    if ($plugins->isPluginInstalled('commerce')) {
        // Craft 5 tests have Commerce: uninstall it for real, then put it and its seed products back.
        expect($plugins->uninstallPlugin('commerce'))->toBeTrue();
        expect(quickFormsForeignKeys())->toBe($before);
        expect($plugins->installPlugin('commerce'))->toBeTrue();
        SeedProducts::structure();
        SeedProducts::content();
    } else {
        // Craft 6 tests have no other plugin: everything a plugin's uninstall tells the others.
        $other = new class('qf-other') extends craft\base\Plugin {
        };
        $plugins->trigger(Plugins::EVENT_BEFORE_UNINSTALL_PLUGIN, new PluginEvent(['plugin' => $other]));
        Craft::$app->getProjectConfig()->set('plugins.qf-other', ['enabled' => true, 'schemaVersion' => '1.0.0']);
        Craft::$app->getProjectConfig()->remove('plugins.qf-other');
        $plugins->trigger(Plugins::EVENT_AFTER_UNINSTALL_PLUGIN, new PluginEvent(['plugin' => $other]));
    }

    expect(quickFormsForeignKeys())->toBe($before);
});

/**
 * The foreign keys of the plugin's tables, as `table(columns) → table(columns)`, sorted.
 *
 * @return string[]
 */
function quickFormsForeignKeys(): array
{
    $schema = Craft::$app->getDb()->getSchema();
    $keys = [];
    foreach (quickFormsTables() as $table) {
        foreach ($schema->getTableSchema($table, true)?->foreignKeys ?? [] as $key) {
            $target = array_shift($key);
            $keys[] = sprintf('%s(%s) → %s(%s)', $table, implode(',', array_keys($key)), $target, implode(',', array_values($key)));
        }
    }
    sort($keys);

    return $keys;
}

/**
 * The plugin's tables that are in the database.
 *
 * @return string[]
 */
function quickFormsTables(): array
{
    $db = Craft::$app->getDb();
    $names = $db->getDriverName() === 'pgsql'
        ? (new Query())->select(['tablename'])->from(['pg_tables'])->where(['schemaname' => 'public'])->column()
        : $db->createCommand('SHOW TABLES')->queryColumn();

    return array_values(array_filter($names, static fn(string $name): bool => str_starts_with($name, 'quickforms_')));
}
