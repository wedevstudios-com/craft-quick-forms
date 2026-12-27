<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use JsonException;
use wedevstudios\quickforms\fields\FieldType;
use wedevstudios\quickforms\helpers\Schema;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\spam\Providers;

/**
 * The form document: one JSON structure that holds a whole form, read by the renderer, the validator, the builder,
 * GraphQL, the JSON endpoint, MCP and export alike.
 *
 * ```
 * {schema, uid, handle, name, settings: {...},
 *  pages: [{uid, label, rows: [{uid, fields: [{uid, type, handle, label, instructions, required, hideLabel, settings}]}]}],
 *  rules: [], notifications: [], integrations: []}
 * ```
 *
 * Every page, row and field has a UID that never changes, so translations, submissions and imports can refer to
 * them. Documents are checked strictly: unknown keys, wrong types and unknown field types are refused.
 */
class Documents extends Component
{
    public const SCHEMA_VERSION = 1;

    /** The most a document can be, encoded. */
    public const MAX_BYTES = 512 * 1024;
    public const MAX_PAGES = 50;
    public const MAX_ROWS = 200;
    public const MAX_PER_ROW = 4;
    public const MAX_FIELDS = 500;

    /** Settings that only people with "Change advanced form settings" may change. */
    public const ADVANCED_SETTINGS = [
        'afterSubmit', 'redirectEntry', 'redirectUrl', 'retentionDays', 'retentionUntil', 'storeData', 'storeIp',
        'honeypot', 'minSeconds', 'proofOfWork', 'rateLimit', 'contentRules', 'acceptWithoutScript', 'spamResponse',
        'captcha', 'spamService', 'savePartials', 'captureUtm', 'captureParameters', 'pdfTemplate',
        'approvalSteps', 'approvedStatus', 'rejectedStatus', 'allowEditing', 'editDays', 'publicSubmissions', 'publicFields',
        'showResults', 'resultsMinimum', 'agentTool', 'aiFields', 'aiSpam', 'aiRouteField', 'aiRouteCategories',
    ];

    /** The URL parameters `captureUtm` keeps. */
    public const UTM_PARAMETERS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /**
     * Field types that only people with "Change advanced form settings" may add, change or remove: a hidden field
     * carries a value nobody sees, which notifications and integrations may send on.
     */
    public const ADVANCED_TYPES = ['hidden', 'payment'];

    public const HANDLE_PATTERN = '/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/';

    /**
     * Handles that a field can't have: names the plugin reads from requests and submissions, and Craft's own
     * reserved words (the same list on Craft 5 and Craft 6).
     */
    public const RESERVED_HANDLES = [
        // The plugin's
        'action', 'redirect', 'token', 'site', 'notes', 'code', 'form', 'formId', 'formUid', 'page', 'submission',
        'submissionId', 'values', 'files', 'csrf', 'spam', 'ip', 'user', 'userId', 'assignee', 'p', 'qf', 'quickForms',
        // Craft 5's CSRF field; the configured name is refused too.
        'CRAFT_CSRF_TOKEN',
        // Craft's (craft\base\Field::RESERVED_HANDLES and HandleValidator::$baseReservedWords)
        'ancestors', 'applyingDraft', 'archived', 'attribute', 'attributeLabel', 'attributeLabels', 'attributeNames',
        'attributes', 'awaitingFieldValues', 'behavior', 'behaviors', 'canSetProperties', 'canonical', 'children',
        'contentTable', 'dateCreated', 'dateDeleted', 'dateLastMerged', 'dateUpdated', 'descendants', 'draftId',
        'duplicateOf', 'enabled', 'enabledForSite', 'error', 'errorSummary', 'errors', 'false', 'fieldLayoutId',
        'fieldValue', 'fieldValues', 'fields', 'firstSave', 'from', 'groupBy', 'handle', 'hardDelete', 'hasMethods',
        'having', 'icon', 'id', 'indexBy', 'isNewForSite', 'isProvisionalDraft', 'join', 'language', 'level', 'lft',
        'link', 'localized', 'mergingCanonicalChanges', 'n', 'name', 'newSiteIds', 'next', 'nextSibling', 'no', 'owner',
        'params', 'parent', 'parents', 'prev', 'prevSibling', 'previewing', 'propagateAll', 'propagateRequired',
        'propagating', 'ref', 'relatedToAssets', 'relatedToCategories', 'relatedToEntries', 'relatedToTags',
        'relatedToUsers', 'resaving', 'revisionId', 'rgt', 'root', 'rules', 'scenario', 'searchKeywords', 'searchScore',
        'select', 'selectOption', 'siblings', 'siteId', 'siteSettingsId', 'slug', 'sortOrder', 'status', 'structureId',
        'tempId', 'this', 'title', 'trashed', 'true', 'uid', 'union', 'updatingFromDerivative', 'uri', 'url', 'viewMode',
        'where', 'withQueries', 'y', 'yes',
    ];

    /**
     * The settings of a form, described for {@see Schema}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function settingsSchema(): array
    {
        return [
            'submitLabel' => ['type' => 'string', 'max' => 100, 'default' => Craft::t('quick-forms', 'Send'), 'translatable' => true],
            'successMessage' => ['type' => 'text', 'max' => 2000, 'default' => Craft::t('quick-forms', 'Thank you. We’ve received your answers.'), 'translatable' => true],
            'errorMessage' => ['type' => 'text', 'max' => 500, 'default' => Craft::t('quick-forms', 'There’s a problem with your answers.'), 'translatable' => true],
            'afterSubmit' => ['type' => 'enum', 'values' => ['message', 'entry', 'url'], 'default' => 'message'],
            'redirectEntry' => ['type' => 'uid', 'nullable' => true, 'default' => null],
            'redirectUrl' => ['type' => 'string', 'max' => 2000, 'default' => ''],
            'retentionDays' => ['type' => 'int', 'min' => 1, 'max' => 3650, 'default' => 365],
            'retentionUntil' => ['type' => 'date', 'default' => ''],
            'storeData' => ['type' => 'bool', 'default' => true],
            'storeIp' => ['type' => 'bool', 'default' => false],
            'description' => ['type' => 'text', 'max' => 1000, 'default' => ''],
            // Spam protection: the built-in checks are on by default.
            'honeypot' => ['type' => 'bool', 'default' => true],
            'minSeconds' => ['type' => 'int', 'min' => 0, 'max' => 3600, 'default' => 3],
            'proofOfWork' => ['type' => 'bool', 'default' => true],
            'rateLimit' => ['type' => 'int', 'min' => 0, 'max' => 10000, 'default' => 10],
            'contentRules' => ['type' => 'bool', 'default' => true],
            'acceptWithoutScript' => ['type' => 'bool', 'default' => false],
            'spamResponse' => ['type' => 'enum', 'values' => ['success', 'message'], 'default' => 'success'],
            'spamMessage' => ['type' => 'text', 'max' => 500, 'default' => Craft::t('quick-forms', 'We couldn’t accept your answers. Please try again later, or contact us another way.'), 'translatable' => true],
            'captcha' => ['type' => 'enum', 'values' => ['', ...Providers::CAPTCHAS], 'default' => ''],
            'spamService' => ['type' => 'enum', 'values' => ['', ...Providers::SERVICES], 'default' => ''],
            // Forms with more than one page.
            'nextLabel' => ['type' => 'string', 'max' => 100, 'default' => Craft::t('quick-forms', 'Next'), 'translatable' => true],
            'backLabel' => ['type' => 'string', 'max' => 100, 'default' => Craft::t('quick-forms', 'Back'), 'translatable' => true],
            'showProgress' => ['type' => 'bool', 'default' => true],
            'showSummary' => ['type' => 'bool', 'default' => false],
            // Save and continue later, by a link only the visitor gets.
            'allowResume' => ['type' => 'bool', 'default' => false],
            'resumeDays' => ['type' => 'int', 'min' => 1, 'max' => 365, 'default' => 30],
            'saveLabel' => ['type' => 'string', 'max' => 100, 'default' => Craft::t('quick-forms', 'Save and continue later'), 'translatable' => true],
            // Answers kept as visitors go from page to page, before they send the form.
            'savePartials' => ['type' => 'bool', 'default' => false],
            // URL parameters kept with each submission: the five utm_ ones, and any listed.
            'captureUtm' => ['type' => 'bool', 'default' => false],
            'captureParameters' => ['type' => 'string', 'max' => 500, 'default' => ''],
            // A template in the project for the form's PDFs; the plugin's `_quick-forms/pdf` when there's none.
            'pdfTemplate' => ['type' => 'string', 'max' => 500, 'default' => ''],
            // The inbox: approval steps a new submission goes through, and the status it ends in.
            'approvalSteps' => ['type' => 'steps', 'max' => Inbox::MAX_STEPS, 'default' => []],
            'approvedStatus' => ['type' => 'status', 'default' => ''],
            'rejectedStatus' => ['type' => 'status', 'default' => ''],
            // Changing one's answers later, by a signed link in a notification.
            'allowEditing' => ['type' => 'bool', 'default' => false],
            'editDays' => ['type' => 'int', 'min' => 1, 'max' => Inbox::MAX_EDIT_DAYS, 'default' => 7],
            // Submissions with a public status shown on the site, with only these fields (handles, by commas).
            'publicSubmissions' => ['type' => 'bool', 'default' => false],
            'publicFields' => ['type' => 'string', 'max' => 2000, 'default' => ''],
            // One question at a time, in the same markup.
            'display' => ['type' => 'enum', 'values' => ['standard', 'conversational'], 'default' => 'standard'],
            // Quizzes: choices have scores, and each submission's score is worked out on the server.
            'scoring' => ['type' => 'bool', 'default' => false],
            // Polls: what everyone has answered so far, shown after a post once enough people have.
            'showResults' => ['type' => 'bool', 'default' => false],
            'resultsMinimum' => ['type' => 'int', 'min' => 1, 'max' => 1000, 'default' => 5],
            // AI agents in the visitor's browser (WebMCP): the form says it's a tool they may fill in. They never
            // send it themselves; the visitor does.
            'agentTool' => ['type' => 'bool', 'default' => false],
            'agentDescription' => ['type' => 'text', 'max' => 500, 'default' => '', 'translatable' => true],
            // AI, when an admin has turned it on: the fields whose answers may go to it (handles, by commas), and
            // what it does with them as each post comes in.
            'aiFields' => ['type' => 'string', 'max' => 2000, 'default' => ''],
            'aiSpam' => ['type' => 'bool', 'default' => false],
            'aiRouteField' => ['type' => 'string', 'max' => 64, 'default' => ''],
            'aiRouteCategories' => ['type' => 'string', 'max' => 2000, 'default' => ''],
        ];
    }

    /**
     * A new form with one page and no fields.
     *
     * @return array<string, mixed>
     */
    public function blank(string $name, string $handle): array
    {
        return $this->normalize([
            'uid' => StringHelper::UUID(),
            'handle' => $handle,
            'name' => $name,
            'settings' => ['retentionDays' => Plugin::getInstance()->getSettings()->defaultRetentionDays],
            'pages' => [['uid' => StringHelper::UUID(), 'label' => Craft::t('quick-forms', 'Page 1'), 'rows' => []]],
        ]);
    }

    /**
     * A document with every key in its place and order, and defaults for what's missing. Only for documents
     * that {@see self::check()} accepted.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function normalize(array $document): array
    {
        return [
            'schema' => self::SCHEMA_VERSION,
            'uid' => strtolower($document['uid'] ?? StringHelper::UUID()),
            'handle' => $document['handle'] ?? '',
            'name' => $document['name'] ?? '',
            'settings' => Schema::normalize(self::settingsSchema(), $document['settings'] ?? []),
            'pages' => array_map(fn(array $page): array => [
                'uid' => strtolower($page['uid'] ?? StringHelper::UUID()),
                'label' => $page['label'] ?? '',
                'rows' => array_map(fn(array $row): array => [
                    'uid' => strtolower($row['uid'] ?? StringHelper::UUID()),
                    'fields' => array_map($this->normalizeField(...), array_values($row['fields'] ?? [])),
                ], array_values($page['rows'] ?? [])),
            ], array_values($document['pages'] ?? [])),
            'rules' => Plugin::getInstance()->getLogic()->normalizeRules(is_array($document['rules'] ?? null) ? $document['rules'] : []),
            'notifications' => Plugin::getInstance()->getNotifications()->normalize(is_array($document['notifications'] ?? null) ? $document['notifications'] : []),
            'integrations' => Plugin::getInstance()->getIntegrations()->normalize(is_array($document['integrations'] ?? null) ? $document['integrations'] : []),
        ];
    }

    /**
     * What's wrong with a document, by path, such as `pages.0.rows.1.fields.0.handle`. Empty when it can be saved.
     *
     * @return array<string, string>
     */
    public function check(mixed $document): array
    {
        $errors = $this->checkStructure($document);
        if ($errors !== []) {
            return $errors;
        }
        /** @var array<string, mixed> $document */
        $normalized = $this->normalize($document);

        // Each UID once, and each handle once whatever its case.
        $uids = [strtolower($normalized['uid']) => 'uid'];
        $handles = [];
        $count = 0;
        foreach ($normalized['pages'] as $p => $page) {
            $errors += $this->unique($uids, $page['uid'], "pages.$p.uid");
            foreach ($page['rows'] as $r => $row) {
                $errors += $this->unique($uids, $row['uid'], "pages.$p.rows.$r.uid");
                foreach ($row['fields'] as $f => $field) {
                    $path = "pages.$p.rows.$r.fields.$f";
                    $count++;
                    $errors += $this->unique($uids, $field['uid'], "$path.uid");
                    $key = strtolower($field['handle']);
                    if (isset($handles[$key])) {
                        $errors["$path.handle"] = Craft::t('quick-forms', 'Another field has the handle “{handle}”.', ['handle' => $field['handle']]);
                    }
                    $handles[$key] = true;
                    $errors += $this->checkFieldRules($field, $path);
                    $errors += $this->checkUploads($field, $path, $normalized['settings']['storeData']);
                    $inner = [];
                    foreach ($field['settings']['fields'] ?? [] as $i => $sub) {
                        $subPath = "$path.settings.fields.$i";
                        $errors += $this->unique($uids, $sub['uid'], "$subPath.uid") + $this->checkFieldRules($sub, $subPath);
                        if (isset($inner[strtolower($sub['handle'])])) {
                            $errors["$subPath.handle"] = Craft::t('quick-forms', 'Another field has the handle “{handle}”.', ['handle' => $sub['handle']]);
                        }
                        $inner[strtolower($sub['handle'])] = true;
                    }
                }
            }
        }
        if ($count > self::MAX_FIELDS) {
            $errors['pages'] = Craft::t('quick-forms', 'A form can have {max} fields at most.', ['max' => self::MAX_FIELDS]);
        }

        $settings = $normalized['settings'];
        if ($settings['afterSubmit'] === 'entry' && $settings['redirectEntry'] === null) {
            $errors['settings.redirectEntry'] = Craft::t('quick-forms', 'Choose the entry to go to.');
        }
        if ($settings['afterSubmit'] === 'url' && !$this->isRedirectUrl($settings['redirectUrl'])) {
            $errors['settings.redirectUrl'] = Craft::t('quick-forms', 'Give an address that starts with https://, http:// or /.');
        }
        if ($settings['pdfTemplate'] !== '' && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_\-]*(/[A-Za-z0-9_][A-Za-z0-9_\-.]*)*$~', $settings['pdfTemplate']) !== 1) {
            $errors['settings.pdfTemplate'] = Craft::t('quick-forms', 'Give the path of a template in your project’s templates folder, such as {example}.', ['example' => '_pdfs/claim']);
        }
        foreach (preg_split('/[\s,]+/', trim($settings['captureParameters'])) ?: [] as $name) {
            if ($name !== '' && preg_match(FieldType::PARAMETER_PATTERN, $name) !== 1) {
                $errors['settings.captureParameters'] = Craft::t('quick-forms', '“{name}” isn’t a URL parameter name. Use letters, digits, dots, dashes and underscores, separated by commas.', ['name' => $name]);
                break;
            }
        }
        $errors += $this->checkAi($normalized);
        $errors += Plugin::getInstance()->getLogic()->check($normalized, is_array($document['rules'] ?? null) ? $document['rules'] : []);
        $errors += Plugin::getInstance()->getNotifications()->check($normalized, $document['notifications'] ?? null);
        $errors += Plugin::getInstance()->getIntegrations()->check($normalized, $document['integrations'] ?? null);
        $errors += Plugin::getInstance()->getPayments()->check($normalized);
        $errors += Plugin::getInstance()->getEncryption()->check($normalized);
        $unknown = Plugin::getInstance()->getPlaceholders()->unknown($settings['redirectUrl'] . ' ' . $settings['successMessage'], $normalized);
        if ($unknown !== []) {
            $errors['settings.successMessage'] ??= Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
        }

        if (strlen($this->encode($normalized)) > self::MAX_BYTES) {
            $errors[''] = Craft::t('quick-forms', 'The form is too large.');
        }

        return $errors;
    }

    /**
     * What a change from one document to another does that needs "Change advanced form settings": advanced
     * settings, hidden fields, who gets notifications, and the handles of the form and of fields it had before, which templates,
     * placeholders and integrations use. Both documents must have passed {@see self::check()}.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return string[] What changed: `handle`, `settings.<name>`, `rules.<uid>` (redirect and status rules),
     *     `notifications.<uid>` (who gets them), `integrations.<uid>`, `fields.<uid>` or `fields.<uid>.handle`
     */
    public function advancedChanges(array $old, array $new): array
    {
        $old = $this->normalize($old);
        $new = $this->normalize($new);
        $changes = $old['handle'] !== $new['handle'] ? ['handle'] : [];
        foreach (self::ADVANCED_SETTINGS as $name) {
            if ($old['settings'][$name] !== $new['settings'][$name]) {
                $changes[] = "settings.$name";
            }
        }
        $rules = static fn(array $document): array => array_column(array_filter(
            $document['rules'],
            static fn(array $rule): bool => in_array($rule['target'], Logic::ADVANCED_TARGETS, true),
        ), null, 'uid');
        $oldRules = $rules($old);
        $newRules = $rules($new);
        foreach ($oldRules + $newRules as $uid => $rule) {
            if (!isset($oldRules[$uid], $newRules[$uid]) || $this->encode($oldRules[$uid]) !== $this->encode($newRules[$uid])) {
                $changes[] = "rules.$uid";
            }
        }
        foreach (Plugin::getInstance()->getNotifications()->advancedChanges($old['notifications'], $new['notifications']) as $uid) {
            $changes[] = "notifications.$uid";
        }
        foreach (Plugin::getInstance()->getIntegrations()->changes($old['integrations'], $new['integrations']) as $uid) {
            $changes[] = "integrations.$uid";
        }
        $before = $this->fieldsOf($old);
        $after = $this->fieldsOf($new);
        foreach ($before + $after as $uid => $field) {
            $was = $before[$uid] ?? null;
            $is = $after[$uid] ?? null;
            $advanced = in_array($was['type'] ?? null, self::ADVANCED_TYPES, true) || in_array($is['type'] ?? null, self::ADVANCED_TYPES, true);
            if ($advanced && ($was === null || $is === null || $this->encode($was) !== $this->encode($is))) {
                $changes[] = "fields.$uid";
            } elseif ($was !== null && $is !== null && $was['handle'] !== $is['handle']) {
                $changes[] = "fields.$uid.handle";
            }
        }

        return $changes;
    }

    /**
     * What a change from one document to another does that only admins may do: add, change or remove an
     * integration that creates entries or users, or give a notification's sender an environment variable.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return string[] `integrations.<uid>` and `notifications.<uid>.from`
     */
    public function adminChanges(array $old, array $new): array
    {
        $old = $this->normalize($old);
        $new = $this->normalize($new);
        $plugin = Plugin::getInstance();

        return [
            ...array_map(static fn(string $uid): string => "integrations.$uid", $plugin->getIntegrations()->adminChanges($old['integrations'], $new['integrations'])),
            ...array_map(static fn(string $uid): string => "notifications.$uid.from", $plugin->getNotifications()->adminChanges($old['notifications'], $new['notifications'])),
        ];
    }

    /**
     * A document as JSON, the same bytes for the same document.
     *
     * @param array<string, mixed> $document
     */
    public function encode(array $document, bool $pretty = false): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    /**
     * @return array<string, mixed>|null Null for text that isn't a JSON object
     */
    public function decode(string $json): ?array
    {
        try {
            $document = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($document) && !array_is_list($document) ? $document : null;
    }

    /**
     * The fields of a document in order, by UID.
     *
     * @param array<string, mixed> $document
     * @return array<string, array<string, mixed>>
     */
    public function fieldsOf(array $document): array
    {
        $fields = [];
        foreach ($document['pages'] ?? [] as $page) {
            foreach ($page['rows'] ?? [] as $row) {
                foreach ($row['fields'] ?? [] as $field) {
                    $fields[$field['uid']] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * A field by its handle.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>|null
     */
    public function fieldByHandle(array $document, string $handle): ?array
    {
        foreach ($this->fieldsOf($document) as $field) {
            if (strcasecmp($field['handle'], $handle) === 0) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The same document with new UIDs throughout, for a copy. References to the old UIDs elsewhere in the document
     * (rules, notifications, integrations) follow.
     *
     * @param array<string, mixed> $document
     * @param array<string, string>|null $map Set to the new UIDs by old UID
     * @param-out array<string, string> $map
     * @return array<string, mixed>
     */
    public function withNewUids(array $document, ?array &$map = null): array
    {
        $uids = [$document['uid'] => StringHelper::UUID()];
        foreach ($document['pages'] as $page) {
            $uids[$page['uid']] = StringHelper::UUID();
            foreach ($page['rows'] as $row) {
                $uids[$row['uid']] = StringHelper::UUID();
                foreach ($row['fields'] as $field) {
                    $uids[$field['uid']] = StringHelper::UUID();
                }
            }
        }
        /** @var array<string, string> $uids */
        $map = $uids;
        $json = strtr($this->encode($document), $uids);

        return $this->normalize((array)json_decode($json, true, 64, JSON_THROW_ON_ERROR));
    }

    /**
     * Whether a field handle is free to use.
     */
    public function isReserved(string $handle): bool
    {
        $handle = strtolower($handle);
        $csrf = strtolower((string)Craft::$app->getConfig()->getGeneral()->csrfTokenName);

        return $handle === $csrf || in_array($handle, array_map(strtolower(...), self::RESERVED_HANDLES), true);
    }

    /**
     * Whether a form can send people to an address after it's submitted: a path on the site, or http(s).
     */
    public function isRedirectUrl(string $url): bool
    {
        if (preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            return false;
        }

        // No placeholder in the host: `https://example.com{field:x}` could become another site.
        return str_starts_with($url, '/') && !str_starts_with($url, '//')
            || preg_match('~^https?://[^/?#{}]+(?:[/?#]|$)~i', $url) === 1;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private function normalizeField(array $field): array
    {
        $type = Plugin::getInstance()->getFieldTypes()->classOf((string)($field['type'] ?? ''));

        $settings = $type !== null ? Schema::normalize($type::settings(), $field['settings'] ?? []) : ($field['settings'] ?? []);
        if ($type !== null && $type::subFieldTypes() !== [] && is_array($settings['fields'] ?? null)) {
            $settings['fields'] = array_map($this->normalizeField(...), array_values(array_filter($settings['fields'], 'is_array')));
        }

        return [
            'uid' => strtolower($field['uid'] ?? StringHelper::UUID()),
            'type' => $field['type'] ?? '',
            'handle' => $field['handle'] ?? '',
            ...Schema::normalize(FieldType::COMMON, $field),
            'settings' => $settings,
        ];
    }

    /**
     * The AI settings: listed fields that exist, and a hidden field for the category a post gets.
     *
     * @param array<string, mixed> $document Normalised
     * @return array<string, string>
     */
    private function checkAi(array $document): array
    {
        $settings = $document['settings'];
        $errors = [];
        $unknown = array_filter(Ai::handles($settings['aiFields']), fn(string $handle): bool => $this->fieldByHandle($document, $handle) === null);
        if ($unknown !== []) {
            $errors['settings.aiFields'] = Craft::t('quick-forms', 'These fields don’t exist: {handles}', ['handles' => implode(', ', $unknown)]);
        }
        if ($settings['aiRouteField'] !== '') {
            $field = $this->fieldByHandle($document, $settings['aiRouteField']);
            if ($field === null || $field['type'] !== 'hidden') {
                $errors['settings.aiRouteField'] = Craft::t('quick-forms', 'Choose a hidden field of the form.');
            } elseif (Ai::categories($settings['aiRouteCategories']) === []) {
                $errors['settings.aiRouteCategories'] = Craft::t('quick-forms', 'Give the categories, separated by commas.');
            }
        }
        if (count(array_filter(array_map(trim(...), explode(',', $settings['aiRouteCategories'])))) > Ai::MAX_CATEGORIES) {
            $errors['settings.aiRouteCategories'] = Craft::t('quick-forms', 'Give {max} categories at most.', ['max' => Ai::MAX_CATEGORIES]);
        }

        return $errors;
    }

    /**
     * Keys, types and lengths, before anything is normalised.
     *
     * @return array<string, string>
     */
    private function checkStructure(mixed $document): array
    {
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            return ['' => Craft::t('quick-forms', 'A form must be a JSON object.')];
        }
        $errors = $this->keys($document, ['schema', 'uid', 'handle', 'name', 'settings', 'pages', 'rules', 'notifications', 'integrations'], '');
        if (($document['schema'] ?? self::SCHEMA_VERSION) !== self::SCHEMA_VERSION) {
            $errors['schema'] = Craft::t('quick-forms', 'This form was made by a version of Quick Forms that this one can’t read.');
        }
        if (isset($document['uid']) && !(is_string($document['uid']) && StringHelper::isUUID($document['uid']))) {
            $errors['uid'] = Craft::t('quick-forms', 'This must be a UID.');
        }
        $errors += $this->handle($document['handle'] ?? null, 'handle', false);
        $name = $document['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255 || preg_match('/[\r\n]/', $name) === 1) {
            $errors['name'] = Craft::t('quick-forms', 'Give the form a name of one line, 255 characters at most.');
        }
        if (isset($document['settings'])) {
            $errors += is_array($document['settings']) && ($document['settings'] === [] || !array_is_list($document['settings']))
                ? Schema::validate(self::settingsSchema(), $document['settings'], 'settings')
                : ['settings' => Craft::t('quick-forms', 'This must be an object.')];
        }
        if (isset($document['rules']) && (!is_array($document['rules']) || ($document['rules'] !== [] && !array_is_list($document['rules'])))) {
            $errors['rules'] = Craft::t('quick-forms', 'This must be a list.');
        }
        if (isset($document['notifications']) && (!is_array($document['notifications']) || ($document['notifications'] !== [] && !array_is_list($document['notifications'])))) {
            $errors['notifications'] = Craft::t('quick-forms', 'This must be a list.');
        }
        if (isset($document['integrations']) && (!is_array($document['integrations']) || ($document['integrations'] !== [] && !array_is_list($document['integrations'])))) {
            $errors['integrations'] = Craft::t('quick-forms', 'This must be a list.');
        }

        $pages = $document['pages'] ?? null;
        if (!is_array($pages) || !array_is_list($pages) || $pages === []) {
            return $errors + ['pages' => Craft::t('quick-forms', 'A form needs at least one page.')];
        }
        if (count($pages) > self::MAX_PAGES) {
            return $errors + ['pages' => Craft::t('quick-forms', 'A form can have {max} pages at most.', ['max' => self::MAX_PAGES])];
        }
        foreach ($pages as $p => $page) {
            $errors += $this->checkPage($page, "pages.$p");
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function checkPage(mixed $page, string $path): array
    {
        if (!is_array($page) || array_is_list($page)) {
            return [$path => Craft::t('quick-forms', 'This must be an object.')];
        }
        $errors = $this->keys($page, ['uid', 'label', 'rows'], $path) + $this->uid($page['uid'] ?? null, "$path.uid");
        if (isset($page['label']) && (!is_string($page['label']) || mb_strlen($page['label']) > 255 || preg_match('/[\r\n]/', $page['label']) === 1)) {
            $errors["$path.label"] = Craft::t('quick-forms', 'This must be one line, 255 characters at most.');
        }
        $rows = $page['rows'] ?? [];
        if (!is_array($rows) || ($rows !== [] && !array_is_list($rows)) || count($rows) > self::MAX_ROWS) {
            return $errors + ["$path.rows" => Craft::t('quick-forms', 'A page can have {max} rows at most.', ['max' => self::MAX_ROWS])];
        }
        foreach ($rows as $r => $row) {
            $rowPath = "$path.rows.$r";
            if (!is_array($row) || array_is_list($row)) {
                $errors[$rowPath] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            $errors += $this->keys($row, ['uid', 'fields'], $rowPath) + $this->uid($row['uid'] ?? null, "$rowPath.uid");
            $fields = $row['fields'] ?? null;
            if (!is_array($fields) || !array_is_list($fields) || $fields === [] || count($fields) > self::MAX_PER_ROW) {
                $errors["$rowPath.fields"] = Craft::t('quick-forms', 'A row has one to {max} fields.', ['max' => self::MAX_PER_ROW]);
                continue;
            }
            foreach ($fields as $f => $field) {
                $errors += $this->checkField($field, "$rowPath.fields.$f");
            }
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    /**
     * @param string[]|null $allowed The types a field inside a group, repeater or table may have; null for a field
     *     of the form itself
     */
    private function checkField(mixed $field, string $path, ?array $allowed = null): array
    {
        if (!is_array($field) || array_is_list($field)) {
            return [$path => Craft::t('quick-forms', 'This must be an object.')];
        }
        $errors = $this->keys($field, ['uid', 'type', 'handle', ...array_keys(FieldType::COMMON), 'settings'], $path)
            + $this->uid($field['uid'] ?? null, "$path.uid")
            + $this->handle($field['handle'] ?? null, "$path.handle", $allowed === null);
        $type = is_string($field['type'] ?? null) ? Plugin::getInstance()->getFieldTypes()->classOf($field['type']) : null;
        if ($type === null || ($allowed !== null && !in_array($field['type'], $allowed, true))) {
            return $errors + ["$path.type" => Craft::t('quick-forms', 'There’s no field type “{type}”.', ['type' => is_string($field['type'] ?? null) ? $field['type'] : ''])];
        }
        if (!is_string($field['label'] ?? null) || trim($field['label']) === '') {
            $errors["$path.label"] = Craft::t('quick-forms', 'Give the field a label.');
        }
        $common = array_intersect_key($field, FieldType::COMMON);
        $errors += Schema::validate(FieldType::COMMON, $common, $path);
        $settings = $field['settings'] ?? [];
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            return $errors + ["$path.settings" => Craft::t('quick-forms', 'This must be an object.')];
        }

        $errors += Schema::validate($type::settings(), $settings, "$path.settings");
        if ($type::subFieldTypes() !== [] && is_array($settings['fields'] ?? null) && array_is_list($settings['fields']) && !isset($errors["$path.settings.fields"])) {
            foreach ($settings['fields'] as $i => $sub) {
                $errors += $this->checkField($sub, "$path.settings.fields.$i", $type::subFieldTypes());
            }
        }

        return $errors;
    }

    /**
     * Fields that keep files need a volume to keep them in, and a form that keeps its submissions: a file belongs
     * to one.
     *
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function checkUploads(array $field, string $path, mixed $storeData): array
    {
        $keepsFiles = $field['type'] === 'file' || ($field['type'] === 'signature' && ($field['settings']['allowDrawing'] ?? true));
        if (!$keepsFiles) {
            return [];
        }
        if (Plugin::getInstance()->getUploads()->volume() === null) {
            return ["$path.type" => $field['type'] === 'file'
                ? Craft::t('quick-forms', 'Choose a volume for uploads in the Quick Forms settings before adding a file upload field.')
                : Craft::t('quick-forms', 'Choose a volume for uploads in the Quick Forms settings, or let people only type their name.'), ];
        }
        if ($storeData === false) {
            return ["$path.type" => Craft::t('quick-forms', 'Files are kept with submissions, so this form must keep its submissions.')];
        }

        return [];
    }

    /**
     * The checks on one normalised field that look at more than one of its settings.
     *
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function checkFieldRules(array $field, string $path): array
    {
        $type = Plugin::getInstance()->getFieldTypes()->classOf($field['type']);
        if ($type === null) {
            return [];
        }
        $errors = [];
        foreach ($type::validateSettings($field['settings']) as $name => $message) {
            $errors["$path.settings.$name"] = $message;
        }
        if (!$type::canBeRequired() && $field['required']) {
            $errors["$path.required"] = Craft::t('quick-forms', 'This field can’t be required.');
        }
        if ($field['prefill'] !== '' && (!$type::hasValue() || $type::isComputed() || $type::subFieldTypes() !== [] || preg_match(FieldType::PARAMETER_PATTERN, $field['prefill']) !== 1)) {
            $errors["$path.prefill"] = Craft::t('quick-forms', 'Give the name of a URL parameter: letters, digits, dots, dashes and underscores.');
        }

        return $errors;
    }

    /**
     * @param array<mixed> $object
     * @param string[] $allowed
     * @return array<string, string>
     */
    private function keys(array $object, array $allowed, string $path): array
    {
        $errors = [];
        foreach (array_diff(array_keys($object), $allowed) as $key) {
            $errors[ltrim("$path.$key", '.')] = Craft::t('quick-forms', 'This setting doesn’t exist.');
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function uid(mixed $uid, string $path): array
    {
        return $uid === null || (is_string($uid) && StringHelper::isUUID($uid)) ? [] : [$path => Craft::t('quick-forms', 'This must be a UID.')];
    }

    /**
     * @return array<string, string>
     */
    private function handle(mixed $handle, string $path, bool $field): array
    {
        if (!is_string($handle) || preg_match(self::HANDLE_PATTERN, $handle) !== 1) {
            return [$path => Craft::t('quick-forms', 'A handle starts with a letter and has only letters, digits and underscores, 64 at most.')];
        }
        if ($field ? $this->isReserved($handle) : in_array(strtolower($handle), ['new', 'trash', 'settings', 'forms', 'submissions'], true)) {
            return [$path => Craft::t('quick-forms', '“{handle}” is a reserved word.', ['handle' => $handle])];
        }

        return [];
    }

    /**
     * @param array<string, string> $uids
     * @return array<string, string>
     */
    private function unique(array &$uids, string $uid, string $path): array
    {
        $key = strtolower($uid);
        if (isset($uids[$key])) {
            return [$path => Craft::t('quick-forms', 'Another part of the form has this UID.')];
        }
        $uids[$key] = $path;

        return [];
    }
}
