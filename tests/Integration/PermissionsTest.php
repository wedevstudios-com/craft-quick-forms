<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\controllers\BaseController;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\tests\Support\Web;
use wedevstudios\quickforms\web\Access;

/**
 * Every web action of the plugin with what it takes, read from the controllers' own `access()` lists.
 *
 * @return array<string, array{class-string<BaseController>, Access}>
 */
function allActions(): array
{
    $actions = [];
    foreach (glob(dirname(__DIR__, 2) . '/src/controllers/*Controller.php') as $file) {
        $class = new ReflectionClass('wedevstudios\\quickforms\\controllers\\' . basename($file, '.php'));
        if ($class->isAbstract()) {
            continue;
        }
        expect($class->isSubclassOf(BaseController::class))->toBeTrue($class->getName() . ' must extend BaseController');
        $controller = StringHelper::toKebabCase(substr($class->getShortName(), 0, -strlen('Controller')));
        $access = $class->getMethod('access')->invoke(null);
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (preg_match('/^action([A-Z]\w*)$/', $method->getName(), $match) && str_starts_with($method->class, 'wedevstudios\\')) {
                $id = StringHelper::toKebabCase($match[1]);
                $actions["$controller/$id"] = [$class->getName(), $access[$id] ?? null];
            }
        }
        // An entry for an action that doesn't exist is a mistake too.
        foreach (array_keys($access) as $id) {
            expect(isset($actions["$controller/$id"]))->toBeTrue("$controller/$id is listed but has no action");
        }
    }

    return $actions;
}

it('names who may use every action', function() {
    $unlisted = array_keys(array_filter(allActions(), static fn(array $action): bool => $action[1] === null));
    expect($unlisted)->toBe([]);
    foreach (allActions() as $route => [, $access]) {
        // Public and object-checked actions say why; the others name a permission of the plugin.
        if ($access->permissions === []) {
            expect($access->reason)->not->toBe('', "$route needs a reason");
        } else {
            expect(array_diff($access->permissions, Permissions::all()))->toBe([], $route);
        }
    }
});

it('refuses an action its controller doesn’t list', function() {
    $controller = new class('forms', Craft::$app) extends BaseController {
        public static function access(): array
        {
            return [];
        }

        public function actionSecret(): string
        {
            return 'secret';
        }
    };
    $action = $controller->createAction('secret');
    expect(fn() => $controller->beforeAction($action))->toThrow(yii\web\ForbiddenHttpException::class);
});

it('refuses every action without its permission', function() {
    $this->withoutTransaction();
    $needs = [];
    foreach (allActions() as $route => [, $access]) {
        foreach ($access->permissions as $permission) {
            $needs[$permission][] = [$route, $access->post];
        }
    }
    foreach ($needs as $permission => $actions) {
        // Everything but this one.
        asUser(array_values(array_diff(Permissions::all(), [$permission])), function(string $name) use ($permission, $actions) {
            $open = [];
            foreach ($actions as [$route, $post]) {
                $status = Web::cp($name, "actions/quick-forms/$route", json: $post ? [] : null)->getStatusCode();
                if ($status !== 403) {
                    $open[$route] = $status;
                }
            }
            expect($open)->toBe([], "Without $permission");
        });
    }
});

it('lets people in with the permissions, and changes nothing by following a link', function() {
    $this->withoutTransaction();
    asUser(Permissions::all(), function(string $name) {
        $closed = [];
        $followed = [];
        foreach (allActions() as $route => [, $access]) {
            if ($access->permissions === []) {
                continue;
            }
            $status = Web::cp($name, "actions/quick-forms/$route")->getStatusCode();
            // Admin-only actions stay closed to everyone else, whatever they hold (a link to one that changes
            // something is refused before that).
            if ($access->admin) {
                if (!in_array($status, $access->post ? [403, 405] : [403], true)) {
                    $followed[$route] = $status;
                }
                continue;
            }
            if (!$access->post && $status === 403) {
                $closed[] = $route;
            }
            if ($access->post && !in_array($status, [400, 405], true)) {
                $followed[$route] = $status;
            }
        }
        expect($closed)->toBe([])->and($followed)->toBe([]);
    });
});

it('asks visitors to sign in', function() {
    $this->withoutTransaction();
    $open = [];
    foreach (allActions() as $route => [, $access]) {
        if ($access->visitors) {
            continue;
        }
        $method = $access->post ? 'POST' : 'GET';
        $cp = Web::get("https://test.example.test/admin/actions/quick-forms/$route", method: $method)->getStatusCode();
        $site = Web::get("https://test.example.test/index.php?action=quick-forms/$route", method: $method)->getStatusCode();
        if ($cp < 300 || $cp >= 500 || $site < 300 || $site >= 500) {
            $open[$route] = [$cp, $site];
        }
    }
    expect($open)->toBe([]);
});

it('keeps every permission’s parents', function() {
    $user = userWith(Permissions::EDIT_ADVANCED);
    expect(Permissions::can(Permissions::EDIT_ADVANCED, $user))->toBeFalse();
    $user = userWith(Permissions::VIEW_FORMS, Permissions::EDIT_FORMS, Permissions::EDIT_ADVANCED);
    expect(Permissions::can(Permissions::EDIT_ADVANCED, $user))->toBeTrue();
});

it('opens the section on each of its screens, and sends people to the first they may see', function() {
    $this->withoutTransaction();
    asUser([Permissions::VIEW_SUBMISSIONS], function(string $name, $user) {
        Craft::$app->getUser()->setIdentity($user);
        $item = wedevstudios\quickforms\Plugin::getInstance()->getCpNavItem();
        expect($item['url'])->toBe('quick-forms')
            ->and(array_keys($item['subnav']))->toBe(['submissions', 'emails', 'integrations']);

        $response = Web::cp($name, 'quick-forms');
        expect($response->getStatusCode())->toBe(302)
            ->and($response->getHeaderLine('Location'))->toEndWith('/admin/quick-forms/submissions');
    });
    asUser([Permissions::VIEW_FORMS], function(string $name) {
        expect(Web::cp($name, 'quick-forms')->getHeaderLine('Location'))->toEndWith('/admin/quick-forms/overview');
    });
});
