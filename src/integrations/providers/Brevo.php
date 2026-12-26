<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a Brevo contact, by email, with its attributes, on lists.
 */
final class Brevo extends Provider
{
    public function handle(): string
    {
        return 'brevo';
    }

    public function name(): string
    {
        return 'Brevo';
    }

    public function group(): string
    {
        return self::EMAIL;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'the European Union');
    }

    public function apiVersion(): string
    {
        return 'API v3';
    }

    public function docsUrl(): string
    {
        return 'https://developers.brevo.com/reference/createcontact';
    }

    public function host(array $settings): string
    {
        return 'api.brevo.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'API key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$BREVO_API_KEY'],
            ['key' => 'lists', 'label' => Craft::t('quick-forms', 'List IDs'), 'kind' => self::TEXT, 'pattern' => '/^\d+(\s*,\s*\d+)*$/', 'example' => '2, 7', 'help' => Craft::t('quick-forms', 'Optional, separated by commas.')],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'FIRSTNAME', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'LASTNAME', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'SMS', 'label' => Craft::t('quick-forms', 'Mobile number, with its country code')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $attributes = array_filter($call->otherFields(['email']), static fn(string $value): bool => $value !== '');
        $lists = array_map('intval', self::items($call->setting('lists')));
        $response = $call->request('POST', 'https://api.brevo.com/v3/contacts', [
            'headers' => ['api-key' => $call->setting('apiKey')],
            'json' => ['email' => $call->field('email'), 'updateEnabled' => true]
                + ($attributes !== [] ? ['attributes' => $attributes] : [])
                + ($lists !== [] ? ['listIds' => $lists] : []),
        ]);

        return Outcome::of($response, $response->getStatusCode() === 201 ? Craft::t('quick-forms', 'Contact created') : Craft::t('quick-forms', 'Contact updated'), 'Brevo');
    }
}
