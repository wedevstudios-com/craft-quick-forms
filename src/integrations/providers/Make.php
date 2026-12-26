<?php

namespace wedevstudios\quickforms\integrations\providers;

/**
 * A Make "Custom webhook": the signed webhook, to an address on one of Make's zones (hook.eu1.make.com and so on).
 */
final class Make extends Webhook
{
    public function handle(): string
    {
        return 'make';
    }

    public function name(): string
    {
        return 'Make';
    }

    public function docsUrl(): string
    {
        return 'https://apps.make.com/gateway';
    }

    protected function checkUrl(string $url): ?string
    {
        return $url === '' ? null : $this->hostError($url, ['/^hook\.(eu|us)[0-9]+\.make\.com$/', '/^hook\.integromat\.com$/'], $this->example());
    }

    protected function example(): string
    {
        return 'https://hook.eu1.make.com/abc123';
    }
}
