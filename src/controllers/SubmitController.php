<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * What visitors' browsers ask for: a form's context, and sending a form.
 *
 * Posts are checked by where they come from instead of by a token in the page ({@see Compat::isSameOriginPost()}),
 * as Craft 5.13 and 6 do, so pages with forms can be cached for everyone. Craft's own token check is therefore off
 * for this controller; {@see beforeAction()} does the plugin's.
 */
class SubmitController extends BaseController
{
    public $enableCsrfValidation = false;

    public static function access(): array
    {
        return [
            'context' => Access::visitors('A form page is the same for everyone; this gives each visitor what can’t be cached: a signed start stamp, and a CSRF token for browsers that need one.', false),
            'index' => Access::visitors('Visitors send forms. The answers are checked against the form, and the post must come from the site’s own pages.'),
        ];
    }

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        // Answers differ for everyone: never keep them in a cache.
        Compat::setHeader('Cache-Control', 'no-store');
        if ($action->id === 'index' && Compat::checksRequestForgery() && !Compat::isSameOriginPost() && !Compat::hasValidCsrfToken()) {
            throw new BadRequestHttpException(Craft::t('yii', 'Unable to verify your data submission.'));
        }

        return true;
    }

    /**
     * The context of a form for one visitor, as JSON. Asked for when the visitor starts the form.
     */
    public function actionContext(): YiiResponse
    {
        $form = $this->form($this->request->getQueryParam('form'));
        Compat::setHeader('X-Robots-Tag', 'noindex');
        $tokens = Plugin::getInstance()->getTokens();
        $settings = $form->document['settings'];
        $stamp = $tokens->issue($form->uid);
        $nonce = explode('.', $stamp)[1];
        // The script asks for this when a visitor first moves into the form.
        Plugin::getInstance()->getFunnel()->count($form, 'start');

        return $this->asJson(array_filter([
            'form' => $form->uid,
            'stamp' => $stamp,
            // The proof of work to solve before sending, and how long to wait at least (the time trap).
            'proof' => $settings['proofOfWork'] ? $tokens->challenge($nonce) : null,
            'wait' => (int)$settings['minSeconds'],
            'csrf' => Compat::csrfTokenForOldBrowsers(),
            // For `today()` in calculations, in the site's time zone.
            'today' => Plugin::getInstance()->getLogic()->today(),
        ], static fn($value) => $value !== null));
    }

    /**
     * Sends a form, on Craft 5 (Craft 6 takes posts on the page itself: {@see \wedevstudios\quickforms\compat\craft6\SitePosts}).
     * With JavaScript the answer is JSON; without, a redirect, or nothing, so that Craft renders the page the form
     * is on and the form shows its result. A post with `qf[do]` is one of the script's other requests
     * ({@see \wedevstudios\quickforms\services\Submit::act()}).
     */
    public function actionIndex(): ?YiiResponse
    {
        $qf = $this->request->getBodyParam('qf');
        $form = $this->form(is_array($qf) ? ($qf['form'] ?? null) : null);
        $body = $this->request->getBodyParams();
        $do = is_array($qf) ? ($qf['do'] ?? null) : null;
        if (is_string($do) && $do !== '') {
            [$status, $answer] = Plugin::getInstance()->getSubmit()->act($form, $do, is_array($body) ? $body : [], Craft::$app->getSites()->getCurrentSite());

            return $this->asJson($answer)->setStatusCode($status);
        }
        $result = Plugin::getInstance()->getSubmit()->submit($form, is_array($body) ? $body : [], Craft::$app->getSites()->getCurrentSite());

        if ($this->request->getAcceptsJson()) {
            return $this->asJson(Plugin::getInstance()->getSubmit()->json($form, $result))->setStatusCode($result->success ? 200 : 422);
        }
        if ($result->success && $result->redirect !== null) {
            return $this->redirect($result->redirect);
        }
        Plugin::getInstance()->getRenderer()->remember($form->uid, $result);

        return null;
    }

    /**
     * A form visitors may send, by UID.
     */
    private function form(mixed $uid): Form
    {
        return Plugin::getInstance()->getSubmit()->postableForm($uid)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This form isn’t available.'));
    }
}
