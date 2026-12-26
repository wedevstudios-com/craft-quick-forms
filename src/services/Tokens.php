<?php

namespace wedevstudios\quickforms\services;

use craft\base\Component;
use wedevstudios\quickforms\helpers\Compat;

/**
 * Signed values the plugin gives visitors and checks when they come back.
 *
 * A start stamp says when a visitor started a form. It comes from the context endpoint, never from the cached
 * page, and is signed with the site's key and bound to the form, so it can't be made up or moved to another
 * form. Spam checks (the time trap) and public submissions rely on it.
 */
final class Tokens extends Component
{
    /** How far ahead of the server's clock a stamp may be, in seconds, for servers whose clocks differ. */
    private const CLOCK_SKEW = 60;

    /**
     * A start stamp for a form: the time, and a signature over the form and the time.
     */
    public function startStamp(string $formUid, ?int $time = null): string
    {
        $time ??= time();

        return $time . '.' . $this->sign("start|$formUid|$time");
    }

    /**
     * When the visitor started the form, by a stamp from {@see startStamp()}, or null if the stamp isn't valid
     * for this form.
     */
    public function verifyStartStamp(mixed $stamp, string $formUid): ?int
    {
        if (!is_string($stamp) || preg_match('/^(\d{1,12})\.([A-Za-z0-9_-]{43})$/', $stamp, $match) !== 1) {
            return null;
        }
        $time = (int)$match[1];
        if ($time > time() + self::CLOCK_SKEW || !hash_equals($this->sign("start|$formUid|$time"), $match[2])) {
            return null;
        }

        return $time;
    }

    private function sign(string $data): string
    {
        $key = hash_hmac('sha256', 'quick-forms tokens', Compat::siteSecret(), true);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $data, $key, true)), '+/', '-_'), '=');
    }
}
