<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\payments\GatewayException;
use wedevstudios\quickforms\payments\WebhookRequest;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * Payments: a visitor's way to the provider's page and back, the providers' notifications, and staff asking a
 * provider about a payment.
 *
 * Visitors carry a signed link that works for a week ({@see \wedevstudios\quickforms\services\Payments::token()}).
 * Coming back proves nothing: the provider is asked. Notifications aren't posts from the site's pages, so Craft's
 * token check is off for them; each provider's signature is checked instead.
 */
class PaymentsController extends BaseController
{
    public static function access(): array
    {
        return [
            'pay' => Access::visitors('A visitor who sent a form that takes a payment follows a signed link to the provider’s page.', false),
            'return' => Access::visitors('The provider sends the visitor back here with the same signed link; the payment is asked for, not taken from the link.', false),
            'webhook' => Access::visitors('Payment providers send notifications here. Each is checked against the provider’s signature, and only says which payment to ask the provider about.'),
            'check' => Access::change(Permissions::VIEW_SUBMISSIONS),
        ];
    }

    public function beforeAction($action): bool
    {
        // Visitors' links and providers' notifications carry no token; staff's button is a post with one. Set here, so
        // Craft 6's own check, which asks this method, sees it too.
        $this->enableCsrfValidation = $action->id === 'check';
        if (!parent::beforeAction($action)) {
            return false;
        }
        if ($action->id !== 'check') {
            // Each visitor's links differ: never keep them in a cache.
            Compat::setHeader('Cache-Control', 'no-store');
            Compat::setHeader('X-Robots-Tag', 'noindex');
        }

        return true;
    }

    /**
     * Sends a visitor to the provider's page: the one that's open, else a new one. When that can't be done, back to
     * the form, which says why and offers to try again.
     */
    public function actionPay(): YiiResponse
    {
        $payments = Plugin::getInstance()->getPayments();
        $payment = $payments->fromToken($this->request->getQueryParam('t'))
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This payment link has expired.'));
        try {
            return $this->redirect($payments->start($payment));
        } catch (GatewayException $e) {
            Craft::warning("Payment {$payment['id']} couldn’t start: " . $e->getMessage(), __METHOD__);

            return $this->redirect($payments->backUrl($payments->one((int)$payment['id']) ?? $payment));
        }
    }

    /**
     * Where the provider sends a visitor back, paid or not: the provider is asked, then the visitor goes to the form's
     * redirect, or back to the form, which shows how the payment went.
     */
    public function actionReturn(): YiiResponse
    {
        $payments = Plugin::getInstance()->getPayments();
        $payment = $payments->fromToken($this->request->getQueryParam('t'))
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'This payment link has expired.'));
        try {
            $payment = $payments->sync($payment);
        } catch (GatewayException $e) {
            // The notification or the scheduler will tell; the form says it's waiting.
            Craft::warning("Payment {$payment['id']} couldn’t be checked on return: " . $e->getMessage(), __METHOD__);
        }

        return $this->redirect($payments->afterReturn($payment));
    }

    /**
     * A provider's notification, as `?gateway=stripe`.
     */
    public function actionWebhook(): YiiResponse
    {
        $handle = (string)$this->request->getQueryParam('gateway', '');
        $headers = [];
        foreach ($this->request->getHeaders()->toArray() as $name => $values) {
            $headers[strtolower((string)$name)] = is_array($values) ? (string)reset($values) : (string)$values;
        }
        $status = Plugin::getInstance()->getPayments()->handleWebhook($handle, new WebhookRequest(
            $this->request->getRawBody(),
            $headers,
            $this->request->getAbsoluteUrl(),
        ));

        return $this->asRaw($status === 200 ? 'OK' : '')->setStatusCode($status);
    }

    /**
     * Staff ask the provider about a submission's payment now, instead of waiting for its notification.
     */
    public function actionCheck(): ?YiiResponse
    {
        $payments = Plugin::getInstance()->getPayments();
        $payment = $payments->one((int)$this->request->getRequiredBodyParam('paymentId'))
            ?? throw new NotFoundHttpException(Craft::t('quick-forms', 'That payment doesn’t exist.'));
        $submission = $payment['submissionId'] !== null ? \wedevstudios\quickforms\elements\Submission::find()->id((int)$payment['submissionId'])->status(null)->one() : null;
        if ($submission === null || !Compat::canView($submission)) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'That payment doesn’t exist.'));
        }
        try {
            $payment = $payments->sync($payment);
        } catch (GatewayException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(Craft::t('quick-forms', '{provider} says: {state}.', [
            'provider' => $payments->label((string)$payment['gateway']),
            'state' => $payments->describe($payment)['label'],
        ]));
    }
}
