<?php

namespace wedevstudios\quickforms\compat\craft6;

use Closure;
use Craft;
use CraftCms\Cms\Http\Middleware\HandleTemplateRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * Craft 6 only: takes a form's post on the page the form is on, before Craft renders that page.
 *
 * Craft 6 sends every action request through a session, which would give each visitor who sends a form a session
 * cookie, and with it pages that can't be cached for them. Its site pages start a session only when something
 * writes to one, so on Craft 6 forms post to their own page without an `action`, and this middleware, in Craft's
 * `craft.web` group, handles them: JSON for the front-end core, a redirect, or the page itself with the form's
 * result. Craft has already checked that the post comes from the site's own pages; the plugin checks again.
 */
final class SitePosts
{
    public static function register(): void
    {
        // Plugins load when the app boots, before a request is routed, so the group has it for this request. It
        // goes before Craft's template fallback, which would otherwise render the page for the 404 of a form
        // that isn't there.
        $router = app(Router::class);
        $group = $router->getMiddlewareGroups()['craft.web'] ?? [];
        if (in_array(self::class, $group, true)) {
            return;
        }
        $at = array_search(HandleTemplateRequest::class, $group, true);
        array_splice($group, $at === false ? count($group) : $at, 0, [self::class]);
        $router->middlewareGroup('craft.web', $group);
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $qf = $request->request->all()['qf'] ?? null;
        if (!$request->isMethod('POST') || !is_array($qf) || !array_key_exists('form', $qf) || !$request->isSiteRequest() || $request->isActionRequest()) {
            return $next($request);
        }
        if (!Compat::isSameOriginPost()) {
            throw new BadRequestHttpException(Craft::t('yii', 'Unable to verify your data submission.'));
        }
        $plugin = Plugin::getInstance();
        $submit = $plugin->getSubmit();
        $form = $submit->postableForm($qf['form'])
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This form isn’t available.'));
        $connection = DB::connection();
        $wroteBefore = $connection->hasModifiedRecords();
        $do = $qf['do'] ?? null;
        $result = null;
        $answer = null;
        if (is_string($do) && $do !== '') {
            $answer = $submit->act($form, $do, $request->request->all(), Craft::$app->getSites()->getCurrentSite());
        } else {
            $result = $submit->submit($form, $request->request->all(), Craft::$app->getSites()->getCurrentSite());
        }
        // Craft keeps the time of a request's database writes in the session, so the visitor's next request reads
        // from the primary database. Nothing a visitor sees next reads back what they sent, so a visitor without a
        // session isn't given one for it. Writes made while the page renders still count.
        if (!$wroteBefore && !$request->cookies->has((string)config('session.cookie'))) {
            $connection->forgetRecordModificationState();
        }

        if ($answer !== null) {
            $response = new JsonResponse($answer[1], $answer[0]);
        } elseif ($result === null) {
            throw new BadRequestHttpException();
        } elseif ($request->wantsJson()) {
            $response = new JsonResponse($submit->json($form, $result), $result->success ? 200 : 422);
        } elseif ($result->success && $result->redirect !== null) {
            $response = new RedirectResponse($result->redirect);
        } else {
            $plugin->getRenderer()->remember($form->uid, $result);
            $response = $next($request);
        }
        if ($response instanceof Response) {
            // Answers differ for everyone: never keep them in a cache.
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }
}
