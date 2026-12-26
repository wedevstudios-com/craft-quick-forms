<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Adds a row to a Google Sheet, through the customer's own service account, which the sheet is shared with. No
 * Google app or verification is involved. Values go in as text (`RAW`), so an answer is never read as a formula.
 */
final class GoogleSheets extends Provider
{
    public const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';
    public const TOKEN = 'https://oauth2.googleapis.com/token';

    public function handle(): string
    {
        return 'googlesheets';
    }

    public function name(): string
    {
        return 'Google Sheets';
    }

    public function group(): string
    {
        return self::PRODUCTIVITY;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'Google’s data centres');
    }

    public function apiVersion(): string
    {
        return 'Sheets API v4';
    }

    public function docsUrl(): string
    {
        return 'https://developers.google.com/identity/protocols/oauth2/service-account';
    }

    public function host(array $settings): string
    {
        return 'sheets.googleapis.com';
    }

    public function sendsEverything(): bool
    {
        return true;
    }

    public function settings(): array
    {
        return [
            ['key' => 'key', 'label' => Craft::t('quick-forms', 'Service account key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$GOOGLE_SERVICE_ACCOUNT', 'help' => Craft::t('quick-forms', 'The service account’s JSON key, or the same in base64, in an environment variable. Share the sheet with the service account’s address as an editor.')],
            ['key' => 'spreadsheet', 'label' => Craft::t('quick-forms', 'Spreadsheet ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[A-Za-z0-9_-]{20,}$/', 'example' => '1BxiMVs0XRA5nFMdKvBdBZjgmUUqptlbs74OgvE2upms', 'help' => Craft::t('quick-forms', 'The long ID in the sheet’s address.')],
            ['key' => 'sheet', 'label' => Craft::t('quick-forms', 'Sheet'), 'kind' => self::TEXT, 'default' => 'Sheet1'],
        ];
    }

    public function send(Call $call): Outcome
    {
        $key = self::serviceAccount($call->setting('key'));
        if ($key === null) {
            return Outcome::fail(Craft::t('quick-forms', 'The service account key isn’t a JSON key with a client_email and a private_key.'));
        }
        [$token] = $call->token(function() use ($call, $key): array {
            $response = $call->request('POST', self::TOKEN, ['form_params' => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => self::assertion($key['client_email'], $key['private_key'], time()),
            ]]);
            $data = self::tokenData($response, 'Google');

            return [$data['access_token'], (int)($data['expires_in'] ?? 3600)];
        });
        if ($call->fields !== []) {
            $row = array_values($call->fields);
        } else {
            $row = [(string)($call->payload['submission']['dateCreated'] ?? '')];
            foreach ($call->payload['answers'] ?? [] as $value) {
                $row[] = is_array($value) ? implode(', ', array_map('strval', array_filter($value, 'is_scalar'))) : (string)$value;
            }
        }
        $sheet = $call->setting('sheet') ?: 'Sheet1';
        $range = "'" . str_replace("'", "''", $sheet) . "'!A1";
        $response = $call->request('POST', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($call->setting('spreadsheet')) . '/values/' . rawurlencode($range) . ':append', [
            'headers' => ['Authorization' => "Bearer $token"],
            'query' => ['valueInputOption' => 'RAW', 'insertDataOption' => 'INSERT_ROWS'],
            'json' => ['majorDimension' => 'ROWS', 'values' => [$row]],
        ]);
        if ($response->getStatusCode() === 401) {
            $call->forgetToken();

            return new Outcome(Outcome::RETRY, Craft::t('quick-forms', 'The token expired; trying again.'), 401);
        }
        $updated = (string)(self::data($response)['updates']['updatedRange'] ?? '');

        return Outcome::of($response, $updated !== '' ? Craft::t('quick-forms', 'Row added: {range}', ['range' => $updated]) : Craft::t('quick-forms', 'Row added'), 'Google');
    }

    /**
     * A service account's JSON key, given as JSON or base64 of it.
     *
     * @return array{client_email: string, private_key: string}|null
     */
    public static function serviceAccount(string $value): ?array
    {
        $json = json_decode($value, true);
        if (!is_array($json)) {
            $decoded = base64_decode($value, true);
            $json = $decoded !== false ? json_decode($decoded, true) : null;
        }
        if (!is_array($json) || !is_string($json['client_email'] ?? null) || !is_string($json['private_key'] ?? null)) {
            return null;
        }

        return ['client_email' => $json['client_email'], 'private_key' => $json['private_key']];
    }

    /**
     * A signed JWT that asks Google for a token for the service account (RS256).
     */
    public static function assertion(string $email, string $privateKey, int $now): string
    {
        $encode = static fn(string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)) . '.' . $encode(json_encode([
            'iss' => $email,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException(Craft::t('quick-forms', 'The service account’s private key couldn’t sign the request.'));
        }

        return $unsigned . '.' . $encode($signature);
    }
}
