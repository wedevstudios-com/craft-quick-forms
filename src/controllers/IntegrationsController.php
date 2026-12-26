<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Response;
use GuzzleHttp\Exception\GuzzleException;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\providers\ConstantContact;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;
use wedevstudios\quickforms\services\Integrations;
use wedevstudios\quickforms\web\Access;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The integration status screen: each service with the API version the plugin speaks, how each form's
 * integrations are doing, and their calls. A call carries answers, so the calls take "View submissions", and a call
 * for a submission the user may not see is refused.
 */
class IntegrationsController extends BaseController
{
    private const PER_PAGE = 50;
    private const PKCE_SESSION = 'quickForms.constantContactPkce';

    public static function access(): array
    {
        return [
            'index' => Access::signedIn('The screen shows what each of the user’s permissions allows: forms’ integrations with "Edit forms", calls with "View submissions".'),
            'call' => Access::view(Permissions::VIEW_SUBMISSIONS),
            'resend' => Access::change(Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS),
            'try-now' => Access::change(Permissions::VIEW_SUBMISSIONS, Permissions::EDIT_SUBMISSIONS),
            'restart' => Access::change(Permissions::EDIT_FORMS, Permissions::EDIT_ADVANCED),
            'constant-contact' => Access::signedIn('Admins only, checked by the action: it connects an account for the site.'),
        ];
    }

    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        $canForms = Permissions::can(Permissions::EDIT_FORMS);
        $canCalls = Permissions::can(Permissions::VIEW_SUBMISSIONS);
        if (!$canForms && !$canCalls) {
            throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
        }
        $plugin = Plugin::getInstance();
        $integrations = $plugin->getIntegrations();
        $forms = $plugin->getForms()->all();
        $names = [];
        foreach ($forms as $form) {
            $names[$form->id] = $form->name;
        }

        // Each form's integrations, and each service's last good call among them.
        $used = [];
        $lastOk = [];
        $states = $integrations->states(array_keys($names));
        foreach ($forms as $form) {
            foreach ($form->document['integrations'] ?? [] as $integration) {
                $state = $states[$form->id][$integration['uid']] ?? null;
                $type = (string)$integration['type'];
                if (($state['lastOkAt'] ?? null) !== null && $state['lastOkAt'] > ($lastOk[$type] ?? '')) {
                    $lastOk[$type] = $state['lastOkAt'];
                }
                $used[] = [
                    'form' => $form,
                    'integration' => $integration,
                    'provider' => $integrations->provider($type),
                    'state' => $state,
                    'health' => Integrations::health($state, (bool)$integration['enabled']),
                ];
            }
        }

        $calls = [];
        $total = 0;
        $state = $this->request->getQueryParam('state');
        $state = in_array($state, [Deliveries::QUEUED, Deliveries::SENDING, Deliveries::RETRYING, Deliveries::DONE, Deliveries::FAILED, Deliveries::STOPPED, Deliveries::SKIPPED], true) ? $state : null;
        $formId = (int)$this->request->getQueryParam('formId') ?: null;
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        if ($canCalls) {
            $filters = ['state' => $state, 'formId' => $formId];
            $calls = $plugin->getDeliveries()->find($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $total = $plugin->getDeliveries()->count($filters);
        }
        $names[0] = Craft::t('quick-forms', 'A deleted form');

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Integrations'))
            ->selectedSubnavItem('integrations')
            ->contentTemplate('quick-forms/_integrations/index', [
                'providers' => $integrations->providers(),
                'used' => $canForms ? $used : [],
                'lastOk' => $lastOk,
                'calls' => $calls,
                'forms' => $names,
                'state' => $state,
                'formId' => $formId,
                'page' => $page,
                'pages' => max(1, (int)ceil($total / self::PER_PAGE)),
                'canForms' => $canForms,
                'canCalls' => $canCalls,
                'canRestart' => Permissions::can(Permissions::EDIT_ADVANCED),
                'isAdmin' => $this->user()->admin,
            ] + self::labels());
    }

    public function actionCall(int $deliveryId): Response
    {
        $call = $this->call($deliveryId);
        $plugin = Plugin::getInstance();
        $form = $call['formId'] !== null ? $plugin->getForms()->getById($call['formId'], true) : null;
        $integration = $form !== null ? $plugin->getIntegrations()->find($form->document, $call['integrationUid']) : null;

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Call {id}', ['id' => $call['id']]))
            ->selectedSubnavItem('integrations')
            ->addCrumb(Craft::t('quick-forms', 'Integrations'), 'quick-forms/integrations')
            ->contentTemplate('quick-forms/_integrations/call', [
                'call' => $call,
                'form' => $form,
                'integration' => $integration,
                'provider' => $plugin->getIntegrations()->provider($call['provider']),
                'canResend' => Permissions::can(Permissions::EDIT_SUBMISSIONS),
            ] + self::labels());
    }

    public function actionResend(): ?YiiResponse
    {
        $call = $this->call((int)$this->request->getRequiredBodyParam('deliveryId'));
        $copy = Plugin::getInstance()->getDeliveries()->resend($call['id'], $this->user()->id);
        if ($copy === null) {
            return $this->asFailure(Craft::t('quick-forms', 'This call can’t be sent again: it’s still on its way, or its answers weren’t kept.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'The answers will be sent again.'), ['deliveryId' => $copy], "quick-forms/integrations/calls/$copy");
    }

    public function actionTryNow(): ?YiiResponse
    {
        $call = $this->call((int)$this->request->getRequiredBodyParam('deliveryId'));
        if (!Plugin::getInstance()->getDeliveries()->tryNow($call['id'])) {
            return $this->asFailure(Craft::t('quick-forms', 'This call isn’t waiting to be tried again.'));
        }

        return $this->asSuccess(Craft::t('quick-forms', 'It will be tried again in a moment.'));
    }

    public function actionRestart(): ?YiiResponse
    {
        $form = Plugin::getInstance()->getForms()->getById((int)$this->request->getRequiredBodyParam('formId'))
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'That form doesn’t exist.'));
        $uid = (string)$this->request->getRequiredBodyParam('integration');
        if (Plugin::getInstance()->getIntegrations()->find($form->document, $uid) === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That integration isn’t in the form.'));
        }
        Plugin::getInstance()->getIntegrations()->restart((int)$form->id, $uid);

        return $this->asSuccess(Craft::t('quick-forms', 'The integration is on again. New submissions are sent to it; the ones it missed can be resent from their calls.'));
    }

    /**
     * Connects a Constant Contact account with the customer's own app, through PKCE (no client secret), and shows
     * the refresh token once, for the site's environment. Nothing is stored.
     */
    public function actionConstantContact(): Response|YiiResponse
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);
        $session = Craft::$app->getSession();
        // The address Constant Contact sends people back to, as registered with the app: without Craft's site parameter.
        $redirect = UrlHelper::removeParam(UrlHelper::cpUrl('quick-forms/integrations/constant-contact'), 'site');
        $variables = ['token' => null, 'error' => null, 'redirect' => $redirect, 'clientVariable' => '$CONSTANT_CONTACT_CLIENT_ID'];

        if ($this->request->getIsPost()) {
            $variable = trim((string)$this->request->getBodyParam('clientId'));
            $clientId = preg_match(Integrations::ENV, $variable) === 1 ? Compat::env($variable) : '';
            if ($clientId === '') {
                $variables['error'] = Craft::t('quick-forms', 'Give the environment variable that holds the app’s API key, such as {example}, and set it first.', ['example' => '$CONSTANT_CONTACT_CLIENT_ID']);

                return $this->constantContactScreen($variables);
            }
            $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $state = bin2hex(random_bytes(16));
            $session->set(self::PKCE_SESSION, ['verifier' => $verifier, 'state' => $state, 'clientId' => $clientId]);
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            return $this->redirect(ConstantContact::AUTHORIZE . '?' . http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => $redirect,
                'response_type' => 'code',
                'scope' => 'contact_data offline_access',
                'state' => $state,
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
            ], '', '&', PHP_QUERY_RFC3986));
        }

        $code = $this->request->getQueryParam('code');
        if ($code !== null || $this->request->getQueryParam('error') !== null) {
            $pending = $session->get(self::PKCE_SESSION);
            $session->remove(self::PKCE_SESSION);
            if (!is_array($pending) || !hash_equals((string)($pending['state'] ?? ''), (string)$this->request->getQueryParam('state'))) {
                throw new BadRequestHttpException(Craft::t('quick-forms', 'This answer from Constant Contact doesn’t belong to a connection started here. Start again.'));
            }
            if (!is_string($code) || $code === '') {
                $variables['error'] = Craft::t('quick-forms', 'Constant Contact didn’t connect: {reason}', ['reason' => (string)$this->request->getQueryParam('error_description', $this->request->getQueryParam('error'))]);

                return $this->constantContactScreen($variables);
            }
            try {
                $response = Compat::httpClient(['timeout' => 15, 'allow_redirects' => false, 'http_errors' => false])->request('POST', ConstantContact::TOKEN, ['form_params' => [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirect,
                    'client_id' => $pending['clientId'],
                    'code_verifier' => $pending['verifier'],
                ]]);
            } catch (GuzzleException $e) {
                $variables['error'] = Craft::t('quick-forms', 'Constant Contact couldn’t be reached: {reason}', ['reason' => $e->getMessage()]);

                return $this->constantContactScreen($variables);
            }
            $data = json_decode((string)$response->getBody(), true);
            if (!is_array($data) || !is_string($data['refresh_token'] ?? null)) {
                $variables['error'] = Craft::t('quick-forms', 'Constant Contact didn’t give a refresh token: {reason}', ['reason' => Outcome::detail($response) ?: (string)$response->getStatusCode()]);

                return $this->constantContactScreen($variables);
            }
            $variables['token'] = $data['refresh_token'];
            // The token is shown once, on a page nobody should keep.
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', 'no-store');
        }

        return $this->constantContactScreen($variables);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function constantContactScreen(array $variables): Response
    {
        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Connect Constant Contact'))
            ->selectedSubnavItem('integrations')
            ->addCrumb(Craft::t('quick-forms', 'Integrations'), 'quick-forms/integrations')
            ->contentTemplate('quick-forms/_integrations/constant-contact', $variables);
    }

    /**
     * The words for a call's state and an integration's health.
     *
     * @return array{callStates: array<string, string>, healths: array<string, string>}
     */
    private static function labels(): array
    {
        return [
            'callStates' => [
                Deliveries::QUEUED => Craft::t('quick-forms', 'Waiting'),
                Deliveries::SENDING => Craft::t('quick-forms', 'Sending'),
                Deliveries::RETRYING => Craft::t('quick-forms', 'Trying again'),
                Deliveries::DONE => Craft::t('quick-forms', 'Done'),
                Deliveries::FAILED => Craft::t('quick-forms', 'Failed'),
                Deliveries::STOPPED => Craft::t('quick-forms', 'Stopped'),
                Deliveries::SKIPPED => Craft::t('quick-forms', 'Not sent'),
            ],
            'healths' => [
                'off' => Craft::t('quick-forms', 'Off'),
                'stopped' => Craft::t('quick-forms', 'Stopped'),
                'failing' => Craft::t('quick-forms', 'Failing'),
                'working' => Craft::t('quick-forms', 'Working'),
                'new' => Craft::t('quick-forms', 'Not called yet'),
            ],
        ];
    }

    /**
     * A call the user may see: one for a submission they may see, or for none.
     *
     * @return array<string, mixed>
     */
    private function call(int $id): array
    {
        $call = Plugin::getInstance()->getDeliveries()->one($id)
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'That call doesn’t exist.'));
        if ($call['submissionId'] !== null) {
            $submission = Submission::find()->id($call['submissionId'])->status(null)->trashed(null)->one();
            if ($submission !== null && !Compat::canView($submission)) {
                throw new ForbiddenHttpException(Craft::t('app', 'User is not authorized to perform this action.'));
            }
        }

        return $call;
    }
}
