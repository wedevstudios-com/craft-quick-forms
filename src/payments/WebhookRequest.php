<?php

namespace wedevstudios\quickforms\payments;

/**
 * A notification as it arrived: the exact bytes of its body, its headers in lower case, and the URL it came to.
 */
final class WebhookRequest
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $rawBody,
        public readonly array $headers,
        public readonly string $url,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
