<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\models\Site;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The JSON endpoints for sites that draw forms themselves: a form's description, a start token, a submit and an
 * upload. Each only calls {@see \wedevstudios\quickforms\services\Headless}, as GraphQL does. On Craft 5 they're
 * at `_quick-forms/headless/<action>` and `actions/quick-forms/headless/<action>`; Craft 6 has routes of its own
 * at the first ({@see \wedevstudios\quickforms\compat\craft6\HeadlessRoutes}).
 *
 * They take posts from anywhere, without a CSRF token, as Craft's GraphQL endpoint does: no one is signed in for
 * them, and a submit needs a start token or a captcha, then passes every check a page's post does.
 */
class HeadlessController extends BaseController
{
    public $enableCsrfValidation = false;

    public static function access(): array
    {
        return [
            'schema' => Access::visitors('A form’s description is what any page with the form shows.', false),
            'start' => Access::visitors('Visitors start forms. A start token is signed, used once, and only for the form it names.'),
            'submit' => Access::visitors('Visitors send forms. A submit needs a start token or a captcha, and passes the same checks as a post from a page.'),
            'upload' => Access::visitors('Visitors send files with forms. An upload needs the form’s start token, and is limited per hour.'),
        ];
    }

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        // Answers and tokens differ for everyone; a description may change when the form does.
        Compat::setHeader('Cache-Control', 'no-store');
        Compat::setHeader('X-Robots-Tag', 'noindex');

        return true;
    }

    public function actionSchema(): YiiResponse
    {
        $headless = Plugin::getInstance()->getHeadless();

        return $this->asJson($headless->schema($this->form($this->request->getQueryParam('form')), $this->site($this->request->getQueryParam('site'))));
    }

    public function actionStart(): YiiResponse
    {
        return $this->asJson(Plugin::getInstance()->getHeadless()->start($this->form($this->param('form'))));
    }

    public function actionSubmit(): YiiResponse
    {
        $form = $this->form($this->param('form'));
        $answers = $this->param('answers');
        [$status, $body] = Plugin::getInstance()->getHeadless()->submit($form, is_array($answers) ? $answers : [], [
            'token' => $this->param('token'),
            'captcha' => $this->param('captcha'),
            'proof' => $this->param('proof'),
        ], $this->site($this->param('site')));

        return $this->asJson($body)->setStatusCode($status);
    }

    public function actionUpload(): YiiResponse
    {
        $form = $this->form($this->param('form'));
        [$status, $body] = Plugin::getInstance()->getHeadless()->upload($form, $this->param('field'), $this->param('token'), $this->site($this->param('site')));

        return $this->asJson($body)->setStatusCode($status);
    }

    /** A value from the JSON body or the form post. */
    private function param(string $name): mixed
    {
        return $this->request->getBodyParam($name);
    }

    private function form(mixed $reference): Form
    {
        return Plugin::getInstance()->getHeadless()->form($reference)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This form isn’t available.'));
    }

    private function site(mixed $handle): Site
    {
        return Plugin::getInstance()->getHeadless()->site($handle)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'There’s no such site.'));
    }
}
