<?php

namespace wedevstudios\quickforms\importers;

use Craft;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\Plugin;

/**
 * Reads another form plugin's forms, notifications and submissions from its tables, as Quick Forms documents.
 *
 * Texts the other plugin filled in with its own references or Twig become Quick Forms placeholders where one means
 * the same; anything else is kept as plain text and listed in the form's notes, as is anything Quick Forms has no
 * place for.
 */
abstract class Importer
{
    /** The longest a notification's text may be, as {@see \wedevstudios\quickforms\services\Notifications} allows. */
    private const MAX_BODY = 20000;

    /** @var array<string, string> New handles by the other plugin's handles, of the form being read */
    protected array $handles = [];

    /** @var array<string, true> Handles used in the form being read, lower-cased */
    private array $taken = [];

    /** The plugin's handle, as `quick-forms/import/<handle>` takes it. */
    abstract public function handle(): string;

    /** The plugin's name. */
    abstract public function name(): string;

    /** Whether the plugin's tables are there. */
    abstract public function isPresent(Source $source): bool;

    /**
     * The forms there are to import.
     *
     * @return list<array{key: string, name: string, handle: string, submissions: int}>
     */
    abstract public function forms(Source $source): array;

    /**
     * One form, by the key {@see forms()} gives.
     */
    abstract public function read(Source $source, string $key): ImportedForm;

    /** Starts reading a form: handles from before are forgotten. */
    protected function startForm(): void
    {
        $this->handles = [];
        $this->taken = [];
    }

    /**
     * A field of the document, with a handle of its own made from the other plugin's.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function field(string $type, string $sourceHandle, string $label, array $settings = [], bool $required = false, string $instructions = ''): array
    {
        $handle = $this->newHandle($sourceHandle !== '' ? $sourceHandle : $label);
        if ($sourceHandle !== '') {
            $this->handles[$sourceHandle] = $handle;
        }

        return [
            'uid' => StringHelper::UUID(),
            'type' => $type,
            'handle' => $handle,
            'label' => self::line($label !== '' ? $label : $sourceHandle, 255),
            'instructions' => mb_substr(trim($instructions), 0, 1000),
            'required' => $required,
            'settings' => $settings,
        ];
    }

    /**
     * A handle that fits Quick Forms' rules and isn't taken in the form: letters and digits as they were where they
     * can be, a number added when it's taken.
     */
    protected function newHandle(string $wanted): string
    {
        $handle = trim($wanted);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $handle)) {
            $handle = preg_replace('/[^A-Za-z0-9]/', '', StringHelper::toCamelCase(StringHelper::toAscii($wanted))) ?? '';
            $handle = preg_replace('/^[^A-Za-z]+/', '', $handle) ?? '';
        }
        $handle = substr($handle !== '' ? $handle : 'field', 0, 60);
        $documents = Plugin::getInstance()->getDocuments();
        // A word Craft keeps for itself, such as `name` or `title`, becomes `yourName`.
        if ($documents->isReserved($handle)) {
            $handle = 'your' . ucfirst($handle);
        }
        $candidate = $handle;
        for ($i = 2; isset($this->taken[strtolower($candidate)]) || $documents->isReserved($candidate); $i++) {
            $candidate = $handle . $i;
        }
        $this->taken[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * Choices with a label and a value each, one line and 255 characters at most, values unique.
     *
     * @param iterable<array{label?: mixed, value?: mixed, selected?: mixed}> $options
     * @return list<array{label: string, value: string, selected: bool}>
     */
    protected static function options(iterable $options): array
    {
        $kept = [];
        $values = [];
        foreach ($options as $option) {
            $label = self::line((string)($option['label'] ?? $option['value'] ?? ''), 255);
            $value = self::line((string)($option['value'] ?? $label), 255);
            if ($label === '' && $value === '') {
                continue;
            }
            $label = $label !== '' ? $label : $value;
            $value = $value !== '' ? $value : $label;
            if (isset($values[$value])) {
                continue;
            }
            $values[$value] = true;
            $kept[] = ['label' => $label, 'value' => $value, 'selected' => (bool)($option['selected'] ?? false)];
        }

        return $kept;
    }

    /**
     * A page of rows of fields; rows of more than four fields are split.
     *
     * @param list<list<array<string, mixed>>> $rows
     * @return array<string, mixed>
     */
    protected static function page(string $label, array $rows): array
    {
        $kept = [];
        foreach ($rows as $fields) {
            foreach (array_chunk($fields, 4) as $chunk) {
                $kept[] = ['uid' => StringHelper::UUID(), 'fields' => $chunk];
            }
        }

        return ['uid' => StringHelper::UUID(), 'label' => self::line($label, 255), 'rows' => $kept];
    }

    /**
     * A document with what every form needs.
     *
     * @param list<array<string, mixed>> $pages
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>> $notifications
     * @return array<string, mixed>
     */
    protected static function document(string $name, string $handle, array $pages, array $settings, array $notifications): array
    {
        $pages = array_values(array_filter($pages, static fn(array $page): bool => $page['rows'] !== []));

        return [
            'schema' => 1,
            'uid' => StringHelper::UUID(),
            'handle' => $handle,
            'name' => self::line($name, 255) ?: $handle,
            'settings' => $settings,
            'pages' => $pages !== [] ? $pages : [self::page('', [])],
            'notifications' => $notifications,
        ];
    }

    /**
     * A notification that fits Quick Forms' rules. Placeholders the plugin doesn't have become plain text, the
     * sender is the site's, and addresses that aren't addresses or placeholders of email fields are left out; each
     * change goes into the notes. Null when no address is left.
     *
     * @param array<string, mixed> $notification With `to`, `subject` and `body` as Quick Forms placeholders
     * @param array<string, mixed> $document The form so far, for its fields
     * @param list<string> $notes
     * @return array<string, mixed>|null
     */
    protected function notification(array $notification, array $document, array &$notes): ?array
    {
        $placeholders = Plugin::getInstance()->getPlaceholders();
        $name = self::line((string)($notification['name'] ?? ''), 100) ?: Craft::t('quick-forms', 'Email');
        $quoted = static fn(string $text): string => '“' . $name . '”: ' . $text;
        foreach (['subject' => false, 'body' => true] as $key => $email) {
            $text = (string)($notification[$key] ?? '');
            $unknown = $placeholders->unknown($text, $document, $email);
            foreach ($unknown as $placeholder) {
                $text = str_replace('{' . $placeholder . '}', '[' . $placeholder . ']', $text);
            }
            if ($unknown !== []) {
                $notes[] = $quoted(Craft::t('quick-forms', 'these references have no placeholder and are plain text now: {names}', ['names' => implode(', ', $unknown)]));
            }
            $notification[$key] = $key === 'subject' ? self::line($text, 255) : mb_substr(trim($text), 0, self::MAX_BODY);
        }
        if (trim($notification['subject']) === '') {
            $notification['subject'] = Craft::t('quick-forms', 'New answers to {name}', ['name' => '{form.name}']);
        }
        if (trim($notification['body']) === '') {
            $notification['body'] = '{' . \wedevstudios\quickforms\services\Placeholders::ALL_ANSWERS . '}';
        }
        // The site's name is the sender's name when none is set.
        if (trim((string)($notification['fromName'] ?? '')) === '{site.name}') {
            $notification['fromName'] = '';
        }
        foreach (['fromName', 'fromEmail'] as $key) {
            if (str_contains((string)($notification[$key] ?? ''), '{')) {
                $notes[] = $quoted(Craft::t('quick-forms', 'the sender is the site’s now, as it can’t come from an answer.'));
                $notification[$key] = '';
            }
        }
        $notifications = Plugin::getInstance()->getNotifications();
        $kept = [];
        foreach (\wedevstudios\quickforms\services\Notifications::entries((string)($notification['to'] ?? '')) as $entry) {
            if ($this->addressProblem($entry, $document) === null) {
                $kept[] = $entry;
            } else {
                $notes[] = $quoted(Craft::t('quick-forms', 'left out “{address}”, which isn’t an address or a placeholder of an email field.', ['address' => $entry]));
            }
        }
        $replyTo = trim((string)($notification['replyTo'] ?? ''));
        if ($replyTo !== '' && $this->addressProblem($replyTo, $document) !== null) {
            $notes[] = $quoted(Craft::t('quick-forms', 'left out the reply-to address “{address}”.', ['address' => $replyTo]));
            $replyTo = '';
        }
        if ($kept === []) {
            $notes[] = $quoted(Craft::t('quick-forms', 'not imported, as it had no address to go to.'));

            return null;
        }

        return $notifications->normalize([[
            'name' => $name,
            'enabled' => (bool)($notification['enabled'] ?? true),
            'to' => implode(', ', $kept),
            'replyTo' => $replyTo,
            'fromName' => self::line((string)($notification['fromName'] ?? ''), 255),
            'fromEmail' => trim((string)($notification['fromEmail'] ?? '')),
            'subject' => $notification['subject'],
            'body' => $notification['body'],
            'attachFiles' => (bool)($notification['attachFiles'] ?? false),
        ]])[0];
    }

    /**
     * Why an address or placeholder can't take an email, or null when it can.
     *
     * @param array<string, mixed> $document
     */
    private function addressProblem(string $entry, array $document): ?string
    {
        $entry = trim($entry);
        if (preg_match('/^\{field:([A-Za-z0-9_]+)\}$/', $entry, $match)) {
            $field = Plugin::getInstance()->getDocuments()->fieldByHandle($document, $match[1]);

            return ($field['type'] ?? null) === 'email' ? null : 'field';
        }

        return filter_var($entry, FILTER_VALIDATE_EMAIL) !== false ? null : 'address';
    }

    /**
     * Rich text as the other plugin's editor (TipTap/ProseMirror) saves it, as plain text in paragraphs, with
     * variable tags as their references.
     */
    protected static function richText(mixed $nodes): string
    {
        $nodes = self::json($nodes);
        if ($nodes === [] && is_string(func_get_arg(0))) {
            return trim((string)func_get_arg(0));
        }
        $walk = static function(array $nodes) use (&$walk): string {
            $text = '';
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $children = is_array($node['content'] ?? null) ? $walk($node['content']) : '';
                $text .= match ($node['type'] ?? '') {
                    'text' => (string)($node['text'] ?? ''),
                    'variableTag' => (string)($node['attrs']['value'] ?? ''),
                    'hardBreak' => "\n",
                    'listItem' => '- ' . trim($children) . "\n",
                    'bulletList', 'orderedList' => $children . "\n",
                    'paragraph', 'heading', 'blockquote' => trim($children) . "\n\n",
                    default => $children,
                };
            }

            return $text;
        };

        return trim(preg_replace("/\n{3,}/", "\n\n", $walk(array_is_list($nodes) ? $nodes : [$nodes])) ?? '');
    }

    /**
     * HTML as plain text in lines, the way an email's text part reads.
     */
    protected static function htmlText(string $html): string
    {
        $text = preg_replace(['/<br\s*\/?>/i', '/<li[^>]*>/i', '/<\/(p|div|li|h[1-6]|tr|ul|ol|table)>/i'], ["\n", '- ', "\n"], $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map('trim', explode("\n", str_replace("\r", '', $text)));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    /**
     * Twig the other plugin ran on a text: the parts a placeholder means become one, the rest stays as plain text
     * and goes into the notes.
     *
     * @param array<string, string> $more More Twig expressions (inside `{{ }}`, trimmed) and the placeholders they become
     * @param list<string> $notes
     */
    protected function twig(string $text, string $where, array &$notes, array $more = []): string
    {
        // Loops over every field become all the answers.
        $text = preg_replace('/\{%-?\s*for\s+\w+\s+in\s+(allFields|allFieldsWithoutValues|fields|allAnswers)\b.*?%\}.*?\{%-?\s*endfor\s*-?%\}/s', '{allAnswers}', $text) ?? $text;
        $known = $more + [
            'form.name' => '{form.name}',
            'form.handle' => '{form.handle}',
            'craft.app.systemName' => '{site.name}',
            'general.systemName' => '{site.name}',
            'siteName' => '{site.name}',
            'currentSite.name' => '{site.name}',
            'siteUrl' => '{site.url}',
            'currentSite.baseUrl' => '{site.url}',
            'submission.id' => '{submission.id}',
            'submissionId' => '{submission.id}',
            'submission.uid' => '{submission.uid}',
            'submission.cpEditUrl' => '{submission.url}',
            'allFields' => '{allAnswers}',
        ];
        $text = preg_replace_callback('/\{\{-?\s*(.*?)\s*-?\}\}/s', function(array $match) use ($known): string {
            $expression = trim($match[1]);
            if (isset($known[$expression])) {
                return $known[$expression];
            }
            if (preg_match('/^dateCreated\b/', $expression)) {
                return '{submission.date}';
            }
            // A field by its handle, its value, or with a filter.
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:\.(?:value|valueAsString|label))?(?:\s*\|.*)?$/', $expression, $field) && isset($this->handles[$field[1]])) {
                return '{field:' . $this->handles[$field[1]] . '}';
            }

            return $match[0];
        }, $text) ?? $text;
        if (preg_match_all('/\{\{.*?\}\}|\{%.*?%\}/s', $text, $left) > 0) {
            $notes[] = $where . ': ' . Craft::t('quick-forms', 'Twig that Quick Forms shows as plain text: {code}. Use placeholders, or a condition on the notification.', [
                'code' => implode(' ', array_map(static fn(string $code): string => mb_substr($code, 0, 80), array_unique($left[0]))),
            ]);
        }

        return $text;
    }

    /**
     * JSON as the database returns it, or an array already decoded.
     *
     * @return array<mixed>
     */
    protected static function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Text on one line, cut to a length. */
    protected static function line(string $text, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? ''), 0, $max);
    }

    /**
     * File extensions for kinds of file as Craft names them (`image`, `pdf`), as a file field takes them: those of
     * the kinds that a file field can take. Empty when none can, and the field takes its usual ones.
     *
     * @param list<string> $kinds
     */
    protected static function extensionsOf(array $kinds): string
    {
        $all = \craft\helpers\Assets::getFileKinds();
        $uploads = Plugin::getInstance()->getUploads();
        $extensions = [];
        foreach ($kinds as $kind) {
            foreach ($all[$kind]['extensions'] ?? [] as $extension) {
                // Only those a field can take.
                if ($uploads->problemWith($extension) === null) {
                    $extensions[] = $extension;
                }
            }
        }

        return implode(', ', array_unique($extensions));
    }
}
