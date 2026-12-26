<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a MailerLite subscriber, by email, with fields, in groups.
 */
final class MailerLite extends Provider
{
    public function handle(): string
    {
        return 'mailerlite';
    }

    public function name(): string
    {
        return 'MailerLite';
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
        return 'API (connect.mailerlite.com)';
    }

    public function docsUrl(): string
    {
        return 'https://developers.mailerlite.com/docs/subscribers.html';
    }

    public function host(array $settings): string
    {
        return 'connect.mailerlite.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'token', 'label' => Craft::t('quick-forms', 'API token'), 'kind' => self::SECRET, 'required' => true, 'example' => '$MAILERLITE_API_TOKEN'],
            ['key' => 'groups', 'label' => Craft::t('quick-forms', 'Group IDs'), 'kind' => self::TEXT, 'pattern' => '/^\d+(\s*,\s*\d+)*$/', 'example' => '111222333444555666', 'help' => Craft::t('quick-forms', 'Optional, separated by commas.')],
            ['key' => 'status', 'label' => Craft::t('quick-forms', 'New subscribers are'), 'kind' => self::SELECT, 'default' => 'unconfirmed', 'options' => [
                'unconfirmed' => Craft::t('quick-forms', 'Unconfirmed (MailerLite asks them to confirm)'),
                'active' => Craft::t('quick-forms', 'Active'),
            ]],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'name', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'last_name', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'phone', 'label' => Craft::t('quick-forms', 'Phone')],
            ['key' => 'company', 'label' => Craft::t('quick-forms', 'Company')],
            ['key' => 'city', 'label' => Craft::t('quick-forms', 'City')],
            ['key' => 'country', 'label' => Craft::t('quick-forms', 'Country')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $fields = array_filter($call->otherFields(['email']), static fn(string $value): bool => $value !== '');
        $groups = self::items($call->setting('groups'));
        $response = $call->request('POST', 'https://connect.mailerlite.com/api/subscribers', [
            'headers' => ['Authorization' => 'Bearer ' . $call->setting('token')],
            'json' => ['email' => $call->field('email'), 'status' => $call->setting('status') === 'active' ? 'active' : 'unconfirmed']
                + ($fields !== [] ? ['fields' => $fields] : [])
                + ($groups !== [] ? ['groups' => $groups] : []),
        ]);

        return Outcome::of($response, $response->getStatusCode() === 201 ? Craft::t('quick-forms', 'Subscriber created') : Craft::t('quick-forms', 'Subscriber updated'), 'MailerLite');
    }
}
