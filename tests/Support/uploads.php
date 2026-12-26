<?php

/**
 * A claim form with upload and signature fields, and helpers for upload tests.
 */

use craft\db\Query;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/**
 * Lets forms keep files, in the test project's private volume. Returns the volume's UID.
 */
function useUploadsVolume(): string
{
    $uid = (string)Craft::$app->getVolumes()->getVolumeByHandle('qfUploads')?->uid;
    Plugin::getInstance()->getSettings()->uploadVolume = $uid;

    return $uid;
}

/**
 * A claim form: a name, an upload field and a signature.
 *
 * @param array<string, mixed> $file The upload field's settings
 * @param array<string, mixed> $settings The form's settings
 * @return array<string, mixed>
 */
function claimDocument(array $file = [], array $settings = [], bool $signatureRequired = false): array
{
    $document = Forms::contact('claim', ['name' => 'Expense claim', 'settings' => ['acceptWithoutScript' => true, ...$settings]]);
    $document['pages'][0]['rows'] = [
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('text', 'fullName', 'Your name', [], true)]],
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('file', 'receipts', 'Receipts', ['extensions' => 'pdf, jpg, jpeg, png, gif', 'maxSize' => 2, 'maxFiles' => 3, ...$file], true)]],
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('signature', 'signature', 'Signature', ['allowDrawing' => true, 'statement' => 'These are true.'], $signatureRequired)]],
    ];

    return $document;
}

/** @param array<string, mixed> $file */
function claimForm(array $file = [], array $settings = [], bool $signatureRequired = false): Form
{
    return Plugin::getInstance()->getForms()->save(claimDocument($file, $settings, $signatureRequired), 'console');
}

/**
 * A field of a form, as its document holds it.
 *
 * @return array<string, mixed>
 */
function claimField(Form $form, string $handle): array
{
    foreach (Plugin::getInstance()->getDocuments()->fieldsOf($form->document) as $field) {
        if ($field['handle'] === $handle) {
            return $field;
        }
    }
    throw new RuntimeException("No field $handle.");
}

/** @param array<string, mixed> $input */
function sendClaim(Form $form, array $input): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $input + ['qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
}

/** The pending or attached upload rows of a form. */
function uploadRows(Form $form): array
{
    return (new Query())->from(Table::UPLOADS)->where(['formId' => $form->id])->orderBy(['id' => SORT_ASC])->all();
}
