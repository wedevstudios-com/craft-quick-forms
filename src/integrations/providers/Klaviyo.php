<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a Klaviyo profile, by email, and adds it to a list: as a subscriber to email marketing when
 * the setting says so, or only as a member otherwise. Whether the person agreed is the integration's condition.
 */
final class Klaviyo extends Provider
{
    public const REVISION = '2025-10-15';
    public const API = 'https://a.klaviyo.com/api';

    private const PROFILE = ['email', 'first_name', 'last_name', 'phone_number', 'organization', 'title'];

    public function handle(): string
    {
        return 'klaviyo';
    }

    public function name(): string
    {
        return 'Klaviyo';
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
        return 'API revision ' . self::REVISION;
    }

    public function docsUrl(): string
    {
        return 'https://developers.klaviyo.com/en/reference/create_or_update_profile';
    }

    public function host(array $settings): string
    {
        return 'a.klaviyo.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'Private API key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$KLAVIYO_PRIVATE_KEY', 'help' => Craft::t('quick-forms', 'With the profiles, lists and subscriptions write scopes.')],
            ['key' => 'list', 'label' => Craft::t('quick-forms', 'List ID'), 'kind' => self::TEXT, 'pattern' => '/^[A-Za-z0-9]{6}$/', 'example' => 'XyZ123', 'help' => Craft::t('quick-forms', 'Optional.')],
            ['key' => 'subscribe', 'label' => Craft::t('quick-forms', 'Subscribe them to email marketing (give the integration a condition on a consent field, so only people who agree are subscribed)'), 'kind' => self::BOOL, 'default' => false],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'first_name', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'last_name', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'phone_number', 'label' => Craft::t('quick-forms', 'Phone, with its country code')],
            ['key' => 'organization', 'label' => Craft::t('quick-forms', 'Organization')],
            ['key' => 'title', 'label' => Craft::t('quick-forms', 'Job title')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $headers = [
            'Authorization' => 'Klaviyo-API-Key ' . $call->setting('apiKey'),
            'revision' => self::REVISION,
            'Accept' => 'application/vnd.api+json',
            'Content-Type' => 'application/vnd.api+json',
        ];
        $created = false;
        if (!isset($call->progress['profileId'])) {
            $attributes = array_filter(array_intersect_key($call->fields, array_flip(self::PROFILE)), static fn(string $value): bool => $value !== '');
            $properties = array_filter($call->otherFields(self::PROFILE), static fn(string $value): bool => $value !== '');
            if ($properties !== []) {
                $attributes['properties'] = $properties;
            }
            $response = $call->request('POST', self::API . '/profile-import', ['headers' => $headers, 'body' => json_encode(['data' => ['type' => 'profile', 'attributes' => $attributes]], JSON_THROW_ON_ERROR)]);
            $id = self::data($response)['data']['id'] ?? null;
            if ($response->getStatusCode() >= 300 || $id === null) {
                return Outcome::of($response, '', 'Klaviyo');
            }
            $call->progress['profileId'] = (string)$id;
            $created = $response->getStatusCode() === 201;
        }
        $done = $created ? Craft::t('quick-forms', 'Profile created') : Craft::t('quick-forms', 'Profile updated');
        $list = $call->setting('list');
        if ($list === '') {
            return Outcome::ok($done);
        }
        if ($call->setting('subscribe') !== '') {
            $response = $call->request('POST', self::API . '/profile-subscription-bulk-create-jobs', ['headers' => $headers, 'body' => json_encode(['data' => [
                'type' => 'profile-subscription-bulk-create-job',
                'attributes' => ['profiles' => ['data' => [[
                    'type' => 'profile',
                    'attributes' => ['email' => $call->field('email'), 'subscriptions' => ['email' => ['marketing' => ['consent' => 'SUBSCRIBED']]]],
                ]]]],
                'relationships' => ['list' => ['data' => ['type' => 'list', 'id' => $list]]],
            ]], JSON_THROW_ON_ERROR)]);

            return Outcome::of($response, Craft::t('quick-forms', '{done}, and subscribed to the list', ['done' => $done]), 'Klaviyo');
        }
        $response = $call->request('POST', self::API . '/lists/' . rawurlencode($list) . '/relationships/profiles', ['headers' => $headers, 'body' => json_encode(['data' => [['type' => 'profile', 'id' => $call->progress['profileId']]]], JSON_THROW_ON_ERROR)]);

        return Outcome::of($response, Craft::t('quick-forms', '{done}, and added to the list', ['done' => $done]), 'Klaviyo');
    }
}
