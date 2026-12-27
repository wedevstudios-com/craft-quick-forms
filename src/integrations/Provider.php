<?php

namespace wedevstudios\quickforms\integrations;

use Craft;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickforms\services\Placeholders;

/**
 * Somewhere a form's answers can go: a webhook, a CRM, an email list, a sheet, an entry. Each provider says what it
 * needs (settings, with secrets only ever as environment variables), what it takes (the fields answers can be
 * mapped to), where the data goes, and how to send one submission's mapped answers.
 *
 * A provider's hosts are fixed in its code; where a customer gives an address (a webhook, a CRM's own domain), it's
 * checked against the provider's pattern and, for webhooks, against private networks ({@see Call::request()}).
 */
abstract class Provider
{
    /** Webhooks and automation services. */
    public const AUTOMATION = 'automation';

    /** Entries and users in this Craft site. */
    public const ELEMENTS = 'elements';

    public const CRM = 'crm';
    public const EMAIL = 'email';
    public const PRODUCTIVITY = 'productivity';

    /** A setting that holds a secret: only an environment variable, such as `$HUBSPOT_TOKEN`. */
    public const SECRET = 'secret';

    /** An address: written out, or an environment variable. */
    public const URL = 'url';

    public const TEXT = 'text';
    public const SELECT = 'select';
    public const BOOL = 'bool';

    /** The handle saved in a form's document, such as `hubspot`. */
    abstract public function handle(): string;

    /** The provider's name, as people know it. */
    abstract public function name(): string;

    /** {@see self::AUTOMATION}, {@see self::ELEMENTS}, {@see self::CRM}, {@see self::EMAIL} or {@see self::PRODUCTIVITY}. */
    abstract public function group(): string;

    /**
     * Sends one submission's mapped answers. Network failures may be thrown: they're tried again.
     */
    abstract public function send(Call $call): Outcome;

    /**
     * Where the provider keeps data, for the "where the data goes" line, such as "United States". Empty when it
     * depends on the customer's account.
     */
    public function region(): string
    {
        return '';
    }

    /** The API version the code is written against, for the integration status screen. */
    public function apiVersion(): string
    {
        return '';
    }

    /** The provider's documentation for setting it up. */
    public function docsUrl(): string
    {
        return '';
    }

    /**
     * The host the data goes to, for the "where the data goes" line, from the integration's settings as saved
     * (environment variables not yet resolved).
     *
     * @param array<string, mixed> $settings
     */
    public function host(array $settings): string
    {
        return '';
    }

    /**
     * What the integration needs, in order.
     *
     * @return list<array{key: string, label: string, kind: string, required?: bool, help?: string, options?: array<string, string>, default?: mixed, pattern?: string, example?: string, source?: string}>
     */
    public function settings(): array
    {
        return [];
    }

    /**
     * The fields the provider takes, which answers are mapped to.
     *
     * @return list<array{key: string, label: string, required?: bool}>
     */
    public function targets(): array
    {
        return [];
    }

    /** Whether other keys may be typed in, such as a CRM's custom properties. */
    public function customTargets(): bool
    {
        return true;
    }

    /**
     * Whether it sends a message (Slack, Teams) rather than fields: the mapping is then one `message` template.
     */
    public function sendsMessage(): bool
    {
        return false;
    }

    /**
     * Whether, with nothing mapped, it sends every answer (webhooks).
     */
    public function sendsEverything(): bool
    {
        return false;
    }

    /**
     * Problems with settings beyond their kinds, by setting key, such as an address on the wrong host. Settings
     * are as saved: environment variables aren't resolved.
     *
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    public function checkSettings(array $settings): array
    {
        return [];
    }

    /**
     * How answers are put into its message: {@see Placeholders::TEXT}, or {@see Placeholders::MARKDOWN} for chat
     * that renders Markdown, so an answer can't post a disguised link.
     */
    public function messageFormat(): string
    {
        return Placeholders::TEXT;
    }

    /**
     * Whether only admins may add or change it: integrations that create users or entries.
     */
    public function adminOnly(): bool
    {
        return false;
    }

    /**
     * A JSON response's body as an array; empty when it isn't JSON.
     *
     * @return array<mixed>
     */
    protected static function data(ResponseInterface $response): array
    {
        $data = json_decode((string)$response->getBody(), true);
        $response->getBody()->rewind();

        return is_array($data) ? $data : [];
    }

    /**
     * A token endpoint's answer: its data when it holds a token, or the call ends as the answer says (tried again
     * after a 5xx, failed after a refusal).
     *
     * @return array<mixed>
     * @throws Answered
     */
    protected static function tokenData(ResponseInterface $response, string $who, string $key = 'access_token'): array
    {
        $data = self::data($response);
        if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
            return $data;
        }
        $outcome = Outcome::of($response, '', $who);
        if ($outcome->result === Outcome::OK) {
            $outcome = Outcome::fail(Craft::t('quick-forms', '{who} gave no access token: {detail}', ['who' => $who, 'detail' => Outcome::detail($response) ?: '—']), $response->getStatusCode());
        }

        throw new Answered($outcome);
    }

    /**
     * A setting written as a list, such as "12, 15": its items.
     *
     * @return string[]
     */
    protected static function items(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $text) ?: []), static fn(string $item): bool => $item !== ''));
    }

    /**
     * A setting's address must be on one of these hosts, by pattern.
     *
     * @param string[] $patterns Regular expressions matched against the whole host
     */
    protected function hostError(string $url, array $patterns, string $example): ?string
    {
        if (str_starts_with(trim($url), '$')) {
            return null;
        }
        $parts = parse_url(trim($url));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '') {
            return Craft::t('quick-forms', 'Give an address that starts with https://, such as {example}.', ['example' => $example]);
        }
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $host) === 1) {
                return null;
            }
        }

        return Craft::t('quick-forms', 'This address isn’t one of {name}’s. It looks like {example}.', ['name' => $this->name(), 'example' => $example]);
    }
}
