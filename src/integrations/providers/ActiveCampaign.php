<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates an ActiveCampaign contact, by email, with custom fields by their IDs, and subscribes them to
 * a list.
 */
final class ActiveCampaign extends Provider
{
    private const ACCOUNT = '/^[a-z0-9-]+\.api-us1\.com$/';

    public function handle(): string
    {
        return 'activecampaign';
    }

    public function name(): string
    {
        return 'ActiveCampaign';
    }

    public function group(): string
    {
        return self::EMAIL;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function apiVersion(): string
    {
        return 'API v3';
    }

    public function docsUrl(): string
    {
        return 'https://developers.activecampaign.com/reference/sync-a-contacts-data';
    }

    public function host(array $settings): string
    {
        $account = trim((string)($settings['account'] ?? ''));

        return str_starts_with($account, '$') ? '' : strtolower($account);
    }

    public function settings(): array
    {
        return [
            ['key' => 'account', 'label' => Craft::t('quick-forms', 'API address'), 'kind' => self::TEXT, 'required' => true, 'pattern' => self::ACCOUNT, 'example' => 'acme.api-us1.com'],
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'API key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$ACTIVECAMPAIGN_API_KEY'],
            ['key' => 'list', 'label' => Craft::t('quick-forms', 'List ID'), 'kind' => self::TEXT, 'pattern' => '/^\d+$/', 'example' => '3', 'help' => Craft::t('quick-forms', 'Optional: the list to subscribe them to.')],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'firstName', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'lastName', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'phone', 'label' => Craft::t('quick-forms', 'Phone')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $account = strtolower($call->setting('account'));
        if (preg_match(self::ACCOUNT, $account) !== 1) {
            return Outcome::fail(Craft::t('quick-forms', 'This isn’t an ActiveCampaign API address: {host}', ['host' => $account]));
        }
        $api = "https://$account/api/3";
        $headers = ['Api-Token' => $call->setting('apiKey')];
        if (!isset($call->progress['contactId'])) {
            $contact = array_filter(array_intersect_key($call->fields, array_flip(['email', 'firstName', 'lastName', 'phone'])), static fn(string $value): bool => $value !== '');
            $custom = [];
            foreach ($call->otherFields(['email', 'firstName', 'lastName', 'phone']) as $field => $value) {
                $custom[] = ['field' => (string)$field, 'value' => $value];
            }
            if ($custom !== []) {
                $contact['fieldValues'] = $custom;
            }
            $response = $call->request('POST', "$api/contact/sync", ['headers' => $headers, 'json' => ['contact' => $contact]]);
            $id = self::data($response)['contact']['id'] ?? null;
            if ($response->getStatusCode() >= 300 || $id === null) {
                return Outcome::of($response, '', 'ActiveCampaign');
            }
            $call->progress['contactId'] = (string)$id;
        }
        $list = $call->setting('list');
        if ($list !== '' && !isset($call->progress['listed'])) {
            $response = $call->request('POST', "$api/contactLists", ['headers' => $headers, 'json' => ['contactList' => [
                'list' => $list,
                'contact' => $call->progress['contactId'],
                'status' => 1,
            ]]]);
            if ($response->getStatusCode() >= 300) {
                return Outcome::of($response, '', 'ActiveCampaign');
            }
            $call->progress['listed'] = true;

            return Outcome::ok(Craft::t('quick-forms', 'Contact synced and subscribed to the list'), $response->getStatusCode());
        }

        return Outcome::ok(Craft::t('quick-forms', 'Contact synced'));
    }
}
