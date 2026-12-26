<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a Constant Contact contact, by email, on lists, with the customer's own app through PKCE, which
 * needs no client secret. The refresh token comes from {@see \wedevstudios\quickforms\controllers\IntegrationsController::actionConstantContact()}
 * and must be long-lived (the app's "Long Lived Refresh Tokens" setting).
 */
final class ConstantContact extends Provider
{
    public const AUTHORIZE = 'https://authz.constantcontact.com/oauth2/default/v1/authorize';
    public const TOKEN = 'https://authz.constantcontact.com/oauth2/default/v1/token';

    private const CONTACT = ['email_address', 'first_name', 'last_name', 'phone_number', 'company_name', 'job_title'];

    public function handle(): string
    {
        return 'constantcontact';
    }

    public function name(): string
    {
        return 'Constant Contact';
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
        return 'V3 API';
    }

    public function docsUrl(): string
    {
        return 'https://developer.constantcontact.com/api_guide/pkce_flow.html';
    }

    public function host(array $settings): string
    {
        return 'api.cc.email';
    }

    public function settings(): array
    {
        return [
            ['key' => 'clientId', 'label' => Craft::t('quick-forms', 'API key (client ID)'), 'kind' => self::SECRET, 'required' => true, 'example' => '$CONSTANT_CONTACT_CLIENT_ID'],
            ['key' => 'refreshToken', 'label' => Craft::t('quick-forms', 'Refresh token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$CONSTANT_CONTACT_REFRESH_TOKEN', 'help' => Craft::t('quick-forms', 'Get one with “Connect Constant Contact” on the integration status screen.')],
            ['key' => 'lists', 'label' => Craft::t('quick-forms', 'List IDs'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[0-9a-f-]{36}(\s*,\s*[0-9a-f-]{36})*$/', 'example' => '04fe9a97-a579-43c5-bb1a-58ed29bf0a6a'],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email_address', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'first_name', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'last_name', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'phone_number', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'company_name', 'label' => Craft::t('quick-forms', 'Company')],
            ['key' => 'job_title', 'label' => Craft::t('quick-forms', 'Job title')],
        ];
    }

    public function send(Call $call): Outcome
    {
        [$token] = $call->token(function() use ($call): array {
            $response = $call->request('POST', self::TOKEN, ['form_params' => [
                'grant_type' => 'refresh_token',
                'refresh_token' => $call->setting('refreshToken'),
                'client_id' => $call->setting('clientId'),
            ]]);
            $data = self::tokenData($response, 'Constant Contact');

            return [$data['access_token'], (int)($data['expires_in'] ?? 3600)];
        });
        $contact = array_filter(array_intersect_key($call->fields, array_flip(self::CONTACT)), static fn(string $value): bool => $value !== '');
        $custom = [];
        foreach ($call->otherFields(self::CONTACT) as $key => $value) {
            if (StringHelper::isUUID((string)$key) && $value !== '') {
                $custom[] = ['custom_field_id' => (string)$key, 'value' => $value];
            }
        }
        $response = $call->request('POST', 'https://api.cc.email/v3/contacts/sign_up_form', [
            'headers' => ['Authorization' => "Bearer $token"],
            'json' => $contact + ['list_memberships' => self::items($call->setting('lists'))] + ($custom !== [] ? ['custom_fields' => $custom] : []),
        ]);
        if ($response->getStatusCode() === 401) {
            $call->forgetToken();

            return new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'The token expired; trying again.'), 401);
        }

        return Outcome::of($response, (self::data($response)['action'] ?? '') === 'updated' ? Craft::t('quick-forms', 'Contact updated') : Craft::t('quick-forms', 'Contact created'), 'Constant Contact');
    }
}
