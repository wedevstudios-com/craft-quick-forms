<?php

namespace wedevstudios\quickforms\integrations;

use Craft;
use Psr\Http\Message\ResponseInterface;

/**
 * How a call to an integration went: done, worth trying again later, failed for good, or stopped because the
 * receiver says it's gone (HTTP 410), which turns the integration off until someone turns it on again.
 */
final class Outcome
{
    public const OK = 'ok';
    public const RETRY = 'retry';
    public const FAIL = 'fail';
    public const STOP = 'stop';

    /**
     * @param string $result {@see self::OK}, {@see self::RETRY}, {@see self::FAIL} or {@see self::STOP}
     * @param string $summary One line for the log, such as "Contact created" or "HubSpot answered 401: …"
     */
    public function __construct(
        public readonly string $result,
        public readonly string $summary,
        public readonly ?int $code = null,
    ) {
    }

    public static function ok(string $summary, ?int $code = null): self
    {
        return new self(self::OK, $summary, $code);
    }

    public static function fail(string $summary, ?int $code = null): self
    {
        return new self(self::FAIL, $summary, $code);
    }

    /**
     * The outcome of an HTTP response: 2xx is done; 408, 425, 429 and 5xx are tried again; 410 stops; any other
     * answer fails, as sending it again wouldn't change it.
     *
     * @param string $done The summary when it worked
     * @param string $who Who answered, such as "HubSpot"
     */
    public static function of(ResponseInterface $response, string $done, string $who): self
    {
        $code = $response->getStatusCode();
        if ($code >= 200 && $code < 300) {
            return self::ok($done, $code);
        }
        $summary = Craft::t('quick-forms', '{who} answered {code}', ['who' => $who, 'code' => $code]);
        $detail = self::detail($response);
        if ($detail !== '') {
            $summary .= ': ' . $detail;
        }
        if ($code === 410) {
            return new self(self::STOP, $summary, $code);
        }
        if (in_array($code, [408, 425, 429], true) || $code >= 500) {
            return new self(self::RETRY, $summary, $code);
        }

        return self::fail($summary, $code);
    }

    /**
     * What a provider said was wrong, from the usual places in a JSON body, in one short line.
     */
    public static function detail(ResponseInterface $response): string
    {
        $body = (string)$response->getBody();
        $response->getBody()->rewind();
        $data = json_decode($body, true);
        $text = '';
        if (is_array($data)) {
            foreach (['message', 'detail', 'error_description', 'title', 'error', 'errors', 'Message', 'msg'] as $key) {
                $value = $data[$key] ?? null;
                if (is_array($value)) {
                    // A list of errors, or one error as an object ({"error": {"code": …, "message": …}}).
                    $value = array_is_list($value) ? ($value[0] ?? null) : $value;
                    $value = is_array($value) ? ($value['message'] ?? $value['detail'] ?? $value['title'] ?? json_encode($value)) : $value;
                }
                if (is_string($value) && trim($value) !== '') {
                    $text = $value;
                    break;
                }
            }
            if ($text === '' && isset($data[0]) && is_array($data[0])) {
                $text = (string)($data[0]['message'] ?? $data[0]['errorCode'] ?? '');
            }
        } elseif (!str_contains($body, '<')) {
            $text = $body;
        }
        $text = trim((string)preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > 160 ? mb_substr($text, 0, 159) . '…' : $text;
    }
}
