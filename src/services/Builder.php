<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use wedevstudios\quickforms\fields\FieldType;
use wedevstudios\quickforms\fields\TextLike;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * What the form builder needs from the server: the form, the field types and their settings with their labels, the
 * limits a document has, and every text it shows, translated. The builder holds nothing of its own: it edits the
 * document and sends it back to be checked and saved like any other.
 */
class Builder extends Component
{
    /** Where a setting is in the builder's settings panel. */
    public const TAB_GENERAL = 'general';
    public const TAB_CHECKS = 'checks';
    public const TAB_LOOK = 'look';

    /**
     * Everything the builder starts with, as JSON for its page.
     *
     * @return array<string, mixed>
     */
    public function config(Form $form, string $postUrl): array
    {
        $request = Craft::$app->getRequest();

        return [
            'formId' => $form->id,
            'version' => $form->version,
            'document' => $form->document,
            'advanced' => Permissions::can(Permissions::EDIT_ADVANCED),
            'types' => $this->types(),
            'common' => $this->describe(FieldType::COMMON, ''),
            'groups' => [
                'basic' => Craft::t('quick-forms', 'Basic'),
                'choice' => Craft::t('quick-forms', 'Choice'),
                'advanced' => Craft::t('quick-forms', 'Advanced'),
                'layout' => Craft::t('quick-forms', 'Layout'),
            ],
            'limits' => [
                'pages' => Documents::MAX_PAGES,
                'rows' => Documents::MAX_ROWS,
                'perRow' => Documents::MAX_PER_ROW,
                'fields' => Documents::MAX_FIELDS,
            ],
            'advancedTypes' => Documents::ADVANCED_TYPES,
            'reserved' => array_values(array_unique(array_map(strtolower(...), [
                ...Documents::RESERVED_HANDLES,
                (string)Craft::$app->getConfig()->getGeneral()->csrfTokenName,
            ]))),
            'postUrl' => $postUrl,
            'csrf' => ['name' => $request->csrfParam, 'value' => $request->getCsrfToken()],
            'language' => Craft::$app->language,
            'messages' => $this->messages(),
            'maxBytes' => Documents::MAX_BYTES,
        ];
    }

    /**
     * The field types, in the order the builder lists them.
     *
     * `common` has the labels of settings every field has, where this type words them differently: an object, so
     * none is `{}` in JSON.
     *
     * @return array<string, array{name: string, group: string, hasValue: bool, settings: array<string, array<string, mixed>>, common: object}>
     */
    public function types(): array
    {
        $texts = $this->settingTexts();
        $types = [];
        foreach (Plugin::getInstance()->getFieldTypes()->all() as $type => $class) {
            $types[$type] = [
                'name' => $class::displayName(),
                'group' => $class::group(),
                'hasValue' => $class::hasValue(),
                'settings' => $this->describe($class::settings(), $type),
                'common' => (object)$this->describe(array_filter(FieldType::COMMON, static fn(string $name): bool => isset($texts["$type.$name"]), ARRAY_FILTER_USE_KEY), $type),
            ];
        }

        return $types;
    }

    /**
     * A page with a form document rendered as a visitor sees it, for the builder's preview. It's shown in a
     * sandboxed frame with no scripts, in the plain theme, with that theme's styles inside the page.
     *
     * @param array<string, mixed> $document Checked and normalised
     */
    public function preview(Form $form, array $document): string
    {
        $draft = new Form($form->id, $form->uid, $document['handle'], $document['name'], $form->groupName, 'enabled', $document, $form->version, $form->dateCreated, $form->dateUpdated, null);
        $html = Plugin::getInstance()->getRenderer()->html($draft, ['theme' => Themes::PLAIN, 'includeJs' => false, 'includeCss' => false]);
        $css = (string)file_get_contents(dirname(__DIR__) . '/web/assets/front/dist/quick-forms.css');
        $language = htmlspecialchars(Craft::$app->getSites()->getCurrentSite()->language, ENT_QUOTES);
        $title = htmlspecialchars(Craft::t('quick-forms', 'Preview'), ENT_QUOTES);

        return <<<HTML
            <!doctype html>
            <html lang="$language">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>$title</title>
            <style>body{margin:0;padding:24px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;line-height:1.5;color:#1f2933;background:#fff}</style>
            <style>$css</style>
            </head>
            <body>
            $html
            </body>
            </html>
            HTML;
    }

    /**
     * A group of settings as the builder shows them: their rules, with a label, instructions, the tab they're on and
     * labels for the values they can have.
     *
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, array<string, mixed>>
     */
    private function describe(array $schema, string $type): array
    {
        $texts = $this->settingTexts();
        $described = [];
        foreach ($schema as $name => $rules) {
            $text = $texts["$type.$name"] ?? $texts[$name] ?? [$name, '', self::TAB_GENERAL];
            $described[$name] = $rules + [
                'label' => $text[0],
                'instructions' => $text[1],
                'tab' => $text[2],
            ];
            if ($name === 'autocomplete') {
                $described[$name]['choices'] = $this->autocompleteChoices();
            } elseif ($name === 'layout') {
                $described[$name]['choices'] = [
                    'vertical' => Craft::t('quick-forms', 'One below the other'),
                    'horizontal' => Craft::t('quick-forms', 'Side by side'),
                ];
            } elseif ("$type.$name" === 'heading.level') {
                $described[$name]['choices'] = [
                    2 => Craft::t('quick-forms', 'Level 2 (largest)'),
                    3 => Craft::t('quick-forms', 'Level 3'),
                    4 => Craft::t('quick-forms', 'Level 4'),
                ];
            }
        }

        return $described;
    }

    /**
     * Each setting's label, instructions and tab, by name, or by type and name where a type differs.
     *
     * @return array<string, array{string, string, string}>
     */
    private function settingTexts(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);

        return [
            'label' => [$t('Label'), '', self::TAB_GENERAL],
            'heading.label' => [$t('Heading'), '', self::TAB_GENERAL],
            'paragraph.label' => [$t('Name'), $t('Only shown in the builder.'), self::TAB_GENERAL],
            'instructions' => [$t('Instructions'), $t('Shown under the label.'), self::TAB_GENERAL],
            'required' => [$t('Required'), '', self::TAB_GENERAL],
            'hideLabel' => [$t('Hide the label'), $t('Screen readers still read it.'), self::TAB_LOOK],
            'placeholder' => [$t('Placeholder'), $t('Shown in the empty input. It doesn’t replace the label.'), self::TAB_LOOK],
            'dropdown.placeholder' => [$t('Empty first choice'), $t('Such as “Choose one”. Leave it empty to start with the first choice.'), self::TAB_GENERAL],
            'default' => [$t('Default value'), '', self::TAB_GENERAL],
            'hidden.default' => [$t('Value'), $t('What the field sends. Visitors don’t see it.'), self::TAB_GENERAL],
            'date.default' => [$t('Default date'), '', self::TAB_GENERAL],
            'autocomplete' => [$t('Autocomplete'), $t('What the field asks for, so browsers can fill it in.'), self::TAB_GENERAL],
            'minLength' => [$t('Fewest characters'), '', self::TAB_CHECKS],
            'maxLength' => [$t('Most characters'), '', self::TAB_CHECKS],
            'rows' => [$t('Height in lines'), '', self::TAB_LOOK],
            'min' => [$t('Lowest'), '', self::TAB_CHECKS],
            'max' => [$t('Highest'), '', self::TAB_CHECKS],
            'date.min' => [$t('Earliest date'), '', self::TAB_CHECKS],
            'date.max' => [$t('Latest date'), '', self::TAB_CHECKS],
            'step' => [$t('Step'), $t('The difference between allowed numbers: 1 for whole numbers, 0.01 for amounts.'), self::TAB_CHECKS],
            'prefix' => [$t('Before the number'), $t('Such as £.'), self::TAB_LOOK],
            'suffix' => [$t('After the number'), $t('Such as kg.'), self::TAB_LOOK],
            'country' => [$t('Country code'), $t('Two capital letters, such as GB, for numbers written without their country code.'), self::TAB_CHECKS],
            'options' => [$t('Choices'), '', self::TAB_GENERAL],
            'layout' => [$t('Layout'), '', self::TAB_LOOK],
            'minChoices' => [$t('Fewest choices'), '', self::TAB_CHECKS],
            'maxChoices' => [$t('Most choices'), '', self::TAB_CHECKS],
            'consent.text' => [$t('What people agree to'), '', self::TAB_GENERAL],
            'paragraph.text' => [$t('Text'), $t('Blank lines start new paragraphs.'), self::TAB_GENERAL],
            'level' => [$t('Size'), $t('Level 2 is the largest heading inside the form.'), self::TAB_LOOK],
        ];
    }

    /**
     * Labels of the `autocomplete` values, with the value itself after each.
     *
     * @return array<string, string>
     */
    private function autocompleteChoices(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);
        $labels = [
            '' => $t('None'),
            'off' => $t('Off: browsers don’t fill it in'),
            'name' => $t('Full name'),
            'honorific-prefix' => $t('Title, such as Ms'),
            'given-name' => $t('First name'),
            'additional-name' => $t('Middle name'),
            'family-name' => $t('Last name'),
            'honorific-suffix' => $t('Suffix, such as Jr'),
            'nickname' => $t('Nickname'),
            'organization' => $t('Organisation'),
            'organization-title' => $t('Job title'),
            'street-address' => $t('Street address'),
            'address-line1' => $t('Address line 1'),
            'address-line2' => $t('Address line 2'),
            'address-line3' => $t('Address line 3'),
            'address-level1' => $t('County, state or province'),
            'address-level2' => $t('Town or city'),
            'postal-code' => $t('Postcode'),
            'country' => $t('Country code'),
            'country-name' => $t('Country'),
            'email' => $t('Email address'),
            'tel' => $t('Phone number'),
            'url' => $t('Website'),
            'bday' => $t('Date of birth'),
            'language' => $t('Language'),
            'username' => $t('Username'),
            'transaction-amount' => $t('Amount'),
        ];
        $choices = [];
        foreach (TextLike::AUTOCOMPLETE as $value) {
            $choices[$value] = $value === '' ? $labels[''] : "{$labels[$value]} ($value)";
        }

        return $choices;
    }

    /**
     * Every text the builder shows, by its English text.
     *
     * @return array<string, string>
     */
    private function messages(): array
    {
        $messages = [];
        $t = static function(string $message) use (&$messages): void {
            $messages[$message] = Craft::t('quick-forms', $message);
        };
        // BUILDER MESSAGES START
        $t('+ {count} more');
        $t('A form can have {max} fields at most.');
        $t('A form can have {max} pages at most.');
        $t('A page can have {max} rows at most.');
        $t('Accessibility check');
        $t('Actions');
        $t('Actions for “{label}”');
        $t('Add a choice');
        $t('Add a field');
        $t('Add a page');
        $t('Added page {num}.');
        $t('Added “{label}”.');
        $t('Advanced');
        $t('All changes saved');
        $t('At first');
        $t('Builder');
        $t('By');
        $t('Checks');
        $t('Choice {num} is chosen at first');
        $t('Choose a field to change its settings, or a page to rename it.');
        $t('Choose a type to add it after the selected field, or drag it onto the form.');
        $t('Chosen at first');
        $t('Close');
        $t('Close the check');
        $t('Copied “{label}”.');
        $t('Current');
        $t('Delete');
        $t('Delete field');
        $t('Delete page');
        $t('Deleted “{label}”. Undo brings it back.');
        $t('Desktop');
        $t('Drag to move');
        $t('Duplicate');
        $t('Each save keeps a version. Restoring one saves a copy of it as the newest, so nothing is lost.');
        $t('Find a field type');
        $t('Fix the settings the save would refuse, then preview again.');
        $t('Fixed.');
        $t('Form');
        $t('Form saved.');
        $t('General');
        $t('Go to the field');
        $t('Handle');
        $t('History');
        $t('How templates, placeholders and exports name the field.');
        $t('It can’t go further that way.');
        $t('Label');
        $t('Label hidden');
        $t('Label of choice {num}');
        $t('Load theirs');
        $t('Loading the preview…');
        $t('Loading the versions…');
        $t('Look');
        $t('Move back');
        $t('Move cancelled.');
        $t('Move choice {num} down');
        $t('Move choice {num} up');
        $t('Move down');
        $t('Move left');
        $t('Move on');
        $t('Move right');
        $t('Move to page {num}: {name}');
        $t('Move up');
        $t('Move with the keyboard');
        $t('Moving “{label}”. Arrow keys move it, Page Up and Page Down move it to another page, Enter puts it down, Escape puts it back.');
        $t('Moving “{label}”: arrow keys move it, Enter puts it down, Escape puts it back.');
        $t('No field type matches.');
        $t('Note');
        $t('Nothing found. The check looks for missing labels, placeholders used as labels, missing autocomplete, colour used alone, headings that skip a level and captchas with puzzles.');
        $t('One thing to look at. It doesn’t stop you saving.');
        $t('Only people who may change advanced form settings can change hidden fields.');
        $t('Option {num}');
        $t('Page deleted. Its fields moved to the page before it.');
        $t('Page moved to place {num}.');
        $t('Page name');
        $t('Page {num}');
        $t('Page {page}, row {row} of {rows}');
        $t('Pages');
        $t('Phone');
        $t('Preview');
        $t('Preview of the form');
        $t('Put down. {where}');
        $t('Redo');
        $t('Redone.');
        $t('Remove choice {num}');
        $t('Required');
        $t('Restore');
        $t('Restoring a version loses your unsaved changes. Restore version {num}?');
        $t('Restoring…');
        $t('Row {num}');
        $t('Save');
        $t('Save mine anyway');
        $t('Saved');
        $t('Saving…');
        $t('Set autocomplete to “{value}”');
        $t('Settings');
        $t('Show the label');
        $t('Shown in the plain theme. Your site’s own styles may change how it looks. Nothing is sent from the preview.');
        $t('Shown in the progress bar of forms with more than one page.');
        $t('Tablet');
        $t('Templates use it, so only people who may change advanced form settings can change it.');
        $t('That row is full.');
        $t('The form couldn’t be saved.');
        $t('The form couldn’t be saved. Check your connection, then try again.');
        $t('The heading “{name}” skips a level. Use level {level} here.');
        $t('The preview couldn’t be made.');
        $t('The version couldn’t be restored.');
        $t('The versions couldn’t be loaded.');
        $t('This page has no fields yet. Choose a field type, or drag one here.');
        $t('Two fields on one page are called “{name}”. Screen reader users can’t tell them apart.');
        $t('Undo');
        $t('Undone.');
        $t('Unsaved changes');
        $t('Use level {level}');
        $t('Value');
        $t('Value of choice {num}');
        $t('Version');
        $t('Versions');
        $t('Width');
        $t('Your unsaved changes will be lost.');
        $t('beside {fields}, place {index} of {count}');
        $t('hCaptcha can ask people to solve picture puzzles, which some can’t. Turnstile, Friendly Captcha and reCAPTCHA v3 don’t.');
        $t('on its own');
        $t('version {num}');
        $t('{count} things to look at. They don’t stop you saving.');
        $t('{label} (copy)');
        $t('{width} px');
        $t('“{name}” doesn’t say what it asks for, so browsers can’t fill it in.');
        $t('“{name}” has no label.');
        $t('“{name}” shows only a placeholder, which disappears as people type. Show its label.');
        $t('“{name}” uses colour alone to say something. Say it in words too.');
        // BUILDER MESSAGES END

        return $messages;
    }
}
