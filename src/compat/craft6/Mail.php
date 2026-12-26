<?php

namespace wedevstudios\quickforms\compat\craft6;

use CraftCms\Cms\Email\Data\EmailSettings;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail as Mailers;
use Illuminate\Support\HtmlString;

/**
 * Craft 6 only: email through the mailer the site chose in Settings → Email, for the email's site. That is a
 * Laravel mailer, or the `craft-transport` mailer the adapter makes from a Craft 5 transport adapter.
 */
final class Mail
{
    /**
     * @param array{siteId: ?int, from: array<string, string>, to: list<string>, replyTo: ?string, subject: string, html: string, text: string, attachments: list<array{name: string, mimeType: string, content: string}>} $email
     */
    public static function send(array $email): void
    {
        $settings = EmailSettings::fromProjectConfig()->resolveForSite($email['siteId']);
        Mailers::mailer($settings->resolvedMailer())->send(
            ['html' => new HtmlString($email['html']), 'text' => new HtmlString($email['text'])],
            [],
            static function(Message $message) use ($email): void {
                foreach ($email['from'] as $address => $name) {
                    $message->from((string)$address, $name !== '' ? $name : null);
                }
                $message->to($email['to']);
                if ($email['replyTo'] !== null && $email['replyTo'] !== '') {
                    $message->replyTo($email['replyTo']);
                }
                $message->subject($email['subject']);
                foreach ($email['attachments'] as $file) {
                    $message->attachData($file['content'], $file['name'], ['mime' => $file['mimeType']]);
                }
            },
        );
    }

    /**
     * The site's sender.
     *
     * @return array{email: string, name: string}
     */
    public static function from(?int $siteId): array
    {
        $settings = EmailSettings::fromProjectConfig()->resolveForSite($siteId);

        return [
            'email' => (string)($settings->resolvedFromEmail() ?? config('mail.from.address') ?? ''),
            'name' => (string)($settings->resolvedFromName() ?? config('mail.from.name') ?? ''),
        ];
    }
}
