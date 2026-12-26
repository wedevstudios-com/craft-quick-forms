<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * A message in a Slack channel, through an incoming webhook. The webhook's address is a password, so it's only ever
 * an environment variable. Answers are escaped, so they can't mention a channel or make links.
 */
final class Slack extends Provider
{
    public const HOST = 'hooks.slack.com';

    public function handle(): string
    {
        return 'slack';
    }

    public function name(): string
    {
        return 'Slack';
    }

    public function group(): string
    {
        return self::PRODUCTIVITY;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function apiVersion(): string
    {
        return Craft::t('quick-forms', 'Incoming webhooks');
    }

    public function docsUrl(): string
    {
        return 'https://api.slack.com/messaging/webhooks';
    }

    public function host(array $settings): string
    {
        return self::HOST;
    }

    public function sendsMessage(): bool
    {
        return true;
    }

    public function customTargets(): bool
    {
        return false;
    }

    public function settings(): array
    {
        return [
            ['key' => 'url', 'label' => Craft::t('quick-forms', 'Webhook address'), 'kind' => self::SECRET, 'required' => true, 'example' => '$SLACK_WEBHOOK_URL', 'help' => Craft::t('quick-forms', 'The incoming webhook’s address, https://hooks.slack.com/services/…, in an environment variable: anyone with it can post to the channel.')],
            ['key' => 'message', 'label' => Craft::t('quick-forms', 'Message'), 'kind' => 'template', 'required' => true, 'default' => "{form.name}\n{allAnswers}\n{submission.url}"],
        ];
    }

    public function send(Call $call): Outcome
    {
        $url = $call->setting('url');
        if (strtolower((string)parse_url($url, PHP_URL_HOST)) !== self::HOST) {
            return Outcome::fail(Craft::t('quick-forms', 'The address in the environment variable isn’t a Slack webhook ({example}).', ['example' => 'https://hooks.slack.com/services/…']));
        }
        $text = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string)($call->payload['message'] ?? ''));
        $response = $call->request('POST', $url, ['json' => ['text' => $text, 'unfurl_links' => false, 'unfurl_media' => false]]);

        return Outcome::of($response, Craft::t('quick-forms', 'Message posted'), 'Slack');
    }
}
