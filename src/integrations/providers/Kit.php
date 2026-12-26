<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Creates or updates a Kit (formerly ConvertKit) subscriber, by email, and adds them to a Kit form or tag.
 */
final class Kit extends Provider
{
    public const API = 'https://api.kit.com/v4';

    public function handle(): string
    {
        return 'kit';
    }

    public function name(): string
    {
        return 'Kit';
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
        return 'API v4';
    }

    public function docsUrl(): string
    {
        return 'https://developers.kit.com/api-reference/subscribers/create-a-subscriber';
    }

    public function host(array $settings): string
    {
        return 'api.kit.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'API key (v4)'), 'kind' => self::SECRET, 'required' => true, 'example' => '$KIT_API_KEY'],
            ['key' => 'form', 'label' => Craft::t('quick-forms', 'Kit form ID'), 'kind' => self::TEXT, 'pattern' => '/^\d+$/', 'example' => '1234567', 'help' => Craft::t('quick-forms', 'Optional: adds them to a Kit form, which can send its own confirmation.')],
            ['key' => 'tag', 'label' => Craft::t('quick-forms', 'Tag ID'), 'kind' => self::TEXT, 'pattern' => '/^\d+$/', 'example' => '7654321', 'help' => Craft::t('quick-forms', 'Optional.')],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email_address', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'first_name', 'label' => Craft::t('quick-forms', 'First name')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $headers = ['X-Kit-Api-Key' => $call->setting('apiKey')];
        $created = false;
        if (!isset($call->progress['subscriberId'])) {
            $fields = array_filter($call->otherFields(['email_address', 'first_name']), static fn(string $value): bool => $value !== '');
            $response = $call->request('POST', self::API . '/subscribers', ['headers' => $headers, 'json' => array_filter([
                'email_address' => $call->field('email_address'),
                'first_name' => $call->field('first_name'),
            ]) + ($fields !== [] ? ['fields' => $fields] : [])]);
            $id = self::data($response)['subscriber']['id'] ?? null;
            if ($response->getStatusCode() >= 300 || $id === null) {
                return Outcome::of($response, '', 'Kit');
            }
            $call->progress['subscriberId'] = (int)$id;
            $created = $response->getStatusCode() === 201;
        }
        foreach (['form' => 'forms', 'tag' => 'tags'] as $setting => $path) {
            $id = $call->setting($setting);
            if ($id === '' || isset($call->progress[$setting])) {
                continue;
            }
            $response = $call->request('POST', self::API . "/$path/$id/subscribers/{$call->progress['subscriberId']}", ['headers' => $headers, 'json' => new \stdClass()]);
            if ($response->getStatusCode() >= 300) {
                return Outcome::of($response, '', 'Kit');
            }
            $call->progress[$setting] = true;
        }

        return Outcome::ok($created ? Craft::t('quick-forms', 'Subscriber created') : Craft::t('quick-forms', 'Subscriber updated'));
    }
}
