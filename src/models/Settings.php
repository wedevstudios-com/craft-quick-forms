<?php

namespace wedevstudios\quickforms\models;

use craft\base\Model;
use wedevstudios\quickforms\ai\HttpGenerator;

/**
 * Quick Forms' settings, kept in project config under `plugins.quick-forms.settings`. A site can fix any of
 * them in `config/quick-forms.php` (`config/craft/quick-forms.php` on Craft 6).
 */
final class Settings extends Model
{
    /** How long submissions are kept by default, in days. Every form gets its own period when it's created. */
    public int $defaultRetentionDays = 365;

    /**
     * The environment variable with the key for encrypted fields. Only a reference is kept here, never the key: the
     * key itself must not be in project config.
     */
    public string $encryptionKey = '$QF_ENCRYPTION_KEY';

    /** The environment variable with earlier keys, comma-separated, still read until `rotate-key` has run. */
    public string $previousEncryptionKeys = '$QF_ENCRYPTION_KEY_PREVIOUS';

    /** What happens to a user's submissions when their account is deleted: `keep` them without the link, or `delete`. */
    public string $deletedUserSubmissions = 'keep';

    /** Whether submissions record the visitor's IP address. Off by default: an IP address is personal data. */
    public bool $storeIpAddresses = false;

    /** The theme forms use unless a template asks for another: `plain`, `tailwind` or `bootstrap`. */
    public string $theme = 'plain';

    /** Whether the plain theme brings its own stylesheet. Off for sites that style the `qf-` classes themselves. */
    public bool $includeCss = true;

    /** How long the spam folder keeps what it caught, in days. */
    public int $spamRetentionDays = 30;

    /** Words and phrases that make a post spam, one per line, matched as whole words in any case. */
    public string $blockedWords = '';

    /** Email addresses that make a post spam, one per line. */
    public string $blockedEmails = '';

    /** Domains (and their subdomains) that make a post spam, in an email address or a link. One per line. */
    public string $blockedDomains = '';

    /** IP addresses and ranges (`203.0.113.0/24`) whose posts are spam, one per line. */
    public string $blockedIps = '';

    /** The most links a post may have in all its answers; 0 for no limit. */
    public int $maxLinks = 3;

    /** Whether names and other short answers that look like random letters make a post spam. */
    public bool $detectGibberish = true;

    /** Captchas wait until the site calls `QuickForms.consent()` (after its cookie banner), instead of loading on the visitor's first interaction with a form. */
    public bool $captchaAfterConsent = false;

    // The optional services' keys. Each can be an environment variable reference, such as `$TURNSTILE_SECRET`.
    public string $turnstileSiteKey = '';
    public string $turnstileSecretKey = '';
    public string $recaptchaSiteKey = '';
    public string $recaptchaSecretKey = '';
    /** The lowest reCAPTCHA v3 score that passes, from 0 (a bot) to 1 (a person). */
    public float $recaptchaMinScore = 0.5;
    public string $hcaptchaSiteKey = '';
    public string $hcaptchaSecretKey = '';
    public string $friendlyCaptchaSiteKey = '';
    public string $friendlyCaptchaApiKey = '';
    public string $akismetApiKey = '';
    public string $cleantalkApiKey = '';
    public string $oopspamApiKey = '';

    /** The UID of the volume uploads go to: one whose files have no public URLs. None until an admin chooses one. */
    public string $uploadVolume = '';

    /** Whether upload fields may take SVG images, which can hold scripts. They're cleaned when they do. */
    public bool $allowSvgUploads = false;

    /**
     * A ClamAV daemon that checks each upload, as `tcp://host:port` or `unix:///path/to/clamd.sock`, or an
     * environment variable that holds one. None by default.
     */
    public string $virusScanner = '';

    /** What happens to an upload when the virus scanner can't be reached: `refuse` it, or `accept` it unchecked. */
    public string $whenScannerFails = 'refuse';

    /** How many hours an upload waits for its form to be sent before it's deleted. Saved answers keep theirs longer. */
    public int $pendingUploadHours = 24;

    /** Emails like a confirmation, to an address a visitor gave, at most this many an hour to one address. */
    public int $confirmationsPerAddress = 3;

    /** And at most this many an hour from one connection. */
    public int $confirmationsPerIp = 10;

    /** Megabytes of attachments one email can take, in all. */
    public float $attachmentLimit = 10;

    /** Who gets alerts when an email fails, and the daily digest: addresses or an environment variable. */
    public string $alertRecipients = '';

    /** Whether the people who get alerts also get a digest each morning. */
    public bool $sendDigest = false;

    /** DKIM selectors to look for in the sender-domain check, besides the common ones. */
    public string $dkimSelectors = '';

    /**
     * Whether webhooks may call addresses on private networks, and plain HTTP: for a local n8n or a test receiver.
     * Only in `config/quick-forms.php`, never on the settings screen.
     */
    public bool $allowPrivateWebhooks = false;

    /**
     * Payment providers, by handle (`stripe`, `paypal`, `mollie`, `square`): `enabled`, and each provider's settings
     * ({@see \wedevstudios\quickforms\payments\Gateway::settingFields()}), whose secrets are environment variable
     * references.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $gateways = [];

    /** Against card testing: payments one connection can start in an hour. */
    public int $paymentsPerIp = 5;

    /** And payment pages one form can open in an hour, from everyone. */
    public int $paymentsPerForm = 100;

    /** Whether AI assistants on Craft's MCP server may make and change forms, as far as their user may. */
    public bool $mcpWriteTools = false;

    /** Whether AI assistants may read submissions' answers (never those of encrypted fields). */
    public bool $mcpAnswers = false;

    /** Whether people with the permission may use AI: building, translating and summarizing, and screening. */
    public bool $aiEnabled = false;

    /** Who answers on Craft 5, one of {@see HttpGenerator::PROVIDERS}. Craft 6 has AI settings of its own. */
    public string $aiProvider = '';

    /** The address of the API of a service that isn't in the list. */
    public string $aiUrl = '';

    /** The environment variable that has the key. */
    public string $aiKey = '$QUICK_FORMS_AI_KEY';

    /** The model's name, as the service calls it. */
    public string $aiModel = '';

    /** How often each user can ask in a day, and everyone of a site (visitors' screenings too) in a month. */
    public int $aiUserLimit = 50;
    public int $aiSiteLimit = 2000;

    /** How many people must have answered a field before its answers are summarized. */
    public int $aiSummaryMinimum = 10;

    /**
     * The settings only admins may change: they send data to services outside the site, or name environment
     * variables, whose values a key that's shown on the site's pages would give away.
     */
    public const ADMIN_ONLY = [
        'aiEnabled', 'aiProvider', 'aiUrl', 'aiKey', 'aiModel', 'aiUserLimit', 'aiSiteLimit', 'aiSummaryMinimum',
        'mcpWriteTools', 'mcpAnswers', 'virusScanner', 'whenScannerFails', 'encryptionKey', 'previousEncryptionKeys',
        ...self::KEYS,
    ];

    /** Settings that are never taken from the settings screen, only from `config/quick-forms.php`. */
    public const CONFIG_ONLY = ['allowPrivateWebhooks'];

    /** The settings that are keys, which the settings screen shows as environment variable fields. */
    public const KEYS = [
        'turnstileSiteKey', 'turnstileSecretKey', 'recaptchaSiteKey', 'recaptchaSecretKey', 'hcaptchaSiteKey',
        'hcaptchaSecretKey', 'friendlyCaptchaSiteKey', 'friendlyCaptchaApiKey', 'akismetApiKey', 'cleantalkApiKey',
        'oopspamApiKey',
    ];

    /** The settings that are lists, one entry per line. */
    public const LISTS = ['blockedWords', 'blockedEmails', 'blockedDomains', 'blockedIps'];

    protected function defineRules(): array
    {
        return [
            [['defaultRetentionDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['spamRetentionDays'], 'integer', 'min' => 1, 'max' => 365],
            [['maxLinks'], 'integer', 'min' => 0, 'max' => 1000],
            [['recaptchaMinScore'], 'number', 'min' => 0, 'max' => 1],
            [['storeIpAddresses', 'includeCss', 'detectGibberish', 'captchaAfterConsent', 'allowSvgUploads'], 'boolean'],
            [['pendingUploadHours'], 'integer', 'min' => 1, 'max' => 720],
            [['confirmationsPerAddress', 'confirmationsPerIp'], 'integer', 'min' => 1, 'max' => 1000],
            [['paymentsPerIp'], 'integer', 'min' => 1, 'max' => 100],
            [['paymentsPerForm'], 'integer', 'min' => 1, 'max' => 100000],
            [['gateways'], 'validateGateways'],
            [['encryptionKey'], 'required'],
            [['encryptionKey', 'previousEncryptionKeys'], 'match', 'pattern' => '/^(\$[A-Z_][A-Z0-9_]*)?$/', 'message' => \Craft::t('quick-forms', 'Use an environment variable, such as {example}, so the key isn’t stored in project config.', ['example' => '$QF_ENCRYPTION_KEY'])],
            [['deletedUserSubmissions'], 'in', 'range' => ['keep', 'delete']],
            [['attachmentLimit'], 'number', 'min' => 0.1, 'max' => 50],
            [['sendDigest', 'mcpWriteTools', 'mcpAnswers', 'aiEnabled'], 'boolean'],
            [['aiProvider'], 'in', 'range' => ['', ...HttpGenerator::PROVIDERS]],
            [['aiKey'], 'match', 'pattern' => '/^\$\w+$/', 'message' => \Craft::t('quick-forms', 'Enter the name of an environment variable, such as {example}. The key itself would end up in your project config files.', ['example' => '$QUICK_FORMS_AI_KEY'])],
            [['aiUrl', 'aiModel'], 'string', 'max' => 200],
            [['aiUrl'], 'match', 'pattern' => '#^(https://[a-z0-9-]+(\.[a-z0-9-]+)+(:\d+)?(/[^\s?\#]*)?)?$#i', 'message' => \Craft::t('quick-forms', 'Enter an address that starts with https://, such as {example}.', ['example' => 'https://ai.example.com/v1'])],
            [['aiUrl'], 'required', 'when' => static fn(self $model): bool => $model->aiProvider === HttpGenerator::COMPATIBLE],
            [['aiUserLimit', 'aiSiteLimit'], 'integer', 'min' => 1, 'max' => 1000000],
            [['aiSummaryMinimum'], 'integer', 'min' => 3, 'max' => 10000],
            [['alertRecipients'], 'string', 'max' => 1000],
            [['alertRecipients'], 'validateRecipients'],
            [['dkimSelectors'], 'match', 'pattern' => '/^[A-Za-z0-9._\-\s,]*$/', 'message' => \Craft::t('quick-forms', 'Give selectors separated by commas, such as {example}.', ['example' => 's1, mail'])],
            [['dkimSelectors'], 'string', 'max' => 500],
            [['whenScannerFails'], 'in', 'range' => ['refuse', 'accept']],
            [['uploadVolume'], 'validateUploadVolume'],
            [['virusScanner'], 'validateScanner'],
            [['theme'], 'in', 'range' => ['plain', 'tailwind', 'bootstrap']],
            [self::LISTS, 'string', 'max' => 65000],
            [self::KEYS, 'string', 'max' => 500],
            [self::KEYS, 'validateKey'],
        ];
    }

    /**
     * Each provider's settings are text, a lightswitch's a boolean, and its secrets environment variable references,
     * so no key is kept in project config.
     */
    public function validateGateways(string $attribute): void
    {
        foreach ($this->gateways as $handle => $config) {
            $class = \wedevstudios\quickforms\Plugin::getInstance()?->getPayments()->types()[$handle] ?? null;
            if ($class === null || !is_array($config)) {
                $this->addError($attribute, \Craft::t('quick-forms', 'There’s no payment provider “{handle}”.', ['handle' => (string)$handle]));
                continue;
            }
            foreach ($class::settingFields() as $name => $field) {
                $value = $config[$name] ?? '';
                if (($field['secret'] ?? false) && is_string($value) && $value !== '' && preg_match('/^\$[A-Z_][A-Z0-9_]*$/', $value) !== 1) {
                    $this->addError("gateways.$handle.$name", \Craft::t('quick-forms', 'Use an environment variable, such as {example}, so the secret isn’t stored in project config.', ['example' => '$' . strtoupper($handle) . '_' . strtoupper(preg_replace('/(?<!^)[A-Z]/', '_$0', $name) ?? $name)]));
                }
            }
        }
    }

    /**
     * Uploads may only go to a volume whose files have no public URLs: anything else would let anyone who guesses a
     * file's address download what visitors sent.
     */
    public function validateUploadVolume(string $attribute): void
    {
        if ($this->uploadVolume === '') {
            return;
        }
        $volume = \Craft::$app->getVolumes()->getVolumeByUid($this->uploadVolume);
        if ($volume === null) {
            $this->addError($attribute, \Craft::t('quick-forms', 'That volume doesn’t exist.'));
        } elseif (\wedevstudios\quickforms\helpers\Compat::volumeHasUrls($volume)) {
            $this->addError($attribute, \Craft::t('quick-forms', 'Files in that volume have public URLs. Choose a volume without them, so only people who may see submissions can download what visitors upload.'));
        }
    }

    /**
     * Addresses, separated by commas, or an environment variable that holds them.
     */
    public function validateRecipients(string $attribute): void
    {
        foreach (\wedevstudios\quickforms\services\Notifications::entries((string)$this->$attribute) as $entry) {
            if (preg_match('/^\$[A-Z_][A-Z0-9_]*$/', $entry) !== 1 && filter_var($entry, FILTER_VALIDATE_EMAIL) === false) {
                $this->addError($attribute, \Craft::t('quick-forms', '“{entry}” isn’t an email address.', ['entry' => mb_substr($entry, 0, 100)]));

                return;
            }
        }
    }

    /**
     * The scanner's address: a TCP or Unix socket of clamd, or an environment variable that holds one.
     */
    public function validateScanner(string $attribute): void
    {
        $value = trim($this->virusScanner);
        if ($value === '' || preg_match('/^\$[A-Z_][A-Z0-9_]*$/', $value) === 1) {
            return;
        }
        if (preg_match('~^(tcp://[A-Za-z0-9.\-\[\]:]+:\d{1,5}|unix:///\S+)$~', $value) !== 1) {
            $this->addError($attribute, \Craft::t('quick-forms', 'Give clamd’s address as {tcp} or {unix}, or an environment variable that holds it.', ['tcp' => 'tcp://127.0.0.1:3310', 'unix' => 'unix:///var/run/clamav/clamd.ctl']));
        }
    }

    /**
     * Secret keys belong in environment variables, not in project config, which is committed: a secret must be a
     * reference like `$TURNSTILE_SECRET`. Site keys are public and may be written out.
     */
    public function validateKey(string $attribute): void
    {
        $value = trim((string)$this->$attribute);
        $secret = !str_ends_with($attribute, 'SiteKey');
        if ($value !== '' && $secret && preg_match('/^\$[A-Z_][A-Z0-9_]*$/', $value) !== 1) {
            $this->addError($attribute, \Craft::t('quick-forms', 'Use an environment variable, such as {example}, so the secret isn’t stored in project config.', ['example' => '$' . strtoupper(preg_replace('/(?<!^)[A-Z]/', '_$0', $attribute) ?? $attribute)]));
        }
    }
}
