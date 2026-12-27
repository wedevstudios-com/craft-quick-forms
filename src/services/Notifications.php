<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use Throwable;
use Twig\Markup;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\NotifyEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * A form's notifications: the emails a submission sends, to the team or to the person who filled the form in.
 *
 * They are part of the form's document. When a form is sent, each notification that's on and whose conditions
 * hold is rendered there and then into a row of its own ({@see Emails}), which a background task sends by its ID.
 *
 * Nothing a visitor types can choose a recipient: addresses come from the notification itself, from the answer
 * to an email field the notification names, or from a choice field's answer through a map the notification holds.
 * A visitor's address can be in To or Reply-To, never in From, and every header loses its line breaks.
 *
 * Subjects and messages use placeholders, never Twig. A message is plain text with a little formatting
 * (`**bold**`, `_italic_`, `[a link](https://…)` and lists of lines that start with `- `), turned into HTML here
 * with every answer escaped. Layouts are templates of the site's, rendered in Craft's sandbox.
 */
class Notifications extends Component
{
    /**
     * A notification's email, put together and about to be queued: change it, or send nothing.
     *
     * @see NotifyEvent
     */
    public const EVENT_BEFORE_NOTIFY = 'beforeNotify';

    public const MAX_NOTIFICATIONS = 20;

    public const MAX_RECIPIENTS = 20;

    public const MAX_ROUTES = 100;

    public const MAX_BODY = 20000;

    /** The plugin's own layout, a site template. */
    public const LAYOUT = Renderer::TEMPLATE_ROOT . '/email';

    /**
     * The settings that decide who gets a form's answers, and so need "Change advanced form settings" to change.
     */
    public const ADVANCED_KEYS = ['to', 'routes', 'replyTo', 'fromName', 'fromEmail', 'attachPdf', 'attachFiles'];

    /** The field types a notification can take an address from. */
    public const ADDRESS_TYPES = ['email'];

    /** The field types whose answer can choose recipients: one choice each. */
    public const ROUTE_TYPES = ['dropdown', 'radios'];

    /** An environment variable, such as `$TEAM_EMAIL`. */
    private const ENV = '/^\$[A-Z_][A-Z0-9_]*$/';

    /** A placeholder for an answer, such as `{field:email}`. */
    private const FIELD = '/^\{field:([a-zA-Z0-9_]+)\}$/';

    /**
     * Notifications with every key in place, for a document that passed {@see check()}.
     *
     * @param array<mixed> $notifications
     * @return list<array<string, mixed>>
     */
    public function normalize(array $notifications): array
    {
        return array_values(array_map(static fn(array $notification): array => [
            'uid' => strtolower((string)($notification['uid'] ?? StringHelper::UUID())),
            'name' => $notification['name'] ?? '',
            'enabled' => $notification['enabled'] ?? true,
            'to' => $notification['to'] ?? '',
            'routes' => is_array($notification['routes'] ?? null) ? [
                'field' => isset($notification['routes']['field']) && is_string($notification['routes']['field']) ? strtolower($notification['routes']['field']) : ($notification['routes']['field'] ?? null),
                'map' => is_array($notification['routes']['map'] ?? null) ? array_values(array_map(static fn($route): mixed => is_array($route) ? [
                    'value' => $route['value'] ?? '',
                    'to' => $route['to'] ?? '',
                ] : $route, $notification['routes']['map'])) : ($notification['routes']['map'] ?? []),
            ] : null,
            'replyTo' => $notification['replyTo'] ?? '',
            'fromName' => $notification['fromName'] ?? '',
            'fromEmail' => $notification['fromEmail'] ?? '',
            'subject' => $notification['subject'] ?? '',
            'body' => $notification['body'] ?? '',
            'layout' => $notification['layout'] ?? '',
            'attachPdf' => $notification['attachPdf'] ?? false,
            'attachFiles' => $notification['attachFiles'] ?? false,
            'when' => $notification['when'] ?? null,
        ], array_filter($notifications, 'is_array')));
    }

    /**
     * A notification as the builder starts it: to the site's own address, with every answer.
     *
     * @return array<string, mixed>
     */
    public function blank(): array
    {
        return $this->normalize([[
            'name' => Craft::t('quick-forms', 'Email to the team'),
            'subject' => Craft::t('quick-forms', 'New answers to {name}', ['name' => '{form.name}']),
            'body' => Craft::t('quick-forms', 'Someone sent {name}:', ['name' => '{form.name}']) . "\n\n{allAnswers}\n\n[" . Craft::t('quick-forms', 'See it in the control panel') . '](' . '{submission.url})',
        ]])[0];
    }

    /**
     * What's wrong with a document's notifications, by path. The rest of the document must have passed.
     *
     * @param array<string, mixed> $document Normalised
     * @param mixed $notifications As sent, before normalising
     * @return array<string, string>
     */
    public function check(array $document, mixed $notifications): array
    {
        if ($notifications === null || $notifications === []) {
            return [];
        }
        if (!is_array($notifications) || !array_is_list($notifications)) {
            return ['notifications' => Craft::t('quick-forms', 'This must be a list.')];
        }
        if (count($notifications) > self::MAX_NOTIFICATIONS) {
            return ['notifications' => Craft::t('quick-forms', 'A form can have {max} notifications at most.', ['max' => self::MAX_NOTIFICATIONS])];
        }
        $plugin = Plugin::getInstance();
        $documents = $plugin->getDocuments();
        $placeholders = $plugin->getPlaceholders();
        $errors = [];
        $uids = [];
        foreach ($notifications as $i => $notification) {
            $path = "notifications.$i";
            if (!is_array($notification) || array_is_list($notification)) {
                $errors[$path] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            foreach (array_diff(array_keys($notification), ['uid', 'name', 'enabled', 'to', 'routes', 'replyTo', 'fromName', 'fromEmail', 'subject', 'body', 'layout', 'attachPdf', 'attachFiles', 'when']) as $key) {
                $errors["$path.$key"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
            }
            if (isset($notification['uid'])) {
                if (!is_string($notification['uid']) || !StringHelper::isUUID($notification['uid'])) {
                    $errors["$path.uid"] = Craft::t('quick-forms', 'This must be a UID.');
                } elseif (isset($uids[strtolower($notification['uid'])])) {
                    $errors["$path.uid"] = Craft::t('quick-forms', 'Another part of the form has this UID.');
                } else {
                    $uids[strtolower($notification['uid'])] = true;
                }
            }
            $name = $notification['name'] ?? null;
            if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || preg_match('/[\r\n]/', $name) === 1) {
                $errors["$path.name"] = Craft::t('quick-forms', 'Give it a name of one line, 100 characters at most.');
            }
            foreach (['enabled', 'attachPdf', 'attachFiles'] as $key) {
                if (array_key_exists($key, $notification) && !is_bool($notification[$key])) {
                    $errors["$path.$key"] = Craft::t('quick-forms', 'This must be true or false.');
                }
            }
            foreach (['to' => 1000, 'replyTo' => 255, 'fromName' => 255, 'fromEmail' => 255, 'subject' => 255, 'body' => self::MAX_BODY, 'layout' => 64] as $key => $max) {
                $value = $notification[$key] ?? '';
                if (!is_string($value) || mb_strlen($value) > $max) {
                    $errors["$path.$key"] = Craft::t('quick-forms', 'This must be text of {max} characters at most.', ['max' => $max]);
                } elseif ($key !== 'body' && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                    $errors["$path.$key"] = Craft::t('quick-forms', 'This must be one line.');
                }
            }
            $to = is_string($notification['to'] ?? '') ? (string)($notification['to'] ?? '') : '';
            $entries = self::entries($to);
            if (count($entries) > self::MAX_RECIPIENTS) {
                $errors["$path.to"] = Craft::t('quick-forms', 'An email can go to {max} addresses at most.', ['max' => self::MAX_RECIPIENTS]);
            } elseif (!isset($errors["$path.to"])) {
                foreach ($entries as $entry) {
                    $problem = $this->addressProblem($entry, $document, true);
                    if ($problem !== null) {
                        $errors["$path.to"] = $problem;
                        break;
                    }
                }
            }

            $routes = $notification['routes'] ?? null;
            if ($routes !== null) {
                $errors += $this->checkRoutes($routes, "$path.routes", $document);
            }
            if ($entries === [] && $routes === null && !isset($errors["$path.to"])) {
                $errors["$path.to"] = Craft::t('quick-forms', 'Give at least one address, or choose who gets it by an answer.');
            }

            $replyTo = $notification['replyTo'] ?? '';
            if (is_string($replyTo) && trim($replyTo) !== '' && !isset($errors["$path.replyTo"])) {
                $replyEntries = self::entries($replyTo);
                $problem = count($replyEntries) > 1
                    ? Craft::t('quick-forms', 'Give one address.')
                    : $this->addressProblem($replyEntries[0], $document, true);
                if ($problem !== null) {
                    $errors["$path.replyTo"] = $problem;
                }
            }

            // The sender is the site's, never a visitor's: no placeholders at all.
            $fromEmail = $notification['fromEmail'] ?? '';
            if (is_string($fromEmail) && trim($fromEmail) !== '' && !isset($errors["$path.fromEmail"])) {
                $problem = str_contains($fromEmail, '{')
                    ? Craft::t('quick-forms', 'The From address is always yours. A visitor’s address can only go in Reply-To.')
                    : $this->addressProblem(trim($fromEmail), $document, false);
                if ($problem !== null) {
                    $errors["$path.fromEmail"] = $problem;
                }
            }
            $fromName = $notification['fromName'] ?? '';
            if (is_string($fromName) && str_contains($fromName, '{') && !isset($errors["$path.fromName"])) {
                $errors["$path.fromName"] = Craft::t('quick-forms', 'The From name is always yours: it can’t have placeholders.');
            }

            $subject = $notification['subject'] ?? null;
            if (is_string($subject) && !isset($errors["$path.subject"])) {
                if (trim($subject) === '') {
                    $errors["$path.subject"] = Craft::t('quick-forms', 'Give the email a subject.');
                } elseif (($unknown = $placeholders->unknown($subject, $document)) !== []) {
                    $errors["$path.subject"] = Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
                }
            }
            $body = $notification['body'] ?? null;
            if (is_string($body) && !isset($errors["$path.body"])) {
                if (trim($body) === '') {
                    $errors["$path.body"] = Craft::t('quick-forms', 'Write the message.');
                } elseif (($unknown = $placeholders->unknown($body, $document, true)) !== []) {
                    $errors["$path.body"] = Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
                }
            }

            $layout = $notification['layout'] ?? '';
            if (is_string($layout) && $layout !== '' && !isset($errors["$path.layout"]) && $plugin->getEmailLayouts()->getByHandle($layout) === null) {
                $errors["$path.layout"] = Craft::t('quick-forms', 'There’s no email layout “{handle}”.', ['handle' => $layout]);
            }
            if ((($notification['attachPdf'] ?? false) === true || ($notification['attachFiles'] ?? false) === true) && !$document['settings']['storeData']) {
                $errors["$path." . (($notification['attachPdf'] ?? false) === true ? 'attachPdf' : 'attachFiles')] = Craft::t('quick-forms', 'A form that keeps no answers can’t attach them.');
            }

            $when = $notification['when'] ?? null;
            if ($when !== null) {
                $errors += $plugin->getLogic()->checkConditions($document, $when, "$path.when");
            }
        }

        // A notification's UID mustn't be one of the form's other parts.
        $taken = [strtolower((string)$document['uid']) => true];
        foreach ($documents->fieldsOf($document) as $uid => $field) {
            $taken[$uid] = true;
        }
        foreach ($notifications as $i => $notification) {
            if (is_array($notification) && is_string($notification['uid'] ?? null) && isset($taken[strtolower($notification['uid'])])) {
                $errors["notifications.$i.uid"] = Craft::t('quick-forms', 'Another part of the form has this UID.');
            }
        }

        return $errors;
    }

    /**
     * The notifications that differ between two documents in who gets them, by UID: added, removed, or with a
     * change to {@see ADVANCED_KEYS}.
     *
     * @param list<array<string, mixed>> $old Normalised
     * @param list<array<string, mixed>> $new Normalised
     * @return string[]
     */
    public function advancedChanges(array $old, array $new): array
    {
        $pick = static fn(array $notification): string => json_encode(array_intersect_key($notification, array_flip(self::ADVANCED_KEYS)), JSON_THROW_ON_ERROR);
        $before = array_column($old, null, 'uid');
        $after = array_column($new, null, 'uid');
        $changed = [];
        foreach ($before + $after as $uid => $notification) {
            if (!isset($before[$uid], $after[$uid]) || $pick($before[$uid]) !== $pick($after[$uid])) {
                $changed[] = (string)$uid;
            }
        }

        return $changed;
    }

    /**
     * Notifications whose sender names an environment variable or alias that it didn't before. Only admins may
     * do that: the From name and address are shown in previews and sent in emails, so the variable's value
     * would be read by whoever set it.
     *
     * @param array<int, array<string, mixed>> $old
     * @param array<int, array<string, mixed>> $new
     * @return string[] UIDs
     */
    public function adminChanges(array $old, array $new): array
    {
        $references = static fn(array $notification): array => array_filter(
            [trim((string)($notification['fromName'] ?? '')), trim((string)($notification['fromEmail'] ?? ''))],
            static fn(string $value): bool => preg_match('/^[$@]/', $value) === 1,
        );
        $before = array_column($old, null, 'uid');
        $changed = [];
        foreach ($new as $notification) {
            $was = isset($before[$notification['uid']]) ? $references($before[$notification['uid']]) : [];
            if (array_diff($references($notification), $was) !== []) {
                $changed[] = (string)$notification['uid'];
            }
        }

        return $changed;
    }

    /**
     * Queues the emails of a form that was just sent, or of a submission let out of the spam folder: one row
     * each, sent in the background. Caps on emails to visitors' addresses apply here.
     *
     * @param array<string, mixed> $document In the site's language, normalised
     * @param array<string, mixed> $values Answers by field UID, as the rules left them
     * @return int[] The rows' IDs
     */
    public function queue(Form $form, array $document, array $values, Site $site, ?Submission $submission, ?string $ip): array
    {
        $plugin = Plugin::getInstance();
        $emails = $plugin->getEmails();
        $ids = [];
        foreach ($document['notifications'] ?? [] as $notification) {
            if (!$notification['enabled']) {
                continue;
            }
            if ($notification['when'] !== null && !$plugin->getLogic()->holds($document, $notification['when'], $values)) {
                continue;
            }
            $row = [
                'formId' => $form->id,
                'submissionId' => $submission?->id,
                'notificationUid' => $notification['uid'],
                'kind' => Emails::KIND_NOTIFICATION,
                'siteId' => $site->id,
                'language' => $submission?->language ?: $site->language,
                'forget' => !$document['settings']['storeData'],
            ];
            try {
                $email = $this->render($document, $notification, $values, $site, $submission);
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
                $ids[] = $emails->create($row + [
                    'state' => Emails::FAILED,
                    'fromEmail' => '',
                    'recipients' => [],
                    'subject' => mb_substr((string)$notification['name'], 0, 255),
                    'error' => Craft::t('quick-forms', 'The email couldn’t be put together: {message}', ['message' => $e->getMessage()]),
                ]);
                continue;
            }
            if ($this->hasEventHandlers(self::EVENT_BEFORE_NOTIFY)) {
                $event = new NotifyEvent(['form' => $form, 'submission' => $submission, 'notification' => $notification, 'email' => $email]);
                $this->trigger(self::EVENT_BEFORE_NOTIFY, $event);
                if (!$event->isValid) {
                    continue;
                }
                $email = $event->email;
                $email['recipients'] = array_values(array_filter($email['recipients'], static fn($recipient): bool => is_array($recipient) && filter_var($recipient['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false));
            }
            [$recipients, $note] = $this->capped($email['recipients'], $ip);
            $attachments = $submission !== null ? array_values(array_filter([
                $notification['attachPdf'] ? Emails::ATTACH_PDF : null,
                $notification['attachFiles'] ? Emails::ATTACH_FILES : null,
            ])) : [];
            $id = $emails->create($row + [
                'state' => $recipients === [] ? Emails::SKIPPED : Emails::QUEUED,
                'fromName' => $email['fromName'],
                'fromEmail' => $email['fromEmail'],
                'recipients' => $recipients === [] ? $email['recipients'] : $recipients,
                'replyTo' => $email['replyTo'],
                'subject' => $email['subject'],
                'htmlBody' => $email['html'],
                'textBody' => $email['text'],
                'attachments' => $attachments,
                'error' => $recipients === [] ? ($note ?? Craft::t('quick-forms', 'No one to send it to: the answers gave no address.')) : $note,
            ]);
            $ids[] = $id;
            if ($recipients !== []) {
                $emails->queue($id);
            }
        }

        return $ids;
    }

    /**
     * A notification's email for a set of answers: its recipients, sender, subject and both bodies.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $notification Normalised
     * @param array<string, mixed> $values Answers by field UID
     * @return array{recipients: list<array{email: string, visitor: bool}>, replyTo: ?string, fromName: string, fromEmail: string, subject: string, html: string, text: string}
     */
    public function render(array $document, array $notification, array $values, ?Site $site, ?Submission $submission): array
    {
        $language = $submission?->language ?: ($site->language ?? Craft::$app->language);

        return Compat::withLanguage($language, function() use ($document, $notification, $values, $site, $submission): array {
            $context = $this->context($document, $values, $site, $submission);
            $recipients = [];
            foreach (self::entries((string)$notification['to']) as $entry) {
                foreach ($this->addresses($entry, $document, $values) as $address) {
                    $recipients[strtolower($address['email'])] ??= $address;
                }
            }
            foreach ($this->routed($notification['routes'], $values) as $address) {
                $recipients[strtolower($address['email'])] ??= $address;
            }
            $replyTo = null;
            if (trim((string)$notification['replyTo']) !== '') {
                $replyTo = $this->addresses(self::entries((string)$notification['replyTo'])[0] ?? '', $document, $values)[0]['email'] ?? null;
            }
            $default = Compat::mailFrom($site?->id);
            $fromEmail = trim((string)$notification['fromEmail']) !== '' ? (self::validAddresses(Compat::env((string)$notification['fromEmail']))[0] ?? '') : '';
            $fromName = trim((string)$notification['fromName']) !== '' ? Compat::env((string)$notification['fromName']) : '';
            $placeholders = Plugin::getInstance()->getPlaceholders();
            $subject = mb_substr($placeholders->resolve((string)$notification['subject'], $context, Placeholders::HEADER), 0, 255);
            $html = $this->bodyHtml((string)$notification['body'], $context);

            return [
                'recipients' => array_slice(array_values($recipients), 0, self::MAX_RECIPIENTS),
                'replyTo' => $replyTo,
                'fromName' => self::oneLine($fromName !== '' ? $fromName : $default['name']),
                'fromEmail' => $fromEmail !== '' ? $fromEmail : $default['email'],
                'subject' => $subject,
                'html' => $this->layout((string)$notification['layout'], $subject, $html, $document, $site),
                'text' => $this->bodyText((string)$notification['body'], $context),
            ];
        });
    }

    /**
     * The placeholders' context for a set of answers, with `{allAnswers}`.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function context(array $document, array $values, ?Site $site, ?Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $types = $plugin->getFieldTypes();
        $lines = [];
        $rows = '';
        foreach ($plugin->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if (!$type::hasValue() || ($values[$uid] ?? null) === null) {
                continue;
            }
            $text = trim($type->valueAsText($values[$uid]));
            if ($text === '') {
                continue;
            }
            $label = (string)($field['label'] ?? $field['handle']);
            $lines[] = $label . ': ' . (str_contains($text, "\n") ? "\n" . $text : $text);
            $rows .= '<tr><th style="text-align:left;vertical-align:top;padding:6px 12px 6px 0;">' . self::escape($label) . '</th>'
                . '<td style="vertical-align:top;padding:6px 0;">' . nl2br(self::escape($text), false) . '</td></tr>';
        }

        // A payment's amount and state, for receipts.
        $payment = $plugin->getPayments()->placeholders($submission?->id);
        if ($payment !== []) {
            $label = Craft::t('quick-forms', 'Payment');
            $text = $payment['amount'] . ' (' . $payment['status'] . ')';
            $lines[] = "$label: $text";
            $rows .= '<tr><th style="text-align:left;vertical-align:top;padding:6px 12px 6px 0;">' . self::escape($label) . '</th>'
                . '<td style="vertical-align:top;padding:6px 0;">' . self::escape($text) . '</td></tr>';
        }

        return [
            'document' => $document,
            'values' => $values,
            'site' => $site,
            'payment' => $payment,
            'submission' => ($submission !== null ? array_filter([
                'id' => $submission->id,
                'uid' => $submission->uid,
                'date' => $submission->dateCreated,
                'url' => $submission->id !== null ? UrlHelper::cpUrl("quick-forms/submissions/$submission->id") : null,
                'editUrl' => $submission->id !== null ? Plugin::getInstance()->getInbox()->editUrl($submission) : null,
            ]) : []) + Plugin::getInstance()->getResults()->placeholders($document, $values),
            'allAnswers' => [
                'text' => implode("\n", $lines),
                'html' => $rows === '' ? '' : '<table role="presentation" style="border-collapse:collapse;width:100%;">' . $rows . '</table>',
            ],
        ];
    }

    /**
     * A message as HTML: its formatting turned into tags, then its placeholders filled in, escaped.
     *
     * @param array<string, mixed> $context
     */
    public function bodyHtml(string $body, array $context): string
    {
        $placeholders = Plugin::getInstance()->getPlaceholders();
        $blocks = preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $body))) ?: [];
        $html = [];
        foreach ($blocks as $block) {
            $lines = explode("\n", trim($block));
            if (trim($block) === '{' . Placeholders::ALL_ANSWERS . '}') {
                $html[] = $block;
            } elseif (array_filter($lines, static fn(string $line): bool => preg_match('/^\s*[-*]\s+/', $line) !== 1) === []) {
                $items = array_map(fn(string $line): string => '<li>' . $this->inline((string)preg_replace('/^\s*[-*]\s+/', '', $line), $context) . '</li>', $lines);
                $html[] = '<ul>' . implode('', $items) . '</ul>';
            } else {
                $html[] = '<p>' . implode('<br>', array_map(fn(string $line): string => $this->inline($line, $context), $lines)) . '</p>';
            }
        }

        return $placeholders->resolve(implode("\n", $html), $context, Placeholders::HTML);
    }

    /**
     * A message as plain text: links written out, the formatting marks gone, the placeholders filled in.
     *
     * @param array<string, mixed> $context
     */
    public function bodyText(string $body, array $context): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($body));
        $text = (string)preg_replace_callback('/\[([^\]\n]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)/', fn(array $m): string => $m[1] . ' (' . ($this->linkUrl($m[2], $context) ?? '') . ')', $text);
        $text = (string)preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
        $text = (string)preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '$1', $text);
        $text = (string)preg_replace('/(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/', '$1', $text);

        return trim(Plugin::getInstance()->getPlaceholders()->resolve($text, $context));
    }

    /**
     * One line of a message as HTML. Links are set aside first, so the formatting can't reach inside them.
     *
     * @param array<string, mixed> $context
     */
    private function inline(string $line, array $context): string
    {
        $line = str_replace("\x01", '', $line);
        $links = [];
        $line = (string)preg_replace_callback('/\[([^\]\n]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)/', function(array $m) use (&$links, $context): string {
            $url = $this->linkUrl($m[2], $context);
            $links[] = $url === null
                ? self::format(self::escape($m[1]))
                : '<a href="' . self::escape($url) . '">' . self::format(self::escape($m[1])) . '</a>';

            return "\x01" . (count($links) - 1) . "\x01";
        }, $line);
        $line = self::format(self::escape($line));

        return (string)preg_replace_callback('/\x01(\d+)\x01/', static fn(array $m): string => $links[(int)$m[1]], $line);
    }

    /**
     * A link's address with its placeholders filled in, or null when it isn't a web or mail address. An address
     * that is one placeholder, such as `{submission.url}`, is taken as it is; elsewhere answers are encoded.
     *
     * @param array<string, mixed> $context
     */
    private function linkUrl(string $template, array $context): ?string
    {
        $placeholders = Plugin::getInstance()->getPlaceholders();
        $url = preg_match('/^\{[a-zA-Z.:_0-9]+\}$/', $template) === 1
            ? $placeholders->resolve($template, $context, Placeholders::HEADER)
            : $placeholders->resolve($template, $context, Placeholders::URL);

        // Braces too are refused, so what an answer brings in can't become a placeholder later.
        return preg_match('~^(https?://|mailto:)[^\s"<>{}]+$~i', $url) === 1 ? $url : null;
    }

    private static function format(string $escaped): string
    {
        $escaped = (string)preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);
        $escaped = (string)preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $escaped);

        return (string)preg_replace('/(?<!\w)_(?!\s)(.+?)(?<!\s)_(?!\w)/', '<em>$1</em>', $escaped);
    }

    /**
     * The message inside a layout: the site's, in Craft's sandbox, or the plugin's own.
     *
     * @param array<string, mixed> $document
     */
    public function layout(string $handle, string $subject, string $html, array $document, ?Site $site): string
    {
        $template = self::LAYOUT;
        if ($handle !== '') {
            $layout = Plugin::getInstance()->getEmailLayouts()->getByHandle($handle);
            if ($layout !== null && Compat::siteTemplateExists($layout['template'])) {
                $template = $layout['template'];
            } else {
                Craft::warning("The email layout “{$handle}” or its template doesn’t exist, so the standard one was used.", 'quick-forms');
            }
        }

        return Compat::renderSandboxedSiteTemplate($template, [
            'subject' => $subject,
            'body' => new Markup($html, 'UTF-8'),
            'formName' => (string)$document['name'],
            'siteName' => $site?->getName() ?? '',
            'siteUrl' => $site?->getBaseUrl() ?? '',
            'language' => Compat::language(),
        ]);
    }

    /**
     * Who a notification goes to by a choice field's answer.
     *
     * @param array{field: string, map: list<array{value: string, to: string}>}|null $routes
     * @param array<string, mixed> $values
     * @return list<array{email: string, visitor: bool}>
     */
    private function routed(?array $routes, array $values): array
    {
        if ($routes === null) {
            return [];
        }
        $answer = $values[$routes['field']] ?? null;
        if (!is_string($answer) || $answer === '') {
            return [];
        }
        foreach ($routes['map'] as $route) {
            if ((string)$route['value'] === $answer) {
                $addresses = [];
                foreach (self::entries((string)$route['to']) as $entry) {
                    foreach (self::validAddresses(str_starts_with($entry, '$') ? Compat::env($entry) : $entry) as $email) {
                        $addresses[] = ['email' => $email, 'visitor' => false];
                    }
                }

                return $addresses;
            }
        }

        return [];
    }

    /**
     * The addresses one entry of a list gives: an address, an environment variable's addresses, or a valid
     * address answered in an email field.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $values
     * @return list<array{email: string, visitor: bool}>
     */
    private function addresses(string $entry, array $document, array $values): array
    {
        if (preg_match(self::FIELD, $entry, $match) === 1) {
            $field = Plugin::getInstance()->getDocuments()->fieldByHandle($document, $match[1]);
            $answer = $field !== null ? ($values[$field['uid']] ?? null) : null;

            // A visitor's answer is one address and nothing else: never a list, and never a line with more after it.
            $answer = is_string($answer) ? trim($answer) : '';

            return $answer !== '' && self::validAddresses($answer) === [$answer] ? [['email' => $answer, 'visitor' => true]] : [];
        }

        return array_map(static fn(string $email): array => ['email' => $email, 'visitor' => false], self::validAddresses(str_starts_with($entry, '$') ? Compat::env($entry) : $entry));
    }

    /**
     * The visitor addresses that are under their caps: so many confirmations an hour to one address, and from one
     * connection. Those that go are counted.
     *
     * @param list<array{email: string, visitor: bool}> $recipients
     * @return array{0: list<array{email: string, visitor: bool}>, 1: ?string} What's left, and why any went
     */
    private function capped(array $recipients, ?string $ip): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $visitors = array_filter($recipients, static fn(array $r): bool => $r['visitor']);
        if ($visitors === []) {
            return [$recipients, null];
        }
        $note = null;
        if ($ip !== null && $ip !== '' && Compat::hits("confirmations-ip|$ip", 3600) >= $settings->confirmationsPerIp) {
            $note = Craft::t('quick-forms', 'Not sent to {emails}: this connection has had {max} emails like it in the last hour.', [
                'emails' => implode(', ', array_column($visitors, 'email')),
                'max' => $settings->confirmationsPerIp,
            ]);

            return [array_values(array_filter($recipients, static fn(array $r): bool => !$r['visitor'])), $note];
        }
        $kept = [];
        $dropped = [];
        foreach ($recipients as $recipient) {
            if ($recipient['visitor'] && Compat::hits('confirmations-to|' . strtolower($recipient['email']), 3600) >= $settings->confirmationsPerAddress) {
                $dropped[] = $recipient['email'];
                continue;
            }
            $kept[] = $recipient;
        }
        if ($dropped !== []) {
            $note = Craft::t('quick-forms', 'Not sent to {emails}: that address has had {max} emails like it in the last hour.', [
                'emails' => implode(', ', $dropped),
                'max' => $settings->confirmationsPerAddress,
            ]);
        }
        $counted = false;
        foreach ($kept as $recipient) {
            if ($recipient['visitor']) {
                Compat::countHit('confirmations-to|' . strtolower($recipient['email']), 3600);
                $counted = true;
            }
        }
        if ($counted && $ip !== null && $ip !== '') {
            Compat::countHit("confirmations-ip|$ip", 3600);
        }

        return [$kept, $note];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function addressProblem(string $entry, array $document, bool $answers): ?string
    {
        if (preg_match(self::FIELD, $entry, $match) === 1) {
            if (!$answers) {
                return Craft::t('quick-forms', 'The From address is always yours. A visitor’s address can only go in Reply-To.');
            }
            $field = Plugin::getInstance()->getDocuments()->fieldByHandle($document, $match[1]);
            if ($field === null) {
                return Craft::t('quick-forms', 'There’s no field “{handle}”.', ['handle' => $match[1]]);
            }
            if (!in_array($field['type'], self::ADDRESS_TYPES, true)) {
                return Craft::t('quick-forms', 'Only an email field’s answer can be an address: “{handle}” isn’t one.', ['handle' => $match[1]]);
            }

            return null;
        }
        if (preg_match(self::ENV, $entry) === 1 || filter_var($entry, FILTER_VALIDATE_EMAIL) !== false) {
            return null;
        }

        return Craft::t('quick-forms', '“{entry}” isn’t an email address.', ['entry' => mb_substr($entry, 0, 100)]);
    }

    /**
     * @return array<string, string>
     */
    private function checkRoutes(mixed $routes, string $path, array $document): array
    {
        if (!is_array($routes) || array_is_list($routes)) {
            return [$path => Craft::t('quick-forms', 'This must be an object.')];
        }
        $errors = [];
        foreach (array_diff(array_keys($routes), ['field', 'map']) as $key) {
            $errors["$path.$key"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
        }
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        $field = is_string($routes['field'] ?? null) ? ($fields[strtolower($routes['field'])] ?? null) : null;
        if ($field === null || !in_array($field['type'], self::ROUTE_TYPES, true)) {
            $errors["$path.field"] = Craft::t('quick-forms', 'Choose a dropdown or radio buttons field.');
        }
        $map = $routes['map'] ?? null;
        if (!is_array($map) || !array_is_list($map) || $map === [] || count($map) > self::MAX_ROUTES) {
            return $errors + ["$path.map" => Craft::t('quick-forms', 'Give between 1 and {max} answers with their addresses.', ['max' => self::MAX_ROUTES])];
        }
        foreach ($map as $j => $route) {
            if (!is_array($route) || array_is_list($route) || array_diff(array_keys($route), ['value', 'to']) !== []
                || !is_string($route['value'] ?? null) || mb_strlen($route['value']) > 255 || !is_string($route['to'] ?? null) || mb_strlen($route['to']) > 1000) {
                $errors["$path.map.$j"] = Craft::t('quick-forms', 'Give an answer and the addresses it sends to.');
                continue;
            }
            $entries = self::entries($route['to']);
            if ($entries === [] || count($entries) > self::MAX_RECIPIENTS) {
                $errors["$path.map.$j.to"] = Craft::t('quick-forms', 'Give between 1 and {max} addresses.', ['max' => self::MAX_RECIPIENTS]);
                continue;
            }
            foreach ($entries as $entry) {
                if (str_contains($entry, '{')) {
                    $errors["$path.map.$j.to"] = Craft::t('quick-forms', 'Give addresses here, not placeholders.');
                    break;
                }
                $problem = $this->addressProblem($entry, $document, false);
                if ($problem !== null) {
                    $errors["$path.map.$j.to"] = $problem;
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * The entries of a list of addresses, separated by commas, semicolons or spaces.
     *
     * @return string[]
     */
    public static function entries(string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $list) ?: []), static fn(string $entry): bool => $entry !== ''));
    }

    /**
     * The valid addresses in a text, each on one line with no control characters.
     *
     * @return string[]
     */
    public static function validAddresses(string $text): array
    {
        $valid = [];
        foreach (self::entries($text) as $entry) {
            if (mb_strlen($entry) <= 254 && preg_match('/[\x00-\x1F\x7F<>"]/', $entry) !== 1 && filter_var($entry, FILTER_VALIDATE_EMAIL) !== false) {
                $valid[] = $entry;
            }
        }

        return $valid;
    }

    public static function oneLine(string $value): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
