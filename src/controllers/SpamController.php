<?php

namespace wedevstudios\quickforms\controllers;

use Craft;
use craft\web\Response;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Spam;
use wedevstudios\quickforms\web\Access;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;

/**
 * The spam folder: what the spam checks caught, to let through or delete.
 */
final class SpamController extends BaseController
{
    private const PER_PAGE = 50;

    public static function access(): array
    {
        return [
            'index' => Access::view(Permissions::MANAGE_SPAM),
            'not-spam' => Access::change(Permissions::MANAGE_SPAM),
            'delete' => Access::change(Permissions::MANAGE_SPAM),
        ];
    }

    /**
     * The spam folder: caught posts, newest first, of one form or all, with why each was caught.
     */
    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $forms = $plugin->getForms()->all();
        $formId = (int)$this->request->getQueryParam('form') ?: null;
        $form = $formId !== null ? $plugin->getForms()->getById($formId) : null;
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $total = $plugin->getSpam()->total($form?->id);
        $posts = [];
        foreach ($plugin->getSpam()->find($form?->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE) as $row) {
            $posts[] = [
                'id' => $row['id'],
                'date' => \craft\helpers\DateTimeHelper::toDateTime($row['dateCreated']) ?: null,
                'form' => $plugin->getForms()->getById($row['formId']),
                'reasons' => array_map(static fn(array $reason): string => Spam::reasonLabel((string)($reason['reason'] ?? ''), isset($reason['detail']) ? (string)$reason['detail'] : null), $row['reasons']),
                'preview' => self::preview($row),
            ];
        }

        return $this->asCpScreen()
            ->title(Craft::t('quick-forms', 'Spam folder'))
            ->selectedSubnavItem('spam')
            ->contentTemplate('quick-forms/_spam/index', [
                'posts' => $posts,
                'forms' => $forms,
                'form' => $form,
                'page' => $page,
                'pages' => max(1, (int)ceil($total / self::PER_PAGE)),
                'total' => $total,
                'days' => $plugin->getSettings()->spamRetentionDays,
            ]);
    }

    /**
     * "Not spam": makes a submission from a caught post.
     */
    public function actionNotSpam(): YiiResponse
    {
        $id = (int)$this->request->getRequiredBodyParam('id');
        if (Plugin::getInstance()->getSpam()->one($id) === null) {
            throw new NotFoundHttpException(Craft::t('quick-forms', 'This post isn’t in the spam folder.'));
        }
        $submission = Plugin::getInstance()->getSpam()->promote($id);

        $message = $submission->paymentState !== null
            ? Craft::t('quick-forms', 'Moved to submissions. It owed a payment that wasn’t made, so its emails and integrations weren’t sent.')
            : Craft::t('quick-forms', 'Moved to submissions.');

        return $this->asSuccess($message, ['submissionId' => $submission->id]);
    }

    /**
     * Deletes caught posts.
     */
    public function actionDelete(): YiiResponse
    {
        $ids = array_filter(array_map('intval', (array)$this->request->getRequiredBodyParam('ids')));
        $count = Plugin::getInstance()->getSpam()->delete($ids);

        return $this->asSuccess(Craft::t('quick-forms', '{count, plural, =1{Deleted one post.} other{Deleted # posts.}}', ['count' => $count]), ['count' => $count]);
    }

    /**
     * The first few answers of a caught post, as label and text, so people can tell spam from a real message.
     *
     * @param array<string, mixed> $row
     * @return list<array{label: string, text: string}>
     */
    private static function preview(array $row): array
    {
        $plugin = Plugin::getInstance();
        $form = $plugin->getForms()->getById((int)$row['formId']);
        if ($form === null) {
            return [];
        }
        $preview = [];
        foreach ($plugin->getDocuments()->fieldsOf($form->document) as $field) {
            $value = $row['answers'][$field['uid']] ?? null;
            $text = is_array($value) ? implode(', ', array_filter(array_map(static fn($item): string => is_scalar($item) ? (string)$item : '', $value))) : (is_scalar($value) ? (string)$value : '');
            if (trim($text) === '') {
                continue;
            }
            $preview[] = ['label' => (string)($field['label'] ?? $field['handle']), 'text' => mb_strimwidth(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 0, 140, '…')];
            if (count($preview) === 3) {
                break;
            }
        }

        return $preview;
    }
}
