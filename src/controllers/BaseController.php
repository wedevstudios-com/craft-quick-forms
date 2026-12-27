<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\web\Access;
use yii\base\Action;
use yii\web\ForbiddenHttpException;

/**
 * Base class for every web controller of the plugin. It refuses by default.
 *
 * Each controller lists every one of its actions in {@see access()} with who may use it. An action that isn't
 * listed is refused before anything runs; one that is gets its permissions, its request method and the control
 * panel checked here, before the action's own code. `tests/Integration/PermissionsTest` lists every action and
 * proves that a user without its permission is refused.
 */
abstract class BaseController extends Controller
{
    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    /**
     * Every action of the controller, by its ID (`save-form`), with who may use it.
     *
     * @return array<string, Access>
     */
    abstract public static function access(): array;

    public function init(): void
    {
        parent::init();
        $anonymous = [];
        foreach (static::access() as $id => $access) {
            if ($access->visitors) {
                $anonymous[$id] = self::ALLOW_ANONYMOUS_LIVE;
            }
        }
        $this->allowAnonymous = $anonymous === [] ? self::ALLOW_ANONYMOUS_NEVER : $anonymous;
    }

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        $access = static::access()[$action->id] ?? null;
        if ($access === null) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        if (!parent::beforeAction($action)) {
            return false;
        }
        if ($access->cp) {
            $this->requireCpRequest();
        }
        if ($access->post) {
            $this->requirePostRequest();
        }
        if (!$access->visitors && Craft::$app->getUser()->getIdentity() === null) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        foreach ($access->permissions as $permission) {
            $this->requirePermission($permission);
        }
        if ($access->admin) {
            $this->requireAdmin(false);
        }

        return true;
    }

    /**
     * The plugin's permissions also take the permissions they're nested under.
     */
    public function requirePermission(string $permissionName): void
    {
        if (str_starts_with($permissionName, 'quick-forms:') && !Permissions::can($permissionName)) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        parent::requirePermission($permissionName);
    }

    /**
     * Whether what lives in project config can be changed in this environment.
     */
    protected function allowsAdminChanges(): bool
    {
        return (bool)Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    protected function user(): User
    {
        return Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
    }

    /**
     * A model's errors as one sentence list for a notice.
     */
    protected static function errorSummary(object $model): string
    {
        $messages = [];
        foreach (Compat::errors($model) as $errors) {
            foreach ((array)$errors as $error) {
                $messages[] = (string)$error;
            }
        }

        return implode(' ', array_unique($messages));
    }
}
