<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use DateTime;
use DateTimeZone;
use wedevstudios\quickforms\fields\Composite;
use wedevstudios\quickforms\logic\Expression;
use wedevstudios\quickforms\logic\ExpressionError;
use wedevstudios\quickforms\logic\Resolver;
use wedevstudios\quickforms\logic\Values;
use wedevstudios\quickforms\Plugin;

/**
 * A form's rules and calculations, between its document and {@see Resolver}.
 *
 * Rules live in the document's `rules` list:
 *
 * ```
 * {uid, target: field|page|submit|redirect|status, of: field or page UID|null, action: show|hide|goTo|set,
 *  when: {match: all|any, conditions: [{field: UID, operator, value} or a group, …]}, url: …|null, status: UID|null}
 * ```
 *
 * A field, page or the send button has at most one show or hide rule; redirect and status rules apply in order, the
 * first that holds winning. Notifications and integrations get rules of the same shape in later versions.
 */
final class Logic extends Component
{
    /** What a rule can apply to, and the actions for each. */
    public const TARGETS = [
        'field' => ['show', 'hide'],
        'page' => ['show', 'hide'],
        'submit' => ['show', 'hide'],
        'redirect' => ['goTo'],
        'status' => ['set'],
    ];

    /** Rule targets that only people with "Change advanced form settings" may change. */
    public const ADVANCED_TARGETS = ['redirect', 'status'];

    public const MAX_RULES = 200;
    public const MAX_CONDITIONS = 50;
    public const MAX_DEPTH = 3;

    /**
     * What {@see Resolver} and the page's script read: the fields with an answer, by page, the pages and the rules.
     * The same for every visitor, so it can go into a cached page.
     *
     * @param array<string, mixed> $document Normalised
     * @return array{fields: list<array<string, mixed>>, pages: list<string>, rules: list<array<string, mixed>>}
     */
    public function spec(array $document): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $fields = [];
        $pages = [];
        foreach ($document['pages'] as $page) {
            $pages[] = $page['uid'];
            foreach ($page['rows'] as $row) {
                foreach ($row['fields'] as $field) {
                    $type = $types->classOf($field['type']);
                    if ($type === null) {
                        continue;
                    }
                    // Fields without an answer (headings, text blocks) are there for their rules.
                    $entry = ['uid' => $field['uid'], 'handle' => $field['handle'], 'page' => $page['uid'], 'kind' => $type::hasValue() ? $type::valueKind() : 'none'];
                    if ($type::isComputed()) {
                        $entry += array_intersect_key($field['settings'], array_flip(['formula', 'format', 'decimals', 'currency', 'prefix', 'suffix']));
                    }
                    $fields[] = $entry;
                }
            }
        }

        return ['fields' => $fields, 'pages' => $pages, 'rules' => array_values($document['rules'] ?? [])];
    }

    /**
     * Whether a form has anything for the page's script to work out.
     *
     * @param array<string, mixed> $document
     */
    public function hasLogic(array $document): bool
    {
        if (($document['rules'] ?? []) !== []) {
            return true;
        }
        $types = Plugin::getInstance()->getFieldTypes();
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $field) {
            $type = $types->classOf($field['type']);
            if ($type !== null && $type::isComputed()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a form shows for a set of answers, by UID: which fields and pages show, whether it can be sent, the
     * answers that count (null for hidden fields, and each calculation's result), and where its redirect and
     * status rules point.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $values Answers by field UID, as field types normalise them
     * @return array{fields: array<string, bool>, pages: array<string, bool>, submit: bool, values: array<string, mixed>, redirect: string|null, status: string|null}
     */
    public function resolve(array $document, array $values, ?string $today = null): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        $byHandle = [];
        foreach ($fields as $uid => $field) {
            $type = $types->of($field);
            if ($type::hasValue()) {
                $byHandle[$field['handle']] = $type->logicValue($values[$uid] ?? null);
            }
        }
        $result = Resolver::resolve($this->spec($document), $byHandle, $today ?? $this->today());

        $shown = [];
        $answers = [];
        foreach ($fields as $uid => $field) {
            $type = $types->classOf($field['type']);
            $visible = $result['fields'][$field['handle']] ?? true;
            $shown[$uid] = $visible;
            if ($type !== null && $type::hasValue()) {
                $answers[$uid] = !$visible ? null : ($type::isComputed() ? ($result['values'][$field['handle']] ?? null) : ($values[$uid] ?? null));
            }
        }

        return [
            'fields' => $shown,
            'pages' => $result['pages'],
            'submit' => $result['submit'],
            'values' => $answers,
            'redirect' => $result['redirect'],
            'status' => $result['status'],
        ];
    }

    /**
     * Whether a group of conditions, such as a notification's "Send when", holds for answers that
     * {@see resolve()} gave: hidden fields count as unanswered.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $group
     * @param array<string, mixed> $values Answers by field UID, as {@see resolve()} gives them
     */
    public function holds(array $document, array $group, array $values): bool
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $handles = [];
        $byHandle = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            $handles[$uid] = $field['handle'];
            $type = $types->of($field);
            if ($type::hasValue()) {
                $byHandle[$field['handle']] = $type::isComputed() ? ($values[$uid] ?? null) : $type->logicValue($values[$uid] ?? null);
            }
        }

        return Resolver::test($group, $byHandle, $handles);
    }

    /**
     * What's wrong with a group of conditions outside a rule, such as a notification's "Send when", by path.
     *
     * @param array<string, mixed> $document Normalised
     * @return array<string, string>
     */
    public function checkConditions(array $document, mixed $group, string $path): array
    {
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        $count = 0;
        $errors = $this->checkGroup($group, $path, 1, $count, $fields, null);
        if ($count > self::MAX_CONDITIONS) {
            $errors[$path] = Craft::t('quick-forms', 'A rule can have {max} conditions at most.', ['max' => self::MAX_CONDITIONS]);
        }

        return $errors;
    }

    /**
     * Today's date in the site's time zone, for `today()` and `age()`.
     */
    public function today(): string
    {
        return (new DateTime('now', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
    }

    /**
     * Rules with every key in place, for a document that passed {@see check()}.
     *
     * @param array<mixed> $rules
     * @return list<array<string, mixed>>
     */
    public function normalizeRules(array $rules): array
    {
        return array_values(array_map(static fn(array $rule): array => [
            'uid' => strtolower((string)($rule['uid'] ?? StringHelper::UUID())),
            'target' => $rule['target'] ?? 'field',
            'of' => isset($rule['of']) ? strtolower((string)$rule['of']) : null,
            'action' => $rule['action'] ?? 'show',
            'when' => $rule['when'] ?? ['match' => 'all', 'conditions' => []],
            'url' => $rule['url'] ?? null,
            'status' => $rule['status'] ?? null,
        ], array_filter($rules, 'is_array')));
    }

    /**
     * What's wrong with a document's rules and calculations, by path. The document's structure must have passed.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<mixed> $rules As sent, before normalising
     * @return array<string, string>
     */
    public function check(array $document, array $rules): array
    {
        $errors = [];
        $types = Plugin::getInstance()->getFieldTypes();
        $paths = [];
        $fields = [];
        $pages = [];
        foreach ($document['pages'] as $p => $page) {
            $pages[$page['uid']] = true;
            foreach ($page['rows'] as $r => $row) {
                foreach ($row['fields'] as $f => $field) {
                    $paths[$field['uid']] = "pages.$p.rows.$r.fields.$f";
                    $fields[$field['uid']] = $field;
                }
            }
        }

        if (!array_is_list($rules) || count($rules) > self::MAX_RULES) {
            return ['rules' => Craft::t('quick-forms', 'A form can have {max} rules at most.', ['max' => self::MAX_RULES])];
        }
        $taken = [];
        foreach ($rules as $i => $rule) {
            $path = "rules.$i";
            if (!is_array($rule) || array_is_list($rule)) {
                $errors[$path] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            foreach (array_diff(array_keys($rule), ['uid', 'target', 'of', 'action', 'when', 'url', 'status']) as $key) {
                $errors["$path.$key"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
            }
            if (isset($rule['uid']) && !(is_string($rule['uid']) && StringHelper::isUUID($rule['uid']))) {
                $errors["$path.uid"] = Craft::t('quick-forms', 'This must be a UID.');
            }
            $target = $rule['target'] ?? null;
            if (!is_string($target) || !isset(self::TARGETS[$target])) {
                $errors["$path.target"] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', array_keys(self::TARGETS))]);
                continue;
            }
            if (!in_array($rule['action'] ?? null, self::TARGETS[$target], true)) {
                $errors["$path.action"] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', self::TARGETS[$target])]);
            }
            $of = is_string($rule['of'] ?? null) ? strtolower($rule['of']) : ($rule['of'] ?? null);
            $exists = match ($target) {
                'field' => is_string($of) && isset($fields[$of]),
                'page' => is_string($of) && isset($pages[$of]),
                default => $of === null,
            };
            if (!$exists) {
                $errors["$path.of"] = in_array($target, ['field', 'page'], true)
                    ? Craft::t('quick-forms', 'This rule is for a part of the form that isn’t there.')
                    : Craft::t('quick-forms', 'This must be empty.');
            }
            if (in_array($target, ['field', 'page', 'submit'], true)) {
                $key = $target . '|' . (is_string($of) ? $of : '');
                if (isset($taken[$key])) {
                    $errors["$path.of"] = Craft::t('quick-forms', 'There’s already a rule for this.');
                }
                $taken[$key] = true;
            }
            if ($target === 'redirect') {
                $url = $rule['url'] ?? null;
                $documents = Plugin::getInstance()->getDocuments();
                if (!is_string($url) || mb_strlen($url) > 2000 || !$documents->isRedirectUrl($url)) {
                    $errors["$path.url"] = Craft::t('quick-forms', 'Give an address that starts with https://, http:// or /.');
                } elseif (($unknown = Plugin::getInstance()->getPlaceholders()->unknown($url, $document)) !== []) {
                    $errors["$path.url"] = Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
                }
            } elseif (($rule['url'] ?? null) !== null) {
                $errors["$path.url"] = Craft::t('quick-forms', 'This must be empty.');
            }
            if ($target === 'status') {
                if (!is_string($rule['status'] ?? null) || !isset(Plugin::getInstance()->getStatuses()->all()[$rule['status']])) {
                    $errors["$path.status"] = Craft::t('quick-forms', 'Choose a status.');
                }
            } elseif (($rule['status'] ?? null) !== null) {
                $errors["$path.status"] = Craft::t('quick-forms', 'This must be empty.');
            }
            $count = 0;
            $errors += $this->checkGroup($rule['when'] ?? null, "$path.when", 1, $count, $fields, $target === 'field' ? $of : null);
            if ($count > self::MAX_CONDITIONS) {
                $errors["$path.when"] = Craft::t('quick-forms', 'A rule can have {max} conditions at most.', ['max' => self::MAX_CONDITIONS]);
            }
        }

        return $errors + $this->checkFormulas($fields, $paths);
    }

    /**
     * Words for why a formula can't be read, in the reader's language.
     */
    public function message(ExpressionError $error): string
    {
        $params = $error->params;

        return match ($error->kind) {
            'empty' => Craft::t('quick-forms', 'Write the calculation.'),
            'tooLong' => Craft::t('quick-forms', 'A calculation can be {max, number} characters at most.', ['max' => Expression::MAX_LENGTH]),
            'tooDeep' => Craft::t('quick-forms', 'This calculation has too many brackets inside each other.'),
            'expected' => Craft::t('quick-forms', 'The calculation needs “{token}” here.', ['token' => $params['token'] ?? '']),
            'incomplete' => Craft::t('quick-forms', 'The calculation stops before it’s complete.'),
            'unclosedText' => Craft::t('quick-forms', 'Text in the calculation needs a closing quotation mark.'),
            'badReference' => Craft::t('quick-forms', 'Write a field in a calculation as its handle in curly brackets, such as {example}.', ['example' => '{price}']),
            'unknownFunction' => Craft::t('quick-forms', 'The calculation uses “{name}”, which isn’t one of its functions.', ['name' => $params['name'] ?? '']),
            'arguments' => Craft::t('quick-forms', '“{name}” in the calculation has the wrong number of values.', ['name' => $params['name'] ?? '']),
            default => Craft::t('quick-forms', 'There’s something unexpected in the calculation: “{token}”.', ['token' => $params['token'] ?? '']),
        };
    }

    /**
     * @param array<string, array<string, mixed>> $fields By UID
     * @return array<string, string>
     */
    private function checkGroup(mixed $group, string $path, int $depth, int &$count, array $fields, ?string $self): array
    {
        if (!is_array($group) || array_is_list($group)) {
            return [$path => Craft::t('quick-forms', 'This must be an object.')];
        }
        $errors = [];
        foreach (array_diff(array_keys($group), ['match', 'conditions']) as $key) {
            $errors["$path.$key"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
        }
        if (!in_array($group['match'] ?? null, ['all', 'any'], true)) {
            $errors["$path.match"] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => 'all, any']);
        }
        $conditions = $group['conditions'] ?? null;
        if (!is_array($conditions) || !array_is_list($conditions) || $conditions === []) {
            return $errors + ["$path.conditions" => Craft::t('quick-forms', 'Add at least one condition.')];
        }
        $types = Plugin::getInstance()->getFieldTypes();
        foreach ($conditions as $i => $condition) {
            $at = "$path.conditions.$i";
            if (is_array($condition) && array_key_exists('match', $condition)) {
                $errors += $depth >= self::MAX_DEPTH
                    ? [$at => Craft::t('quick-forms', 'Groups of conditions can go {max} deep at most.', ['max' => self::MAX_DEPTH])]
                    : $this->checkGroup($condition, $at, $depth + 1, $count, $fields, $self);
                continue;
            }
            $count++;
            if (!is_array($condition) || array_is_list($condition)) {
                $errors[$at] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            foreach (array_diff(array_keys($condition), ['field', 'operator', 'value']) as $key) {
                $errors["$at.$key"] = Craft::t('quick-forms', 'This setting doesn’t exist.');
            }
            $uid = is_string($condition['field'] ?? null) ? strtolower($condition['field']) : '';
            $type = isset($fields[$uid]) ? $types->classOf($fields[$uid]['type']) : null;
            if ($type === null || !$type::hasValue() || Resolver::OPERATORS[$type::valueKind()] === []) {
                $errors["$at.field"] = Craft::t('quick-forms', 'Choose a field with an answer.');
                continue;
            }
            if ($uid === $self) {
                $errors["$at.field"] = Craft::t('quick-forms', 'A field can’t depend on its own answer.');
                continue;
            }
            $kind = $type::valueKind();
            $operator = $condition['operator'] ?? null;
            if (!in_array($operator, Resolver::OPERATORS[$kind], true)) {
                $errors["$at.operator"] = Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', Resolver::OPERATORS[$kind])]);
                continue;
            }
            $value = $condition['value'] ?? null;
            $error = match (true) {
                in_array($operator, Resolver::NO_VALUE, true) => $value === null ? null : Craft::t('quick-forms', 'This must be empty.'),
                in_array($operator, Resolver::LIST_VALUE, true) => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= 100
                    && array_filter($value, static fn($item) => !is_string($item) || mb_strlen($item) > 255) === []
                    ? null : Craft::t('quick-forms', 'Choose at least one answer.'),
                !is_string($value) && !is_int($value) && !is_float($value), is_string($value) && mb_strlen($value) > 255 => Craft::t('quick-forms', 'Give an answer to compare with, 255 characters at most.'),
                in_array($operator, ['lt', 'lte', 'gt', 'gte'], true) && $kind === 'date' && !$this->isDate($value) => Craft::t('quick-forms', 'This must be a date as YYYY-MM-DD.'),
                in_array($operator, ['lt', 'lte', 'gt', 'gte'], true) && $kind !== 'date' && !is_numeric($value) => Craft::t('quick-forms', 'This must be a number.'),
                default => null,
            };
            if ($error !== null) {
                $errors["$at.value"] = $error;
            }
        }

        return $errors;
    }

    /**
     * Whether a value is a date as YYYY-MM-DD.
     */
    public function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && Values::toDays($value) !== null;
    }

    /**
     * Each calculation reads fields that exist, and none depends on itself.
     *
     * @param array<string, array<string, mixed>> $fields By UID
     * @param array<string, string> $paths
     * @return array<string, string>
     */
    private function checkFormulas(array $fields, array $paths): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $byHandle = [];
        foreach ($fields as $field) {
            $byHandle[$field['handle']] = $field;
        }
        $errors = [];
        $reads = [];
        foreach ($fields as $uid => $field) {
            $type = $types->classOf($field['type']);
            if ($type === null || !$type::isComputed()) {
                continue;
            }
            try {
                $references = Expression::references((string)($field['settings']['formula'] ?? ''));
            } catch (ExpressionError) {
                // Reported with the field's settings.
                continue;
            }
            $path = "$paths[$uid].settings.formula";
            $reads[$field['handle']] = [];
            foreach ($references as $reference) {
                [$handle, $sub] = array_pad(explode('.', $reference, 2), 2, null);
                $target = $byHandle[$handle] ?? null;
                $targetType = $target !== null ? $types->classOf($target['type']) : null;
                if ($target === null || $targetType === null || !$targetType::hasValue()) {
                    $errors[$path] ??= Craft::t('quick-forms', 'There’s no field with the handle “{handle}” to calculate with.', ['handle' => $handle]);
                    continue;
                }
                if ($handle === $field['handle']) {
                    $errors[$path] ??= Craft::t('quick-forms', 'A calculation can’t use its own result.');
                    continue;
                }
                if ($sub !== null) {
                    $subs = is_subclass_of($targetType, Composite::class) ? array_column($target['settings']['fields'] ?? [], 'handle') : [];
                    if (!in_array($sub, $subs, true)) {
                        $errors[$path] ??= Craft::t('quick-forms', '“{handle}” has no field with the handle “{sub}”.', ['handle' => $handle, 'sub' => $sub]);
                    }
                }
                if ($targetType::isComputed()) {
                    $reads[$field['handle']][] = $handle;
                }
            }
        }

        // A calculation that reads itself through others never settles.
        foreach (array_keys($reads) as $start) {
            $seen = [];
            $stack = [[$start, [$start]]];
            while ($stack !== []) {
                [$at, $trail] = array_pop($stack);
                foreach ($reads[$at] ?? [] as $next) {
                    if ($next === $start) {
                        $errors["{$paths[$byHandle[$start]['uid']]}.settings.formula"] ??= Craft::t('quick-forms', 'This calculation depends on its own result through {names}.', ['names' => implode(', ', array_slice($trail, 1)) ?: $start]);
                        continue 3;
                    }
                    if (!isset($seen[$next])) {
                        $seen[$next] = true;
                        $stack[] = [$next, [...$trail, $next]];
                    }
                }
            }
        }

        return $errors;
    }
}
