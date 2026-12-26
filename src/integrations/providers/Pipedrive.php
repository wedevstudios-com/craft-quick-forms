<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Finds or creates a Pipedrive person by email, and adds a lead for them. Each step is remembered, so a retry
 * doesn't create the person twice.
 */
final class Pipedrive extends Provider
{
    public const API = 'https://api.pipedrive.com';

    public function handle(): string
    {
        return 'pipedrive';
    }

    public function name(): string
    {
        return 'Pipedrive';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'the EU or the United States, by account');
    }

    public function apiVersion(): string
    {
        return 'API v2 (persons), v1 (leads)';
    }

    public function docsUrl(): string
    {
        return 'https://developers.pipedrive.com/docs/api/v1';
    }

    public function host(array $settings): string
    {
        return 'api.pipedrive.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'token', 'label' => Craft::t('quick-forms', 'API token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$PIPEDRIVE_API_TOKEN'],
            ['key' => 'lead', 'label' => Craft::t('quick-forms', 'Add a lead for the person'), 'kind' => self::BOOL, 'default' => true],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'name', 'label' => Craft::t('quick-forms', 'Name'), 'required' => true],
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email')],
            ['key' => 'phone', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'leadTitle', 'label' => Craft::t('quick-forms', 'Lead title')],
        ];
    }

    public function customTargets(): bool
    {
        return false;
    }

    public function send(Call $call): Outcome
    {
        $headers = ['x-api-token' => $call->setting('token')];
        $created = false;
        if (!isset($call->progress['personId'])) {
            $email = $call->field('email');
            if ($email !== '') {
                $response = $call->request('GET', self::API . '/api/v2/persons/search', ['headers' => $headers, 'query' => ['term' => $email, 'fields' => 'email', 'exact_match' => 'true']]);
                if ($response->getStatusCode() !== 200) {
                    return Outcome::of($response, '', 'Pipedrive');
                }
                $found = self::data($response)['data']['items'][0]['item']['id'] ?? null;
                if ($found !== null) {
                    $call->progress['personId'] = (int)$found;
                }
            }
        }
        if (!isset($call->progress['personId'])) {
            $person = ['name' => $call->field('name')];
            if ($call->field('email') !== '') {
                $person['emails'] = [['value' => $call->field('email'), 'primary' => true, 'label' => 'work']];
            }
            if ($call->field('phone') !== '') {
                $person['phones'] = [['value' => $call->field('phone'), 'primary' => true, 'label' => 'work']];
            }
            $response = $call->request('POST', self::API . '/api/v2/persons', ['headers' => $headers, 'json' => $person]);
            $id = self::data($response)['data']['id'] ?? null;
            if ($response->getStatusCode() >= 300 || $id === null) {
                return Outcome::of($response, '', 'Pipedrive');
            }
            $call->progress['personId'] = (int)$id;
            $created = true;
        }
        if ($call->setting('lead') !== '' && !isset($call->progress['leadId'])) {
            $response = $call->request('POST', self::API . '/v1/leads', ['headers' => $headers, 'json' => [
                'title' => $call->field('leadTitle') !== '' ? $call->field('leadTitle') : $call->field('name'),
                'person_id' => $call->progress['personId'],
            ]]);
            $id = self::data($response)['data']['id'] ?? null;
            if ($response->getStatusCode() >= 300 || $id === null) {
                return Outcome::of($response, '', 'Pipedrive');
            }
            $call->progress['leadId'] = (string)$id;

            return Outcome::ok($created ? Craft::t('quick-forms', 'Person and lead created') : Craft::t('quick-forms', 'Lead added to an existing person'), $response->getStatusCode());
        }

        return Outcome::ok($created ? Craft::t('quick-forms', 'Person created') : Craft::t('quick-forms', 'Person already there'));
    }
}
