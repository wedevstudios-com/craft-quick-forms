<?php

/**
 * Captures the tables the importers read, from a Craft 5 site with Formie, Freeform, Wheel Form and Contact Form
 * data, as the JSON files the importer tests read through {@see \wedevstudios\quickforms\tests\Support\FixtureSource}.
 *
 *     php tests/fixtures/importers/capture.php /path/to/site
 *
 * The site must have Quick Forms installed. Only the rows the importers read are kept: Craft's element rows of the
 * forms and submissions, and the files their submissions hold.
 */

use craft\elements\Asset;
use wedevstudios\quickforms\importers\DatabaseSource;

$site = rtrim($argv[1] ?? '', '/');
if ($site === '' || !is_file("$site/bootstrap.php")) {
    fwrite(STDERR, "Give the path of the site to capture from.\n");
    exit(1);
}
require "$site/bootstrap.php";
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$source = new DatabaseSource();
$tables = [
    'formie' => ['formie_forms', 'formie_fields', 'formie_form_fields', 'formie_fieldlayout_pages', 'formie_fieldlayout_rows', 'formie_submissions', 'formie_submission_statuses', 'formie_notifications'],
    'freeform' => ['freeform_forms', 'freeform_forms_fields', 'freeform_forms_pages', 'freeform_forms_rows', 'freeform_submissions', 'freeform_statuses', 'freeform_notification_templates', 'freeform_forms_notifications'],
    'wheelform' => ['wheelform_forms', 'wheelform_form_fields', 'wheelform_messages', 'wheelform_message_values'],
    'contactform' => ['contactform_submissions'],
];
// Freeform keeps each form's answers in a table of its own.
foreach ($source->tables('freeform_submissions_') as $table) {
    $tables['freeform'][] = $table;
}
$elementTables = ['formie_forms', 'formie_submissions', 'freeform_submissions'];

foreach ($tables as $name => $list) {
    $captured = ['tables' => [], 'files' => []];
    $elementIds = [];
    foreach ($list as $table) {
        $rows = $source->rows($table);
        $captured['tables'][$table] = $rows;
        if (in_array($table, $elementTables, true)) {
            array_push($elementIds, ...array_map(static fn(array $row): int => (int)$row['id'], $rows));
        }
    }
    if ($elementIds !== []) {
        $captured['tables']['elements'] = $source->rows('elements', ['id' => $elementIds]);
        $captured['tables']['elements_sites'] = $source->rows('elements_sites', ['elementId' => $elementIds]);
    }
    if ($name === 'contactform') {
        $captured['tables']['projectconfig'] = $source->rows('projectconfig', ['path' => 'plugins.contact-form.settings.toEmail'], null);
    }
    // Files the submissions hold, by asset ID.
    $json = json_encode($captured['tables']);
    preg_match_all('/\\\\?"assetId\\\\?":\s*(\d+)/', $json, $wheel);
    $assetIds = $wheel[1];
    foreach ($captured['tables']['formie_submissions'] ?? [] as $row) {
        foreach (json_decode((string)$row['content'], true) ?: [] as $value) {
            if (is_array($value) && array_is_list($value) && $value !== [] && array_filter($value, 'is_int') === $value) {
                array_push($assetIds, ...$value);
            }
        }
    }
    foreach (array_unique(array_map('intval', $assetIds)) as $assetId) {
        if (Asset::find()->id($assetId)->status(null)->exists() && ($file = $source->file($assetId)) !== null) {
            $captured['files'][$assetId] = ['name' => $file['name'], 'contents' => base64_encode($file['contents'])];
        }
    }
    $path = __DIR__ . "/$name.json";
    file_put_contents($path, json_encode($captured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    printf("%s: %d tables, %d files\n", basename($path), count($captured['tables']), count($captured['files']));
}
