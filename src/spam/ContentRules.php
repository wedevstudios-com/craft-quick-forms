<?php

namespace wedevstudios\quickforms\spam;

/**
 * The content rules of the built-in spam checks, as plain functions: blocked words, addresses, domains and IP
 * addresses, the number of links, and gibberish. Lists come from the plugin's settings, one entry per line.
 */
final class ContentRules
{
    /** What finds a link in an answer. */
    private const LINK = '~\b(?:https?://|www\.)[^\s<>"\']+~iu';

    /**
     * The entries of a list setting: one per line (commas work too), trimmed, lowercased, without duplicates.
     *
     * @return string[]
     */
    public static function entries(string $list): array
    {
        $entries = [];
        foreach (preg_split('/[\r\n,]+/', $list) ?: [] as $entry) {
            $entry = mb_strtolower(trim($entry));
            if ($entry !== '') {
                $entries[$entry] = true;
            }
        }

        return array_keys($entries);
    }

    /**
     * The first blocked word or phrase in a text, matched as a whole word in any case, or null.
     *
     * @param string[] $words
     */
    public static function blockedWord(string $text, array $words): ?string
    {
        foreach ($words as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu', $text) === 1) {
                return $word;
            }
        }

        return null;
    }

    /**
     * How many links a text has.
     */
    public static function linkCount(string $text): int
    {
        return (int)preg_match_all(self::LINK, $text);
    }

    /**
     * The hosts of the links in a text, lowercased.
     *
     * @return string[]
     */
    public static function linkHosts(string $text): array
    {
        preg_match_all(self::LINK, $text, $matches);
        $hosts = [];
        foreach ($matches[0] as $link) {
            $host = parse_url(str_starts_with(strtolower($link), 'www.') ? "http://$link" : $link, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = mb_strtolower($host);
            }
        }

        return $hosts;
    }

    /**
     * Whether a host is one of the domains, or under one of them.
     *
     * @param string[] $domains
     */
    public static function inDomains(string $host, array $domains): bool
    {
        $host = rtrim(mb_strtolower($host), '.');
        foreach ($domains as $domain) {
            $domain = ltrim($domain, '@.*');
            if ($domain !== '' && ($host === $domain || str_ends_with($host, ".$domain"))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an IP address is in the list: as an address, or in a range like `203.0.113.0/24` or `2001:db8::/32`.
     *
     * @param string[] $entries
     */
    public static function ipBlocked(string $ip, array $entries): bool
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        foreach ($entries as $entry) {
            [$network, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
            $range = @inet_pton($network);
            if ($range === false || strlen($range) !== strlen($address)) {
                continue;
            }
            $bits = $bits === null ? strlen($range) * 8 : (ctype_digit($bits) ? (int)$bits : -1);
            if ($bits < 0 || $bits > strlen($range) * 8) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($address, 0, $bytes) !== substr($range, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($address[$bytes]) & $mask) === (ord($range[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a short answer, such as a name, looks like the random letters bots fill fields with: a word of ten
     * or more Latin letters that changes case at every other letter or more often (four times at least), or has
     * no vowel. Real names (McDonald, DeShawn) change case once or twice. Words with other letters are never
     * gibberish.
     */
    public static function gibberish(string $text): bool
    {
        foreach (preg_split('/[^\p{L}]+/u', $text) ?: [] as $word) {
            if (preg_match('/^[a-zA-Z]{10,}$/', $word) !== 1) {
                continue;
            }
            // Changes of case after the second letter, so a capital first letter doesn't count.
            $switches = 0;
            for ($i = 2, $length = strlen($word); $i < $length; $i++) {
                $switches += ctype_upper($word[$i]) !== ctype_upper($word[$i - 1]) ? 1 : 0;
            }
            if (($switches >= 4 && $switches * 2 >= strlen($word) - 2) || preg_match('/[aeiouyAEIOUY]/', $word) !== 1) {
                return true;
            }
        }

        return false;
    }
}
