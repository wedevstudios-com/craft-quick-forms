<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\exports\CsvWriter;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Exports;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Exports: what goes in each format, that nothing in a cell runs as a formula, that an export that stopped carries
 * on where it was, who may download one, and saved exports that run on a schedule.
 */

function exportsService(): Exports
{
    return Plugin::getInstance()->getExports();
}

function exportForm(): Form
{
    return Plugin::getInstance()->getForms()->save(Forms::contact('export' . StringHelper::randomString(6)), 'console');
}

function exportSend(Form $form, array $changes = []): int
{
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'lastName' => 'Lovelace',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => 'Hello there.',
        'people' => '3',
        'interests' => ['support', 'sales'],
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->success)->toBeTrue(json_encode($result->errors));

    return (int)$result->submission->id;
}

/** Runs an export's steps as the queue would, and returns its row. */
function runExport(int $id): array
{
    for ($i = 0; $i < 100 && exportsService()->step($id); $i++) {
        // Another batch.
    }

    return exportsService()->one($id);
}

/** @return list<list<string>> */
function csvRows(string $path): array
{
    $text = (string)file_get_contents($path);
    expect(str_starts_with($text, "\u{FEFF}"))->toBeTrue();
    $rows = [];
    foreach (preg_split('/\r\n/', trim(substr($text, 3))) as $line) {
        $rows[] = str_getcsv($line, ',', '"', '');
    }

    return $rows;
}

describe('formats', function() {
    it('writes CSV with a header row, and no cell a spreadsheet would run', function() {
        $form = exportForm();
        exportSend($form, ['firstName' => '=HYPERLINK("http://evil.example","x")', 'lastName' => '-1', 'message' => "@SUM(A1)\nsecond line"]);
        exportSend($form, ['firstName' => 'Grace', 'people' => '12']);
        $export = runExport(exportsService()->start($form, Exports::CSV, exportsService()->criteria([]), null));

        expect($export['state'])->toBe(Exports::DONE)
            ->and($export['done'])->toBe(2);
        $rows = csvRows(exportsService()->path($export));
        $header = $rows[0];
        $first = array_combine($header, $rows[1]);
        expect($header)->toContain('ID', 'Date sent', 'Status', 'First name', 'Interests')
            ->and($first['First name'])->toBe('\'=HYPERLINK("http://evil.example","x")')
            // A number stays a number.
            ->and($first['Last name'])->toBe('-1')
            ->and($first['Message'])->toBe("'@SUM(A1)\nsecond line")
            ->and($first['Interests'])->toBe('Sales, Support')
            ->and(array_combine($header, $rows[2])['How many people'])->toBe('12');
    });

    it('escapes each kind of formula start', function(string $text, string $written) {
        expect(CsvWriter::safe($text))->toBe($written);
    })->with([
        ['=1+1', "'=1+1"],
        ['+33 1 23', "'+33 1 23"],
        ['-12', '-12'],
        ['-x', "'-x"],
        ['@cmd', "'@cmd"],
        ["\tx", "'\tx"],
        ["\rx", "'\rx"],
        ['plain', 'plain'],
        ['', ''],
    ]);

    it('writes an Excel workbook with the text as it is', function() {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('No zip extension.');
        }
        $form = exportForm();
        exportSend($form, ['firstName' => '=1+1 & <b>', 'people' => '7']);
        $export = runExport(exportsService()->start($form, Exports::XLSX, exportsService()->criteria([]), null));
        $zip = new ZipArchive();
        expect($zip->open(exportsService()->path($export)))->toBeTrue();
        $sheet = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
        $workbook = $zip->getFromName('xl/workbook.xml');
        $zip->close();

        $xml = simplexml_load_string($sheet);
        expect($xml)->not->toBeFalse()
            ->and($workbook)->toContain('Submissions')
            ->and($sheet)->toContain('=1+1 &amp; &lt;b&gt;')
            ->and($sheet)->not->toContain('<f>')
            ->and($sheet)->toContain('<c><v>7</v></c>')
            ->and(count($xml->sheetData->row))->toBe(2);
    });

    it('writes JSON with an object for each submission, by field handle', function() {
        $form = exportForm();
        exportSend($form);
        exportSend($form, ['firstName' => 'Grace']);
        $export = runExport(exportsService()->start($form, Exports::JSON, exportsService()->criteria([]), null));
        $data = json_decode((string)file_get_contents(exportsService()->path($export)), true, 512, JSON_THROW_ON_ERROR);

        expect($data)->toHaveCount(2)
            ->and($data[0]['firstName'])->toBe('Ada')
            ->and($data[0]['interests'])->toBe(['sales', 'support'])
            ->and($data[0]['people'])->toBe(3)
            ->and($data[1]['firstName'])->toBe('Grace')
            ->and($data[0])->toHaveKeys(['id', 'dateCreated', 'status']);
    });
});

describe('which submissions', function() {
    it('exports only the chosen statuses, days and submissions', function() {
        $form = exportForm();
        $a = exportSend($form, ['firstName' => 'A']);
        $b = exportSend($form, ['firstName' => 'B']);
        $c = exportSend($form, ['firstName' => 'C']);
        $statuses = Plugin::getInstance()->getStatuses();
        $done = $statuses->getByHandle('done') ?? $statuses->get($statuses->save(['name' => 'Done', 'handle' => 'done']));
        $submission = wedevstudios\quickforms\elements\Submission::find()->id($b)->status(null)->one();
        Plugin::getInstance()->getInbox()->setStatus($submission, $done['uid'], null);
        $count = fn(array $criteria) => (int)exportsService()->query((int)$form->id, exportsService()->criteria($criteria))->count();
        $today = (new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');

        expect($count([]))->toBe(3)
            ->and($count(['statuses' => [$done['uid']]]))->toBe(1)
            ->and($count(['ids' => "$a,$c"]))->toBe(2)
            ->and($count(['from' => $today, 'to' => $today]))->toBe(3)
            ->and($count(['to' => '2000-01-01']))->toBe(0)
            ->and(exportsService()->criteria(['statuses' => ['nope'], 'from' => '2026-13-45', 'ids' => 'x,4']))->toBe(['statuses' => [], 'from' => '', 'to' => '', 'ids' => [4]]);
    });
});

describe('carrying on', function() {
    it('picks up an export that stopped part way, without what the stopped step wrote', function() {
        $form = exportForm();
        $first = exportSend($form, ['firstName' => 'One']);
        exportSend($form, ['firstName' => 'Two']);
        exportSend($form, ['firstName' => 'Three']);
        $id = exportsService()->start($form, Exports::CSV, exportsService()->criteria([]), null);
        $export = exportsService()->one($id);
        $writer = exportsService()->writer(Exports::CSV);
        $columns = exportsService()->columns($form);
        // As if a step wrote the header and the first submission, then a second step died half way through a row.
        $written = $writer->start($columns) . $writer->row($columns, exportsService()->cells($form, $columns, wedevstudios\quickforms\elements\Submission::find()->id($first)->status(null)->one()), true);
        file_put_contents(exportsService()->path($export) . '.part', $written . '9999,"half a ro');
        Db::update(Table::EXPORTS, ['state' => Exports::RUNNING, 'done' => 1, 'lastId' => $first, 'bytes' => strlen($written)], ['id' => $id]);

        $export = runExport($id);
        $header = csvRows(exportsService()->path($export))[0];
        $column = array_search('First name', $header, true);
        expect($export['done'])->toBe(3)
            ->and(array_column(array_slice(csvRows(exportsService()->path($export)), 1), $column))->toBe(['One', 'Two', 'Three'])
            ->and((string)file_get_contents(exportsService()->path($export)))->not->toContain('half a ro');
    });

    it('queues exports whose job was lost, and deletes old ones with their files', function() {
        $form = exportForm();
        exportSend($form);
        $lost = exportsService()->start($form, Exports::CSV, exportsService()->criteria([]), null);
        Db::update(Table::EXPORTS, ['state' => Exports::RUNNING], ['id' => $lost]);
        Craft::$app->getDb()->createCommand()->update(Table::EXPORTS, ['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $lost], [], false)->execute();
        $old = runExport(exportsService()->start($form, Exports::CSV, exportsService()->criteria([]), null));
        Craft::$app->getDb()->createCommand()->update(Table::EXPORTS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-2 days'))], ['id' => $old['id']], [], false)->execute();

        $result = exportsService()->sweep();
        expect($result['exportsRequeued'])->toBeGreaterThanOrEqual(1)
            ->and(exportsService()->one($lost)['state'])->toBe(Exports::QUEUED)
            ->and($result['exportsDeleted'])->toBeGreaterThanOrEqual(1)
            ->and(exportsService()->one($old['id']))->toBeNull()
            ->and(is_file(exportsService()->path($old)))->toBeFalse();
    });
});

describe('who may download', function() {
    it('lets only the person who started it, the people its profile emails, and admins download an export', function() {
        $form = exportForm();
        $owner = savedUserWith('qf-owner-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS);
        $colleague = savedUserWith('qf-colleague-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS);
        $recipient = savedUserWith('qf-recipient-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS);
        $viewer = savedUserWith('qf-viewer-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS);
        $admin = User::find()->admin()->status(null)->one();
        $export = exportsService()->one(exportsService()->start($form, Exports::CSV, exportsService()->criteria([]), (int)$owner->id));

        expect(exportsService()->canDownload($export, $owner))->toBeTrue()
            ->and(exportsService()->canDownload($export, $colleague))->toBeFalse()
            ->and(exportsService()->canDownload($export, $admin))->toBeTrue()
            ->and(exportsService()->canDownload($export, $viewer))->toBeFalse();

        $profileId = exportsService()->saveProfile(['name' => 'Weekly', 'formId' => $form->id, 'format' => Exports::CSV, 'schedule' => 'weekly', 'recipients' => [$recipient->id]], (int)$owner->id);
        $scheduled = exportsService()->one(exportsService()->runProfile($profileId, null));
        expect(exportsService()->canDownload($scheduled, $recipient))->toBeTrue()
            ->and(exportsService()->canDownload($scheduled, $colleague))->toBeFalse();
    });

    it('lets only the person who made a profile, and admins, change, run or delete it, so nobody adds themselves to its recipients', function() {
        $this->withoutTransaction();
        Forms::removeAll();
        $form = exportForm();
        $permissions = [Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS];
        try {
            asUser($permissions, function(string $ownerName, User $owner) use ($form, $permissions) {
                $profileId = exportsService()->saveProfile(['name' => 'Weekly', 'formId' => $form->id, 'format' => Exports::CSV, 'schedule' => 'weekly', 'recipients' => [$owner->id]], (int)$owner->id);
                asUser($permissions, function(string $name, User $colleague) use ($form, $profileId) {
                    $post = static fn(string $action, array $data): int => Web::cp($name, "actions/quick-forms/exports/$action", form: $data, headers: ['Accept' => 'application/json'])->getStatusCode();

                    expect(Web::cp($name, "quick-forms/exports/new?profileId=$profileId")->getStatusCode())->toBe(403)
                        ->and($post('start', ['profileId' => $profileId, 'formId' => $form->id, 'format' => Exports::CSV, 'name' => 'Weekly', 'schedule' => 'weekly', 'recipients' => [$colleague->id]]))->toBe(403)
                        ->and($post('run-profile', ['profileId' => $profileId]))->toBe(403)
                        ->and($post('delete-profile', ['profileId' => $profileId]))->toBe(403)
                        ->and(exportsService()->profile($profileId)['recipients'])->not->toContain((int)$colleague->id)
                        ->and((string)Web::cp($name, 'quick-forms/exports')->getBody())->not->toContain("profileId=$profileId");
                });
                expect(Web::cp($ownerName, "quick-forms/exports/new?profileId=$profileId")->getStatusCode())->toBe(200);
            });
        } finally {
            Db::delete(Table::EXPORT_PROFILES, ['formId' => $form->id]);
            Forms::removeAll();
        }
    });
});

describe('saved exports', function() {
    it('checks a profile’s settings', function() {
        $form = exportForm();
        $errors = function(array $profile) {
            try {
                exportsService()->saveProfile($profile, null);
            } catch (InvalidFormException $e) {
                return array_keys($e->errors);
            }

            return [];
        };

        expect($errors(['name' => '', 'formId' => 0, 'format' => 'pdf', 'schedule' => 'hourly']))->toBe(['name', 'formId', 'format', 'schedule', 'recipients'])
            ->and($errors(['name' => 'Daily', 'formId' => $form->id, 'format' => Exports::CSV, 'schedule' => 'daily', 'recipients' => []]))->toBe(['recipients'])
            ->and($errors(['name' => 'Once', 'formId' => $form->id, 'format' => Exports::JSON, 'schedule' => '']))->toBe([]);
    });

    it('runs profiles when they’re due, and emails a link to the file', function() {
        $form = exportForm();
        exportSend($form);
        $recipient = savedUserWith('qf-recipient-' . StringHelper::randomString(5), Permissions::VIEW_SUBMISSIONS, Permissions::EXPORT_SUBMISSIONS);
        $id = exportsService()->saveProfile(['name' => 'Daily claims', 'formId' => $form->id, 'format' => Exports::CSV, 'schedule' => 'daily', 'recipients' => [$recipient->id]], null);
        Db::update(Table::EXPORT_PROFILES, ['nextRunAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $id]);

        expect(exportsService()->runScheduled())->toBe(1)
            ->and(exportsService()->runScheduled())->toBe(0);
        $exportId = (int)(new Query())->select(['id'])->from(Table::EXPORTS)->where(['profileId' => $id])->scalar();
        runExport($exportId);
        $email = (new Query())->from(Table::EMAILS)->where(['kind' => 'export', 'formId' => $form->id])->one();
        expect($email)->not->toBeNull()
            ->and($email['recipients'])->toContain($recipient->email)
            ->and($email['textBody'])->toContain("quick-forms/exports/$exportId/download");

        $profile = exportsService()->profile($id);
        expect(new DateTime($profile['nextRunAt'], new DateTimeZone('UTC')))->toBeGreaterThan(new DateTime('+23 hours'));
    });

    it('exports only what’s new since the last run, when asked', function() {
        $form = exportForm();
        exportSend($form);
        $id = exportsService()->saveProfile(['name' => 'New ones', 'formId' => $form->id, 'format' => Exports::CSV, 'criteria' => ['sinceLastRun' => true]], null);
        $first = runExport(exportsService()->runProfile($id, null));
        Craft::$app->getDb()->createCommand()->update(Table::SUBMISSIONS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['formId' => $form->id], [], false)->execute();
        Craft::$app->getDb()->createCommand()->update(Table::EXPORT_PROFILES, ['lastRunAt' => Db::prepareDateForDb(new DateTime('-30 minutes'))], ['id' => $id], [], false)->execute();
        exportSend($form, ['firstName' => 'Later']);
        $second = runExport(exportsService()->runProfile($id, null));

        expect($first['done'])->toBe(1)
            ->and($second['done'])->toBe(1);
    });
});
