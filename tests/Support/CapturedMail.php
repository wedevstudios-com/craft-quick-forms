<?php

namespace wedevstudios\quickforms\tests\Support;

use Craft;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Takes the place of the site's mail transport in tests, under Craft's own mailer on Craft 5 and Laravel's on
 * Craft 6, so emails go through the plugin's real sending code and land here instead of a server.
 */
final class CapturedMail
{
    /** @var list<Email> */
    public static array $sent = [];

    /** When set, the transport refuses every email with this message, as a mail server would. */
    public static ?string $refuseWith = null;

    private static ?TransportInterface $transport = null;

    public static function start(): void
    {
        self::$sent = [];
        self::$refuseWith = null;
        self::$transport ??= new class() implements TransportInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if (CapturedMail::$refuseWith !== null) {
                    throw new TransportException(CapturedMail::$refuseWith);
                }
                if (!$message instanceof Email) {
                    throw new RuntimeException('Only emails are expected.');
                }
                CapturedMail::$sent[] = $message;

                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }

            public function __toString(): string
            {
                return 'quick-forms-test://';
            }
        };
        $transport = self::$transport;

        if (CraftApp::isCraft6()) {
            $manager = app('mail.manager');
            $manager->extend('quick-forms-test', static fn() => $transport);
            config(['mail.mailers.quick-forms-test' => ['transport' => 'quick-forms-test'], 'mail.default' => 'quick-forms-test']);
            $manager->purge('quick-forms-test');

            return;
        }
        $mailer = Craft::$app->getMailer();
        // Craft's console app writes mail to files when it runs tests.
        $mailer->useFileTransport = false;
        $mailer->setTransport($transport);
    }

    /**
     * The one email sent, or a failure when there are more or none.
     */
    public static function only(): Email
    {
        if (count(self::$sent) !== 1) {
            throw new RuntimeException(count(self::$sent) . ' emails were sent, not one.');
        }

        return self::$sent[0];
    }

    /**
     * @return list<string>
     */
    public static function addresses(array $addresses): array
    {
        return array_map(static fn($address): string => $address->getAddress(), $addresses);
    }
}
