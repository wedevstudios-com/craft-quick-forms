<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Adds or updates a subscriber on a Campaign Monitor list, by email, with custom fields by their keys.
 */
final class CampaignMonitor extends Provider
{
    public function handle(): string
    {
        return 'campaignmonitor';
    }

    public function name(): string
    {
        return 'Campaign Monitor';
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
        return 'API v3.3';
    }

    public function docsUrl(): string
    {
        return 'https://www.campaignmonitor.com/api/v3-3/subscribers/';
    }

    public function host(array $settings): string
    {
        return 'api.createsend.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'API key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$CAMPAIGN_MONITOR_API_KEY'],
            ['key' => 'list', 'label' => Craft::t('quick-forms', 'List ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[a-f0-9]{32}$/', 'example' => 'a58ee1d3039b8bec838e6d1482a8a965'],
            ['key' => 'consent', 'label' => Craft::t('quick-forms', 'Consent to track'), 'kind' => self::SELECT, 'default' => 'Unchanged', 'options' => [
                'Unchanged' => Craft::t('quick-forms', 'Leave as it is'),
                'Yes' => Craft::t('quick-forms', 'Yes'),
                'No' => Craft::t('quick-forms', 'No'),
            ]],
            ['key' => 'resubscribe', 'label' => Craft::t('quick-forms', 'Subscribe again people who unsubscribed (give the integration a condition on a consent field, so only people who agree are)'), 'kind' => self::BOOL, 'default' => false],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'EmailAddress', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'Name', 'label' => Craft::t('quick-forms', 'Name')],
            ['key' => 'MobileNumber', 'label' => Craft::t('quick-forms', 'Mobile number')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $subscriber = array_filter(array_intersect_key($call->fields, array_flip(['EmailAddress', 'Name', 'MobileNumber'])), static fn(string $value): bool => $value !== '');
        $custom = [];
        foreach ($call->otherFields(['EmailAddress', 'Name', 'MobileNumber']) as $key => $value) {
            $custom[] = ['Key' => (string)$key, 'Value' => $value];
        }
        $response = $call->request('POST', 'https://api.createsend.com/api/v3.3/subscribers/' . rawurlencode($call->setting('list')) . '.json', [
            'auth' => [$call->setting('apiKey'), 'x'],
            'json' => $subscriber + [
                'CustomFields' => $custom,
                // Someone who unsubscribed stays unsubscribed unless the integration says otherwise.
                'Resubscribe' => $call->setting('resubscribe') !== '',
                'RestartSubscriptionBasedAutoresponders' => false,
                'ConsentToTrack' => in_array($call->setting('consent'), ['Yes', 'No'], true) ? $call->setting('consent') : 'Unchanged',
            ],
        ]);

        return Outcome::of($response, Craft::t('quick-forms', 'Subscriber added'), 'Campaign Monitor');
    }
}
