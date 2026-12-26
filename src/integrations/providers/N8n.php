<?php

namespace wedevstudios\quickforms\integrations\providers;

/**
 * An n8n "Webhook" node, on n8n's cloud or self-hosted: the signed webhook. A self-hosted n8n on a private network
 * needs `allowPrivateWebhooks` in `config/quick-forms.php`.
 */
final class N8n extends Webhook
{
    public function handle(): string
    {
        return 'n8n';
    }

    public function name(): string
    {
        return 'n8n';
    }

    public function docsUrl(): string
    {
        return 'https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.webhook/';
    }

    protected function example(): string
    {
        return 'https://acme.app.n8n.cloud/webhook/forms';
    }
}
