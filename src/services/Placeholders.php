<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\models\Site;
use DateTimeInterface;
use wedevstudios\quickforms\Plugin;

/**
 * Fills in placeholders such as `{field:email}`, `{form.name}`, `{site.name}` and `{submission.id}` in subjects,
 * messages, recipients and redirect addresses.
 *
 * This is a fixed list, not a template language: nothing is ever run, and what a placeholder brings in isn't
 * looked at again, so an answer that contains `{form.name}` or `{{ … }}` stays as it is. Text for HTML is escaped
 * by whoever prints it, after this; values in an address are encoded here, and values for an email header lose
 * their line breaks here.
 */
class Placeholders extends Component
{
    /** Values as they are. */
    public const TEXT = 'text';

    /** Values encoded for a part of a URL; the rest of the address stays as written. */
    public const URL = 'url';

    /** One line, without control characters, for email headers. */
    public const HEADER = 'header';

    /** Values escaped for HTML, with their line breaks kept. */
    public const HTML = 'html';

    /** Values with Markdown's characters escaped, for chat that renders it: an answer can't make a link. */
    public const MARKDOWN = 'markdown';

    /** All the answers, in an email's message. */
    public const ALL_ANSWERS = 'allAnswers';

    /** Anything written like a placeholder, known or not. */
    private const PATTERN = '/\{([a-z][a-zA-Z0-9_]*(?:[.:][a-zA-Z0-9_]+)*)\}/';

    /**
     * The placeholders, for screens that list them.
     *
     * @return array<string, array{label: string, help: string}>
     */
    public static function definitions(): array
    {
        $define = static fn(string $label, string $help): array => ['label' => $label, 'help' => $help];

        return [
            'field:handle' => $define(Craft::t('quick-forms', 'Answer'), Craft::t('quick-forms', 'The answer to a field, by its handle')),
            'form.name' => $define(Craft::t('quick-forms', 'Form name'), Craft::t('quick-forms', 'The form’s name')),
            'form.handle' => $define(Craft::t('quick-forms', 'Form handle'), Craft::t('quick-forms', 'The form’s handle')),
            'site.name' => $define(Craft::t('quick-forms', 'Site name'), Craft::t('quick-forms', 'The name of the site the form was sent from')),
            'site.url' => $define(Craft::t('quick-forms', 'Site address'), Craft::t('quick-forms', 'The address of the site the form was sent from')),
            'submission.id' => $define(Craft::t('quick-forms', 'Submission number'), Craft::t('quick-forms', 'The submission’s number')),
            'submission.uid' => $define(Craft::t('quick-forms', 'Submission UID'), Craft::t('quick-forms', 'The submission’s unique ID')),
            'submission.date' => $define(Craft::t('quick-forms', 'Date sent'), Craft::t('quick-forms', 'When the form was sent')),
            'submission.url' => $define(Craft::t('quick-forms', 'Submission link'), Craft::t('quick-forms', 'The submission in the control panel')),
            'submission.score' => $define(Craft::t('quick-forms', 'Score'), Craft::t('quick-forms', 'For quizzes: the score of the answers')),
            'submission.maxScore' => $define(Craft::t('quick-forms', 'Highest score'), Craft::t('quick-forms', 'For quizzes: the most the questions shown could score')),
            'payment.amount' => $define(Craft::t('quick-forms', 'Payment amount'), Craft::t('quick-forms', 'For forms that take a payment: the amount, and how often it repeats')),
            'payment.status' => $define(Craft::t('quick-forms', 'Payment status'), Craft::t('quick-forms', 'Paid, or waiting, failed or cancelled')),
            'payment.provider' => $define(Craft::t('quick-forms', 'Payment provider'), Craft::t('quick-forms', 'Stripe, PayPal, Mollie or Square')),
            'payment.reference' => $define(Craft::t('quick-forms', 'Payment reference'), Craft::t('quick-forms', 'The provider’s ID of the payment, to find it in their dashboard')),
            'submission.editUrl' => $define(Craft::t('quick-forms', 'Link to change the answers'), Craft::t('quick-forms', 'For forms that let people change their answers. Anyone with the link can, so use it only in the email to the person who sent the form.')),
        ];
    }

    /**
     * Placeholders in a text that don't exist, or name a field the form doesn't have.
     *
     * @param array<string, mixed> $document
     * @return string[]
     */
    public function unknown(string $template, array $document, bool $email = false): array
    {
        $known = array_diff(array_keys(self::definitions()), ['field:handle']);
        if ($email) {
            $known[] = self::ALL_ANSWERS;
        }
        $documents = Plugin::getInstance()->getDocuments();
        $unknown = [];
        preg_match_all(self::PATTERN, $template, $matches);
        foreach ($matches[1] as $name) {
            if (in_array($name, $known, true)) {
                continue;
            }
            if (str_starts_with($name, 'field:') && $documents->fieldByHandle($document, substr($name, 6)) !== null) {
                continue;
            }
            $unknown[] = $name;
        }

        return array_values(array_unique($unknown));
    }

    /**
     * A text with its placeholders filled in. Unknown placeholders and fields without an answer become nothing.
     *
     * @param array{document: array<string, mixed>, values?: array<string, mixed>, site?: ?Site, submission?: array{id?: int, uid?: string, date?: DateTimeInterface, url?: string}, payment?: array<string, string>, allAnswers?: array{text: string, html: string}} $context
     *   `values` holds the answers by field UID; `allAnswers` what `{allAnswers}` becomes in an email, as text and as HTML
     * @param string $as {@see self::TEXT}, {@see self::URL}, {@see self::HEADER} or {@see self::HTML}
     */
    public function resolve(string $template, array $context, string $as = self::TEXT): string
    {
        $resolved = preg_replace_callback(self::PATTERN, function(array $match) use ($context, $as): string {
            if ($match[1] === self::ALL_ANSWERS && isset($context['allAnswers']) && in_array($as, [self::TEXT, self::HTML, self::MARKDOWN], true)) {
                $all = $context['allAnswers'][$as === self::HTML ? 'html' : 'text'];

                return $as === self::MARKDOWN ? self::markdownText($all) : $all;
            }
            $value = $this->value($match[1], $context);

            return match ($as) {
                self::URL => rawurlencode($value),
                self::HEADER => $this->oneLine($value),
                self::HTML => nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false),
                self::MARKDOWN => self::markdownText($value),
                default => $value,
            };
        }, $template) ?? '';

        return $as === self::HEADER ? $this->oneLine($resolved) : $resolved;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function value(string $name, array $context): string
    {
        $document = $context['document'];
        $site = $context['site'] ?? null;
        $submission = $context['submission'] ?? [];
        if (str_starts_with($name, 'field:')) {
            $field = Plugin::getInstance()->getDocuments()->fieldByHandle($document, substr($name, 6));
            if ($field === null) {
                return '';
            }

            return Plugin::getInstance()->getFieldTypes()->of($field)->valueAsText($context['values'][$field['uid']] ?? null);
        }

        return match ($name) {
            'form.name' => (string)$document['name'],
            'form.handle' => (string)$document['handle'],
            'site.name' => $site?->getName() ?? '',
            'site.url' => $site?->getBaseUrl() ?? '',
            'submission.id' => isset($submission['id']) ? (string)$submission['id'] : '',
            'submission.uid' => $submission['uid'] ?? '',
            'submission.date' => isset($submission['date']) ? Craft::$app->getFormatter()->asDatetime($submission['date'], 'short') : '',
            'submission.url' => $submission['url'] ?? '',
            'submission.editUrl' => $submission['editUrl'] ?? '',
            'submission.score' => (string)($submission['score'] ?? ''),
            'submission.maxScore' => (string)($submission['maxScore'] ?? ''),
            'payment.amount', 'payment.status', 'payment.provider', 'payment.reference' => (string)($context['payment'][substr($name, 8)] ?? ''),
            default => '',
        };
    }

    /**
     * Text that Markdown shows as it is: its special characters escaped, and a line can't start a heading,
     * quote or list.
     */
    public static function markdownText(string $value): string
    {
        $value = (string)preg_replace('/([\\\\`*_{}\[\]()<>#+!|~])/', '\\\\$1', $value);
        $value = (string)preg_replace('/^(\s*)-/m', '$1\\\\-', $value);

        return (string)preg_replace('/^(\s*\d+)\./m', '$1\\\\.', $value);
    }

    private function oneLine(string $value): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
    }
}
