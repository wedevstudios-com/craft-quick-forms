<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;

/**
 * A Zapier "Catch Hook": the signed webhook, to an address on hooks.zapier.com.
 */
final class Zapier extends Webhook
{
    public function handle(): string
    {
        return 'zapier';
    }

    public function name(): string
    {
        return 'Zapier';
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function docsUrl(): string
    {
        return 'https://help.zapier.com/hc/en-us/articles/8496288690317';
    }

    protected function checkUrl(string $url): ?string
    {
        return $url === '' ? null : $this->hostError($url, ['/^hooks\.zapier\.com$/'], $this->example());
    }

    protected function example(): string
    {
        return 'https://hooks.zapier.com/hooks/catch/123456/abcdef/';
    }
}
