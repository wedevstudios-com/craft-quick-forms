<?php

namespace wedevstudios\quickforms\importers;

use Craft;

/**
 * Contact Form (craftcms/contact-form), with the submissions Contact Form Extensions keeps. Contact Form has no
 * forms of its own: each form name its submissions carry becomes a form, with the sender's name, email and subject,
 * and a field for each part of the message (`message[Company]`), or one message field.
 */
final class ContactForm extends Importer
{
    /** The name of submissions without one. */
    private const DEFAULT_FORM = 'contact';

    /** Message parts that are the message itself. */
    private const BODY = ['body', 'message'];

    public function handle(): string
    {
        return 'contact-form';
    }

    public function name(): string
    {
        return 'Contact Form';
    }

    public function isPresent(Source $source): bool
    {
        return $source->hasTable('contactform_submissions');
    }

    public function forms(Source $source): array
    {
        $forms = [];
        foreach ($source->rows('contactform_submissions') as $row) {
            $name = self::formName($row);
            $forms[$name] ??= ['key' => $name, 'name' => ucfirst($name), 'handle' => $name, 'submissions' => 0];
            $forms[$name]['submissions']++;
        }

        return array_values($forms);
    }

    public function read(Source $source, string $key): ImportedForm
    {
        $this->startForm();
        $notes = [];
        $rows = array_values(array_filter($source->rows('contactform_submissions'), static fn(array $row): bool => self::formName($row) === $key));
        if ($rows === []) {
            throw new \InvalidArgumentException("Contact Form has no submissions of the form $key.");
        }
        $handle = $this->newHandle($key);
        $this->startForm();

        // The message's parts, in the order they first appear.
        $parts = [];
        $plain = false;
        foreach ($rows as $row) {
            $message = self::message($row);
            if ($message === null) {
                $plain = true;
                continue;
            }
            foreach (array_keys($message) as $part) {
                if ($part !== 'formName') {
                    $parts[$part] = true;
                }
            }
        }
        $name = $this->field('text', 'fromName', Craft::t('quick-forms', 'Name'), ['autocomplete' => 'name']);
        $email = $this->field('email', 'fromEmail', Craft::t('quick-forms', 'Email'), [], true);
        $subject = $this->field('text', 'subject', Craft::t('quick-forms', 'Subject'));
        $fields = [[$name, $email], [$subject]];
        $partFields = [];
        foreach (array_keys($parts) as $part) {
            $isBody = in_array(strtolower((string)$part), self::BODY, true);
            $partFields[(string)$part] = $this->field($isBody ? 'textarea' : 'text', (string)$part, $isBody ? Craft::t('quick-forms', 'Message') : ucfirst((string)$part));
        }
        if ($plain && !array_filter(array_keys($partFields), static fn(string $part): bool => in_array(strtolower($part), self::BODY, true))) {
            $partFields['message'] = $this->field('textarea', 'message', Craft::t('quick-forms', 'Message'));
        }
        foreach ($partFields as $field) {
            $fields[] = [$field];
        }
        $document = self::document(ucfirst($key), $handle, [self::page('', $fields)], ['retentionDays' => 3650], []);
        $notes[] = Craft::t('quick-forms', 'Quick Forms keeps submissions for 10 years at most. Check “Keep answers for” in the form’s settings.');

        // Contact Form sends every form's email to the address in its settings.
        $to = '';
        foreach ($source->rows('projectconfig', ['path' => 'plugins.contact-form.settings.toEmail'], null) as $setting) {
            $to = (string)(json_decode((string)$setting['value'], true) ?? '');
        }
        if (str_starts_with($to, '$')) {
            $notes[] = Craft::t('quick-forms', 'Contact Form sent its email to the environment variable {name}; give the notification its address.', ['name' => $to]);
            $to = '';
        }
        if ($to !== '') {
            $notification = $this->notification([
                'name' => Craft::t('quick-forms', 'Email to the team'),
                'to' => $to,
                'replyTo' => '{field:' . $email['handle'] . '}',
                'subject' => '{field:' . $subject['handle'] . '}',
                'body' => '{allAnswers}',
            ], $document, $notes);
            if ($notification !== null) {
                $document['notifications'][] = $notification;
            }
        } else {
            $notes[] = Craft::t('quick-forms', 'Contact Form’s settings have no address to send to, so the form sends no email yet.');
        }

        $spam = count(array_filter($rows, static fn(array $row): bool => (bool)$row['isSpam']));
        $submissions = function() use ($rows, $name, $email, $subject, $partFields): \Generator {
            foreach ($rows as $row) {
                if ($row['isSpam']) {
                    continue;
                }
                $values = array_filter([
                    $name['handle'] => self::text($row['fromName']),
                    $email['handle'] => self::text($row['fromEmail']),
                    $subject['handle'] => self::text($row['subject']),
                ], static fn($value): bool => $value !== null);
                $message = self::message($row);
                if ($message === null) {
                    if (isset($partFields['message']) && ($text = self::text($row['message'])) !== null) {
                        $values[$partFields['message']['handle']] = $text;
                    }
                } else {
                    foreach ($message as $part => $value) {
                        if (isset($partFields[(string)$part]) && ($text = self::text(is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : $value)) !== null) {
                            $values[$partFields[(string)$part]['handle']] = $text;
                        }
                    }
                }
                yield [
                    'key' => (string)$row['uid'],
                    'date' => (string)$row['dateCreated'],
                    'siteId' => null,
                    'status' => null,
                    'ip' => null,
                    'userId' => null,
                    'values' => $values,
                    'files' => [],
                ];
            }
        };

        return new ImportedForm($key, $document, true, $notes, $submissions(...), ['spam' => $spam, 'incomplete' => 0, 'trashed' => 0]);
    }

    /** The form a submission came from. */
    private static function formName(array $row): string
    {
        $name = trim((string)($row['form'] ?? ''));

        return $name !== '' ? $name : self::DEFAULT_FORM;
    }

    /**
     * The parts of a message sent as `message[...]`, or null for a message of plain text.
     *
     * @return array<string, mixed>|null
     */
    private static function message(array $row): ?array
    {
        $decoded = json_decode((string)$row['message'], true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string)$value) !== '' ? (string)$value : null;
    }
}
