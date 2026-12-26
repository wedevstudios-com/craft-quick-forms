<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Adds a record to an Airtable table, by field names, letting Airtable convert text to the fields' types.
 */
final class Airtable extends Provider
{
    public function handle(): string
    {
        return 'airtable';
    }

    public function name(): string
    {
        return 'Airtable';
    }

    public function group(): string
    {
        return self::PRODUCTIVITY;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function apiVersion(): string
    {
        return 'Web API v0';
    }

    public function docsUrl(): string
    {
        return 'https://airtable.com/developers/web/api/create-records';
    }

    public function host(array $settings): string
    {
        return 'api.airtable.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'token', 'label' => Craft::t('quick-forms', 'Personal access token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$AIRTABLE_TOKEN', 'help' => Craft::t('quick-forms', 'With the data.records:write scope, for this base.')],
            ['key' => 'base', 'label' => Craft::t('quick-forms', 'Base ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^app[A-Za-z0-9]{14}$/', 'example' => 'appAbCdEfGhIjKlMn'],
            ['key' => 'table', 'label' => Craft::t('quick-forms', 'Table'), 'kind' => self::TEXT, 'required' => true, 'example' => 'Enquiries', 'help' => Craft::t('quick-forms', 'Its name or ID.')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $response = $call->request('POST', 'https://api.airtable.com/v0/' . rawurlencode($call->setting('base')) . '/' . rawurlencode($call->setting('table')), [
            'headers' => ['Authorization' => 'Bearer ' . $call->setting('token')],
            'json' => ['records' => [['fields' => array_filter($call->fields, static fn(string $value): bool => $value !== '')]], 'typecast' => true],
        ]);
        $call->progress['id'] = self::data($response)['records'][0]['id'] ?? null;

        return Outcome::of($response, Craft::t('quick-forms', 'Record created'), 'Airtable');
    }
}
