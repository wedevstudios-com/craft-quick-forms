<?php

use craft\db\Table as CraftTable;
use craft\helpers\Db;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Uploads;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\UploadFiles;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

const CLAIM_PAGE = 'https://test.example.test/qf/form?form=claim';

/**
 * Fields as the parts of a multipart post, with PHP's names for nested values.
 *
 * @param array<array-key, mixed> $fields
 * @return list<array{name: string, contents: string}>
 */
function multipartOf(array $fields, string $prefix = ''): array
{
    $parts = [];
    foreach ($fields as $name => $value) {
        $key = $prefix === '' ? (string)$name : "{$prefix}[$name]";
        if (is_array($value)) {
            $parts = [...$parts, ...multipartOf($value, $key)];
        } else {
            $parts[] = ['name' => $key, 'contents' => (string)$value];
        }
    }

    return $parts;
}

/**
 * Posts the claim form's page as a browser of the site does, with files.
 *
 * @param array<string, mixed> $fields
 * @param list<array{0: string, 1: string, 2: string, 3: string}> $files Each with the field's name, the file's name, contents and type
 * @param array<string, string> $headers
 */
function postClaim(array $fields, array $files = [], array $headers = []): ResponseInterface
{
    $parts = multipartOf([...(Compat::isCraft6() ? [] : ['action' => 'quick-forms/submit']), ...$fields]);
    foreach ($files as [$name, $filename, $contents, $type]) {
        $parts[] = ['name' => $name, 'contents' => $contents, 'filename' => $filename, 'headers' => ['Content-Type' => $type]];
    }

    return Web::get(CLAIM_PAGE, $headers + ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://test.example.test'], 'visitors', 'POST', ['multipart' => $parts]);
}

/**
 * Sends one file the way the script does as soon as it's chosen.
 *
 * @param array<string, string> $qf
 */
function uploadToClaim(Form $form, array $qf, string $name, string $contents, string $type): ResponseInterface
{
    return postClaim(['qf' => [...$qf, 'do' => 'upload', 'field' => 'receipts']], [['file', $name, $contents, $type]], ['Accept' => 'application/json']);
}

beforeEach(function() {
    $this->withoutTransaction();
    Forms::removeAll();
    Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['uploadVolume' => useUploadsVolume()]);
});

afterEach(function() {
    Db::update(Table::UPLOADS, ['dateExpires' => Db::prepareDateForDb(new DateTime('-1 day'))], ['state' => Uploads::PENDING]);
    Db::delete(CraftTable::ELEMENTS, ['type' => Submission::class]);
    while (Plugin::getInstance()->getUploads()->deleteAbandoned() > 0) {
        // In batches.
    }
    Forms::removeAll();
});

it('takes files from guests as the script sends them, and the form’s post attaches them', function() {
    $form = claimForm();
    $qf = Visitor::qf($form);
    $response = uploadToClaim($form, $qf, 'Receipt May.pdf', UploadFiles::pdf(), 'application/pdf');
    $answer = json_decode((string)$response->getBody(), true);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeader('Set-Cookie'))->toBe([])
        ->and($answer['success'])->toBeTrue()
        ->and($answer['name'])->toBe('Receipt May.pdf')
        ->and($answer['token'])->toMatch(Uploads::TOKEN_PATTERN);

    // One taken back is deleted.
    $other = json_decode((string)uploadToClaim($form, $qf, 'wrong.pdf', UploadFiles::pdf(), 'application/pdf')->getBody(), true);
    $discard = postClaim(['qf' => [...$qf, 'do' => 'discard', 'field' => 'receipts', 'token' => $other['token']]], [], ['Accept' => 'application/json']);
    expect($discard->getStatusCode())->toBe(200)
        ->and(array_column(uploadRows($form), 'name'))->toBe(['Receipt May.pdf']);

    $sent = postClaim(['qf' => $qf, 'fullName' => 'Ada', 'receipts' => [$answer['token']], 'signature' => ['typed' => 'Ada Lovelace']], [], ['Accept' => 'application/json']);
    expect($sent->getStatusCode())->toBe(200)
        ->and(json_decode((string)$sent->getBody(), true)['success'])->toBeTrue();
    $row = uploadRows($form)[0];
    expect($row['state'])->toBe(Uploads::ATTACHED)
        ->and((int)$row['submissionId'])->toBe((int)Submission::find()->formId($form->id)->one()->id);
});

it('refuses files the script sends without the form’s stamp, or that fail their checks', function() {
    $form = claimForm();
    $stale = uploadToClaim($form, ['form' => $form->uid, 'stamp' => 'nope'], 'a.pdf', UploadFiles::pdf(), 'application/pdf');
    $fake = uploadToClaim($form, Visitor::qf($form), 'a.pdf', '<?php echo 1;', 'application/pdf');

    expect($stale->getStatusCode())->toBe(400)
        ->and($fake->getStatusCode())->toBe(422)
        ->and(json_decode((string)$fake->getBody(), true)['message'])->toBe('“a.pdf” isn’t the kind of file its name says it is.')
        ->and(uploadRows($form))->toBe([]);
});

it('sends files with the form without the script, and keeps those that passed when the post has errors', function() {
    $form = claimForm();
    $response = postClaim(['qf' => ['form' => $form->uid], 'fullName' => '', 'signature' => ['typed' => 'Ada']], [['receipts[]', 'Receipt.pdf', UploadFiles::pdf(), 'application/pdf']]);
    $dom = new Dom((string)$response->getBody());
    $kept = $dom->one('//*[@data-qf-files]//input[@type="checkbox"]');

    expect($response->getStatusCode())->toBe(200)
        ->and($dom->one('//form')->getAttribute('enctype'))->toBe('multipart/form-data')
        ->and($kept->getAttribute('name'))->toBe('receipts[]')
        ->and($kept->hasAttribute('checked'))->toBeTrue()
        ->and(Dom::text($dom->one('//*[@data-qf-files]//label')))->toContain('Receipt.pdf')
        ->and(array_column(uploadRows($form), 'state'))->toBe([Uploads::PENDING]);

    $response = postClaim(['qf' => ['form' => $form->uid], 'fullName' => 'Ada', 'receipts' => [$kept->getAttribute('value')], 'signature' => ['typed' => 'Ada']]);
    expect((string)$response->getBody())->toContain('data-qf-success')
        ->and(array_column(uploadRows($form), 'state'))->toBe([Uploads::ATTACHED]);

    $response = postClaim(['qf' => ['form' => $form->uid], 'fullName' => 'Grace'], [['receipts[]', 'Second.png', UploadFiles::png(), 'image/png']]);
    expect((string)$response->getBody())->toContain('data-qf-success')
        ->and(array_column(uploadRows($form), 'name'))->toBe(['Receipt.pdf', 'Second.png']);
});

it('lets only people who may see submissions download their files and PDFs, so that browsers can’t run them', function() {
    $form = claimForm();
    $sent = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('Receipt May.pdf', UploadFiles::pdf('May'), 'application/pdf')], 'signature' => ['typed' => 'Ada']]);
    $upload = uploadRows($form)[0]['uid'];
    $field = claimField($form, 'receipts');
    $pending = Plugin::getInstance()->getUploads()->store($form, $field, Plugin::getInstance()->getUploads()->inspect($field, UploadFiles::incoming('b.pdf', UploadFiles::pdf(), 'application/pdf')));
    $submissionId = $sent->submission->id;

    asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($upload, $pending, $submissionId) {
        $download = Web::cp($name, "quick-forms/uploads/$upload");
        expect($download->getStatusCode())->toBe(200)
            ->and((string)$download->getBody())->toBe(UploadFiles::pdf('May'))
            ->and($download->getHeaderLine('Content-Type'))->toStartWith('application/pdf')
            ->and($download->getHeaderLine('Content-Disposition'))->toStartWith('attachment;')
            ->and($download->getHeaderLine('Content-Disposition'))->toContain('Receipt May.pdf')
            ->and($download->getHeaderLine('X-Content-Type-Options'))->toBe('nosniff')
            ->and($download->getHeaderLine('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
            ->and($download->getHeaderLine('Cache-Control'))->toContain('no-store');

        $pdf = Web::cp($name, "quick-forms/submissions/$submissionId/pdf");
        expect($pdf->getStatusCode())->toBe(200)
            ->and($pdf->getHeaderLine('Content-Type'))->toStartWith('application/pdf')
            ->and((string)$pdf->getBody())->toStartWith('%PDF-');

        expect(Web::cp($name, 'quick-forms/uploads/' . $pending['uid'])->getStatusCode())->toBe(404)
            ->and(Web::cp($name, 'quick-forms/uploads/6f1c3c43-5c71-4f3c-9d0c-0d3f8f1b4e10')->getStatusCode())->toBe(404);
    });

    asUser([Permissions::VIEW_FORMS], function(string $name) use ($upload, $submissionId) {
        expect(Web::cp($name, "quick-forms/uploads/$upload")->getStatusCode())->toBe(403)
            ->and(Web::cp($name, "quick-forms/submissions/$submissionId/pdf")->getStatusCode())->toBe(403);
    });

    $guest = Web::get("https://test.example.test/admin/quick-forms/uploads/$upload");
    expect($guest->getStatusCode())->toBe(302)
        ->and($guest->getHeaderLine('Location'))->toContain('login')
        ->and((string)$guest->getBody())->not->toContain('%PDF');
});
