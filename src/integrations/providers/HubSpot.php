<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a HubSpot contact, matched by email, with a service key or a private app's token that has
 * the `crm.objects.contacts.write` scope.
 */
final class HubSpot extends Provider
{
    public const API = 'https://api.hubapi.com';

    public function handle(): string
    {
        return 'hubspot';
    }

    public function name(): string
    {
        return 'HubSpot';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States or the EU, by account');
    }

    public function apiVersion(): string
    {
        return 'CRM API v3';
    }

    public function docsUrl(): string
    {
        return 'https://developers.hubspot.com/docs/api-reference/crm-contacts-v3/guide';
    }

    public function host(array $settings): string
    {
        return 'api.hubapi.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'token', 'label' => Craft::t('quick-forms', 'Access token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$HUBSPOT_TOKEN', 'help' => Craft::t('quick-forms', 'A service key or private app token with the crm.objects.contacts.write scope.')],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'firstname', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'lastname', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'phone', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'company', 'label' => Craft::t('quick-forms', 'Company')],
            ['key' => 'jobtitle', 'label' => Craft::t('quick-forms', 'Job title')],
            ['key' => 'website', 'label' => Craft::t('quick-forms', 'Website')],
            ['key' => 'city', 'label' => Craft::t('quick-forms', 'City')],
            ['key' => 'country', 'label' => Craft::t('quick-forms', 'Country')],
            ['key' => 'lifecyclestage', 'label' => Craft::t('quick-forms', 'Lifecycle stage')],
            ['key' => 'hs_lead_status', 'label' => Craft::t('quick-forms', 'Lead status')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $email = $call->field('email');
        if ($email === '') {
            return Outcome::fail(Craft::t('quick-forms', 'There’s no email address to match the contact by.'));
        }
        $response = $call->request('POST', self::API . '/crm/v3/objects/contacts/batch/upsert', [
            'headers' => ['Authorization' => 'Bearer ' . $call->setting('token')],
            'json' => ['inputs' => [['idProperty' => 'email', 'id' => $email, 'properties' => array_filter($call->fields, static fn(string $value): bool => $value !== '')]]],
        ]);
        $result = self::data($response)['results'][0] ?? [];
        $call->progress['contactId'] = $result['id'] ?? null;

        return Outcome::of($response, ($result['new'] ?? false) ? Craft::t('quick-forms', 'Contact created') : Craft::t('quick-forms', 'Contact updated'), 'HubSpot');
    }
}
