<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use craft\elements\Entry;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates an entry in a section of this site from the answers: its title, slug and custom fields by handle. New
 * entries are disabled unless the integration says otherwise. Only admins may add or change it.
 */
final class CreateEntry extends Provider
{
    public function handle(): string
    {
        return 'entry';
    }

    public function name(): string
    {
        return Craft::t('quick-forms', 'Create an entry');
    }

    public function group(): string
    {
        return self::ELEMENTS;
    }

    public function adminOnly(): bool
    {
        return true;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'this site');
    }

    public function settings(): array
    {
        return [
            ['key' => 'section', 'label' => Craft::t('quick-forms', 'Section'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[0-9a-f-]{36}$/', 'source' => 'sections'],
            ['key' => 'entryType', 'label' => Craft::t('quick-forms', 'Entry type'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[0-9a-f-]{36}$/', 'source' => 'entryTypes'],
            ['key' => 'enabled', 'label' => Craft::t('quick-forms', 'Enable the new entries'), 'kind' => self::BOOL, 'default' => false],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'title', 'label' => Craft::t('quick-forms', 'Title'), 'required' => true],
            ['key' => 'slug', 'label' => Craft::t('quick-forms', 'Slug')],
        ];
    }

    public function checkSettings(array $settings): array
    {
        $entries = Craft::$app->getEntries();
        $section = $entries->getSectionByUid((string)$settings['section']);
        if ($section === null) {
            return ['section' => Craft::t('quick-forms', 'This section doesn’t exist.')];
        }
        $type = $entries->getEntryTypeByUid((string)$settings['entryType']);
        if ($type === null || !in_array($type->id, array_map(static fn($candidate): ?int => $candidate->id, $section->getEntryTypes()), true)) {
            return ['entryType' => Craft::t('quick-forms', 'Choose one of the section’s entry types.')];
        }

        return [];
    }

    public function send(Call $call): Outcome
    {
        if (isset($call->progress['entryId'])) {
            return Outcome::ok(Craft::t('quick-forms', 'Already created'));
        }
        $entries = Craft::$app->getEntries();
        $section = $entries->getSectionByUid($call->setting('section'));
        $type = $entries->getEntryTypeByUid($call->setting('entryType'));
        if ($section === null || $type === null) {
            return Outcome::fail(Craft::t('quick-forms', 'The section or entry type no longer exists.'));
        }
        $siteIds = array_keys($section->getSiteSettings());
        $siteId = (int)($call->payload['site']['id'] ?? 0);
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $type->id;
        $entry->siteId = in_array($siteId, $siteIds, true) ? $siteId : (int)($siteIds[0] ?? Craft::$app->getSites()->getPrimarySite()->id);
        $entry->enabled = $call->setting('enabled') !== '';
        $entry->title = mb_substr($call->field('title'), 0, 255);
        if ($call->field('slug') !== '') {
            $entry->slug = $call->field('slug');
        }
        $layout = $type->getFieldLayout();
        foreach ($call->otherFields(['title', 'slug']) as $handle => $value) {
            if ($layout->getFieldByHandle((string)$handle) === null) {
                return Outcome::fail(Craft::t('quick-forms', 'The entry type has no field “{handle}”.', ['handle' => $handle]));
            }
            $entry->setFieldValue((string)$handle, $value);
        }
        if (!Craft::$app->getElements()->saveElement($entry)) {
            $errors = $entry->getFirstErrors();

            return Outcome::fail(Craft::t('quick-forms', 'The entry wasn’t saved: {errors}', ['errors' => implode(' ', $errors)]));
        }
        $call->progress['entryId'] = (int)$entry->id;

        return Outcome::ok(Craft::t('quick-forms', 'Entry “{title}” created', ['title' => $entry->title]));
    }
}
