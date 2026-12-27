<?php

use wedevstudios\quickforms\console\controllers\FormsController;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\FormFiles;
use wedevstudios\quickforms\tests\Support\Forms;

function formFiles(): FormFiles
{
    return Plugin::getInstance()->getFormFiles();
}

/**
 * The console command, with what it prints kept.
 */
function formsConsole(): FormsController
{
    return new class('forms', Plugin::getInstance()) extends FormsController {
        public string $output = '';

        public function stdout($string): int|bool
        {
            $this->output .= $string;

            return true;
        }

        public function stderr($string): int|bool
        {
            return $this->stdout($string);
        }
    };
}

it('imports an exported form as the same document, here and on a new install', function() {
    $form = Forms::save();
    $field = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($form->document))[0];
    $site = Craft::$app->getSites()->getPrimarySite();
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ["{$field['uid']}.label" => 'Vorname']);
    Plugin::getInstance()->getTranslations()->set($form->id, $site->id, null, ["{$form->uid}.settings.submitLabel" => 'Senden']);
    $file = formFiles()->export($form);

    // The same install: nothing to do.
    expect(formFiles()->import($file)['result'])->toBe(FormFiles::UNCHANGED);

    // A new install: the form is created as it was.
    Plugin::getInstance()->getForms()->delete($form);
    Plugin::getInstance()->getForms()->purgeTrashed();
    $outcome = formFiles()->import($file);

    expect($outcome['result'])->toBe(FormFiles::CREATED)
        ->and($outcome['form']->document)->toBe($form->document)
        ->and($outcome['form']->uid)->toBe($form->uid)
        ->and(formFiles()->export($outcome['form']))->toBe($file);
});

it('updates the form with the file’s UID', function() {
    $form = Forms::save();
    $file = json_decode(formFiles()->export($form), true);
    $file['form']['name'] = 'Contact the team';
    $file['status'] = 'disabled';
    $file['group'] = 'Support';

    $dry = formFiles()->import(json_encode($file), true);
    expect($dry['result'])->toBe(FormFiles::UPDATED)
        ->and(Plugin::getInstance()->getForms()->getById($form->id)->name)->toBe('Contact us');

    $outcome = formFiles()->import(json_encode($file));
    expect($outcome['result'])->toBe(FormFiles::UPDATED)
        ->and($outcome['form']->id)->toBe($form->id)
        ->and($outcome['form']->name)->toBe('Contact the team')
        ->and($outcome['form']->status)->toBe('disabled')
        ->and($outcome['form']->groupName)->toBe('Support')
        ->and($outcome['form']->version)->toBe(2);
});

it('brings a form back from the trash when its file is imported', function() {
    $form = Forms::save();
    $file = formFiles()->export($form);
    Plugin::getInstance()->getForms()->delete($form);

    expect(fn() => formFiles()->import($file, mayRestore: false))->toThrow(InvalidFormException::class, 'Only people who may delete forms can bring it back.')
        ->and(Plugin::getInstance()->getForms()->getByUid($form->uid, true)->isTrashed())->toBeTrue()
        ->and(formFiles()->import($file)['form']->isTrashed())->toBeFalse();
});

it('makes the translations what the file says', function() {
    $form = Forms::save();
    $file = formFiles()->export($form);
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'fr', ["{$form->uid}.settings.submitLabel" => 'Envoyer']);

    expect(formFiles()->import($file)['result'])->toBe(FormFiles::UPDATED)
        ->and(Plugin::getInstance()->getTranslations()->all($form->id))->toBe([]);
});

it('refuses files that aren’t right, and saves nothing from them', function(string $json, string $error) {
    Forms::save('other');
    $count = count(Plugin::getInstance()->getForms()->all());

    expect(fn() => formFiles()->import($json))->toThrow(InvalidFormException::class, $error)
        ->and(Plugin::getInstance()->getForms()->all())->toHaveCount($count);
})->with([
    'not JSON' => ['{nope', 'isn’t a Quick Forms file'],
    'something else' => ['{"name":"x"}', 'isn’t a Quick Forms file'],
    'a newer format' => ['{"quickForms":2,"form":{}}', 'can’t read'],
    'no UID' => [fn() => json_encode(['quickForms' => 1, 'form' => array_diff_key(Forms::contact('noUid'), ['uid' => 1])]), 'needs its UID'],
    'a reserved handle' => [fn() => json_encode(['quickForms' => 1, 'form' => Forms::withField(0, ['handle' => 'redirect'])]), 'reserved'],
    'a taken handle' => [fn() => json_encode(['quickForms' => 1, 'form' => Forms::contact('other')]), 'Another form has the handle'],
    'an unknown site' => [fn() => json_encode(['quickForms' => 1, 'form' => Forms::contact('x'), 'translations' => [['site' => 'nowhere', 'language' => null, 'key' => 'k', 'text' => 't']]]), 'no site'],
    'an unknown text' => [fn() => json_encode(['quickForms' => 1, 'form' => Forms::contact('x'), 'translations' => [['site' => null, 'language' => 'de', 'key' => 'k', 'text' => 't']]]), 'has no text'],
]);

it('exports and imports from the console', function() {
    $folder = sys_get_temp_dir() . '/qf-forms-' . bin2hex(random_bytes(4));
    try {
        $form = Forms::save();
        Forms::save('newsletter');

        $console = formsConsole();
        expect($console->actionExport('contact'))->toBe(0)
            ->and($console->output)->toBe(formFiles()->export($form))
            ->and(formsConsole()->actionExport('nothing'))->not->toBe(0)
            ->and(formsConsole()->actionExport())->not->toBe(0);

        $console = formsConsole();
        $console->folder = $folder;
        expect($console->actionExport())->toBe(0)
            ->and(glob("$folder/*.json"))->toHaveCount(2);

        $console = formsConsole();
        expect($console->actionImportFolder($folder))->toBe(0)
            ->and($console->output)->toContain('0 created, 0 updated, 2 unchanged, 0 failed');

        $file = json_decode(file_get_contents("$folder/contact.json"), true);
        $file['form']['name'] = 'Changed in the repository';
        file_put_contents("$folder/contact.json", json_encode($file));
        file_put_contents("$folder/broken.json", '{"quickForms":1}');

        $console = formsConsole();
        $console->dryRun = true;
        expect($console->actionImportFolder($folder))->not->toBe(0)
            ->and($console->output)->toContain('contact.json: would be updated')->toContain('broken.json wasn’t imported')->toContain('nothing was saved')
            ->and(Plugin::getInstance()->getForms()->getByHandle('contact')->name)->toBe('Contact us');

        unlink("$folder/broken.json");
        $console = formsConsole();
        expect($console->actionImport("$folder/contact.json"))->toBe(0)
            ->and($console->output)->toContain('contact.json: updated')
            ->and(Plugin::getInstance()->getForms()->getByHandle('contact')->name)->toBe('Changed in the repository')
            ->and(formsConsole()->actionImport("$folder/missing.json"))->not->toBe(0);
    } finally {
        array_map('unlink', glob("$folder/*") ?: []);
        @rmdir($folder);
    }
});
