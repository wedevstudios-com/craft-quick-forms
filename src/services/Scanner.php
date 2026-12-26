<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use wedevstudios\quickforms\Plugin;

/**
 * Checks uploads with a ClamAV daemon (clamd), when the settings name one: the file is streamed to it with
 * `INSTREAM`, so clamd needn't see the site's files. Without a scanner every file is {@see SKIPPED}.
 */
final class Scanner extends Component
{
    public const CLEAN = 'clean';
    public const INFECTED = 'infected';
    public const SKIPPED = 'skipped';
    public const UNAVAILABLE = 'unavailable';

    /** How long to wait for clamd, in seconds. */
    public float $timeout = 15.0;

    /** The scanner's address, with any environment variable read. */
    public function address(): string
    {
        return trim((string)App::parseEnv(Plugin::getInstance()->getSettings()->virusScanner));
    }

    /**
     * Checks a file: {@see CLEAN}, {@see INFECTED}, {@see SKIPPED} (no scanner is set), or {@see UNAVAILABLE}
     * (clamd couldn't be reached, or gave no clear answer).
     */
    public function scan(string $path): string
    {
        $address = $this->address();
        if ($address === '' || str_starts_with($address, '$')) {
            return self::SKIPPED;
        }
        $file = @fopen($path, 'rb');
        $socket = @stream_socket_client($address, $code, $message, $this->timeout);
        if ($socket === false || $file === false) {
            Craft::warning("The virus scanner at $address couldn’t be reached: $message", 'quick-forms');

            return self::UNAVAILABLE;
        }
        stream_set_timeout($socket, (int)ceil($this->timeout));
        try {
            fwrite($socket, "zINSTREAM\0");
            while (!feof($file)) {
                $chunk = (string)fread($file, 8192);
                if ($chunk === '') {
                    break;
                }
                fwrite($socket, pack('N', strlen($chunk)) . $chunk);
            }
            fwrite($socket, pack('N', 0));
            $answer = trim((string)stream_get_contents($socket), "\0\r\n ");
        } finally {
            fclose($socket);
            fclose($file);
        }

        return match (true) {
            str_ends_with($answer, ' FOUND') => self::INFECTED,
            str_ends_with($answer, ': OK') || $answer === 'OK' => self::CLEAN,
            default => $this->unclear($answer),
        };
    }

    /**
     * Whether clamd answers a `PING`.
     */
    public function ping(): bool
    {
        $address = $this->address();
        $socket = $address !== '' ? @stream_socket_client($address, $code, $message, 3.0) : false;
        if ($socket === false) {
            return false;
        }
        fwrite($socket, "zPING\0");
        $answer = trim((string)fread($socket, 64), "\0\r\n ");
        fclose($socket);

        return $answer === 'PONG';
    }

    private function unclear(string $answer): string
    {
        Craft::warning('The virus scanner gave an unclear answer: ' . substr($answer, 0, 200), 'quick-forms');

        return self::UNAVAILABLE;
    }
}
