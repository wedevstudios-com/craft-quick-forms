<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates a Salesforce lead or contact, through the customer's own External Client App with the client
 * credentials flow, on their My Domain.
 */
final class Salesforce extends Provider
{
    public const VERSION = 'v64.0';

    private const DOMAIN = '/^[a-z0-9-]+(\.(sandbox|develop|scratch))?\.my\.salesforce\.com$/';

    public function handle(): string
    {
        return 'salesforce';
    }

    public function name(): string
    {
        return 'Salesforce';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'your Salesforce instance’s region');
    }

    public function apiVersion(): string
    {
        return 'REST API ' . self::VERSION;
    }

    public function docsUrl(): string
    {
        return 'https://help.salesforce.com/s/articleView?id=xcloud.configure_client_credentials_flow_for_external_client_apps.htm';
    }

    public function host(array $settings): string
    {
        $domain = trim((string)($settings['domain'] ?? ''));

        return str_starts_with($domain, '$') ? '' : strtolower($domain);
    }

    public function settings(): array
    {
        return [
            ['key' => 'domain', 'label' => Craft::t('quick-forms', 'My Domain'), 'kind' => self::TEXT, 'required' => true, 'pattern' => self::DOMAIN, 'example' => 'acme.my.salesforce.com'],
            ['key' => 'clientId', 'label' => Craft::t('quick-forms', 'Consumer key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$SALESFORCE_CLIENT_ID'],
            ['key' => 'clientSecret', 'label' => Craft::t('quick-forms', 'Consumer secret'), 'kind' => self::SECRET, 'required' => true, 'example' => '$SALESFORCE_CLIENT_SECRET'],
            ['key' => 'object', 'label' => Craft::t('quick-forms', 'Create'), 'kind' => self::SELECT, 'default' => 'Lead', 'options' => ['Lead' => Craft::t('quick-forms', 'A lead'), 'Contact' => Craft::t('quick-forms', 'A contact')]],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'LastName', 'label' => Craft::t('quick-forms', 'Last name'), 'required' => true],
            ['key' => 'FirstName', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'Email', 'label' => Craft::t('quick-forms', 'Email')],
            ['key' => 'Company', 'label' => Craft::t('quick-forms', 'Company (leads need one)')],
            ['key' => 'Phone', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'Title', 'label' => Craft::t('quick-forms', 'Job title')],
            ['key' => 'Website', 'label' => Craft::t('quick-forms', 'Website')],
            ['key' => 'Description', 'label' => Craft::t('quick-forms', 'Description')],
            ['key' => 'LeadSource', 'label' => Craft::t('quick-forms', 'Lead source')],
        ];
    }

    public function send(Call $call): Outcome
    {
        if (isset($call->progress['id'])) {
            return Outcome::ok(Craft::t('quick-forms', 'Already created'));
        }
        $domain = strtolower($call->setting('domain'));
        if (preg_match(self::DOMAIN, $domain) !== 1) {
            return Outcome::fail(Craft::t('quick-forms', 'This isn’t a Salesforce My Domain: {domain}', ['domain' => $domain]));
        }
        [$token, $extra] = $call->token(function() use ($call, $domain): array {
            $response = $call->request('POST', "https://$domain/services/oauth2/token", ['form_params' => [
                'grant_type' => 'client_credentials',
                'client_id' => $call->setting('clientId'),
                'client_secret' => $call->setting('clientSecret'),
            ]]);
            $data = self::tokenData($response, 'Salesforce');

            return [$data['access_token'], 1800, ['instance' => (string)($data['instance_url'] ?? "https://$domain")]];
        });
        $instance = (string)($extra['instance'] ?? "https://$domain");
        if (preg_match(self::DOMAIN, strtolower((string)parse_url($instance, PHP_URL_HOST))) !== 1) {
            return Outcome::fail(Craft::t('quick-forms', 'Salesforce gave an instance that isn’t on my.salesforce.com.'));
        }
        $object = $call->setting('object') === 'Contact' ? 'Contact' : 'Lead';
        $response = $call->request('POST', rtrim($instance, '/') . '/services/data/' . self::VERSION . "/sobjects/$object/", [
            'headers' => ['Authorization' => "Bearer $token"],
            'json' => array_filter($call->fields, static fn(string $value): bool => $value !== ''),
        ]);
        if ($response->getStatusCode() === 401) {
            // The session expired before the cached token said: ask for a new one next time.
            $call->forgetToken();

            return new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'Salesforce’s session expired; trying again.'), 401);
        }
        $call->progress['id'] = self::data($response)['id'] ?? null;
        if ($call->progress['id'] === null) {
            unset($call->progress['id']);
        }

        return Outcome::of($response, $object === 'Lead' ? Craft::t('quick-forms', 'Lead created') : Craft::t('quick-forms', 'Contact created'), 'Salesforce');
    }
}
