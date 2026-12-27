<?php

/**
 * Test helpers for users with given permissions. Loaded from tests/Pest.php.
 */

use craft\elements\User;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\tests\Support\CraftApp;

/**
 * A user who holds exactly the given permissions. It is never saved, so tests don't depend on the
 * edition's user limit.
 */
function userWith(string ...$permissions): User
{
    $user = new class() extends User {
        /** @var string[] */
        public array $granted = [];

        // Untyped like Laravel's can() on Craft 6; compatible with Craft 5's can(string): bool.
        public function can($abilities, $arguments = []): bool
        {
            return is_string($abilities) && in_array(strtolower($abilities), $this->granted, true);
        }
    };
    $user->granted = array_map('strtolower', $permissions);

    return $user;
}

function savedUserWith(string $username, string ...$permissions): User
{
    $user = new User(['username' => $username, 'email' => "$username@example.test", 'active' => true]);
    if (!Craft::$app->getElements()->saveElement($user, false)) {
        throw new RuntimeException('User could not be saved: ' . json_encode(Compat::errors($user)));
    }
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, array_map('strtolower', $permissions));

    return $user;
}

/**
 * Runs a callback with a committed user who may use the control panel and holds the given permissions, for
 * requests to the test web server, and deletes the user afterwards. The callback gets the username.
 *
 * @param string[] $permissions
 */
function asUser(array $permissions, callable $callback): void
{
    $name = 'qf-test-' . bin2hex(random_bytes(4));
    $user = savedUserWith($name, 'accessCp', 'accessPlugin-quick-forms', ...$permissions);
    try {
        $callback($name, $user);
    } finally {
        Craft::$app->getElements()->deleteElement($user, true);
    }
}

/**
 * Runs a callback with a committed admin, for requests to the test web server, and deletes them afterwards. The
 * callback gets the username and the user.
 */
function asAdmin(callable $callback): void
{
    $name = 'qf-admin-' . bin2hex(random_bytes(4));
    $user = new User(['username' => $name, 'email' => "$name@example.test", 'active' => true, 'admin' => true]);
    if (!Craft::$app->getElements()->saveElement($user, false)) {
        throw new RuntimeException('User could not be saved: ' . json_encode(Compat::errors($user)));
    }
    try {
        $callback($name, $user);
    } finally {
        Craft::$app->getElements()->deleteElement($user, true);
    }
}

/**
 * Whether element search can find rows the test saved. Each test runs in a transaction, and MySQL's and
 * MariaDB's full-text indexes only see committed rows, so search terms are only checked on PostgreSQL.
 */
function searchSeesTestRows(): bool
{
    return CraftApp::database() === 'pgsql';
}

/**
 * How many database queries a callback runs. On Craft 6 they come from Laravel and from the adapter's Yii.
 */
function queriesDuring(callable $callback): int
{
    if (!Compat::isCraft6()) {
        return yiiQueriesDuring($callback);
    }

    $db = Illuminate\Support\Facades\DB::connection();
    $db->enableQueryLog();
    $db->flushQueryLog();
    $count = yiiQueriesDuring($callback) + count($db->getQueryLog());
    $db->disableQueryLog();

    return $count;
}

function yiiQueriesDuring(callable $callback): int
{
    $logger = Craft::getLogger();
    [$messages, $flush] = [$logger->messages, $logger->flushInterval];
    $logger->messages = [];
    $logger->flushInterval = PHP_INT_MAX;
    $db = Craft::$app->getDb();
    [$logging, $profiling] = [$db->enableLogging, $db->enableProfiling];
    $db->enableLogging = $db->enableProfiling = true;
    try {
        $callback();
        $queries = array_filter($logger->messages, static fn(array $message): bool => $message[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && str_starts_with($message[2], 'yii\db\Command::'));

        return count($queries);
    } finally {
        [$logger->messages, $logger->flushInterval] = [$messages, $flush];
        [$db->enableLogging, $db->enableProfiling] = [$logging, $profiling];
    }
}

/**
 * Lets the test server change project config, which this process has loaded already. The test has to put
 * everything back the same way; then what's loaded here is right again.
 */
function lettingTheServerSave(callable $test): void
{
    $version = (new craft\db\Query())->select(['configVersion'])->from('{{%info}}')->scalar();
    try {
        $test();
    } finally {
        Craft::$app->getDb()->createCommand()->update('{{%info}}', ['configVersion' => $version])->execute();
        Craft::$app->getCache()->flush();
    }
}
