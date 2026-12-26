<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use DateTime;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;
use wedevstudios\quickforms\Plugin;

/**
 * A signed webhook to the Standard Webhooks specification (standardwebhooks.com): a JSON `form.submitted` event,
 * with `webhook-id`, `webhook-timestamp` and `webhook-signature` headers. The ID stays the same when it's tried
 * again, so receivers can ignore a repeat. Zapier, Make and n8n are presets of it.
 */
class Webhook extends Provider
{
    public const EVENT = 'form.submitted';

    public function handle(): string
    {
        return 'webhook';
    }

    public function name(): string
    {
        return Craft::t('quick-forms', 'Webhook');
    }

    public function group(): string
    {
        return self::AUTOMATION;
    }

    public function apiVersion(): string
    {
        return 'Standard Webhooks 1.0';
    }

    public function docsUrl(): string
    {
        return 'https://www.standardwebhooks.com/';
    }

    public function settings(): array
    {
        return [
            ['key' => 'url', 'label' => Craft::t('quick-forms', 'Address'), 'kind' => self::URL, 'required' => true, 'example' => $this->example()],
            ['key' => 'secret', 'label' => Craft::t('quick-forms', 'Signing secret'), 'kind' => self::SECRET, 'example' => '$QF_WEBHOOK_SECRET', 'help' => Craft::t('quick-forms', 'Optional. A secret starting with whsec_, in an environment variable. Each call is signed with it, so the receiver can check it came from this site.')],
        ];
    }

    public function sendsEverything(): bool
    {
        return true;
    }

    public function host(array $settings): string
    {
        $url = trim((string)($settings['url'] ?? ''));

        return str_starts_with($url, '$') ? '' : strtolower((string)parse_url($url, PHP_URL_HOST));
    }

    public function checkSettings(array $settings): array
    {
        $error = $this->checkUrl(trim((string)($settings['url'] ?? '')));

        return $error !== null ? ['url' => $error] : [];
    }

    public function send(Call $call): Outcome
    {
        $url = $call->setting('url');
        $error = $this->checkUrl($url);
        if ($error !== null) {
            return Outcome::fail($error);
        }
        $payload = $call->payload;
        $body = json_encode([
            'type' => self::EVENT,
            'timestamp' => (new DateTime())->format(DATE_ATOM),
            'data' => [
                'form' => $payload['form'] ?? null,
                'submission' => $payload['submission'] ?? null,
                'site' => $payload['site'] ?? null,
                'answers' => $call->fields !== [] ? $call->fields : ($payload['answers'] ?? []),
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $id = 'msg_' . str_replace('-', '', $call->deliveryUid);
        $timestamp = time();
        $headers = [
            'Content-Type' => 'application/json',
            'webhook-id' => $id,
            'webhook-timestamp' => (string)$timestamp,
        ];
        $secret = $call->setting('secret');
        if ($secret !== '') {
            $headers['webhook-signature'] = self::signature($secret, $id, $timestamp, $body);
        }
        $response = $call->request('POST', $url, ['headers' => $headers, 'body' => $body]);

        return Outcome::of($response, Craft::t('quick-forms', 'Delivered'), $this->host(['url' => $url]) ?: $this->name());
    }

    /**
     * The `webhook-signature` header for a message: `v1,` and the base64 HMAC-SHA256 of "id.timestamp.body", keyed
     * with the secret's bytes (the base64 after `whsec_`, or the text as it is).
     */
    public static function signature(string $secret, string $id, int $timestamp, string $body): string
    {
        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : $secret;

        return 'v1,' . base64_encode(hash_hmac('sha256', "$id.$timestamp.$body", $key === false ? $secret : $key, true));
    }

    /**
     * What's wrong with an address, as given or resolved: written out, it must be https (the guard checks its
     * network when it's called).
     */
    protected function checkUrl(string $url): ?string
    {
        if ($url === '' || str_starts_with($url, '$')) {
            return null;
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && !($scheme === 'http' && Plugin::getInstance()->getSettings()->allowPrivateWebhooks)) {
            return Craft::t('quick-forms', 'Give an address that starts with https://, such as {example}.', ['example' => $this->example()]);
        }

        return null;
    }

    protected function example(): string
    {
        return 'https://example.com/hooks/forms';
    }
}
