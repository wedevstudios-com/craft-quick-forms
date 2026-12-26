<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a Zoho CRM lead or contact, matched by email, through the customer's own Self Client and a
 * refresh token, in their data centre.
 */
final class ZohoCrm extends Provider
{
    public const VERSION = 'v8';

    public const CENTRES = ['com', 'eu', 'in', 'com.au', 'jp', 'ca', 'sa', 'com.cn'];

    public function handle(): string
    {
        return 'zoho';
    }

    public function name(): string
    {
        return 'Zoho CRM';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'the data centre chosen');
    }

    public function apiVersion(): string
    {
        return 'CRM API ' . self::VERSION;
    }

    public function docsUrl(): string
    {
        return 'https://www.zoho.com/crm/developer/docs/api/v8/oauth-overview.html';
    }

    public function host(array $settings): string
    {
        $centre = (string)($settings['dataCentre'] ?? 'com');

        return in_array($centre, self::CENTRES, true) ? "www.zohoapis.$centre" : '';
    }

    public function settings(): array
    {
        return [
            ['key' => 'dataCentre', 'label' => Craft::t('quick-forms', 'Data centre'), 'kind' => self::SELECT, 'default' => 'com', 'options' => [
                'com' => Craft::t('quick-forms', 'United States (zoho.com)'),
                'eu' => Craft::t('quick-forms', 'Europe (zoho.eu)'),
                'in' => Craft::t('quick-forms', 'India (zoho.in)'),
                'com.au' => Craft::t('quick-forms', 'Australia (zoho.com.au)'),
                'jp' => Craft::t('quick-forms', 'Japan (zoho.jp)'),
                'ca' => Craft::t('quick-forms', 'Canada (zohocloud.ca)'),
                'sa' => Craft::t('quick-forms', 'Saudi Arabia (zoho.sa)'),
                'com.cn' => Craft::t('quick-forms', 'China (zoho.com.cn)'),
            ]],
            ['key' => 'clientId', 'label' => Craft::t('quick-forms', 'Client ID'), 'kind' => self::SECRET, 'required' => true, 'example' => '$ZOHO_CLIENT_ID'],
            ['key' => 'clientSecret', 'label' => Craft::t('quick-forms', 'Client secret'), 'kind' => self::SECRET, 'required' => true, 'example' => '$ZOHO_CLIENT_SECRET'],
            ['key' => 'refreshToken', 'label' => Craft::t('quick-forms', 'Refresh token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$ZOHO_REFRESH_TOKEN', 'help' => Craft::t('quick-forms', 'From a Self Client in Zoho’s API console, with the ZohoCRM.modules.ALL scope.')],
            ['key' => 'module', 'label' => Craft::t('quick-forms', 'Create'), 'kind' => self::SELECT, 'default' => 'Leads', 'options' => ['Leads' => Craft::t('quick-forms', 'A lead'), 'Contacts' => Craft::t('quick-forms', 'A contact')]],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'Last_Name', 'label' => Craft::t('quick-forms', 'Last name'), 'required' => true],
            ['key' => 'First_Name', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'Email', 'label' => Craft::t('quick-forms', 'Email')],
            ['key' => 'Phone', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'Company', 'label' => Craft::t('quick-forms', 'Company')],
            ['key' => 'Designation', 'label' => Craft::t('quick-forms', 'Job title')],
            ['key' => 'Website', 'label' => Craft::t('quick-forms', 'Website')],
            ['key' => 'Description', 'label' => Craft::t('quick-forms', 'Description')],
            ['key' => 'Lead_Source', 'label' => Craft::t('quick-forms', 'Lead source')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $centre = $call->setting('dataCentre');
        if (!in_array($centre, self::CENTRES, true)) {
            return Outcome::fail(Craft::t('quick-forms', 'Choose a data centre.'));
        }
        [$token, $extra] = $call->token(function() use ($call, $centre): array {
            $accounts = $centre === 'ca' ? 'https://accounts.zohocloud.ca' : "https://accounts.zoho.$centre";
            $response = $call->request('POST', "$accounts/oauth/v2/token", ['form_params' => [
                'grant_type' => 'refresh_token',
                'refresh_token' => $call->setting('refreshToken'),
                'client_id' => $call->setting('clientId'),
                'client_secret' => $call->setting('clientSecret'),
            ]]);
            $data = self::tokenData($response, 'Zoho');

            return [$data['access_token'], (int)($data['expires_in'] ?? 3600), ['api' => (string)($data['api_domain'] ?? '')]];
        });
        $api = rtrim((string)($extra['api'] ?? ''), '/');
        if (preg_match('/^https:\/\/(www\.zohoapis\.(com|eu|in|com\.au|jp|sa|com\.cn)|www\.zohoapis\.ca|www\.zohocloud\.ca)$/', $api) !== 1) {
            $api = 'https://' . $this->host(['dataCentre' => $centre]);
        }
        $module = $call->setting('module') === 'Contacts' ? 'Contacts' : 'Leads';
        $response = $call->request('POST', "$api/crm/" . self::VERSION . "/$module/upsert", [
            'headers' => ['Authorization' => "Zoho-oauthtoken $token"],
            'json' => ['data' => [array_filter($call->fields, static fn(string $value): bool => $value !== '')], 'duplicate_check_fields' => ['Email']],
        ]);
        if ($response->getStatusCode() === 401) {
            $call->forgetToken();

            return new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'Zoho’s token expired; trying again.'), 401);
        }
        $result = self::data($response)['data'][0] ?? [];
        $code = $response->getStatusCode();
        // A record Zoho refused comes with its reason, whether the answer is a 200 or a 400.
        if ($result !== [] && ($result['status'] ?? '') !== 'success' && $code < 500 && $code !== 429) {
            return Outcome::fail(Craft::t('quick-forms', 'Zoho refused it: {detail}', ['detail' => ($result['message'] ?? '') . (isset($result['details']['api_name']) ? " ({$result['details']['api_name']})" : '')]), $response->getStatusCode());
        }
        $call->progress['id'] = $result['details']['id'] ?? null;

        return Outcome::of($response, ($result['action'] ?? '') === 'update' ? Craft::t('quick-forms', 'Record updated') : Craft::t('quick-forms', 'Record created'), 'Zoho');
    }
}
