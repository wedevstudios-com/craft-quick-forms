<?php

namespace wedevstudios\quickforms\integrations\providers;

use Craft;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;

/**
 * Adds or updates a member of a Mailchimp audience, by email, with double opt-in by default, and tags them.
 */
final class Mailchimp extends Provider
{
    public function handle(): string
    {
        return 'mailchimp';
    }

    public function name(): string
    {
        return 'Mailchimp';
    }

    public function group(): string
    {
        return self::EMAIL;
    }

    public function region(): string
    {
        return Craft::t('quick-forms', 'United States');
    }

    public function apiVersion(): string
    {
        return 'Marketing API 3.0';
    }

    public function docsUrl(): string
    {
        return 'https://mailchimp.com/developer/marketing/api/list-members/';
    }

    public function host(array $settings): string
    {
        return 'api.mailchimp.com';
    }

    public function settings(): array
    {
        return [
            ['key' => 'apiKey', 'label' => Craft::t('quick-forms', 'API key'), 'kind' => self::SECRET, 'required' => true, 'example' => '$MAILCHIMP_API_KEY'],
            ['key' => 'audience', 'label' => Craft::t('quick-forms', 'Audience ID'), 'kind' => self::TEXT, 'required' => true, 'pattern' => '/^[a-z0-9]{5,20}$/', 'example' => 'a1b2c3d4e5'],
            ['key' => 'doubleOptIn', 'label' => Craft::t('quick-forms', 'Ask new members to confirm by email (double opt-in)'), 'kind' => self::BOOL, 'default' => true],
            ['key' => 'tags', 'label' => Craft::t('quick-forms', 'Tags'), 'kind' => self::TEXT, 'help' => Craft::t('quick-forms', 'Optional, separated by commas.')],
        ];
    }

    public function targets(): array
    {
        return [
            ['key' => 'email', 'label' => Craft::t('quick-forms', 'Email'), 'required' => true],
            ['key' => 'FNAME', 'label' => Craft::t('quick-forms', 'First name')],
            ['key' => 'LNAME', 'label' => Craft::t('quick-forms', 'Last name')],
            ['key' => 'PHONE', 'label' => Craft::t('quick-forms', 'Phone')],
        ];
    }

    public function send(Call $call): Outcome
    {
        $key = $call->setting('apiKey');
        if (preg_match('/-([a-z]+[0-9]+)$/', $key, $match) !== 1) {
            return Outcome::fail(Craft::t('quick-forms', 'This isn’t a Mailchimp API key: it should end with its data centre, such as -us21.'));
        }
        $email = $call->field('email');
        if ($email === '') {
            return Outcome::fail(Craft::t('quick-forms', 'There’s no email address to add.'));
        }
        $member = "https://{$match[1]}.api.mailchimp.com/3.0/lists/" . rawurlencode($call->setting('audience')) . '/members/' . md5(mb_strtolower($email));
        $auth = ['quickforms', $key];
        $merge = array_filter($call->otherFields(['email']), static fn(string $value): bool => $value !== '');
        $response = $call->request('PUT', $member, ['auth' => $auth, 'json' => [
            'email_address' => $email,
            'status_if_new' => $call->setting('doubleOptIn') !== '' ? 'pending' : 'subscribed',
        ] + ($merge !== [] ? ['merge_fields' => $merge] : [])]);
        if ($response->getStatusCode() >= 300) {
            return Outcome::of($response, '', 'Mailchimp');
        }
        $status = (string)(self::data($response)['status'] ?? '');
        $tags = self::items($call->setting('tags'));
        if ($tags !== []) {
            $tagged = $call->request('POST', "$member/tags", ['auth' => $auth, 'json' => ['tags' => array_map(static fn(string $tag): array => ['name' => $tag, 'status' => 'active'], $tags)]]);
            if ($tagged->getStatusCode() >= 300) {
                return Outcome::of($tagged, '', 'Mailchimp');
            }
        }

        return Outcome::ok(match ($status) {
            'pending' => Craft::t('quick-forms', 'Member added; waiting for them to confirm'),
            'subscribed' => Craft::t('quick-forms', 'Member subscribed'),
            default => Craft::t('quick-forms', 'Member updated ({status})', ['status' => $status]),
        }, $response->getStatusCode());
    }
}
