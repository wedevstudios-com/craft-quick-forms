<?php

use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\IncomingFile;
use wedevstudios\quickforms\models\Settings;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Uploads;
use wedevstudios\quickforms\tests\Support\FakeClamd;
use wedevstudios\quickforms\tests\Support\UploadFiles;
use wedevstudios\quickforms\tests\Support\Visitor;

/**
 * The errors a file gets in the claim form's upload field.
 *
 * @param array<string, mixed> $settings The field's settings
 * @return list<string>
 */
function fileErrors(IncomingFile $file, array $settings = []): array
{
    $field = ['uid' => StringHelper::UUID(), 'type' => 'file', 'handle' => 'receipts', 'label' => 'Receipts', 'settings' => ['extensions' => 'pdf, jpg, jpeg, png, gif', 'maxSize' => 2, ...$settings]];

    return Plugin::getInstance()->getUploads()->inspect($field, $file)['errors'];
}

beforeEach(function() {
    useUploadsVolume();
});

it('keeps files as private assets with names of their own, and attaches them to the submission', function() {
    $form = claimForm();
    $result = sendClaim($form, [
        'fullName' => 'Ada Lovelace',
        'receipts' => [
            UploadFiles::incoming('Receipt May.pdf', UploadFiles::pdf(), 'application/pdf'),
            UploadFiles::incoming('../../photo.png', UploadFiles::png(), 'image/png'),
        ],
        'signature' => ['typed' => 'Ada Lovelace'],
    ]);

    expect($result->errors)->toBe([])
        ->and($result->success)->toBeTrue();
    $answers = Submission::find()->id($result->submission->id)->one()->getAnswers();
    $files = $answers[claimField($form, 'receipts')['uid']];
    expect(array_column($files, 'name'))->toBe(['Receipt May.pdf', 'photo.png'])
        ->and(array_column($files, 'mimeType'))->toBe(['application/pdf', 'image/png'])
        ->and($answers[claimField($form, 'signature')['uid']])->toBe(['typed' => 'Ada Lovelace']);

    $rows = uploadRows($form);
    expect(array_column($rows, 'state'))->toBe([Uploads::ATTACHED, Uploads::ATTACHED])
        ->and(array_map('intval', array_column($rows, 'submissionId')))->toBe([$result->submission->id, $result->submission->id])
        ->and(array_column($rows, 'dateExpires'))->toBe([null, null])
        ->and(array_column($rows, 'uid'))->toBe(array_column($files, 'uid'));
    foreach ($rows as $row) {
        $asset = Asset::find()->id($row['assetId'])->one();
        expect($asset->getVolume()->handle)->toBe('qfUploads')
            ->and($asset->getFolder()->path)->toBe('quick-forms/claim/')
            ->and($asset->getFilename())->toMatch('/^[0-9a-f]{32}\.(pdf|png)$/')
            ->and($asset->getUrl())->toBeNull();
    }
});

it('refuses files that aren’t what they say they are (OWASP file upload checks)', function(Closure $file, array $settings, string $error) {
    expect(fileErrors($file(), $settings))->toBe([$error]);
})->with([
    'an extension the field doesn’t take' => [fn() => UploadFiles::incoming('notes.txt', 'Hello', 'text/plain'), [], '“notes.txt” isn’t a kind of file this field takes. It takes .pdf, .jpg, .jpeg, .png, .gif.'],
    'no extension' => [fn() => UploadFiles::incoming('receipt', UploadFiles::pdf(), 'application/pdf'), [], '“receipt” isn’t a kind of file this field takes. It takes .pdf, .jpg, .jpeg, .png, .gif.'],
    'a script, even when the field lists it' => [fn() => UploadFiles::incoming('shell.php', '<?php echo 1;', 'application/x-php'), ['extensions' => 'pdf, php'], '“shell.php” isn’t a kind of file this field takes. It takes .pdf.'],
    'a double extension' => [fn() => UploadFiles::incoming('invoice.php.pdf', UploadFiles::pdf(), 'application/pdf'), [], '“invoice.php.pdf” has a second kind of file in its name. Rename it, then try again.'],
    'PHP named as a PDF' => [fn() => UploadFiles::incoming('invoice.pdf', "<?php system(\$_GET['c']);", 'application/pdf'), [], '“invoice.pdf” isn’t the kind of file its name says it is.'],
    'HTML named as a photo' => [fn() => UploadFiles::incoming('photo.jpg', '<html><script>alert(1)</script></html>', 'image/jpeg'), [], '“photo.jpg” isn’t the kind of file its name says it is.'],
    'a polyglot: PHP behind a GIF header' => [fn() => UploadFiles::incoming('photo.gif', "GIF89a\x01\x00\x01\x00<?php system(\$_GET['c']); ?>", 'image/gif'), [], '“photo.gif” couldn’t be read as an image.'],
    'a type the browser declared that isn’t the content’s' => [fn() => UploadFiles::incoming('receipt.pdf', UploadFiles::pdf(), 'text/html'), [], '“receipt.pdf” isn’t the kind of file its name says it is.'],
    'markup near the start of a PDF' => [fn() => UploadFiles::incoming('receipt.pdf', "%PDF-1.4\n<script>alert(1)</script>\n" . substr(UploadFiles::pdf(), 9), 'application/pdf'), [], '“receipt.pdf” holds code a browser could run, so it can’t be uploaded.'],
    'an empty file' => [fn() => UploadFiles::incoming('empty.pdf', '', 'application/pdf'), [], '“empty.pdf” is empty.'],
    'a file bigger than the field takes' => [fn() => UploadFiles::incoming('big.pdf', UploadFiles::pdf() . str_repeat("%padding\n", 13000), 'application/pdf'), ['maxSize' => 0.1], '“big.pdf” is 115 KB. Files can be at most 102 KB.'],
    'a file bigger than PHP takes' => [fn() => UploadFiles::incoming('big.pdf', '', 'application/pdf', UPLOAD_ERR_INI_SIZE), [], '“big.pdf” is too big. Files can be at most 2 MB.'],
    'a file that didn’t arrive whole' => [fn() => UploadFiles::incoming('cut.pdf', '%PDF-1.4', 'application/pdf', UPLOAD_ERR_PARTIAL), [], '“cut.pdf” didn’t arrive whole. Try sending it again.'],
    'an SVG image without the setting' => [fn() => UploadFiles::incoming('logo.svg', UploadFiles::svgWithScript(), 'image/svg+xml'), ['extensions' => 'png, svg'], '“logo.svg” isn’t a kind of file this field takes. It takes .png.'],
]);

it('shows a visitor a file’s name without folders, control characters or text that turns around', function() {
    $file = UploadFiles::incoming("..\\..\\evil\u{202E}gpj.pdf", UploadFiles::pdf(), 'application/pdf');
    $checked = Plugin::getInstance()->getUploads()->inspect(['uid' => StringHelper::UUID(), 'type' => 'file', 'settings' => ['extensions' => 'pdf']], $file);

    expect($checked['errors'])->toBe([])
        ->and($checked['name'])->toBe('evilgpj.pdf');
});

it('draws images again, so nothing but pixels is kept', function() {
    $file = UploadFiles::incoming('photo.png', UploadFiles::png() . "<?php system(\$_GET['c']); ?>", 'image/png');
    $checked = Plugin::getInstance()->getUploads()->inspect(['uid' => StringHelper::UUID(), 'type' => 'file', 'settings' => ['extensions' => 'png']], $file);

    expect($checked['errors'])->toBe([])
        ->and(file_get_contents($checked['path']))->not->toContain('<?php')
        ->and(getimagesize($checked['path'])[0])->toBe(40);
});

it('removes where a photo was taken and its other metadata, and turns it upright', function() {
    $original = UploadFiles::incoming('holiday.jpg', UploadFiles::jpegWithGps(), 'image/jpeg');
    expect(exif_read_data($original->path)['GPSLatitude'] ?? null)->toBe(['51/1', '30/1', '0/1']);

    $checked = Plugin::getInstance()->getUploads()->inspect(['uid' => StringHelper::UUID(), 'type' => 'file', 'settings' => ['extensions' => 'jpg']], $original);
    $exif = @exif_read_data($checked['path']) ?: [];

    expect($checked['errors'])->toBe([])
        ->and($exif)->not->toHaveKey('GPSLatitude')
        ->and($exif)->not->toHaveKey('Orientation')
        ->and(file_get_contents($checked['path']))->not->toContain('Exif')
        // It was 60 wide and lying on its side.
        ->and(array_slice(getimagesize($checked['path']), 0, 2))->toBe([20, 60]);
});

it('takes SVG images only when the settings allow them, without their scripts', function() {
    Plugin::getInstance()->getSettings()->allowSvgUploads = true;
    $file = UploadFiles::incoming('logo.svg', UploadFiles::svgWithScript(), 'image/svg+xml');
    $checked = Plugin::getInstance()->getUploads()->inspect(['uid' => StringHelper::UUID(), 'type' => 'file', 'settings' => ['extensions' => 'png, svg']], $file);
    $kept = (string)file_get_contents($checked['path']);

    expect($checked['errors'])->toBe([])
        ->and($checked['mimeType'])->toBe('image/svg+xml')
        ->and($kept)->toContain('<rect')
        ->and($kept)->not->toContain('<script')
        ->and($kept)->not->toContain('onload')
        ->and(Plugin::getInstance()->getUploads()->problemWith('svg'))->toBeNull();

    Plugin::getInstance()->getSettings()->allowSvgUploads = false;
    expect(Plugin::getInstance()->getUploads()->problemWith('svg'))->toBe('SVG images can hold scripts, so they need “Allow SVG images” in the Quick Forms settings.')
        ->and(Plugin::getInstance()->getUploads()->problemWith('php'))->toBe('Visitors can’t upload “php” files.')
        ->and(Plugin::getInstance()->getUploads()->problemWith('exe'))->toBe('Visitors can’t upload “exe” files.');
});

it('refuses files the virus scanner finds a virus in', function() {
    $clamd = new FakeClamd();
    Plugin::getInstance()->getSettings()->virusScanner = $clamd->start();
    try {
        expect(fileErrors(UploadFiles::incoming('infected.pdf', UploadFiles::pdf() . UploadFiles::eicar(), 'application/pdf')))
            ->toBe(['“infected.pdf” looks like it holds a virus, so it wasn’t kept.'])
            ->and(fileErrors(UploadFiles::incoming('clean.pdf', UploadFiles::pdf(), 'application/pdf')))->toBe([]);
    } finally {
        $clamd->stop();
    }
});

it('refuses files or keeps them unchecked, as the settings say, when the virus scanner can’t be reached', function() {
    $settings = Plugin::getInstance()->getSettings();
    // Nothing listens on port 1.
    $settings->virusScanner = 'tcp://127.0.0.1:1';
    expect(fileErrors(UploadFiles::incoming('receipt.pdf', UploadFiles::pdf(), 'application/pdf')))->toBe(['Files can’t be checked for viruses right now. Try again later.']);

    $settings->whenScannerFails = 'accept';
    expect(fileErrors(UploadFiles::incoming('receipt.pdf', UploadFiles::pdf(), 'application/pdf')))->toBe([]);
});

it('checks the number of files, and that a field’s file came with a token for it', function() {
    $form = claimForm(['maxFiles' => 1]);
    $field = claimField($form, 'receipts');
    $uploads = Plugin::getInstance()->getUploads();
    $two = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [
        UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf'),
        UploadFiles::incoming('b.pdf', UploadFiles::pdf(), 'application/pdf'),
    ]]);
    expect($two->errors[$field['uid']])->toBe(['“Receipts” takes one file at most.']);

    $stored = $uploads->store($form, $field, $uploads->inspect($field, UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf')));
    $otherField = claimField($form, 'signature');
    [$uid, $mac] = explode('.', $stored['token']);
    $forged = [
        'for another field' => $uploads->token($uid, $otherField['uid']),
        'changed' => $uid . '.' . strrev($mac),
        'made up' => StringHelper::UUID() . '.' . $mac,
    ];
    foreach ($forged as $token) {
        expect($uploads->verify($token, $field['uid']))->toBeNull();
        $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [$token]]);
        expect($result->errors[$field['uid']])->toBe(['A file sent earlier has expired. Choose it again.']);
    }
    // Text that isn't a token at all is no answer.
    expect(sendClaim($form, ['fullName' => 'Ada', 'receipts' => ['../../etc/passwd']])->errors[$field['uid']])->toBe(['Choose a file for “Receipts”.']);

    expect($uploads->verify($stored['token'], $field['uid']))->toBe($stored['uid'])
        ->and(sendClaim($form, ['fullName' => 'Ada', 'receipts' => [$stored['token']]])->success)->toBeTrue()
        // A file goes with one submission only.
        ->and(sendClaim($form, ['fullName' => 'Ada', 'receipts' => [$stored['token']]])->errors[$field['uid']])->toBe(['A file sent earlier has expired. Choose it again.']);
});

it('needs a file for a required upload field, and a signature for a required signature field', function() {
    $form = claimForm(signatureRequired: true);
    $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [], 'signature' => ['typed' => ' ', 'drawing' => '']]);

    expect($result->errors)->toBe([
        claimField($form, 'receipts')['uid'] => ['Choose a file for “Receipts”.'],
        claimField($form, 'signature')['uid'] => ['Sign “Signature”: draw your signature or type your full name.'],
    ]);
});

it('keeps a drawn signature as a PNG image, and a typed one as text', function() {
    $form = claimForm();
    $drawing = 'data:image/png;base64,' . base64_encode(UploadFiles::png(600, 200));
    $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf')], 'signature' => ['typed' => 'Ada Lovelace', 'drawing' => $drawing]]);

    expect($result->errors)->toBe([]);
    $answer = Submission::find()->id($result->submission->id)->one()->getAnswers()[claimField($form, 'signature')['uid']];
    $row = (new Query())->from(Table::UPLOADS)->where(['uid' => $answer['drawing']])->one();
    expect($answer['typed'])->toBe('Ada Lovelace')
        ->and($row['kind'])->toBe(Uploads::KIND_SIGNATURE)
        ->and($row['name'])->toBe('signature.png')
        ->and($row['mimeType'])->toBe('image/png')
        ->and($row['state'])->toBe(Uploads::ATTACHED);
});

it('refuses a drawn signature that isn’t a PNG image', function() {
    $form = claimForm();
    $svg = 'data:image/png;base64,' . base64_encode(UploadFiles::svgWithScript());
    $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf')], 'signature' => ['drawing' => $svg]]);

    expect($result->errors)->toBe([claimField($form, 'signature')['uid'] => ['“signature.png” isn’t the kind of file its name says it is.']]);

    // Any other kind of data URL isn't a drawing at all.
    $result = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf')], 'signature' => ['drawing' => 'data:text/html;base64,' . base64_encode('<script>alert(1)</script>')]]);
    expect($result->success)->toBeTrue()
        ->and(Submission::find()->id($result->submission->id)->one()->getAnswers()[claimField($form, 'signature')['uid']] ?? null)->toBeNull();
});

it('keeps files that passed their checks when a post without the script has other errors', function() {
    $form = claimForm();
    $field = claimField($form, 'receipts');
    $result = sendClaim($form, ['fullName' => '', 'receipts' => [
        UploadFiles::incoming('good.pdf', UploadFiles::pdf(), 'application/pdf'),
        UploadFiles::incoming('bad.pdf', '<html></html>', 'application/pdf'),
    ]]);

    expect($result->success)->toBeFalse()
        ->and($result->errors[$field['uid']])->toBe(['“bad.pdf” isn’t the kind of file its name says it is.'])
        ->and($result->values[$field['uid']])->toHaveCount(1);
    $shown = Plugin::getInstance()->getUploads()->shown($field, $result->values[$field['uid']]);
    expect(array_column($shown, 'name'))->toBe(['good.pdf'])
        ->and(array_column(uploadRows($form), 'state'))->toBe([Uploads::PENDING]);
});

it('keeps no more files after a failed post than the field takes, nor beyond the hourly limit', function() {
    $form = claimForm(['maxFiles' => 2]);
    $field = claimField($form, 'receipts');
    $uploads = Plugin::getInstance()->getUploads();
    $files = static fn(int $count): array => array_map(static fn(int $i) => UploadFiles::incoming("r$i.pdf", UploadFiles::pdf(), 'application/pdf'), range(1, $count));
    $errors = ['some-field' => ['Fill this in.']];

    $kept = $uploads->keepChecked($form, $form->document, [$field['uid'] => $files(5)], $errors, '203.0.113.20');
    expect($kept[$field['uid']])->toHaveCount(2)
        ->and(uploadRows($form))->toHaveCount(2);

    // Once a connection has sent its hour's files, a failed post keeps none of its own.
    $key = 'upload|' . $form->uid . '|' . Plugin::getInstance()->getTokens()->fingerprint('203.0.113.21');
    for ($i = 1; $i < Uploads::UPLOADS_PER_HOUR; $i++) {
        wedevstudios\quickforms\helpers\Compat::countHit($key, 3600);
    }
    $kept = $uploads->keepChecked($form, $form->document, [$field['uid'] => $files(2)], $errors, '203.0.113.21');
    expect($kept[$field['uid']])->toHaveCount(1)
        ->and(uploadRows($form))->toHaveCount(3);
});

it('keeps the files of answers saved for later while the link lasts, and only names in partial entries', function() {
    $form = claimForm();
    $field = claimField($form, 'receipts');
    $signature = claimField($form, 'signature');
    $uploads = Plugin::getInstance()->getUploads();
    $stored = $uploads->store($form, $field, $uploads->inspect($field, UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf')));
    $values = [$field['uid'] => [$stored['token'], 'forged.token'], $signature['uid'] => ['typed' => 'Ada', 'drawing' => new IncomingFile('signature.png', '/nowhere', 'image/png', 1)]];

    expect($uploads->forDraft($form, $form->document, $values, false))->toBe([$field['uid'] => [$stored['token']], $signature['uid'] => ['typed' => 'Ada']])
        ->and($uploads->forDraft($form, $form->document, $values, true))->toBe([$field['uid'] => [['name' => 'a.pdf', 'size' => $stored['size']]], $signature['uid'] => ['typed' => 'Ada']]);

    $until = new DateTime('+30 days');
    $uploads->keepUntil($form->document, $values, $until);
    $expires = new DateTime((new Query())->select(['dateExpires'])->from(Table::UPLOADS)->where(['uid' => $stored['uid']])->scalar(), new DateTimeZone('UTC'));
    expect(abs($expires->getTimestamp() - $until->getTimestamp()))->toBeLessThan(2)
        ->and($uploads->resumeFiles($form, $field, [$stored['token']]))->toBe([['token' => $stored['token'], 'name' => 'a.pdf', 'size' => Uploads::size($stored['size'])]]);
});

it('deletes uploads nobody sent in time, and those of submissions that are gone, with their files', function() {
    $form = claimForm();
    $field = claimField($form, 'receipts');
    $uploads = Plugin::getInstance()->getUploads();
    $file = fn() => $uploads->inspect($field, UploadFiles::incoming('a.pdf', UploadFiles::pdf(), 'application/pdf'));
    $expired = $uploads->store($form, $field, $file(), expires: new DateTime('-1 minute'));
    $waiting = $uploads->store($form, $field, $file());
    $sent = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('b.pdf', UploadFiles::pdf(), 'application/pdf')]]);
    $trashed = sendClaim($form, ['fullName' => 'Ada', 'receipts' => [UploadFiles::incoming('c.pdf', UploadFiles::pdf(), 'application/pdf')]]);
    $assetOf = fn(string $uid) => (int)(new Query())->select(['assetId'])->from(Table::UPLOADS)->where(['uid' => $uid])->scalar();
    $expiredAsset = Asset::find()->id($assetOf($expired['uid']))->one();
    $expiredPath = $expiredAsset->getVolume()->getFs()->getRootPath() . '/' . $expiredAsset->getPath();
    expect(is_file($expiredPath))->toBeTrue();

    expect($uploads->deleteAbandoned())->toBe(1)
        ->and(array_column(uploadRows($form), 'uid'))->not->toContain($expired['uid'])
        ->and(Asset::find()->id($expiredAsset->id)->status(null)->trashed(null)->one())->toBeNull()
        ->and(is_file($expiredPath))->toBeFalse()
        ->and(count(uploadRows($form)))->toBe(3);

    // Deleting a submission for good deletes its files.
    Craft::$app->getElements()->deleteElementById($sent->submission->id, hardDelete: true);
    expect(count(uploadRows($form)))->toBe(2);

    // A submission in the trash keeps them, until Craft's garbage collection deletes it from the database.
    Craft::$app->getElements()->deleteElementById($trashed->submission->id);
    expect($uploads->deleteAbandoned())->toBe(0);
    craft\helpers\Db::delete(craft\db\Table::ELEMENTS, ['id' => $trashed->submission->id]);
    expect($uploads->deleteAbandoned())->toBe(1)
        ->and(array_column(uploadRows($form), 'uid'))->toBe([$waiting['uid']]);
});

it('needs a volume for uploads, and a form that keeps its submissions, for files', function() {
    Plugin::getInstance()->getSettings()->uploadVolume = '';
    $errors = Plugin::getInstance()->getDocuments()->check(claimDocument());
    expect($errors)->toBe([
        'pages.0.rows.1.fields.0.type' => 'Choose a volume for uploads in the Quick Forms settings before adding a file upload field.',
        'pages.0.rows.2.fields.0.type' => 'Choose a volume for uploads in the Quick Forms settings, or let people only type their name.',
    ]);

    $typedOnly = claimDocument();
    array_splice($typedOnly['pages'][0]['rows'], 1, 1);
    $typedOnly['pages'][0]['rows'][1]['fields'][0]['settings']['allowDrawing'] = false;
    expect(Plugin::getInstance()->getDocuments()->check($typedOnly))->toBe([]);

    useUploadsVolume();
    expect(Plugin::getInstance()->getDocuments()->check(claimDocument(settings: ['storeData' => false])))->toBe([
        'pages.0.rows.1.fields.0.type' => 'Files are kept with submissions, so this form must keep its submissions.',
        'pages.0.rows.2.fields.0.type' => 'Files are kept with submissions, so this form must keep its submissions.',
    ]);
});

it('only takes a volume without public URLs for uploads, and a scanner address it understands', function(string $attribute, string $value, ?string $error) {
    $settings = new Settings([$attribute => $value === 'qfImages' || $value === 'qfUploads' ? (string)Craft::$app->getVolumes()->getVolumeByHandle($value)->uid : $value]);
    $settings->validate([$attribute]);

    expect($settings->getFirstError($attribute))->toBe($error);
})->with([
    'a private volume' => ['uploadVolume', 'qfUploads', null],
    'a volume with URLs' => ['uploadVolume', 'qfImages', 'Files in that volume have public URLs. Choose a volume without them, so only people who may see submissions can download what visitors upload.'],
    'a volume that’s gone' => ['uploadVolume', '6f1c3c43-5c71-4f3c-9d0c-0d3f8f1b4e10', 'That volume doesn’t exist.'],
    'a TCP address' => ['virusScanner', 'tcp://127.0.0.1:3310', null],
    'a socket' => ['virusScanner', 'unix:///var/run/clamav/clamd.ctl', null],
    'an environment variable' => ['virusScanner', '$CLAMD_ADDRESS', null],
    'a web address' => ['virusScanner', 'http://127.0.0.1:3310', 'Give clamd’s address as tcp://127.0.0.1:3310 or unix:///var/run/clamav/clamd.ctl, or an environment variable that holds it.'],
]);

it('writes a PDF of a submission with its files and signature', function() {
    $form = claimForm();
    $drawing = 'data:image/png;base64,' . base64_encode(UploadFiles::png(600, 200));
    $result = sendClaim($form, ['fullName' => 'Ada Lovelace', 'receipts' => [UploadFiles::incoming('Receipt May.pdf', UploadFiles::pdf(), 'application/pdf')], 'signature' => ['drawing' => $drawing]]);
    $pdf = Plugin::getInstance()->getPdfs()->render(Submission::find()->id($result->submission->id)->one());

    expect($pdf)->toStartWith('%PDF-')
        ->and(strlen($pdf))->toBeGreaterThan(2000);
});

it('takes at most 60 files an hour from one connection for a form', function() {
    $form = claimForm();
    $field = claimField($form, 'receipts');
    $key = 'upload|' . $form->uid . '|' . Plugin::getInstance()->getTokens()->fingerprint('203.0.113.9');
    for ($i = 0; $i < Uploads::UPLOADS_PER_HOUR; $i++) {
        wedevstudios\quickforms\helpers\Compat::countHit($key, 3600);
    }

    [$status, $answer] = Plugin::getInstance()->getUploads()->receive($form, $field, Visitor::qf($form), '203.0.113.9');
    expect($status)->toBe(429)
        ->and($answer['message'])->toBe('Too many files have been sent from your connection in the last hour. Try again later.');

    // Another connection isn't held back, though it sent no file.
    [$status, $answer] = Plugin::getInstance()->getUploads()->receive($form, $field, Visitor::qf($form), '203.0.113.10');
    expect($status)->toBe(400)
        ->and($answer['message'])->toBe('Choose a file to send.');
});

it('finds the EICAR test file with a real ClamAV daemon', function() {
    Plugin::getInstance()->getSettings()->virusScanner = (string)getenv('QF_TEST_CLAMD');

    expect(Plugin::getInstance()->getScanner()->ping())->toBeTrue()
        ->and(fileErrors(UploadFiles::incoming('eicar.txt', UploadFiles::eicar(), 'text/plain'), ['extensions' => 'txt']))
        ->toBe(['“eicar.txt” looks like it holds a virus, so it wasn’t kept.'])
        ->and(fileErrors(UploadFiles::incoming('notes.txt', 'Nothing to see here.', 'text/plain'), ['extensions' => 'txt']))->toBe([]);
})->skip(getenv('QF_TEST_CLAMD') === false || getenv('QF_TEST_CLAMD') === '', 'Set QF_TEST_CLAMD to a clamd address, such as tcp://127.0.0.1:3310, to test with ClamAV.');
