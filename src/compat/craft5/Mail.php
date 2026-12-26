<?php

namespace wedevstudios\quickforms\compat\craft5;

use Craft;
use craft\helpers\App;
use craft\mail\Message;
use RuntimeException;

/**
 * Craft 5 only: email through Craft's mailer, with the site's transport and its `testToEmailAddress`.
 */
final class Mail
{
    /**
     * @param array{siteId: ?int, from: array<string, string>, to: list<string>, replyTo: ?string, subject: string, html: string, text: string, attachments: list<array{name: string, mimeType: string, content: string}>} $email
     */
    public static function send(array $email): void
    {
        $message = Craft::$app->getMailer()->compose();
        if (!$message instanceof Message) {
            throw new RuntimeException('Craft’s mailer must make craft\\mail\\Message objects.');
        }
        $message->siteId = $email['siteId'];
        $message->setFrom($email['from']);
        $message->setTo($email['to']);
        if ($email['replyTo'] !== null && $email['replyTo'] !== '') {
            $message->setReplyTo($email['replyTo']);
        }
        $message->setSubject($email['subject']);
        $message->setHtmlBody($email['html']);
        $message->setTextBody($email['text']);
        foreach ($email['attachments'] as $file) {
            $message->attachContent($file['content'], ['fileName' => $file['name'], 'contentType' => $file['mimeType']]);
        }
        $logged = count(Craft::getLogger()->messages);
        if (!$message->send()) {
            throw new RuntimeException($message->error?->getMessage() ?: self::loggedError($logged) ?? 'The mail server didn’t take the email.');
        }
    }

    /**
     * The reason Craft's mailer logged for an email it didn't send: it catches the transport's error and only logs it.
     */
    private static function loggedError(int $from): ?string
    {
        $messages = Craft::getLogger()->messages;
        // A flush in between leaves fewer messages than before: the reason has gone to the log files.
        for ($i = count($messages) - 1; $i >= $from; $i--) {
            $text = $messages[$i][0] ?? null;
            if (is_string($text) && str_starts_with($text, 'Error sending email: ')) {
                return substr($text, strlen('Error sending email: '));
            }
        }

        return null;
    }

    /**
     * The site's sender.
     *
     * @return array{email: string, name: string}
     */
    public static function from(?int $siteId): array
    {
        $settings = App::mailSettings();

        return [
            'email' => (string)App::parseEnv((string)$settings->fromEmail),
            'name' => (string)App::parseEnv((string)$settings->fromName),
        ];
    }
}
