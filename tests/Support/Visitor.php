<?php

namespace wedevstudios\quickforms\tests\Support;

use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * What a person's browser sends with a form: a start stamp from a while ago and a solved proof of work.
 */
final class Visitor
{
    /**
     * The plugin's own posted values, as the front-end core sends them.
     *
     * @param int $age How many seconds ago the visitor started the form
     * @return array<string, string>
     */
    public static function qf(Form $form, int $age = 10): array
    {
        $tokens = Plugin::getInstance()->getTokens();
        $stamp = $tokens->issue($form->uid, time() - $age);

        return ['form' => $form->uid, 'stamp' => $stamp, 'pow' => self::proof(explode('.', $stamp)[1])];
    }

    /**
     * A solved proof of work for a stamp's nonce, as the browser posts it.
     */
    public static function proof(string $nonce, ?int $expires = null): string
    {
        $number = random_int(0, 1000);
        $challenge = Plugin::getInstance()->getTokens()->challenge($nonce, $expires, $number);

        return self::solve($challenge);
    }

    /**
     * Solves a challenge the way the browser does, by trying every number.
     *
     * @param array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string} $challenge
     */
    public static function solve(array $challenge): string
    {
        for ($number = 0; $number <= $challenge['maxnumber']; $number++) {
            if (hash('sha256', $challenge['salt'] . $number) === $challenge['challenge']) {
                return base64_encode(json_encode([
                    'algorithm' => $challenge['algorithm'],
                    'challenge' => $challenge['challenge'],
                    'number' => $number,
                    'salt' => $challenge['salt'],
                    'signature' => $challenge['signature'],
                ], JSON_THROW_ON_ERROR));
            }
        }
        throw new \RuntimeException('No solution.');
    }
}
