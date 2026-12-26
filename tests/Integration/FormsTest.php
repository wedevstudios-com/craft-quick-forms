<?php

use craft\helpers\Db;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\tests\Support\Forms;

function forms(): FormsService
{
    return Plugin::getInstance()->getForms();
}

it('creates a form with its first version', function() {
    $form = Forms::save();

    expect($form->handle)->toBe('contact')
        ->and($form->version)->toBe(1)
        ->and($form->status)->toBe('enabled')
        ->and($form->fieldCount())->toBe(8)
        ->and(forms()->getByHandle('contact')?->id)->toBe($form->id)
        ->and(forms()->getByUid(strtoupper($form->uid))?->id)->toBe($form->id)
        ->and(forms()->versions($form))->toHaveCount(1)
        ->and(Forms::storedDocument($form->id))->toEqual($form->document);
});

it('keeps a version for each change, and none for a save without one', function() {
    $form = Forms::save();
    $document = $form->document;
    $document['name'] = 'Get in touch';
    $changed = forms()->save($document, FormsService::SOURCE_CP, 'Renamed');
    $again = forms()->save($document, FormsService::SOURCE_CP);

    expect($changed->version)->toBe(2)
        ->and($changed->name)->toBe('Get in touch')
        ->and($again->version)->toBe(2)
        ->and(array_column(forms()->versions($form), 'note'))->toBe(['Renamed', null]);
});

it('refuses a second form with a handle', function() {
    Forms::save();

    expect(fn() => Forms::save())->toThrow(InvalidFormException::class, 'Another form has the handle');
});

it('turns a form off and on without a new version', function() {
    $form = forms()->setStatus(Forms::save(), 'disabled');

    expect($form->isEnabled())->toBeFalse()
        ->and($form->version)->toBe(1)
        ->and(fn() => forms()->setStatus($form, 'archived'))->toThrow(InvalidFormException::class);
});

it('copies a form with new UIDs, its own handle, and its translations', function() {
    $form = Forms::save();
    $field = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($form->document))[0];
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ["{$field['uid']}.label" => 'Vorname']);

    $copy = forms()->duplicate($form);
    $second = forms()->duplicate($form);
    $copyField = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($copy->document))[0];

    expect($copy->handle)->toBe('contactCopy')
        ->and($second->handle)->toBe('contactCopy2')
        ->and($copy->name)->toBe('Contact us (copy)')
        ->and($copy->uid)->not->toBe($form->uid)
        ->and($copy->isEnabled())->toBeFalse()
        ->and($copyField['uid'])->not->toBe($field['uid'])
        ->and(Plugin::getInstance()->getTranslations()->all($copy->id))->toBe([
            ['siteId' => null, 'language' => 'de', 'key' => "{$copyField['uid']}.label", 'text' => 'Vorname'],
        ]);
});

it('moves forms to the trash and back', function() {
    $form = Forms::save();
    forms()->delete($form);

    expect(forms()->getById($form->id))->toBeNull()
        ->and(forms()->getByHandle('contact'))->toBeNull()
        ->and(forms()->all())->toBe([])
        ->and(forms()->all(true))->toHaveCount(1)
        ->and(fn() => forms()->save($form->document, FormsService::SOURCE_CP))->toThrow(InvalidFormException::class, 'trash');

    $other = Forms::save();
    expect(fn() => forms()->restore($form))->toThrow(InvalidFormException::class, 'Change its handle first');

    forms()->delete($other);
    expect(forms()->restore($form)->isTrashed())->toBeFalse();
});

it('removes forms that were in the trash long enough, with their versions and translations', function() {
    $form = Forms::save();
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ["{$form->uid}.settings.submitLabel" => 'Senden']);
    forms()->delete($form);
    Db::update(Table::FORMS, ['dateDeleted' => Db::prepareDateForDb(new DateTime('-1 year'))], ['id' => $form->id], [], false);

    Craft::$app->getGc()->trigger(craft\services\Gc::EVENT_RUN);

    expect(forms()->getById($form->id, true))->toBeNull()
        ->and((new craft\db\Query())->from(Table::FORM_VERSIONS)->where(['formId' => $form->id])->count())->toEqual(0)
        ->and(Plugin::getInstance()->getTranslations()->all($form->id))->toBe([]);
});

it('restores an earlier version as a new one', function() {
    $form = Forms::save();
    $document = $form->document;
    $document['pages'][0]['rows'] = array_slice($document['pages'][0]['rows'], 0, 2);
    $smaller = forms()->save($document, FormsService::SOURCE_CP);

    $restored = forms()->restoreVersion($smaller, 1);

    expect($smaller->fieldCount())->toBe(3)
        ->and($restored->version)->toBe(3)
        ->and($restored->fieldCount())->toBe(8)
        ->and($restored->document)->toBe($form->document)
        ->and(forms()->versions($restored)[0]['note'])->toBe('Restored version 1')
        ->and(fn() => forms()->restoreVersion($restored, 9))->toThrow(InvalidFormException::class);
});

it('drops translations of texts that a form no longer has', function() {
    $form = Forms::save();
    $fields = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($form->document));
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', [
        "{$fields[0]['uid']}.label" => 'Vorname',
        "{$fields[7]['uid']}.label" => 'Datenschutz',
    ]);
    $document = $form->document;
    array_pop($document['pages'][0]['rows']);
    forms()->save($document, FormsService::SOURCE_CP);

    expect(array_column(Plugin::getInstance()->getTranslations()->all($form->id), 'text'))->toBe(['Vorname']);
});

it('refuses translations of texts the form doesn’t have', function() {
    $form = Forms::save();

    expect(fn() => Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ['nothing.label' => 'x']))->toThrow(InvalidFormException::class)
        ->and(fn() => Plugin::getInstance()->getTranslations()->set($form->id, null, 'not a language', []))->toThrow(InvalidFormException::class);
});

it('shows a site its own text first, then its language’s', function() {
    $form = Forms::save();
    $field = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($form->document))[0];
    $site = Craft::$app->getSites()->getPrimarySite();
    $translations = Plugin::getInstance()->getTranslations();
    $base = strtolower(explode('-', $site->language)[0]);
    $translations->set($form->id, null, $base, ["{$field['uid']}.label" => 'Language', "{$form->uid}.settings.submitLabel" => 'Go']);
    $translations->set($form->id, $site->id, null, ["{$field['uid']}.label" => 'Site']);

    $document = $translations->apply($form->document, $translations->forSite($form->id, $site));
    $translated = array_values(Plugin::getInstance()->getDocuments()->fieldsOf($document))[0];

    expect($translated['label'])->toBe('Site')
        ->and($document['settings']['submitLabel'])->toBe('Go');
});
