<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates a Dynamics 365 lead or contact through an app registered in the customer's own Entra tenant, with the
 * client credentials flow and an application user in the environment.
 */
final class Dynamics365 extends Provider
{
    public const VERSION = 'v9.2';

    private const ENVIRONMENT = '/^[a-z0-9-]+\.crm[0-9]*\.dynamics\.com$/';

    public function handle(): string
    {
        return 'dynamics';
    }

    public function name(): string
    {
        return 'Dynamics 365';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'your environment’s region');
    }

    public function apiVersion(): string
    {
        return 'Dataverse Web API ' . self::VERSION;
    }

    public function docsUrl(): string
    {
        return 'https://learn.microsoft.com/power-apps/developer/data-platform/authenticate-oauth';
    }

    public function host(array $settings): string
    {
        $host = trim((string)($settings['environment'] ?? ''));

        return str_starts_with($host, '$') ? '' : strtolower($host);
    }

    public function settings(): array
    {
        return [
            ['key' => 'environment', 'label' => Craft::t('quick-forms', 'Environment'), 'kind' => self::TEXT, 'required' => true, 'pattern' => self::ENVIRONMENT, 'example' => 'acme.crm4.dynamics.com'],
            ['key' => 'tenant', 'label' => Craft::t('quick-forms', 'Tenant ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z0-9.-]+\.[a-z]{2,})$/i', 'example' => 'contoso.onmicrosoft.com'],
            ['key' => 'clientId', 'label' => Craft::t('quick-forms', 'Application (client) ID'), 'kind' => self::SECRET, 'required' => true, 'example' => '$DYNAMICS_CLIENT_ID'],
            ['key' => 'clientSecret', 'label' => Craft::t('quick-forms', 'Client secret'), 'kind' => self::SECRET, 'required' => true, 'example' => '$DYNAMICS_CLIENT_SECRET'],
            ['key' => 'entity', 'label' => Craft::t('quick-forms', 'Create'), 'kind' => self::SELECT, 'default' => 'leads', 'options' => ['leads' => Craft::t('quick-forms', 'A lead'), 'contacts' => Craft::t('quick-forms', 'A contact')]],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'lastname', 'label' => Craft::t('quick-forms', 'Last name'), 'required' => true],
            ['key' => 'firstname', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'emailaddress1', 'label' => Craft::t('quick-forms', 'Email')],
            ['key' => 'telephone1', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'companyname', 'label' => Craft::t('quick-forms', 'Company (leads)')],
            ['key' => 'jobtitle', 'label' => Craft::t('quick-forms', 'Job title')],
            ['key' => 'websiteurl', 'label' => Craft::t('quick-forms', 'Website')],
            ['key' => 'subject', 'label' => Craft::t('quick-forms', 'Topic (leads)')],
            ['key' => 'description', 'label' => Craft::t('quick-forms', 'Description')],
        ];
    }

    public function send(Call $call): Outcome
    {
        if (isset($call->progress['id'])) {
            return Outcome::ok(Craft::t('quick-forms', 'Already created'));
        }
        $host = strtolower($call->setting('environment'));
        if (preg_match(self::ENVIRONMENT, $host) !== 1) {
            return Outcome::fail(Craft::t('quick-forms', 'This isn’t a Dynamics 365 environment: {host}', ['host' => $host]));
        }
        [$token] = $call->token(function() use ($call, $host): array {
            $response = $call->request('POST', 'https://login.microsoftonline.com/' . rawurlencode($call->setting('tenant')) . '/oauth2/v2.0/token', ['form_params' => [
                'grant_type' => 'client_credentials',
                'client_id' => $call->setting('clientId'),
                'client_secret' => $call->setting('clientSecret'),
                'scope' => "https://$host/.default",
            ]]);
            $data = self::tokenData($response, 'Microsoft Entra');

            return [$data['access_token'], (int)($data['expires_in'] ?? 3600)];
        });
        $entity = $call->setting('entity') === 'contacts' ? 'contacts' : 'leads';
        $response = $call->request('POST', "https://$host/api/data/" . self::VERSION . "/$entity", [
            'headers' => ['Authorization' => "Bearer $token", 'OData-MaxVersion' => '4.0', 'OData-Version' => '4.0'],
            'json' => array_filter($call->fields, static fn(string $value): bool => $value !== ''),
        ]);
        if ($response->getStatusCode() === 401) {
            $call->forgetToken();

            return new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'The token expired; trying again.'), 401);
        }
        if (preg_match('/\(([0-9a-f-]{36})\)$/', $response->getHeaderLine('OData-EntityId'), $match) === 1) {
            $call->progress['id'] = $match[1];
        }

        return Outcome::of($response, $entity === 'leads' ? Craft::t('quick-forms', 'Lead created') : Craft::t('quick-forms', 'Contact created'), 'Dynamics 365');
    }
}
