<?php

use craft\db\Query;
use wedevstudios\quickforms\Plugin;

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
