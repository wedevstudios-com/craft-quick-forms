<?php

namespace wedevstudios\quickforms\compat\craft6;

use Craft;
use CraftCms\Cms\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * Craft 6 only: the JSON endpoints for headless sites, at `_quick-forms/headless/<action>`, as
 * {@see \wedevstudios\quickforms\controllers\HeadlessController} has them on Craft 5.
 *
 * Craft 6 checks where every post comes from, which would refuse a headless site's posts. These routes go without
 * that check, as Craft's own GraphQL endpoint does: no one is signed in for them, and a submit needs a start token
 * or a captcha, then passes every check a page's post does.
 */
final class HeadlessRoutes
{
    public static function register(): void
    {
        $router = app(Router::class);
        $middleware = ['web', 'craft', 'craft.web'];
        $path = Compat::HEADLESS_PATH;
        $router->get("$path/schema", [self::class, 'schema'])->middleware($middleware)->withoutMiddleware(PreventRequestForgery::class);
        foreach (['start', 'submit', 'upload'] as $action) {
            $router->post("$path/$action", [self::class, $action])->middleware($middleware)->withoutMiddleware(PreventRequestForgery::class);
        }
    }

    public function schema(Request $request): JsonResponse
    {
        $headless = Plugin::getInstance()->getHeadless();
        $form = $headless->form($request->query('form'));
        $site = $headless->site($request->query('site'));
        if ($form === null || $site === null) {
            return self::missing($form === null);
        }

        return self::json(200, $headless->schema($form, $site));
    }

    public function start(Request $request): JsonResponse
    {
        $headless = Plugin::getInstance()->getHeadless();
        $form = $headless->form($request->input('form'));

        return $form !== null ? self::json(200, $headless->start($form)) : self::missing(true);
    }

    public function submit(Request $request): JsonResponse
    {
        $headless = Plugin::getInstance()->getHeadless();
        $form = $headless->form($request->input('form'));
        $site = $headless->site($request->input('site'));
        if ($form === null || $site === null) {
            return self::missing($form === null);
        }
        $answers = $request->input('answers');
        [$status, $body] = $headless->submit($form, is_array($answers) ? $answers : [], [
            'token' => $request->input('token'),
            'captcha' => $request->input('captcha'),
            'proof' => $request->input('proof'),
        ], $site);

        return self::json($status, $body);
    }

    public function upload(Request $request): JsonResponse
    {
        $headless = Plugin::getInstance()->getHeadless();
        $form = $headless->form($request->input('form'));
        $site = $headless->site($request->input('site'));
        if ($form === null || $site === null) {
            return self::missing($form === null);
        }
        [$status, $body] = $headless->upload($form, $request->input('field'), $request->input('token'), $site);

        return self::json($status, $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    private static function missing(bool $form): JsonResponse
    {
        return self::json(404, ['success' => false, 'message' => $form
            ? Craft::t('quick-forms', 'This form isn’t available.')
            : Craft::t('quick-forms', 'There’s no such site.'), ]);
    }
}
