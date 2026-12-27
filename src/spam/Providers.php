<?php

namespace wedevstudios\quickforms\spam;

use Craft;
use Throwable;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Settings;

/**
 * The optional spam services: four captchas (Cloudflare Turnstile, Google reCAPTCHA v3, hCaptcha, Friendly
 * Captcha) and three content checks (Akismet, CleanTalk, OOPSpam). None is called unless an admin adds its keys
 * and a form uses it. Each is called at a host fixed here, and says what it sends ({@see sends()}). The widgets'
 * scripts load in the browser from `fields/captcha.js`.
 *
 * A check answers true, false, or null when the service can't be asked (no keys, a network error, an error from
 * the service, or reCAPTCHA over its quota): the built-in checks still apply, so the post isn't refused for it.
 */
final class Providers
{
    public const CAPTCHAS = ['turnstile', 'recaptcha', 'hcaptcha', 'friendlycaptcha'];
    public const SERVICES = ['akismet', 'cleantalk', 'oopspam'];

    /** The field each captcha's widget posts its answer in. */
    public const RESPONSE_FIELDS = [
        'turnstile' => 'cf-turnstile-response',
        'recaptcha' => 'g-recaptcha-response',
        'hcaptcha' => 'h-captcha-response',
        'friendlycaptcha' => 'frc-captcha-response',
    ];

    /** reCAPTCHA's documented answer over quota is either an error or this score for everyone. */
    private const RECAPTCHA_OVER_QUOTA_SCORE = 0.9;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * What a service is sent, for the settings screen.
     */
    public static function sends(string $provider): string
    {
        return match ($provider) {
            'turnstile', 'recaptcha', 'hcaptcha' => Craft::t('quick-forms', 'The widget’s answer and the visitor’s IP address. The widget loads the service’s script when the visitor starts the form.'),
            'friendlycaptcha' => Craft::t('quick-forms', 'The widget’s answer. The widget loads the service’s script when the visitor starts the form.'),
            'akismet' => Craft::t('quick-forms', 'The written answers (never encrypted ones), the email address, the IP address and the browser’s name.'),
            'cleantalk', 'oopspam' => Craft::t('quick-forms', 'The written answers (never encrypted ones), the email address and the IP address.'),
            default => '',
        };
    }

    /**
     * Whether a captcha has its keys.
     */
    public function hasCaptcha(string $provider): bool
    {
        [$siteKey, $secret] = $this->captchaKeys($provider);

        return $siteKey !== '' && $secret !== '';
    }

    /**
     * The key the captcha's widget needs in the page, or '' when it isn't set up.
     */
    public function siteKey(string $provider): string
    {
        return $this->hasCaptcha($provider) ? $this->captchaKeys($provider)[0] : '';
    }

    /**
     * Whether a content service has its key.
     */
    public function hasService(string $service): bool
    {
        return $this->serviceKey($service) !== '';
    }

    /**
     * Whether the captcha's answer is good: true, false, or null when the captcha can't be asked.
     *
     * @param array<string, mixed> $input The posted body
     */
    public function verifyCaptcha(string $provider, array $input, ?string $ip): ?bool
    {
        if (!$this->hasCaptcha($provider)) {
            return null;
        }
        [$siteKey, $secret] = $this->captchaKeys($provider);
        $answer = $input[self::RESPONSE_FIELDS[$provider]] ?? null;
        if (!is_string($answer) || $answer === '' || strlen($answer) > 10000) {
            return false;
        }
        $remote = $ip !== null ? ['remoteip' => $ip] : [];

        try {
            return match ($provider) {
                'turnstile' => $this->siteverify('https://challenges.cloudflare.com/turnstile/v0/siteverify', ['secret' => $secret, 'response' => $answer] + $remote),
                'hcaptcha' => $this->siteverify('https://api.hcaptcha.com/siteverify', ['secret' => $secret, 'response' => $answer, 'sitekey' => $siteKey] + $remote),
                'recaptcha' => $this->recaptcha($secret, $answer, $remote),
                'friendlycaptcha' => $this->friendlyCaptcha($secret, $siteKey, $answer),
                default => null,
            };
        } catch (Throwable $e) {
            Craft::warning("The $provider captcha couldn’t be asked: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /**
     * Whether a content service calls the post spam: true, false, or null when it can't be asked.
     *
     * @param array{text: string, email: string, name: string, ip: string|null, userAgent: string, site: string} $post
     */
    public function isSpam(string $service, array $post): ?bool
    {
        $key = $this->serviceKey($service);
        if ($key === '') {
            return null;
        }

        try {
            return match ($service) {
                'akismet' => $this->akismet($key, $post),
                'cleantalk' => $this->cleantalk($key, $post),
                'oopspam' => $this->oopspam($key, $post),
                default => null,
            };
        } catch (Throwable $e) {
            Craft::warning("$service couldn’t be asked: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /**
     * Turnstile and hCaptcha answer the same way.
     *
     * @param array<string, string> $fields
     */
    private function siteverify(string $url, array $fields): ?bool
    {
        $result = $this->post($url, ['form_params' => $fields]);
        if (!is_array($result) || !isset($result['success'])) {
            return null;
        }
        if ($result['success'] === true) {
            return true;
        }
        $codes = (array)($result['error-codes'] ?? []);

        // Errors on the service's side, or with the site's keys, aren't the visitor's doing.
        return array_intersect($codes, ['internal-error', 'missing-input-secret', 'invalid-input-secret', 'sitekey-secret-mismatch']) !== [] ? null : false;
    }

    /**
     * @param array<string, string> $remote
     */
    private function recaptcha(string $secret, string $answer, array $remote): ?bool
    {
        $result = $this->post('https://www.google.com/recaptcha/api/siteverify', ['form_params' => ['secret' => $secret, 'response' => $answer] + $remote]);
        if (!is_array($result) || !isset($result['success'])) {
            return null;
        }
        if ($result['success'] !== true) {
            $codes = (array)($result['error-codes'] ?? []);

            return array_intersect($codes, ['missing-input-secret', 'invalid-input-secret', 'bad-request']) !== [] ? null : false;
        }
        $score = $result['score'] ?? null;
        if (!is_int($score) && !is_float($score)) {
            return null;
        }
        // Over quota, one of Google's documents says every visitor scores 0.9: that score proves nothing.
        if (abs($score - self::RECAPTCHA_OVER_QUOTA_SCORE) < 0.0001) {
            return null;
        }

        return $score >= $this->settings->recaptchaMinScore;
    }

    private function friendlyCaptcha(string $apiKey, string $siteKey, string $answer): ?bool
    {
        $result = $this->post('https://global.frcapi.com/api/v2/captcha/siteverify', [
            'headers' => ['X-API-Key' => $apiKey],
            'json' => ['response' => $answer, 'sitekey' => $siteKey],
        ]);
        if (!is_array($result) || !isset($result['success'])) {
            return null;
        }
        if ($result['success'] === true) {
            return true;
        }
        $code = is_array($result['error'] ?? null) ? ($result['error']['error_code'] ?? '') : '';

        return in_array($code, ['auth_required', 'auth_invalid', 'sitekey_invalid', 'bad_request'], true) ? null : false;
    }

    /**
     * @param array{text: string, email: string, name: string, ip: string|null, userAgent: string, site: string} $post
     */
    private function akismet(string $key, array $post): ?bool
    {
        $response = Compat::httpClient(['timeout' => 5])->post('https://rest.akismet.com/1.1/comment-check', ['form_params' => array_filter([
            'api_key' => $key,
            'blog' => $post['site'],
            'user_ip' => $post['ip'],
            'user_agent' => $post['userAgent'],
            'comment_type' => 'contact-form',
            'comment_author' => $post['name'],
            'comment_author_email' => $post['email'],
            'comment_content' => $post['text'],
        ], static fn($value) => $value !== null && $value !== '')]);
        $body = trim((string)$response->getBody());

        return match ($body) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    /**
     * @param array{text: string, email: string, name: string, ip: string|null, userAgent: string, site: string} $post
     */
    private function cleantalk(string $key, array $post): ?bool
    {
        $result = $this->post('https://moderate.cleantalk.org/api2.0', ['json' => array_filter([
            'method_name' => 'check_message',
            'auth_key' => $key,
            'sender_email' => $post['email'],
            'sender_nickname' => $post['name'],
            'sender_ip' => $post['ip'],
            'message' => $post['text'],
            'js_on' => 1,
        ], static fn($value) => $value !== null && $value !== '')]);
        if (!is_array($result) || !isset($result['allow']) || !empty($result['errno'])) {
            return null;
        }

        return (int)$result['allow'] !== 1;
    }

    /**
     * @param array{text: string, email: string, name: string, ip: string|null, userAgent: string, site: string} $post
     */
    private function oopspam(string $key, array $post): ?bool
    {
        $result = $this->post('https://api.oopspam.com/v1/spamdetection', [
            'headers' => ['X-Api-Key' => $key],
            'json' => array_filter([
                'content' => $post['text'],
                'email' => $post['email'],
                'senderIP' => $post['ip'],
                'checkForLength' => false,
            ], static fn($value) => $value !== null && $value !== ''),
        ]);
        if (!is_array($result) || !isset($result['Score'])) {
            return null;
        }

        // OOPSpam's scores run from 0 to 6; it calls 3 and above spam.
        return (int)$result['Score'] >= 3;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>|null
     */
    private function post(string $url, array $options): ?array
    {
        $response = Compat::httpClient(['timeout' => 5])->post($url, $options + ['http_errors' => false]);
        if ($response->getStatusCode() >= 500) {
            return null;
        }
        $result = json_decode((string)$response->getBody(), true);

        return is_array($result) ? $result : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function captchaKeys(string $provider): array
    {
        $s = $this->settings;
        [$siteKey, $secret] = match ($provider) {
            'turnstile' => [$s->turnstileSiteKey, $s->turnstileSecretKey],
            'recaptcha' => [$s->recaptchaSiteKey, $s->recaptchaSecretKey],
            'hcaptcha' => [$s->hcaptchaSiteKey, $s->hcaptchaSecretKey],
            'friendlycaptcha' => [$s->friendlyCaptchaSiteKey, $s->friendlyCaptchaApiKey],
            default => ['', ''],
        };

        return [Compat::env($siteKey), Compat::env($secret)];
    }

    private function serviceKey(string $service): string
    {
        $s = $this->settings;

        return Compat::env(match ($service) {
            'akismet' => $s->akismetApiKey,
            'cleantalk' => $s->cleantalkApiKey,
            'oopspam' => $s->oopspamApiKey,
            default => '',
        });
    }
}
