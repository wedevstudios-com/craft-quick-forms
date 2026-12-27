<?php

namespace wedevstudios\quickforms\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\db\Connection;
use craft\db\mysql\QueryBuilder as MysqlQueryBuilder;
use craft\db\pgsql\QueryBuilder as PgsqlQueryBuilder;
use craft\elements\User;
use craft\events\DefineSourceTableAttributesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\services\ElementSources;
use craft\web\UrlManager;
use craft\web\View;
use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Utils as GuzzleUtils;
use RuntimeException;
use Twig\Extension\ExtensionInterface;
use wedevstudios\quickforms\compat\craft5\Cache as Craft5Cache;
use wedevstudios\quickforms\compat\craft5\Mail as Craft5Mail;
use wedevstudios\quickforms\compat\craft5\Mcp as Craft5Mcp;
use wedevstudios\quickforms\compat\craft5\Migrations as Craft5Migrations;
use wedevstudios\quickforms\compat\craft5\QueueJob as Craft5QueueJob;
use wedevstudios\quickforms\compat\craft5\TemplateRoots as Craft5TemplateRoots;
use wedevstudios\quickforms\compat\craft6\Authorization;
use wedevstudios\quickforms\compat\craft6\Cache;
use wedevstudios\quickforms\compat\craft6\Counter;
use wedevstudios\quickforms\compat\craft6\Encryption;
use wedevstudios\quickforms\compat\craft6\Environment;
use wedevstudios\quickforms\compat\craft6\Headers;
use wedevstudios\quickforms\compat\craft6\IndexColumns;
use wedevstudios\quickforms\compat\craft6\Locale;
use wedevstudios\quickforms\compat\craft6\Mail as Craft6Mail;
use wedevstudios\quickforms\compat\craft6\Mcp;
use wedevstudios\quickforms\compat\craft6\Migrations;
use wedevstudios\quickforms\compat\craft6\Ordering;
use wedevstudios\quickforms\compat\craft6\QueueJob;
use wedevstudios\quickforms\compat\craft6\Routing;
use wedevstudios\quickforms\compat\craft6\Scheduling;
use wedevstudios\quickforms\compat\craft6\SitePosts;
use wedevstudios\quickforms\compat\craft6\TemplateRoots;
use wedevstudios\quickforms\compat\craft6\Templates;
use wedevstudios\quickforms\compat\craft6\Users as Craft6Users;
use wedevstudios\quickforms\Plugin;
use yii\base\Event;
use yii\db\Expression;
use yii\db\JsonExpression;

/**
 * The few things that differ between Craft 5 and Craft 6 (through its Yii 2 adapter), and between
 * PostgreSQL, MySQL and MariaDB.
 *
 * Everything version-specific is decided here or in a class it chooses, so the rest of the plugin is
 * written once.
 */
final class Compat
{
    /** The site path of a form's context on Craft 6. */
    public const CONTEXT_PATH = '_quick-forms/context';

    /** The site path of the JSON endpoints for headless sites, on both versions. */
    public const HEADLESS_PATH = '_quick-forms/headless';

    /**
     * What answers the plugin's HTTP requests instead of the network: a Guzzle handler. Only for tests.
     *
     * @var callable|null
     */
    public static $httpHandler = null;

    private static ?bool $craft6 = null;

    /**
     * Text for the `label` of Craft's form field macros (`forms.textField()` and the rest). Craft 5 prints it as
     * HTML, so text from a form (a field's label) is encoded; Craft 6 encodes it itself.
     */
    public static function cpFieldLabel(string $text): string
    {
        return self::isCraft6() ? $text : \craft\helpers\Html::encode($text);
    }

    public static function isCraft6(): bool
    {
        return self::$craft6 ??= class_exists(\CraftCms\Cms\Cms::class);
    }

    /**
     * Orders an element query by columns, as `column => SORT_ASC|SORT_DESC`, on both versions.
     *
     * @template T of \craft\elements\db\ElementQueryInterface
     * @param T $query
     * @param array<string, int> $columns
     * @return T
     */
    public static function orderElements(object $query, array $columns): object
    {
        return self::isCraft6() ? Ordering::by($query, $columns) : $query->orderBy($columns);
    }

    /**
     * Whether a volume's files have public URLs. Craft 6 says so on the volume, Craft 5 on its filesystem.
     */
    public static function volumeHasUrls(object $volume): bool
    {
        if (self::isCraft6()) {
            return (bool)$volume->hasUrls;
        }

        return (bool)$volume->getFs()->hasUrls;
    }

    /**
     * The files a post sent under a field's name (`name[]`), as PHP received them, with those of empty file inputs
     * left out.
     *
     * @return list<\wedevstudios\quickforms\models\IncomingFile>
     */
    public static function uploadedFiles(string $name): array
    {
        $files = [];
        if (self::isCraft6()) {
            $files = \wedevstudios\quickforms\compat\craft6\Uploads::incoming($name);
        } else {
            foreach (\yii\web\UploadedFile::getInstancesByName($name) as $file) {
                $files[] = new \wedevstudios\quickforms\models\IncomingFile($file->name, $file->tempName, (string)$file->type, (int)$file->size, $file->error);
            }
        }

        return array_values(array_filter($files, static fn($file) => $file->error !== UPLOAD_ERR_NO_FILE));
    }

    /**
     * Readies a new asset for its volume, to be created from its `tempFilePath`: Craft 6 sets the volume and the
     * create scenario its own way.
     */
    public static function prepareNewAsset(object $asset, int $volumeId): void
    {
        if (self::isCraft6()) {
            \wedevstudios\quickforms\compat\craft6\Uploads::prepareAsset($asset, $volumeId);
        } else {
            \wedevstudios\quickforms\compat\craft5\Uploads::prepareAsset($asset, $volumeId);
        }
    }

    /**
     * Craft's `allowedFileExtensions` (`assets.allowedFileExtensions` on Craft 6), in lower case.
     *
     * @return list<string>
     */
    public static function allowedFileExtensions(): array
    {
        $extensions = self::isCraft6()
            ? \wedevstudios\quickforms\compat\craft6\Uploads::allowedFileExtensions()
            : \wedevstudios\quickforms\compat\craft5\Uploads::allowedFileExtensions();

        return array_map('strtolower', $extensions);
    }

    /**
     * The largest file a visitor can send through PHP: the least of PHP's own limits, Craft's `maxUploadFileSize`
     * (`assets.maxUploadFileSize` on Craft 6), and Craft Cloud's 6 MB for uploads through PHP.
     */
    public static function maxUploadBytes(): int
    {
        $bytes = static function(string|int|null $value): int {
            if ($value === null || $value === '' || $value === 0 || $value === '0') {
                return PHP_INT_MAX;
            }
            if (is_int($value)) {
                return $value;
            }
            $number = (float)$value;
            $unit = strtolower(substr(trim($value), -1));

            return (int)($number * match ($unit) {
                'g' => 1024 ** 3,
                'm' => 1024 ** 2,
                'k' => 1024,
                default => 1,
            });
        };
        $limits = [
            $bytes(ini_get('upload_max_filesize') ?: null),
            $bytes(ini_get('post_max_size') ?: null),
            $bytes(self::isCraft6() ? \wedevstudios\quickforms\compat\craft6\Uploads::maxUploadFileSize() : \wedevstudios\quickforms\compat\craft5\Uploads::maxUploadFileSize()),
        ];
        if (self::onCraftCloud()) {
            $limits[] = 6 * 1024 * 1024;
        }

        return min($limits);
    }

    /** Whether the site runs on Craft Cloud. */
    public static function onCraftCloud(): bool
    {
        return class_exists('craft\\cloud\\Module') || (string)getenv('CRAFT_CLOUD') === '1';
    }

    /**
     * Whether Craft can take uploads straight to the volume, without going through PHP: Craft 5.13's direct
     * uploads. Not yet: 5.13 isn't out, and Craft 6's upload sessions are for the control panel. Until then every
     * upload goes through {@see \wedevstudios\quickforms\services\Uploads}, within {@see maxUploadBytes()}; this
     * is where a direct path is switched on once it can be tested.
     */
    public static function directUploads(): bool
    {
        return false;
    }

    /**
     * The file that can override the plugin's settings, as people find it in their project.
     */
    public static function configFile(): string
    {
        return (self::isCraft6() ? 'config/craft/' : 'config/') . Plugin::HANDLE . '.php';
    }

    /**
     * Whether the site runs in dev mode: Craft 5's devMode setting, or Laravel's APP_DEBUG on Craft 6.
     */
    public static function isDevMode(): bool
    {
        return self::isCraft6()
            ? Environment::isDebug()
            : Craft::$app->getConfig()->getGeneral()->devMode;
    }

    /**
     * The name of the environment the site runs in, such as `production`: CRAFT_ENVIRONMENT on Craft 5,
     * APP_ENV on Craft 6.
     */
    public static function environment(): string
    {
        return self::isCraft6() ? Environment::name() : (string)(Craft::$app->env ?? '');
    }

    /**
     * Returns cached data, or makes it and caches it until something it was made from changes.
     *
     * @param callable(): mixed $make
     * @param string[] $tags
     */
    public static function remember(string $key, callable $make, array $tags): mixed
    {
        return self::isCraft6() ? Cache::remember($key, $make, $tags) : Craft5Cache::remember($key, $make, $tags);
    }

    /**
     * Makes what's being cached, here or in a template, depend on tags, and expire at a time.
     *
     * @param string[] $tags
     */
    public static function dependOn(array $tags, ?DateTime $expires = null): void
    {
        if (self::isCraft6()) {
            Cache::depend($tags, $expires);
        } else {
            Craft5Cache::depend($tags, $expires);
        }
    }

    /**
     * @param string[] $tags
     */
    public static function invalidateTags(array $tags): void
    {
        if (self::isCraft6()) {
            Cache::invalidate($tags);
        } else {
            Craft5Cache::invalidate($tags);
        }
    }

    /**
     * Counts one more event under a key and returns how many there were in the current window of `$seconds`.
     *
     * The count lives in Craft's cache, in plain PHP for both versions, so it doesn't depend on Yii's rate
     * limiter (which Craft 6's project routes can bypass) or on Laravel's middleware. Windows are fixed: a
     * key's count starts again at the next multiple of `$seconds`.
     */
    public static function countHit(string $key, int $seconds): int
    {
        $window = intdiv(time(), max(1, $seconds));
        $cacheKey = 'quick-forms:hits:' . hash('sha256', $key) . ":$window";
        if (self::isCraft6()) {
            return Counter::increment($cacheKey, $seconds);
        }
        $cache = Craft::$app->getCache();
        // Yii's caches have no atomic increment. Under heavy concurrency a few hits may go uncounted, which
        // only makes a limit slightly more lenient.
        $count = (int)$cache->get($cacheKey) + 1;
        $cache->set($cacheKey, $count, $seconds + 1);

        return $count;
    }

    /**
     * Claims a key for `$seconds`: true the first time, false while it's claimed. For single-use values.
     *
     * Craft 6's cache stores add atomically. On Craft 5, Yii's database, Redis and Memcached caches do; its file
     * cache checks and writes in two steps, so two posts in the same instant could both win there.
     */
    public static function claimOnce(string $key, int $seconds): bool
    {
        $cacheKey = 'quick-forms:once:' . hash('sha256', $key);
        if (self::isCraft6()) {
            return Counter::add($cacheKey, $seconds);
        }

        return Craft::$app->getCache()->add($cacheKey, 1, $seconds);
    }

    /**
     * A value kept in Craft's cache for a while, such as an integration's access token, or null.
     */
    public static function cacheGet(string $key): mixed
    {
        $cacheKey = 'quick-forms:value:' . hash('sha256', $key);
        $value = self::isCraft6() ? Counter::value($cacheKey) : Craft::$app->getCache()->get($cacheKey);

        return $value === false ? null : $value;
    }

    /**
     * Keeps a value in Craft's cache for `$seconds`; null forgets it.
     */
    public static function cacheSet(string $key, mixed $value, int $seconds): void
    {
        $cacheKey = 'quick-forms:value:' . hash('sha256', $key);
        if ($value === null) {
            self::isCraft6() ? Counter::forget($cacheKey) : Craft::$app->getCache()->delete($cacheKey);

            return;
        }
        self::isCraft6() ? Counter::put($cacheKey, $value, $seconds) : Craft::$app->getCache()->set($cacheKey, $value, $seconds);
    }

    /**
     * How many events a key has had in the current window, without counting one.
     */
    public static function hits(string $key, int $seconds): int
    {
        $window = intdiv(time(), max(1, $seconds));
        $cacheKey = 'quick-forms:hits:' . hash('sha256', $key) . ":$window";

        return self::isCraft6() ? Counter::get($cacheKey) : (int)Craft::$app->getCache()->get($cacheKey);
    }

    /**
     * Sets a header on the response to this request.
     */
    public static function setHeader(string $name, string $value): void
    {
        if (self::isCraft6()) {
            Headers::set($name, $value);
        } else {
            Craft::$app->getResponse()->getHeaders()->set($name, $value);
        }
    }

    /**
     * Answers with a text that isn't HTML instead of the page a template made.
     */
    public static function answerAs(string $type, string $body): string
    {
        self::setHeader('Content-Type', "$type; charset=utf-8");
        self::setHeader('X-Content-Type-Options', 'nosniff');
        if (self::isCraft6()) {
            Headers::onlyBody($body);
        }

        return $body;
    }

    /**
     * Removes rows of a table that have been in the trash longer than Craft's `softDeleteDuration`. Craft 6 runs
     * it through Laravel's query builder, which takes a table's name without Yii's `{{%…}}`.
     */
    public static function hardDelete(string $table): void
    {
        Craft::$app->getGc()->hardDelete(self::isCraft6() ? trim($table, '{}%') : $table);
    }

    /**
     * The database the site runs on: `pgsql`, `mysql` or `mariadb`.
     */
    public static function database(): string
    {
        $db = Craft::$app->getDb();
        if ($db->getDriverName() === 'pgsql') {
            return 'pgsql';
        }

        // Craft's connection on both versions; Craft 6 declares Yii's.
        return $db instanceof Connection && $db->getIsMaria() ? 'mariadb' : 'mysql';
    }

    public static function isPgsql(): bool
    {
        return Craft::$app->getDb()->getDriverName() === 'pgsql';
    }

    /**
     * SQL for one value in a JSON column, as text: PostgreSQL's `#>>`, and `JSON_UNQUOTE(JSON_EXTRACT())` on MySQL
     * and MariaDB. A JSON null is SQL's NULL on each.
     *
     * @param string[] $path Keys, such as a field's UID; quoted by Craft's query builder
     */
    public static function jsonValue(string $column, array $path): Expression
    {
        $builder = Craft::$app->getDb()->getQueryBuilder();
        if (!$builder instanceof MysqlQueryBuilder && !$builder instanceof PgsqlQueryBuilder) {
            throw new RuntimeException('Unknown database.');
        }

        if ($builder instanceof MysqlQueryBuilder) {
            // MySQL and MariaDB give a JSON null as the text "null"; it's no answer, as on PostgreSQL.
            $db = Craft::$app->getDb();
            $json = sprintf('JSON_EXTRACT(%s, %s)', $db->quoteColumnName($column), $db->quoteValue('$.' . implode('.', array_map(static fn(string $segment): string => "\"$segment\"", $path))));

            return new Expression("(CASE WHEN JSON_TYPE($json) = 'NULL' THEN NULL ELSE JSON_UNQUOTE($json) END)");
        }

        return new Expression($builder->jsonExtract($column, $path));
    }

    /**
     * A value for a JSON column, written the same way on every database. Yii encodes a string a second time on
     * PostgreSQL and MySQL, and MariaDB's JSON columns are text, which takes no array.
     *
     * @param array<mixed> $value
     */
    public static function json(array $value): JsonExpression
    {
        return new JsonExpression($value);
    }

    /**
     * SQL for one value in a JSON column as a number, for comparisons and sorting. Text that isn't a number
     * gives null on every database instead of an error.
     *
     * @param string[] $path
     */
    public static function jsonNumber(string $column, array $path): Expression
    {
        $value = self::jsonValue($column, $path)->expression;

        return new Expression(match (self::database()) {
            'pgsql' => "(CASE WHEN ($value) ~ '^-?[0-9]+(\\.[0-9]+)?$' THEN ($value)::numeric END)",
            default => "(CASE WHEN ($value) REGEXP '^-?[0-9]+(\\\\.[0-9]+)?$' THEN CAST(($value) AS DECIMAL(65,10)) END)",
        });
    }

    /**
     * A query condition on one value in a JSON column, with the same meaning on every database.
     *
     * @param string[] $path
     * @param string $operator `=`, `!=`, `contains`, `includes` (one of a list's values), `starts` (without case), `empty` or `notEmpty`; numbers use `<`, `<=`, `>`, `>=`
     * @return array<int|string, mixed>
     */
    public static function jsonCondition(string $column, array $path, string $operator, string|int|float|null $value = null): array
    {
        $text = self::jsonValue($column, $path);
        // Text compares without case everywhere: MySQL's JSON values have a binary collation, MariaDB's don't.
        $lower = new Expression("LOWER({$text->expression})");
        $folded = mb_strtolower((string)$value);

        return match ($operator) {
            '=' => ['=', $lower, $folded],
            '!=' => ['or', ['!=', $lower, $folded], ['is', $text, null]],
            'contains' => ['like', $lower, $folded],
            // One of a list's values (checkboxes, a multi-select): the value, quoted as JSON writes it.
            'includes' => ['like', $lower, json_encode($folded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            'starts' => ['like', $lower, strtr($folded, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%', false],
            'empty' => ['or', ['is', $text, null], ['=', $text, '']],
            'notEmpty' => ['and', ['not', ['is', $text, null]], ['!=', $text, '']],
            '<', '<=', '>', '>=' => [$operator, self::jsonNumber($column, $path), (float)$value],
            default => throw new RuntimeException("Unknown operator: $operator"),
        };
    }

    /**
     * Adds columns an element index offers for some of its sources, such as one form's answers.
     *
     * @param class-string $elementType
     * @param callable(string): array<string, array<string, mixed>> $columns The columns for a source key
     */
    public static function registerSourceColumns(string $elementType, callable $columns): void
    {
        if (self::isCraft6()) {
            IndexColumns::register($elementType, $columns);

            return;
        }
        ClassEvents::on(ElementSources::class, 'defineSourceTableAttributes', static function(DefineSourceTableAttributesEvent $event) use ($elementType, $columns): void {
            if ($event->elementType === $elementType) {
                $event->attributes = array_merge($event->attributes, $columns($event->source));
            }
        });
    }

    /**
     * A condition in Yii's array syntax as SQL with positional bindings, for Craft 6's element queries, which
     * build with Laravel's query builder. Craft's Yii connection builds it, quoting as the database needs.
     *
     * @param array<int|string, mixed> $condition
     * @return array{0: string, 1: list<mixed>}
     */
    public static function rawCondition(array $condition): array
    {
        $params = [];
        $db = Craft::$app->getDb();
        $sql = $db->quoteSql($db->getQueryBuilder()->buildCondition($condition, $params));
        $bindings = [];
        $sql = (string)preg_replace_callback('/:qp\d+\b/', static function(array $match) use ($params, &$bindings): string {
            $bindings[] = $params[$match[0]];

            return '?';
        }, $sql);

        return [$sql, $bindings];
    }

    /**
     * A Guzzle client set up as Craft's own (config/guzzle.php and the HTTP proxy). Craft 5's
     * `Craft::createGuzzleClient()` calls a function Guzzle has deprecated, so it's built here.
     *
     * @param array<string, mixed> $config
     */
    public static function httpClient(array $config = []): Client
    {
        if (self::$httpHandler !== null) {
            $config['handler'] = self::$httpHandler;
        }
        if (self::isCraft6()) {
            return Craft::createGuzzleClient($config);
        }
        $configService = Craft::$app->getConfig();
        $merged = ArrayHelper::merge(
            ['headers' => ['User-Agent' => 'Craft/' . Craft::$app->getVersion() . ' ' . GuzzleUtils::defaultUserAgent()]],
            $configService->getConfigFromFile('guzzle'),
            $config,
        );
        if ($configService->getGeneral()->httpProxy) {
            $merged['proxy'] = $configService->getGeneral()->httpProxy;
        }

        return new Client($merged);
    }

    /**
     * Craft's template view. Craft 6 declares the getter with Yii's base type; the object is Craft's.
     */
    public static function view(): View
    {
        $view = Craft::$app->getView();
        if (!$view instanceof View) {
            throw new RuntimeException('Craft’s view component is not a craft\\web\\View.');
        }

        return $view;
    }

    /**
     * Runs a task (see `jobs\Tasks`) in the background: Craft's queue on Craft 5, Laravel's on Craft 6.
     *
     * @param array<string, scalar|null> $args IDs and other plain values only
     * @param int $delay Seconds to wait first
     */
    public static function queue(string $task, array $args, string $description, int $delay = 0): void
    {
        if (self::isCraft6()) {
            QueueJob::push($task, $args, $description, $delay);

            return;
        }

        $job = new Craft5QueueJob(['task' => $task, 'args' => $args, 'description' => $description]);
        $delay > 0 ? Craft::$app->getQueue()->delay($delay)->push($job) : Craft::$app->getQueue()->push($job);
    }

    /**
     * Registers a task with Craft 6's scheduler, every five minutes. Craft 5 has no scheduler of its own:
     * there the console command runs from cron.
     *
     * @param callable(): mixed $task
     */
    public static function scheduleEveryFiveMinutes(string $name, callable $task): void
    {
        if (self::isCraft6()) {
            Scheduling::everyFiveMinutes($name, $task);
        }
    }

    /**
     * The path segment that starts a site action's URL (`actions` unless the site changes it). Craft 6 renamed the
     * setting to `routing.actionTrigger` and logs a deprecation for the old name.
     */
    public static function actionTrigger(): string
    {
        $trigger = self::isCraft6() ? Routing::actionTrigger() : Craft::$app->getConfig()->getGeneral()->actionTrigger;

        return trim((string)$trigger, '/');
    }

    /**
     * The key that's this site's own: Craft 5's security key, Craft 6's application key. Only for making others
     * from it that don't give it away.
     */
    public static function siteSecret(): string
    {
        return self::isCraft6() ? Encryption::key() : (string)Craft::$app->getConfig()->getGeneral()->securityKey;
    }

    /**
     * Sends Craft's activation email to a new user, which lets them choose a password.
     */
    public static function sendActivationEmail(User $user): void
    {
        if (self::isCraft6()) {
            Craft6Users::sendActivationEmail($user);

            return;
        }
        Craft::$app->getUsers()->sendActivationEmail($user);
    }

    /**
     * Encrypts a secret with the site's key (Craft 5's security key, Craft 6's application key), as text
     * that fits in a database column.
     */
    public static function encrypt(string $value): string
    {
        if (self::isCraft6()) {
            return Encryption::encrypt($value);
        }

        return base64_encode(Craft::$app->getSecurity()->encryptByKey($value, null));
    }

    /**
     * Decrypts what {@see encrypt()} made; null when it can't, such as after the key changed.
     */
    public static function decrypt(string $value): ?string
    {
        if (self::isCraft6()) {
            return Encryption::decrypt($value);
        }
        $raw = base64_decode($value, true);
        $decrypted = $raw !== false ? Craft::$app->getSecurity()->decryptByKey($raw, null) : false;

        return is_string($decrypted) ? $decrypted : null;
    }

    /**
     * Makes a folder of templates available under a name, in site and control panel templates alike.
     */
    public static function registerTemplateRoot(string $name, string $path): void
    {
        if (self::isCraft6()) {
            TemplateRoots::register($name, $path);
        } else {
            Craft5TemplateRoots::register($name, $path);
        }
    }

    /**
     * Renders a site template, such as a form's, with variables.
     *
     * @param array<string, mixed> $variables
     */
    public static function renderSiteTemplate(string $template, array $variables): string
    {
        return self::isCraft6()
            ? Templates::render($template, $variables)
            : self::view()->renderTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
    }

    /**
     * Renders a site template in Craft's Twig sandbox, for templates whose authors aren't trusted with PHP.
     *
     * @param array<string, mixed> $variables
     */
    public static function renderSandboxedSiteTemplate(string $template, array $variables): string
    {
        return self::isCraft6()
            ? Templates::renderSandboxed($template, $variables)
            : self::view()->renderSandboxedTemplate($template, $variables, View::TEMPLATE_MODE_SITE);
    }

    /**
     * Sends an email through the site's own mailer, or throws.
     *
     * @param array{siteId: ?int, language?: ?string, from: array<string, string>, to: list<string>, replyTo: ?string, subject: string, html: string, text: string, attachments: list<array{name: string, mimeType: string, content: string}>} $email
     */
    public static function sendEmail(array $email): void
    {
        self::isCraft6() ? Craft6Mail::send($email) : Craft5Mail::send($email);
    }

    /**
     * The site's sender: the From address and name in Settings → Email.
     *
     * @return array{email: string, name: string}
     */
    public static function mailFrom(?int $siteId): array
    {
        return self::isCraft6() ? Craft6Mail::from($siteId) : Craft5Mail::from($siteId);
    }

    /**
     * Whether a site template exists, in the project's templates or a registered root.
     */
    public static function siteTemplateExists(string $template): bool
    {
        return self::isCraft6()
            ? Templates::exists($template)
            : self::view()->doesTemplateExist($template, View::TEMPLATE_MODE_SITE);
    }

    /**
     * Adds Twig functions for site and control panel templates.
     */
    public static function registerTwigExtension(ExtensionInterface $extension): void
    {
        if (self::isCraft6()) {
            Templates::registerExtension($extension);
        } else {
            self::view()->registerTwigExtension($extension);
        }
    }

    /**
     * Whether a form post comes from a page of the site itself, by what the browser says.
     *
     * Craft 5.13 and Craft 6 accept posts this way without a CSRF token, so pages with forms can be cached for
     * everyone. The plugin does the same on every version: a browser's `Sec-Fetch-Site` must say `same-origin`;
     * a browser that doesn't send it (it only does for HTTPS and localhost) must send an `Origin` of the site's
     * own scheme and host.
     */
    public static function isSameOriginPost(): bool
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request) {
            return false;
        }
        $headers = $request->getHeaders();
        $fetchSite = $headers->get('Sec-Fetch-Site');
        if (is_string($fetchSite)) {
            return $fetchSite === 'same-origin';
        }
        $origin = $headers->get('Origin');
        if (!is_string($origin) || $origin === '' || $origin === 'null') {
            return false;
        }

        return strcasecmp(rtrim($origin, '/'), (string)$request->getHostInfo()) === 0;
    }

    /**
     * Whether the site checks that posts come from its own pages. Craft 5 sites can turn that off
     * (`enableCsrfProtection`); Craft 6 always checks.
     */
    /**
     * A setting that may be an environment variable reference (`$TURNSTILE_SECRET`), resolved; '' when the
     * variable isn't set.
     */
    public static function env(string $value): string
    {
        $parsed = trim($value) === '' ? '' : App::parseEnv(trim($value));
        if (!is_string($parsed) || preg_match('/^\$[A-Z_][A-Z0-9_]*$/', $parsed) === 1) {
            return '';
        }

        return trim($parsed);
    }

    /**
     * Where the front-end core asks for a form's context. On Craft 6 that's a site URL rule, not an action: Craft 6
     * gives every action request a session, and its site pages start one only when something needs it.
     */
    public static function contextUrl(string $formUid): string
    {
        return self::isCraft6()
            ? UrlHelper::siteUrl(self::CONTEXT_PATH, ['form' => $formUid])
            : UrlHelper::actionUrl('quick-forms/submit/context', ['form' => $formUid]);
    }

    /**
     * The hidden inputs that send a form to the plugin. Craft 5 routes it by its `action`; on Craft 6 the form posts
     * to its own page without one ({@see SitePosts}).
     */
    public static function submitInputs(string $formUid): string
    {
        return (self::isCraft6() ? '' : Html::hiddenInput('action', 'quick-forms/submit')) . Html::hiddenInput('qf[form]', $formUid);
    }

    /**
     * Craft 6 only: the site URL rule for {@see contextUrl()}, and the middleware that takes posts on pages.
     */
    public static function registerSiteRoutes(): void
    {
        if (!self::isCraft6()) {
            Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, static function(RegisterUrlRulesEvent $event): void {
                $event->rules[self::HEADLESS_PATH . '/<action:schema|start|submit|upload>'] = 'quick-forms/headless/<action>';
            });

            return;
        }
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, static function(RegisterUrlRulesEvent $event): void {
            $event->rules[self::CONTEXT_PATH] = 'quick-forms/submit/context';
        });
        SitePosts::register();
        \wedevstudios\quickforms\compat\craft6\HeadlessRoutes::register();
    }

    /**
     * Adds the plugin's queries, mutations and scopes to Craft's GraphQL API ({@see \wedevstudios\quickforms\gql\Schema}).
     * Both versions take the scopes through Craft 5's event; Craft 6 takes queries and mutations in registries
     * of its own.
     */
    public static function registerGql(): void
    {
        $gql = \wedevstudios\quickforms\gql\Schema::class;
        Event::on(\craft\services\Gql::class, \craft\services\Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, static function(\craft\events\RegisterGqlSchemaComponentsEvent $event) use ($gql): void {
            $components = $gql::components();
            $event->queries = array_merge($event->queries, $components['queries']);
            $event->mutations = array_merge($event->mutations, $components['mutations']);
        });
        if (self::isCraft6()) {
            \wedevstudios\quickforms\compat\craft6\GqlQuery::register();

            return;
        }
        Event::on(\craft\services\Gql::class, \craft\services\Gql::EVENT_REGISTER_GQL_QUERIES, static function(\craft\events\RegisterGqlQueriesEvent $event) use ($gql): void {
            $event->queries = array_merge($event->queries, $gql::queries());
        });
        Event::on(\craft\services\Gql::class, \craft\services\Gql::EVENT_REGISTER_GQL_MUTATIONS, static function(\craft\events\RegisterGqlMutationsEvent $event) use ($gql): void {
            $event->mutations = array_merge($event->mutations, $gql::mutations());
        });
    }

    public static function checksRequestForgery(): bool
    {
        return self::isCraft6() || Craft::$app->getConfig()->getGeneral()->enableCsrfProtection;
    }

    /**
     * A CSRF token for a browser that can't show where its posts come from, where the Craft version takes one
     * instead: Craft 5's, as `[name, value]`. Craft 6 accepts such browsers only with a session token, which
     * would start a session for every visitor, so it gets none. Null when no token is needed or there's none.
     *
     * @return array{name: string, value: string}|null
     */
    public static function csrfTokenForOldBrowsers(): ?array
    {
        $request = Craft::$app->getRequest();
        if (self::isCraft6() || !self::checksRequestForgery() || !$request instanceof \craft\web\Request) {
            return null;
        }
        // A browser that sends fetch metadata with this request sends it with its posts too.
        if ($request->getHeaders()->has('Sec-Fetch-Site')) {
            return null;
        }
        return ['name' => $request->csrfParam, 'value' => $request->getCsrfToken()];
    }

    /**
     * Whether a post carries a valid CSRF token of the kind {@see csrfTokenForOldBrowsers()} gives.
     */
    public static function hasValidCsrfToken(): bool
    {
        $request = Craft::$app->getRequest();
        if (self::isCraft6() || !$request instanceof \craft\web\Request) {
            return false;
        }
        $token = $request->getBodyParam($request->csrfParam);

        return is_string($token) && $token !== '' && $request->validateCsrfToken($token);
    }

    /**
     * The plugin's AI tasks in Craft 6's AI settings, where admins choose which provider and model does each.
     * Craft 5 has no AI settings: the plugin's own settings name the service and key.
     */
    public static function registerAiTasks(): void
    {
        if (self::isCraft6() && class_exists(\CraftCms\Cms\Ai\AiTasks::class)) {
            \wedevstudios\quickforms\compat\craft6\ai\TaskGenerator::register();
        }
    }

    /**
     * Adds a class of MCP tools to Craft's MCP server, showing assistants only the methods `$shows` allows.
     *
     * @param class-string $class
     * @param callable(string): bool $shows
     */
    public static function registerMcpCapability(string $class, callable $shows): void
    {
        if (self::isCraft6()) {
            Mcp::register($class, $shows);
        } else {
            Craft5Mcp::register($class, $shows);
        }
    }

    /**
     * Runs a callback with another current site and its language, as when a console command shows a form, and
     * restores the request's site.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withSite(\craft\models\Site $site, callable $callback): mixed
    {
        $sites = Craft::$app->getSites();
        $previous = $sites->getCurrentSite();
        $sites->setCurrentSite($site);
        try {
            return self::withLanguage($site->language, $callback);
        } finally {
            $sites->setCurrentSite($previous);
        }
    }

    /**
     * Runs a callback with Craft translating and formatting in the given language (such as a site's), then
     * restores the language of the request.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withLanguage(?string $language, callable $callback): mixed
    {
        if ($language === null || $language === '') {
            return $callback();
        }

        if (self::isCraft6()) {
            $previous = Locale::get();
            Locale::set($language);
            try {
                return $callback();
            } finally {
                Locale::set($previous);
            }
        }

        $previous = Craft::$app->language;
        Craft::$app->language = $language;
        try {
            return $callback();
        } finally {
            Craft::$app->language = $previous;
        }
    }

    /**
     * The language Craft currently translates into.
     */
    public static function language(): string
    {
        return self::isCraft6() ? Locale::get() : Craft::$app->language;
    }

    /**
     * The names of the plugin's migrations that have run, as Craft records them.
     *
     * @return string[]
     */
    public static function appliedMigrations(object $migrator): array
    {
        return self::isCraft6() ? Migrations::applied($migrator) : Craft5Migrations::applied($migrator);
    }

    /**
     * Runs the plugin's migrations that aren't among `$had`, leaving the others recorded as run.
     *
     * @param string[] $had
     */
    public static function runMigrationsExcept(object $migrator, array $had): void
    {
        if (self::isCraft6()) {
            Migrations::runExcept($migrator, $had);
        } else {
            Craft5Migrations::runExcept($migrator, $had);
        }
    }

    /**
     * Whether a user (the signed-in user by default) may view an element, after authorization events.
     */
    public static function canView(ElementInterface $element, ?User $user = null): bool
    {
        return self::authorize('view', $element, $user);
    }

    /**
     * Whether a user (the signed-in user by default) may save an element, after authorization events.
     */
    public static function canSave(ElementInterface $element, ?User $user = null): bool
    {
        return self::authorize('save', $element, $user);
    }

    /**
     * Says what's wrong with a model or an element, for whoever tried to save it.
     */
    public static function addError(object $model, string $attribute, string $message): void
    {
        if (method_exists($model, 'errors')) {
            $model->errors()->add($attribute, $message);
        } elseif (method_exists($model, 'addError')) {
            $model->addError($attribute, $message);
        }
    }

    /**
     * Validation errors of a model or element, as `attribute => messages`. Craft 6 elements keep them in a
     * Laravel message bag; everything else uses Yii's getErrors().
     *
     * @return array<string, string[]>
     */
    public static function errors(object $model): array
    {
        if (method_exists($model, 'errors')) {
            return $model->errors()->getMessages();
        }
        if (method_exists($model, 'getErrors')) {
            return $model->getErrors();
        }

        return [];
    }

    private static function authorize(string $ability, ElementInterface $element, ?User $user): bool
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return false;
        }
        if (self::isCraft6()) {
            return Authorization::check($ability, $element, $user);
        }
        $elements = Craft::$app->getElements();

        return $ability === 'view' ? $elements->canView($element, $user) : $elements->canSave($element, $user);
    }
}
