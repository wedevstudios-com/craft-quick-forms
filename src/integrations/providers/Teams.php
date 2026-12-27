<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;
use wedevstudios\quickforms\services\Placeholders;

/**
 * A message in a Microsoft Teams channel, through a Workflows (Power Automate) webhook, as an Adaptive Card. The
 * workflow's address is a password, so it's only ever an environment variable.
 */
final class Teams extends Provider
{
    /** Hosts of Workflows' webhook addresses. */
    private const HOSTS = ['/\.logic\.azure\.com$/', '/\.environment\.api\.powerplatform\.com$/'];

    public function handle(): string
    {
        return 'teams';
    }

    public function name(): string
    {
        return 'Microsoft Teams';
    }

    public function group(): string
    {
        return self::PRODUCTIVITY;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'your Microsoft 365 region');
    }

    public function apiVersion(): string
    {
        return Craft::t('quick-forms', 'Workflows webhook, Adaptive Card 1.4');
    }

    public function docsUrl(): string
    {
        return 'https://support.microsoft.com/office/create-incoming-webhooks-with-workflows-for-microsoft-teams-8ae491c7-0394-4861-ba59-055e33f75498';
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
            ['key' => 'url', 'label' => Craft::t('quick-forms', 'Workflow address'), 'kind' => self::SECRET, 'required' => true, 'example' => '$TEAMS_WORKFLOW_URL', 'help' => Craft::t('quick-forms', 'The address of a “Post to a channel when a webhook request is received” workflow, in an environment variable: anyone with it can post to the channel.')],
            ['key' => 'message', 'label' => Craft::t('quick-forms', 'Message'), 'kind' => 'template', 'required' => true, 'default' => "{form.name}\n\n{allAnswers}\n\n{submission.url}"],
        ];
    }

    public function messageFormat(): string
    {
        return Placeholders::MARKDOWN;
    }

    public function send(Call $call): Outcome
    {
        $url = $call->setting('url');
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (array_filter(self::HOSTS, static fn(string $pattern): bool => preg_match($pattern, $host) === 1) === []) {
            return Outcome::fail(Craft::t('quick-forms', 'The address in the environment variable isn’t a Teams workflow’s.'));
        }
        $card = [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => [['type' => 'TextBlock', 'text' => (string)($call->payload['message'] ?? ''), 'wrap' => true]],
                ],
            ]],
        ];
        $response = $call->request('POST', $url, ['json' => $card]);

        return Outcome::of($response, Craft::t('quick-forms', 'Message posted'), 'Teams');
    }
}
