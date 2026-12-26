<?php

namespace wedevstudios\quickforms\services;

use craft\base\Component;
use wedevstudios\quickforms\helpers\Compat;

/**
 * Signed values the plugin gives visitors and checks when they come back.
 *
 * A start token says when a visitor started a form and carries a random nonce. It comes from the context endpoint,
 * never from the cached page, and is signed with the site's key and bound to the form, so it can't be made up or
 * moved to another form. The time trap reads its time; the nonce makes a post single-use.
 *
 * The proof of work is ALTCHA's: the browser finds the number that, appended to a salt, hashes (SHA-256) to the
 * challenge. The salt carries the token's nonce and an expiry, and the challenge is signed, so a solution only
 * counts for that token, once.
 */
final class Tokens extends Component
{
    /** How long a start token stays good, in seconds: a day, for visitors who leave a tab open. */
    public const MAX_AGE = 86400;

    /** The largest number a proof of work hides: about a second of hashing in a browser, on average. */
    public const PROOF_MAX = 50000;

    /** How far ahead of the server's clock a token may be, in seconds, for servers whose clocks differ. */
    private const CLOCK_SKEW = 60;

    /**
     * A start token for a form: the time, a nonce, and a signature over the form, the time and the nonce.
     */
    public function issue(string $formUid, ?int $time = null, ?string $nonce = null): string
    {
        $time ??= time();
        $nonce ??= self::base64Url(random_bytes(16));

        return "$time.$nonce." . $this->sign("start|$formUid|$time|$nonce");
    }

    /**
     * What a start token says, if it's valid for the form: `ok` with its time and nonce, `stale` for a good token
     * older than {@see MAX_AGE}, or `invalid` for anything else (made up, changed, or another form's).
     *
     * @return array{status: 'ok'|'stale'|'invalid', time: int, nonce: string}
     */
    public function verify(mixed $token, string $formUid): array
    {
        $invalid = ['status' => 'invalid', 'time' => 0, 'nonce' => ''];
        if (!is_string($token) || preg_match('/^(\d{1,12})\.([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/', $token, $match) !== 1) {
            return $invalid;
        }
        [, $time, $nonce, $signature] = $match;
        $time = (int)$time;
        if ($time > time() + self::CLOCK_SKEW || !hash_equals($this->sign("start|$formUid|$time|$nonce"), $signature)) {
            return $invalid;
        }

        return ['status' => $time < time() - self::MAX_AGE ? 'stale' : 'ok', 'time' => $time, 'nonce' => $nonce];
    }

    /**
     * An ALTCHA challenge for a token's nonce. `$number` is for tests, which need to know the answer.
     *
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public function challenge(string $nonce, ?int $expires = null, ?int $number = null): array
    {
        $salt = 'qf.' . $nonce . '?expires=' . ($expires ?? time() + self::MAX_AGE);
        $challenge = hash('sha256', $salt . ($number ?? random_int(0, self::PROOF_MAX)));

        return [
            'algorithm' => 'SHA-256',
            'challenge' => $challenge,
            'maxnumber' => self::PROOF_MAX,
            'salt' => $salt,
            'signature' => hash_hmac('sha256', $challenge, $this->key('proof')),
        ];
    }

    /**
     * Whether a proof of work (ALTCHA's payload: base64 of JSON with the algorithm, challenge, number, salt and
     * signature) solves a challenge this site made for the nonce, before it expired.
     */
    public function verifyProof(mixed $payload, string $nonce): bool
    {
        if (!is_string($payload) || $payload === '' || strlen($payload) > 1000 || $nonce === '') {
            return false;
        }
        $decoded = base64_decode($payload, true);
        $proof = is_string($decoded) ? json_decode($decoded, true) : null;
        if (!is_array($proof)) {
            return false;
        }
        $algorithm = $proof['algorithm'] ?? null;
        $challenge = $proof['challenge'] ?? null;
        $number = $proof['number'] ?? null;
        $salt = $proof['salt'] ?? null;
        $signature = $proof['signature'] ?? null;
        if ($algorithm !== 'SHA-256' || !is_string($challenge) || !is_int($number) || !is_string($salt) || !is_string($signature)) {
            return false;
        }
        if ($number < 0 || $number > self::PROOF_MAX || preg_match('/^qf\.' . preg_quote($nonce, '/') . '\?expires=(\d{1,12})$/', $salt, $match) !== 1) {
            return false;
        }
        if ((int)$match[1] < time()) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $challenge, $this->key('proof')), $signature)
            && hash_equals($challenge, hash('sha256', $salt . $number));
    }

    /**
     * A one-way, keyed hash of a value such as an IP address, for counting without keeping the value.
     */
    public function fingerprint(string $value): string
    {
        return substr(hash_hmac('sha256', $value, $this->key('fingerprint')), 0, 32);
    }

    private function sign(string $data): string
    {
        return self::base64Url(hash_hmac('sha256', $data, $this->key('tokens'), true));
    }

    private function key(string $purpose): string
    {
        return hash_hmac('sha256', "quick-forms $purpose", Compat::siteSecret(), true);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
