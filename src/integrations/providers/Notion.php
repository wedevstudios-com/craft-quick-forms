<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Adds a page to a Notion database. Each mapped property is written as its type in the database (title, text,
 * email, number, select and so on), which is read from Notion and kept for ten minutes.
 */
final class Notion extends Provider
{
    public const VERSION = '2022-06-28';
    public const API = 'https://api.notion.com/v1';

    public function handle(): string
    {
        return 'notion';
    }

    public function name(): string
    {
        return 'Notion';
    }

    public function group(): string
    {
        return self::PRODUCTIVITY;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function apiVersion(): string
    {
        return 'API version ' . self::VERSION;
    }

    public function docsUrl(): string
    {
        return 'https://developers.notion.com/reference/post-page';
    }

    public function host(array $settings): string
    {
        return 'api.notion.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'token', 'label' => Craft::t('quick-forms', 'Integration secret'), 'kind' => self::SECRET, 'required' => true, 'example' => '$NOTION_TOKEN', 'help' => Craft::t('quick-forms', 'An internal integration’s secret. Share the database with the integration.')],
            ['key' => 'database', 'label' => Craft::t('quick-forms', 'Database ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}$/i', 'example' => '668d797c76fa49349b05ad288df2d136'],
        ];
    }

    public function send(Call $call): Outcome
    {
        $headers = ['Authorization' => 'Bearer ' . $call->setting('token'), 'Notion-Version' => self::VERSION];
        $database = $call->setting('database');
        $cacheKey = "notion-schema|$call->integrationUid|$database";
        $types = Compat::cacheGet($cacheKey);
        if (!is_array($types)) {
            $response = $call->request('GET', self::API . '/databases/' . rawurlencode($database), ['headers' => $headers]);
            if ($response->getStatusCode() !== 200) {
                return Outcome::of($response, '', 'Notion');
            }
            $types = [];
            foreach (self::data($response)['properties'] ?? [] as $name => $property) {
                $types[(string)$name] = (string)($property['type'] ?? '');
            }
            Compat::cacheSet($cacheKey, $types, 600);
        }
        $properties = [];
        foreach ($call->fields as $name => $value) {
            if (!isset($types[$name])) {
                Compat::cacheSet($cacheKey, null, 0);

                return Outcome::fail(Craft::t('quick-forms', 'The Notion database has no property “{name}”.', ['name' => $name]));
            }
            $property = self::property($types[$name], $value);
            if ($property !== null) {
                $properties[$name] = $property;
            }
        }
        $response = $call->request('POST', self::API . '/pages', ['headers' => $headers, 'json' => [
            'parent' => ['database_id' => $database],
            'properties' => $properties === [] ? new \stdClass() : $properties,
        ]]);
        $call->progress['id'] = self::data($response)['id'] ?? null;

        return Outcome::of($response, Craft::t('quick-forms', 'Page created'), 'Notion');
    }

    /**
     * A property's value as Notion takes it for its type; null to leave it out.
     *
     * @return array<string, mixed>|null
     */
    public static function property(string $type, string $value): ?array
    {
        $text = static fn(string $value): array => array_map(static fn(string $chunk): array => ['text' => ['content' => $chunk]], mb_str_split($value, 2000) ?: []);

        return match ($type) {
            'title' => ['title' => $text($value)],
            'rich_text' => ['rich_text' => $text($value)],
            'email' => $value !== '' ? ['email' => $value] : null,
            'phone_number' => $value !== '' ? ['phone_number' => $value] : null,
            'url' => $value !== '' ? ['url' => $value] : null,
            'number' => is_numeric($value) ? ['number' => $value + 0] : null,
            'checkbox' => ['checkbox' => !in_array(strtolower(trim($value)), ['', '0', 'false', 'no'], true)],
            'select' => $value !== '' ? ['select' => ['name' => mb_substr(str_replace(',', ' ', $value), 0, 100)]] : null,
            'multi_select' => ['multi_select' => array_map(static fn(string $item): array => ['name' => mb_substr($item, 0, 100)], array_values(array_filter(array_map('trim', explode(',', $value)))))],
            'date' => $value !== '' ? ['date' => ['start' => $value]] : null,
            default => null,
        };
    }
}
