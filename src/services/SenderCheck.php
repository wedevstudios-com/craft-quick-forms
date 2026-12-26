<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use DateTime;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\Plugin;

/**
 * Whether mail from an address's domain is likely to arrive: its SPF, DKIM and DMARC records, looked up in DNS,
 * with a verdict in plain words. DKIM keys sit under a selector that only the sending service knows, so the check
 * tries the common ones and those in the plugin's settings; not finding one isn't proof there's none.
 */
class SenderCheck extends Component
{
    public const GOOD = 'good';

    public const FAIR = 'fair';

    public const POOR = 'poor';

    /** Selectors that mail services commonly use. */
    public const SELECTORS = [
        'default', 'google', 'selector1', 'selector2', 'k1', 'k2', 's1', 's2', 'mail', 'dkim', 'smtp',
        'mandrill', 'mxvm', 'pm', 'sendgrid', 'smtpapi', 'em', 'resend', 'mailjet', 'brevo', 'zoho', 'fm1', 'protonmail',
    ];

    /**
     * Answers DNS questions in place of the network, for tests: `fn(string $host): list<string>` gives a host's
     * TXT records.
     *
     * @var (callable(string): list<string>)|null
     */
    public static $resolver = null;

    /**
     * The check for an address's domain, kept for an hour.
     *
     * @return array{domain: string, verdict: string, summary: string, notes: list<string>, spf: ?string, dmarc: ?string, dmarcPolicy: ?string, dkim: list<string>}|null
     *   Null when the address has no domain to look up
     */
    public function check(string $email): ?array
    {
        $domain = strtolower(trim((string)substr($email, (int)strrpos($email, '@') + 1)));
        if (!str_contains($email, '@') || preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) !== 1) {
            return null;
        }
        if (self::$resolver !== null) {
            return $this->lookUp($domain);
        }

        return Compat::remember("sender-check|$domain", function() use ($domain): array {
            Compat::dependOn(['quick-forms:sender-check'], new DateTime('+1 hour'));

            return $this->lookUp($domain);
        }, ['quick-forms:sender-check']);
    }

    /**
     * @return array{domain: string, verdict: string, summary: string, notes: list<string>, spf: ?string, dmarc: ?string, dmarcPolicy: ?string, dkim: list<string>}
     */
    private function lookUp(string $domain): array
    {
        $notes = [];
        $spfRecords = array_values(array_filter($this->txt($domain), static fn(string $record): bool => stripos($record, 'v=spf1') === 0));
        $spf = $spfRecords[0] ?? null;
        $spfOk = false;
        if ($spf === null) {
            $notes[] = Craft::t('quick-forms', '{domain} has no SPF record, so receiving servers can’t tell which servers may send its mail.', ['domain' => $domain]);
        } elseif (count($spfRecords) > 1) {
            $notes[] = Craft::t('quick-forms', '{domain} has more than one SPF record, which makes all of them invalid. Merge them into one.', ['domain' => $domain]);
        } elseif (preg_match('/(^|\s)[+]?all(\s|$)/i', $spf) === 1) {
            $notes[] = Craft::t('quick-forms', 'The SPF record of {domain} ends in “+all”, which lets any server send as it.', ['domain' => $domain]);
        } else {
            $spfOk = true;
        }

        $dmarc = null;
        foreach ($this->txt("_dmarc.$domain") as $record) {
            if (stripos($record, 'v=DMARC1') === 0) {
                $dmarc = $record;
                break;
            }
        }
        $policy = null;
        if ($dmarc !== null && preg_match('/(?:^|;)\s*p\s*=\s*(none|quarantine|reject)/i', $dmarc, $match) === 1) {
            $policy = strtolower($match[1]);
        }
        if ($dmarc === null) {
            $notes[] = Craft::t('quick-forms', '{domain} has no DMARC record. Gmail and Yahoo ask bulk senders for one, and other providers trust mail more with it.', ['domain' => $domain]);
        } elseif ($policy === 'none') {
            $notes[] = Craft::t('quick-forms', 'The DMARC policy of {domain} is “none”: it reports, but doesn’t ask servers to refuse forged mail.', ['domain' => $domain]);
        }

        $selectors = array_values(array_unique(array_merge(
            Notifications::entries(Plugin::getInstance()->getSettings()->dkimSelectors),
            self::SELECTORS,
        )));
        $dkim = [];
        foreach ($selectors as $selector) {
            foreach ($this->txt("$selector._domainkey.$domain") as $record) {
                if (preg_match('/(^|;)\s*p\s*=\s*[A-Za-z0-9+\/]/', $record) === 1) {
                    $dkim[] = $selector;
                    break;
                }
            }
        }
        if ($dkim === []) {
            $notes[] = Craft::t('quick-forms', 'No DKIM key was found for {domain} under the usual names. If your mail service signs mail, add its selector in the plugin’s settings so this check can find it.', ['domain' => $domain]);
        }

        $verdict = match (true) {
            $spfOk && $dmarc !== null && $dkim !== [] && $policy !== 'none' => self::GOOD,
            $spfOk && $dmarc !== null => self::FAIR,
            default => self::POOR,
        };
        $summary = match ($verdict) {
            self::GOOD => Craft::t('quick-forms', 'Mail from {domain} should arrive: it has SPF, DKIM and DMARC.', ['domain' => $domain]),
            self::FAIR => Craft::t('quick-forms', 'Mail from {domain} will mostly arrive, but some may go to spam.', ['domain' => $domain]),
            default => Craft::t('quick-forms', 'Mail from {domain} may go to spam or be refused.', ['domain' => $domain]),
        };

        return [
            'domain' => $domain,
            'verdict' => $verdict,
            'summary' => $summary,
            'notes' => $notes,
            'spf' => $spf,
            'dmarc' => $dmarc,
            'dmarcPolicy' => $policy,
            'dkim' => $dkim,
        ];
    }

    /**
     * A host's TXT records, each as one string.
     *
     * @return list<string>
     */
    private function txt(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $records = @dns_get_record($host, DNS_TXT);
        if (!is_array($records)) {
            return [];
        }
        $texts = [];
        foreach ($records as $record) {
            if (isset($record['entries']) && is_array($record['entries'])) {
                $texts[] = implode('', $record['entries']);
            } elseif (isset($record['txt'])) {
                $texts[] = (string)$record['txt'];
            }
        }

        return $texts;
    }
}
