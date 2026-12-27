<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\helpers\UrlHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\fields\FieldType;
use wedevstudios\quickforms\fields\Payment;
use wedevstudios\quickforms\fields\TextLike;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\integrations\Provider;
use wedevstudios\quickforms\logic\Resolver;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * What the form builder needs from the server: the form, the field types and their settings with their labels, the
 * limits a document has, and every text it shows, translated. The builder holds nothing of its own: it edits the
 * document and sends it back to be checked and saved like any other.
 */
class Builder extends Component
{
    /** Where a setting is in the builder's settings panel. */
    public const TAB_GENERAL = 'general';
    public const TAB_CHECKS = 'checks';
    public const TAB_LOOK = 'look';
    public const TAB_LOGIC = 'logic';

    /**
     * Everything the builder starts with, as JSON for its page.
     *
     * @return array<string, mixed>
     */
    public function config(Form $form, string $postUrl): array
    {
        $request = Craft::$app->getRequest();

        return [
            'formId' => $form->id,
            'version' => $form->version,
            'document' => $form->document,
            'advanced' => Permissions::can(Permissions::EDIT_ADVANCED),
            'types' => $this->types(),
            'common' => $this->describe(FieldType::COMMON, ''),
            'groups' => [
                'basic' => Craft::t('quick-forms', 'Basic'),
                'choice' => Craft::t('quick-forms', 'Choice'),
                'advanced' => Craft::t('quick-forms', 'Advanced'),
                'layout' => Craft::t('quick-forms', 'Layout'),
            ],
            'limits' => [
                'pages' => Documents::MAX_PAGES,
                'rows' => Documents::MAX_ROWS,
                'perRow' => Documents::MAX_PER_ROW,
                'fields' => Documents::MAX_FIELDS,
            ],
            'advancedTypes' => Documents::ADVANCED_TYPES,
            // For conditions: the operators each kind of answer has, and the statuses a rule can set.
            'operators' => array_filter(Resolver::OPERATORS),
            'statuses' => array_values(array_map(static fn(array $status): array => ['uid' => $status['uid'], 'name' => $status['name']], Plugin::getInstance()->getStatuses()->all())),
            'logicLimits' => ['rules' => Logic::MAX_RULES, 'conditions' => Logic::MAX_CONDITIONS, 'depth' => Logic::MAX_DEPTH],
            'reserved' => array_values(array_unique(array_map(strtolower(...), [
                ...Documents::RESERVED_HANDLES,
                (string)Craft::$app->getConfig()->getGeneral()->csrfTokenName,
            ]))),
            'postUrl' => $postUrl,
            'csrf' => ['name' => $request->csrfParam, 'value' => $request->getCsrfToken()],
            'language' => Craft::$app->language,
            'messages' => $this->messages(),
            'maxBytes' => Documents::MAX_BYTES,
            // "Ask AI", when an admin has turned AI on and the user may use it.
            'ai' => Plugin::getInstance()->getAi()->isFor(),
        ];
    }

    /**
     * What the notifications screen starts with: the builder's config, and what emails need.
     *
     * @return array<string, mixed>
     */
    public function notificationsConfig(Form $form, string $postUrl): array
    {
        $plugin = Plugin::getInstance();
        $user = Craft::$app->getUser()->getIdentity();
        $settings = $plugin->getSettings();
        $placeholders = $this->placeholderList();
        $recent = [];
        if (Permissions::can(Permissions::VIEW_SUBMISSIONS)) {
            foreach ($plugin->getEmails()->find(['formId' => $form->id], 8) as $email) {
                $recent[] = [
                    'id' => $email['id'],
                    'subject' => $email['subject'],
                    'state' => $email['state'],
                    'notificationUid' => $email['notificationUid'],
                    'to' => array_column($email['recipients'], 'email'),
                    'date' => Craft::$app->getFormatter()->asDatetime($email['dateSent'] ?? $email['dateCreated'], 'short'),
                    'url' => UrlHelper::cpUrl("quick-forms/emails/{$email['id']}"),
                ];
            }
        }

        return [
            'view' => 'notifications',
            'blank' => $plugin->getNotifications()->blank(),
            'layouts' => array_values(array_map(static fn(array $layout): array => ['handle' => $layout['handle'], 'name' => $layout['name']], $plugin->getEmailLayouts()->all())),
            'defaultFrom' => Compat::mailFrom(Craft::$app->getSites()->getPrimarySite()->id),
            'myEmail' => $user instanceof User ? $user->email : null,
            'placeholders' => $placeholders,
            'emailLimits' => [
                'notifications' => Notifications::MAX_NOTIFICATIONS,
                'recipients' => Notifications::MAX_RECIPIENTS,
                'routes' => Notifications::MAX_ROUTES,
                'body' => Notifications::MAX_BODY,
            ],
            'addressTypes' => Notifications::ADDRESS_TYPES,
            'routeTypes' => Notifications::ROUTE_TYPES,
            'confirmationCap' => $settings->confirmationsPerAddress,
            'attachmentLimit' => Uploads::size((int)round($settings->attachmentLimit * 1024 * 1024)),
            'canSeeAnswers' => Permissions::can(Permissions::VIEW_SUBMISSIONS),
            'recentEmails' => $recent,
            'logUrl' => Permissions::can(Permissions::VIEW_SUBMISSIONS) ? UrlHelper::cpUrl('quick-forms/emails', ['formId' => $form->id]) : null,
        ] + $this->config($form, $postUrl);
    }

    /**
     * What a form's Integrations screen needs: every kind of integration with its settings and fields, how each
     * of the form's integrations is doing, and its recent calls for users who may see answers.
     *
     * @return array<string, mixed>
     */
    public function integrationsConfig(Form $form, string $postUrl): array
    {
        $plugin = Plugin::getInstance();
        $integrations = $plugin->getIntegrations();
        $user = Craft::$app->getUser()->getIdentity();
        $admin = $user instanceof User && $user->admin;
        $formatter = Craft::$app->getFormatter();
        $providers = [];
        foreach ($integrations->providers() as $provider) {
            $providers[] = [
                'handle' => $provider->handle(),
                'name' => $provider->name(),
                'group' => $provider->group(),
                'region' => $provider->region(),
                'apiVersion' => $provider->apiVersion(),
                'docsUrl' => $provider->docsUrl(),
                'settings' => $provider->settings(),
                'targets' => $provider->targets(),
                'customTargets' => $provider->customTargets(),
                'sendsEverything' => $provider->sendsEverything(),
                'sendsMessage' => $provider->sendsMessage(),
                'adminOnly' => $provider->adminOnly(),
                'blank' => $integrations->blank($provider),
            ];
        }
        $states = [];
        foreach ($form->document['integrations'] ?? [] as $integration) {
            $state = $integrations->states([$form->id])[$form->id][$integration['uid']] ?? null;
            $states[$integration['uid']] = [
                'health' => $integrations::health($state, (bool)$integration['enabled']),
                'lastOk' => isset($state['lastOkAt']) ? $formatter->asDatetime($state['lastOkAt'], 'short') : null,
                'lastErrorAt' => isset($state['lastErrorAt']) ? $formatter->asDatetime($state['lastErrorAt'], 'short') : null,
                'lastError' => $state['lastError'] ?? null,
            ];
        }
        $canSeeCalls = Permissions::can(Permissions::VIEW_SUBMISSIONS);

        return [
            'view' => 'integrations',
            'providers' => $providers,
            'providerGroups' => [
                Provider::AUTOMATION => Craft::t('quick-forms', 'Webhooks and automation'),
                Provider::ELEMENTS => Craft::t('quick-forms', 'This site'),
                Provider::CRM => Craft::t('quick-forms', 'CRM'),
                Provider::EMAIL => Craft::t('quick-forms', 'Email marketing'),
                Provider::PRODUCTIVITY => Craft::t('quick-forms', 'Sheets, databases and chat'),
            ],
            'admin' => $admin,
            'sources' => $admin ? $this->integrationSources() : [],
            'states' => $states,
            'placeholders' => $this->placeholderList(),
            'integrationLimits' => ['integrations' => Integrations::MAX_INTEGRATIONS, 'mapping' => Integrations::MAX_MAPPING, 'template' => Integrations::MAX_TEMPLATE],
            'canSeeCalls' => $canSeeCalls,
            'canResend' => $canSeeCalls && Permissions::can(Permissions::EDIT_SUBMISSIONS),
            'recentCalls' => $canSeeCalls ? array_map($this->callForScreen(...), $plugin->getDeliveries()->find(['formId' => $form->id], 10)) : [],
            'statusUrl' => UrlHelper::cpUrl('quick-forms/integrations'),
            'callsUrl' => $canSeeCalls ? UrlHelper::cpUrl('quick-forms/integrations', ['formId' => $form->id]) : null,
        ] + $this->config($form, $postUrl);
    }

    /**
     * A delivery as the screens show it, without what it carried.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function callForScreen(array $row): array
    {
        return [
            'id' => $row['id'],
            'integrationUid' => $row['integrationUid'],
            'provider' => $row['provider'],
            'state' => $row['state'],
            'summary' => $row['summary'] ?? $row['error'],
            'attempts' => $row['attempts'],
            'date' => Craft::$app->getFormatter()->asDatetime($row['dateCreated'], 'short'),
            'submissionId' => $row['submissionId'],
            'submissionUrl' => $row['submissionId'] !== null ? UrlHelper::cpUrl("quick-forms/submissions/{$row['submissionId']}") : null,
            'url' => UrlHelper::cpUrl("quick-forms/integrations/calls/{$row['id']}"),
        ];
    }

    /**
     * The sections, entry types and user groups an admin can point an entry or user integration at.
     *
     * @return array{sections: list<array<string, mixed>>, userGroups: list<array{uid: string, name: string}>, userFields: list<array{handle: string, name: string}>}
     */
    private function integrationSources(): array
    {
        $fields = static fn($layout): array => array_values(array_map(
            static fn($field): array => ['handle' => (string)$field->handle, 'name' => (string)$field->name],
            $layout?->getCustomFields() ?? [],
        ));
        $sections = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $sections[] = [
                'uid' => $section->uid,
                'name' => $section->name,
                'entryTypes' => array_values(array_map(static fn($type): array => [
                    'uid' => $type->uid,
                    'name' => $type->name,
                    'fields' => $fields($type->getFieldLayout()),
                ], $section->getEntryTypes())),
            ];
        }

        return [
            'sections' => $sections,
            'userGroups' => array_values(array_map(static fn($group): array => ['uid' => $group->uid, 'name' => $group->name], Craft::$app->getUserGroups()->getAllGroups())),
            'userFields' => $fields(Craft::$app->getFields()->getLayoutByType(User::class)),
        ];
    }

    /**
     * The placeholders an author can insert, but the answers' own.
     *
     * @return list<array{token: string, label: string}>
     */
    private function placeholderList(): array
    {
        $placeholders = [];
        foreach (Placeholders::definitions() as $name => $definition) {
            if ($name !== 'field:handle') {
                $placeholders[] = ['token' => '{' . $name . '}', 'label' => $definition['label']];
            }
        }

        return $placeholders;
    }

    /**
     * A notification of an unsaved document as it would go out: with the answers of the form's latest
     * submission when the user may see submissions and there is one, or with made-up answers.
     *
     * @param array<string, mixed> $document Normalised
     * @return array<string, mixed>|null `subject`, `html`, `text`, `to`, `replyTo`, `from` and `source` (where the
     *     answers came from) for the screen; `values`, `site`, `submission` and `notification` for a test send
     */
    public function notificationPreview(Form $form, array $document, string $uid, bool $realAnswers): ?array
    {
        $plugin = Plugin::getInstance();
        $notification = array_column($document['notifications'], null, 'uid')[strtolower($uid)] ?? null;
        if ($notification === null) {
            return null;
        }
        // The latest by its ID: element queries order differently on Craft 5 and 6.
        $latest = $realAnswers
            ? (new Query())->select(['s.id'])->from(['s' => Table::SUBMISSIONS])
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[s.id]]')
                ->where(['s.formId' => $form->id, 'e.dateDeleted' => null])
                ->orderBy(['s.id' => SORT_DESC])->limit(1)->scalar()
            : false;
        $submission = $latest !== false && $latest !== null ? Submission::find()->id((int)$latest)->status(null)->one() : null;
        if ($submission !== null && !Compat::canView($submission)) {
            $submission = null;
        }
        $site = ($submission?->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId) : null)
            ?? Craft::$app->getSites()->getPrimarySite();
        $values = $submission !== null
            ? $plugin->getLogic()->resolve($document, $submission->getAnswers())['values']
            : $this->sampleValues($document);
        $email = $plugin->getNotifications()->render($document, $notification, $values, $site, $submission);

        return [
            'subject' => $email['subject'],
            // A real submission's link to change its answers isn't the previewer's to use.
            'html' => Inbox::withoutEditTokens($email['html']),
            'text' => Inbox::withoutEditTokens($email['text']),
            'to' => array_column($email['recipients'], 'email'),
            'replyTo' => $email['replyTo'],
            'from' => $email['fromName'] !== '' ? "{$email['fromName']} <{$email['fromEmail']}>" : $email['fromEmail'],
            'source' => $submission !== null
                ? Craft::t('quick-forms', 'With the answers of submission {id}, sent {date}.', ['id' => $submission->id, 'date' => Craft::$app->getFormatter()->asDatetime($submission->dateCreated, 'short')])
                : Craft::t('quick-forms', 'With made-up answers.'),
            'fromName' => $email['fromName'],
            'fromEmail' => $email['fromEmail'],
            'values' => $values,
            'site' => $site,
            'submission' => $submission,
            'notification' => $notification,
        ];
    }

    /**
     * Made-up answers for a preview: one for each field that has a plain answer.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function sampleValues(array $document): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $values = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if (!$type::hasValue() || $type::isComputed()) {
                continue;
            }
            $options = array_column($field['settings']['options'] ?? [], 'value');
            $value = match (true) {
                in_array($field['type'], Notifications::ADDRESS_TYPES, true) => 'someone@example.com',
                $type::valueKind() === 'text' => Craft::t('quick-forms', 'An answer to “{label}”', ['label' => $field['label'] ?? $field['handle']]),
                $type::valueKind() === 'number' => self::sampleNumber($field['settings'] ?? []),
                $type::valueKind() === 'date' => (new \DateTime())->format('Y-m-d'),
                $type::valueKind() === 'choice' => $options[0] ?? null,
                $type::valueKind() === 'list' => array_slice($options, 0, 1),
                $type::valueKind() === 'bool' => true,
                default => null,
            };
            if ($value !== null) {
                $values[$uid] = $value;
            }
        }

        return $values;
    }

    /**
     * 42, or the nearest number the field takes.
     *
     * @param array<string, mixed> $settings
     */
    private static function sampleNumber(array $settings): int|float
    {
        $number = 42;
        if (is_numeric($settings['max'] ?? null) && $number > $settings['max']) {
            $number = $settings['max'] + 0;
        }
        if (is_numeric($settings['min'] ?? null) && $number < $settings['min']) {
            $number = $settings['min'] + 0;
        }

        return $number;
    }

    /**
     * The field types, in the order the builder lists them.
     *
     * `common` has the labels of settings every field has, where this type words them differently: an object, so
     * none is `{}` in JSON.
     *
     * `kind` is the kind of answer conditions compare ({@see Resolver::OPERATORS}); `computed` says the form works
     * the answer out; `subFieldTypes` are the types a group, repeater or table can hold.
     *
     * @return array<string, array{name: string, group: string, hasValue: bool, kind: string, computed: bool, canBeRequired: bool, subFieldTypes: string[], settings: array<string, array<string, mixed>>, common: object}>
     */
    public function types(): array
    {
        $texts = $this->settingTexts();
        $types = [];
        foreach (Plugin::getInstance()->getFieldTypes()->all() as $type => $class) {
            $types[$type] = [
                'name' => $class::displayName(),
                'group' => $class::group(),
                'offered' => $class::isAvailable(),
                'hasValue' => $class::hasValue(),
                'kind' => $class::hasValue() ? $class::valueKind() : 'none',
                'computed' => $class::isComputed(),
                'canBeRequired' => $class::canBeRequired(),
                'subFieldTypes' => $class::subFieldTypes(),
                'settings' => $this->describe($class::settings(), $type),
                'common' => (object)$this->describe(array_filter(FieldType::COMMON, static fn(string $name): bool => isset($texts["$type.$name"]), ARRAY_FILTER_USE_KEY), $type),
            ];
        }

        return $types;
    }

    /**
     * A page with a form document rendered as a visitor sees it, for the builder's preview. It's shown in a
     * sandboxed frame with no scripts, in the plain theme, with that theme's styles inside the page.
     *
     * Test answers fill the form in and decide what its rules show, as they would for a visitor; calculations show
     * what they come to.
     *
     * @param array<string, mixed> $document Checked and normalised
     * @param array<string, mixed> $answers Test answers by field handle, as a browser posts them
     */
    public function preview(Form $form, array $document, array $answers = []): string
    {
        $draft = new Form($form->id, $form->uid, $document['handle'], $document['name'], $form->groupName, 'enabled', $document, $form->version, $form->dateCreated, $form->dateUpdated, null);
        $values = [];
        if ($answers !== []) {
            $types = Plugin::getInstance()->getFieldTypes();
            foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
                $type = $types->of($field);
                if ($type::hasValue() && !$type::isComputed() && array_key_exists($field['handle'], $answers)) {
                    $values[$uid] = $type->normalizeValue($answers[$field['handle']]);
                }
            }
        }
        $html = Plugin::getInstance()->getRenderer()->html($draft, ['theme' => Themes::PLAIN, 'includeJs' => false, 'includeCss' => false, 'values' => $values]);
        $css = (string)file_get_contents(dirname(__DIR__) . '/web/assets/front/dist/quick-forms.css');
        $language = htmlspecialchars(Craft::$app->getSites()->getCurrentSite()->language, ENT_QUOTES);
        $title = htmlspecialchars(Craft::t('quick-forms', 'Preview'), ENT_QUOTES);

        return <<<HTML
            <!doctype html>
            <html lang="$language">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>$title</title>
            <style>body{margin:0;padding:24px;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;line-height:1.5;color:#1f2933;background:#fff}</style>
            <style>$css</style>
            </head>
            <body>
            $html
            </body>
            </html>
            HTML;
    }

    /**
     * A group of settings as the builder shows them: their rules, with a label, instructions, the tab they're on and
     * labels for the values they can have.
     *
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, array<string, mixed>>
     */
    private function describe(array $schema, string $type): array
    {
        $texts = $this->settingTexts();
        $described = [];
        foreach ($schema as $name => $rules) {
            $text = $texts["$type.$name"] ?? $texts[$name] ?? [$name, '', self::TAB_GENERAL];
            $described[$name] = $rules + [
                'label' => $text[0],
                'instructions' => $text[1],
                'tab' => $text[2],
            ];
            if ($name === 'autocomplete') {
                $described[$name]['choices'] = $this->autocompleteChoices();
            } elseif ($name === 'layout') {
                $described[$name]['choices'] = [
                    'vertical' => Craft::t('quick-forms', 'One below the other'),
                    'horizontal' => Craft::t('quick-forms', 'Side by side'),
                ];
            } elseif ($name === 'format' && $type === 'calculation') {
                $described[$name]['choices'] = [
                    'number' => Craft::t('quick-forms', 'A number'),
                    'currency' => Craft::t('quick-forms', 'An amount of money'),
                    'percent' => Craft::t('quick-forms', 'A percentage (0.25 shows as 25%)'),
                    'text' => Craft::t('quick-forms', 'Text, as it is'),
                ];
            } elseif ($type === 'payment' && $name === 'gateway') {
                $payments = Plugin::getInstance()->getPayments();
                $described[$name]['choices'] = [];
                foreach ($payments->types() as $handle => $class) {
                    $described[$name]['choices'][$handle] = $payments->isEnabled($handle)
                        ? $class::displayName()
                        : Craft::t('quick-forms', '{provider} (not set up yet)', ['provider' => $class::displayName()]);
                }
            } elseif ($type === 'payment' && $name === 'amountFrom') {
                $described[$name]['choices'] = [
                    'fixed' => Craft::t('quick-forms', 'A fixed amount'),
                    'field' => Craft::t('quick-forms', 'What a field comes to'),
                ];
            } elseif ($type === 'payment' && $name === 'repeats') {
                $described[$name]['choices'] = [
                    '' => Craft::t('quick-forms', 'Once'),
                    'week' => Craft::t('quick-forms', 'Every week'),
                    'month' => Craft::t('quick-forms', 'Every month'),
                    'year' => Craft::t('quick-forms', 'Every year'),
                ];
            } elseif ($type === 'payment' && $name === 'amountField') {
                $described[$name]['fieldOf'] = Payment::AMOUNT_TYPES;
            } elseif ($type === 'payment' && $name === 'emailField') {
                $described[$name]['fieldOf'] = ['email'];
            } elseif ("$type.$name" === 'product.productType') {
                $described[$name]['choices'] = ['' => Craft::t('quick-forms', 'Any product type')] + Plugin::getInstance()->getCart()->productTypes();
            } elseif ("$type.$name" === 'scale.style') {
                $described[$name]['choices'] = [
                    'numbers' => Craft::t('quick-forms', 'Numbers'),
                    'stars' => Craft::t('quick-forms', 'Stars'),
                ];
            } elseif ("$type.$name" === 'scale.from') {
                $described[$name]['choices'] = [0 => '0', 1 => '1'];
            } elseif ("$type.$name" === 'scale.to') {
                $described[$name]['choices'] = array_combine(range(2, 10), array_map('strval', range(2, 10)));
            } elseif ("$type.$name" === 'heading.level') {
                $described[$name]['choices'] = [
                    2 => Craft::t('quick-forms', 'Level 2 (largest)'),
                    3 => Craft::t('quick-forms', 'Level 3'),
                    4 => Craft::t('quick-forms', 'Level 4'),
                ];
            }
        }

        return $described;
    }

    /**
     * Each setting's label, instructions and tab, by name, or by type and name where a type differs.
     *
     * @return array<string, array{string, string, string}>
     */
    private function settingTexts(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);

        return [
            'label' => [$t('Label'), '', self::TAB_GENERAL],
            'heading.label' => [$t('Heading'), '', self::TAB_GENERAL],
            'paragraph.label' => [$t('Name'), $t('Only shown in the builder.'), self::TAB_GENERAL],
            'instructions' => [$t('Instructions'), $t('Shown under the label.'), self::TAB_GENERAL],
            'required' => [$t('Required'), '', self::TAB_GENERAL],
            'hideLabel' => [$t('Hide the label'), $t('Screen readers still read it.'), self::TAB_LOOK],
            'placeholder' => [$t('Placeholder'), $t('Shown in the empty input. It doesn’t replace the label.'), self::TAB_LOOK],
            'dropdown.placeholder' => [$t('Empty first choice'), $t('Such as “Choose one”. Leave it empty to start with the first choice.'), self::TAB_GENERAL],
            'default' => [$t('Default value'), '', self::TAB_GENERAL],
            'hidden.default' => [$t('Value'), $t('What the field sends. Visitors don’t see it.'), self::TAB_GENERAL],
            'date.default' => [$t('Default date'), '', self::TAB_GENERAL],
            'autocomplete' => [$t('Autocomplete'), $t('What the field asks for, so browsers can fill it in.'), self::TAB_GENERAL],
            'noticeVersion' => [$t('Version of the notice'), $t('Such as v3 or 2026-12. Each consent is recorded with the wording and this version, so you can show what someone agreed to.'), self::TAB_GENERAL],
            'encrypt' => [$t('Encrypt in the database'), $t('For sensitive answers. The key is in an environment variable, so a copy of the database alone can’t be read. Encrypted answers can’t be filtered or sorted in the list of submissions.'), self::TAB_CHECKS],
            'minLength' => [$t('Fewest characters'), '', self::TAB_CHECKS],
            'maxLength' => [$t('Most characters'), '', self::TAB_CHECKS],
            'rows' => [$t('Height in lines'), '', self::TAB_LOOK],
            'min' => [$t('Lowest'), '', self::TAB_CHECKS],
            'max' => [$t('Highest'), '', self::TAB_CHECKS],
            'date.min' => [$t('Earliest date'), '', self::TAB_CHECKS],
            'date.max' => [$t('Latest date'), '', self::TAB_CHECKS],
            'step' => [$t('Step'), $t('The difference between allowed numbers: 1 for whole numbers, 0.01 for amounts.'), self::TAB_CHECKS],
            'prefix' => [$t('Before the number'), $t('Such as £.'), self::TAB_LOOK],
            'suffix' => [$t('After the number'), $t('Such as kg.'), self::TAB_LOOK],
            'country' => [$t('Country code'), $t('Two capital letters, such as GB, for numbers written without their country code.'), self::TAB_CHECKS],
            'options' => [$t('Choices'), '', self::TAB_GENERAL],
            'layout' => [$t('Layout'), '', self::TAB_LOOK],
            'minChoices' => [$t('Fewest choices'), '', self::TAB_CHECKS],
            'maxChoices' => [$t('Most choices'), '', self::TAB_CHECKS],
            'consent.text' => [$t('What people agree to'), '', self::TAB_GENERAL],
            'paragraph.text' => [$t('Text'), $t('Blank lines start new paragraphs.'), self::TAB_GENERAL],
            'level' => [$t('Size'), $t('Level 2 is the largest heading inside the form.'), self::TAB_LOOK],
            'prefill' => [$t('Fill in from the address'), $t('The name of a URL parameter: with “topic”, a link ending ?topic=billing fills in “billing”.'), self::TAB_LOGIC],
            'formula' => [$t('Calculation'), $t('Fields by their handle in curly brackets, such as {quantity} * {price}.'), self::TAB_GENERAL],
            'format' => [$t('Show the result as'), '', self::TAB_GENERAL],
            'decimals' => [$t('Decimal places'), '', self::TAB_GENERAL],
            'currency' => [$t('Currency'), $t('A three-letter code, such as EUR.'), self::TAB_GENERAL],
            'calculation.prefix' => [$t('Before the result'), '', self::TAB_LOOK],
            'calculation.suffix' => [$t('After the result'), '', self::TAB_LOOK],
            'fields' => [$t('Fields inside'), '', self::TAB_GENERAL],
            'repeater.min' => [$t('Fewest items'), '', self::TAB_CHECKS],
            'repeater.max' => [$t('Most items'), '', self::TAB_CHECKS],
            'table.min' => [$t('Fewest rows'), '', self::TAB_CHECKS],
            'table.max' => [$t('Most rows'), '', self::TAB_CHECKS],
            'addLabel' => [$t('Add button'), $t('Such as “Add another person”. Empty uses “Add another” and the item’s name.'), self::TAB_LOOK],
            'itemLabel' => [$t('Name of one item'), $t('Such as “Person”: items are numbered “Person 1”, “Person 2”.'), self::TAB_LOOK],
            'extensions' => [$t('Kinds of file'), $t('Extensions separated by commas, such as pdf, jpg, png. Craft’s allowedFileExtensions setting must allow each one.'), self::TAB_CHECKS],
            'maxSize' => [$t('Largest file, in MB'), Craft::t('quick-forms', 'This site takes files up to {max}.', ['max' => Uploads::size(Compat::maxUploadBytes())]), self::TAB_CHECKS],
            'maxFiles' => [$t('Most files'), '', self::TAB_CHECKS],
            'payment.label' => [$t('Label'), $t('Such as “Payment” or “Your donation”.'), self::TAB_GENERAL],
            'gateway' => [$t('Payment provider'), $t('Providers are set up under Settings → Payments, with your own account.'), self::TAB_GENERAL],
            'payment.currency' => [$t('Currency'), $t('A three-letter code, such as EUR. Each provider takes its own list of currencies.'), self::TAB_GENERAL],
            'amountFrom' => [$t('Amount'), '', self::TAB_GENERAL],
            'payment.amount' => [$t('Fixed amount'), $t('Such as 25 or 19.99.'), self::TAB_GENERAL],
            'amountField' => [$t('Field with the amount'), $t('A number people type, such as a donation, a dropdown or radio buttons whose values are amounts, or a calculation. The amount is worked out again when the form is sent.'), self::TAB_GENERAL],
            'minAmount' => [$t('Least that can be paid'), $t('Empty for no limit.'), self::TAB_CHECKS],
            'maxAmount' => [$t('Most that can be paid'), $t('Empty for no limit.'), self::TAB_CHECKS],
            'payment.description' => [$t('What the payment is for'), Craft::t('quick-forms', 'Shown on the provider’s page and on the receipt. Placeholders such as {example} work.', ['example' => '{field:name}']), self::TAB_GENERAL],
            'repeats' => [$t('How often'), $t('Payments that repeat are subscriptions, and only Stripe takes them.'), self::TAB_GENERAL],
            'emailField' => [$t('Email of the payer'), $t('Optional. The provider’s page starts with this address, and sends its receipt there.'), self::TAB_GENERAL],
            'product.label' => [$t('Label'), $t('Such as “Ticket” or “Choose a product”.'), self::TAB_GENERAL],
            'productType' => [$t('Products'), $t('The variants of these products that are on sale show, with their price. Once the form is sent, the chosen one goes into the visitor’s cart, with the other answers as its options.'), self::TAB_GENERAL],
            'product.placeholder' => [$t('Empty choice'), $t('Such as “Choose a ticket”.'), self::TAB_LOOK],
            'quantity' => [$t('Let people choose how many'), '', self::TAB_GENERAL],
            'maxQuantity' => [$t('Most at once'), '', self::TAB_CHECKS],
            'signature.allowDrawing' => [$t('Let people draw their signature'), $t('Off: people type their full name. Typing is always possible, for people who can’t draw.'), self::TAB_GENERAL],
            'signature.statement' => [$t('What people sign'), $t('Such as “I confirm these details are true.”'), self::TAB_GENERAL],
            'scale.from' => [$t('From'), '', self::TAB_GENERAL],
            'scale.to' => [$t('To'), $t('Such as 1 to 5 for a rating, or 0 to 10 for how likely people are to recommend you.'), self::TAB_GENERAL],
            'scale.style' => [$t('Show as'), '', self::TAB_LOOK],
            'scale.lowLabel' => [$t('Word for the lowest'), $t('Such as “Not at all likely”.'), self::TAB_GENERAL],
            'scale.highLabel' => [$t('Word for the highest'), $t('Such as “Extremely likely”.'), self::TAB_GENERAL],
        ];
    }

    /**
     * Labels of the `autocomplete` values, with the value itself after each.
     *
     * @return array<string, string>
     */
    private function autocompleteChoices(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);
        $labels = [
            '' => $t('None'),
            'off' => $t('Off: browsers don’t fill it in'),
            'name' => $t('Full name'),
            'honorific-prefix' => $t('Title, such as Ms'),
            'given-name' => $t('First name'),
            'additional-name' => $t('Middle name'),
            'family-name' => $t('Last name'),
            'honorific-suffix' => $t('Suffix, such as Jr'),
            'nickname' => $t('Nickname'),
            'organization' => $t('Organisation'),
            'organization-title' => $t('Job title'),
            'street-address' => $t('Street address'),
            'address-line1' => $t('Address line 1'),
            'address-line2' => $t('Address line 2'),
            'address-line3' => $t('Address line 3'),
            'address-level1' => $t('County, state or province'),
            'address-level2' => $t('Town or city'),
            'postal-code' => $t('Postcode'),
            'country' => $t('Country code'),
            'country-name' => $t('Country'),
            'email' => $t('Email address'),
            'tel' => $t('Phone number'),
            'url' => $t('Website'),
            'bday' => $t('Date of birth'),
            'language' => $t('Language'),
            'username' => $t('Username'),
            'transaction-amount' => $t('Amount'),
        ];
        $choices = [];
        foreach (TextLike::AUTOCOMPLETE as $value) {
            $choices[$value] = $value === '' ? $labels[''] : "{$labels[$value]} ($value)";
        }

        return $choices;
    }

    /**
     * Every text the builder shows, by its English text.
     *
     * @return array<string, string>
     */
    private function messages(): array
    {
        $messages = [];
        $t = static function(string $message) use (&$messages): void {
            $messages[$message] = Craft::t('quick-forms', $message);
        };
        // BUILDER MESSAGES START
        $t('AI gave no answer. Try again in a moment.');
        $t('Applied. Undo takes it back.');
        $t('Apply');
        $t('Ask');
        $t('Ask AI');
        $t('Ask AI to change the form');
        $t('Asking AI. This can take up to a minute.');
        $t('Discard');
        $t('Nothing would change.');
        $t('Such as “Add a phone number after the email, and make the message optional.” Nothing changes until you apply it, and Undo takes it back.');
        $t('The form changed while AI was answering. Ask again.');
        $t('What should change?');
        $t('A link in “{name}” says only “here” or “more”. Say where it goes.');
        $t('“{name}” asks for an answer a second time, which is harder for some people. Remove it; people can check their answers on a summary page instead.');
        $t('“{name}” has a choice without words.');
        $t('“{name}” says where something is or what it looks like. Name it in words too, as not everyone sees the layout.');
        $t('+ {count} more');
        $t('A PDF of the answers');
        $t('A calculation can be {max, number} characters at most.');
        $t('A calculation can’t use its own result.');
        $t('A field that’s gone');
        $t('A form can have {max} fields at most.');
        $t('A form can have {max} pages at most.');
        $t('A form that keeps no answers can’t attach them.');
        $t('A layout that’s gone');
        $t('A page can have {max} rows at most.');
        $t('Accessibility check');
        $t('Actions');
        $t('Actions for “{label}”');
        $t('Add');
        $t('Add a choice');
        $t('Add a condition');
        $t('Add a dropdown or radio buttons field first, such as “Department”.');
        $t('Add a field');
        $t('Add a field inside');
        $t('Add a field to the calculation');
        $t('Add a group');
        $t('Add a line');
        $t('Add a page');
        $t('Add a rule');
        $t('Add an answer…');
        $t('Add an integration');
        $t('Add notification');
        $t('Add the answer to an email field to “{label}”');
        $t('Added page {num}.');
        $t('Added “{label}”.');
        $t('Address');
        $t('Addresses for “{answer}”');
        $t('Addresses, separated by commas, or an environment variable such as {example}. Add the answer to an email field to send it to the person who filled the form in.');
        $t('Advanced');
        $t('All changes saved');
        $t('All of this form’s calls');
        $t('All of this form’s emails');
        $t('All the answers');
        $t('Also send it to people chosen by an answer');
        $t('Always show the send button');
        $t('Always show this field');
        $t('Always show this page');
        $t('An environment variable, such as {example}. Secrets never go in the form or the project config.');
        $t('Another field…');
        $t('Answer');
        $t('Answer for condition {num}');
        $t('Answers');
        $t('Answers for condition {num}');
        $t('At first');
        $t('Attach');
        $t('Back to “{label}”');
        $t('Bold');
        $t('Builder');
        $t('By');
        $t('By the answer to');
        $t('Call {id}');
        $t('Change');
        $t('Checking the sender’s domain…');
        $t('Checks');
        $t('Choice {num} is chosen at first');
        $t('Choose a field');
        $t('Choose a field to change its settings, or a page to rename it.');
        $t('Choose a notification, or add one.');
        $t('Choose a type to add it after the selected field, or drag it onto the form.');
        $t('Choose an integration, or add one.');
        $t('Choose…');
        $t('Chosen at first');
        $t('Chosen by an answer');
        $t('Clear the answers');
        $t('Close');
        $t('Close the check');
        $t('Comparison for condition {num}');
        $t('Condition {num}');
        $t('Conditions');
        $t('Conditions look at other fields’ answers. Add a field with an answer first.');
        $t('Connection');
        $t('Copied “{label}”.');
        $t('Current');
        $t('Delete');
        $t('Delete field');
        $t('Delete integration');
        $t('Delete notification');
        $t('Delete page');
        $t('Delete the integration “{name}”? Calls already made stay in the log.');
        $t('Delete the notification “{name}”?');
        $t('Deleted “{label}”.');
        $t('Deleted “{label}”. Undo brings it back.');
        $t('Desktop');
        $t('Details');
        $t('Done');
        $t('Drag to move');
        $t('Duplicate');
        $t('Each save keeps a version. Restoring one saves a copy of it as the newest, so nothing is lost.');
        $t('Each uses your own account and key. There’s no WeDevStudios service in between.');
        $t('Email layout');
        $t('Email {id}');
        $t('Emails to a visitor’s address: at most {max} an hour to one address.');
        $t('Empty, it’s the sender in Craft’s email settings.');
        $t('Every answer is sent, by its field’s handle. Add lines to send only some, or to name them differently.');
        $t('Every time the form is sent');
        $t('Failed');
        $t('Failing');
        $t('Field for condition {num}');
        $t('Field to fill, line {num}');
        $t('Fields');
        $t('Find a field type');
        $t('Fix the settings the save would refuse, then preview again.');
        $t('Fixed.');
        $t('For you: the list and the call log show it.');
        $t('For you: the list and the delivery log show it.');
        $t('Form');
        $t('Form rules');
        $t('Form saved.');
        $t('Formatting');
        $t('From');
        $t('From address');
        $t('From name');
        $t('General');
        $t('Go to the field');
        $t('Group of conditions');
        $t('Handle');
        $t('Hide it when…');
        $t('History');
        $t('How templates, placeholders and exports name the field.');
        $t('Insert an answer into the message');
        $t('Insert an answer into the subject');
        $t('Insert into “{label}”');
        $t('Insert…');
        $t('Integration');
        $t('Integration status');
        $t('Integrations');
        $t('It can’t go further that way.');
        $t('It couldn’t be tried again.');
        $t('It shows once the settings can be saved.');
        $t('It will be tried again in a moment.');
        $t('Italic');
        $t('Label');
        $t('Label hidden');
        $t('Label of choice {num}');
        $t('Last good call: {date}');
        $t('Link');
        $t('List');
        $t('Load theirs');
        $t('Loading the preview…');
        $t('Loading the versions…');
        $t('Logic');
        $t('Look');
        $t('Message');
        $t('Move back');
        $t('Move cancelled.');
        $t('Move choice {num} down');
        $t('Move choice {num} up');
        $t('Move down');
        $t('Move left');
        $t('Move on');
        $t('Move right');
        $t('Move rule {num} down');
        $t('Move rule {num} up');
        $t('Move to page {num}: {name}');
        $t('Move up');
        $t('Move with the keyboard');
        $t('Move “{label}” down');
        $t('Move “{label}” up');
        $t('Moving “{label}”. Arrow keys move it, Page Up and Page Down move it to another page, Enter puts it down, Escape puts it back.');
        $t('Moving “{label}”: arrow keys move it, Enter puts it down, Escape puts it back.');
        $t('Name');
        $t('Name or ID');
        $t('Name or ID of the other field, line {num}');
        $t('Needs fixing');
        $t('No answer');
        $t('No field type matches.');
        $t('No integrations yet. Add one to send the answers to a CRM, a mailing list, a sheet, a chat or your own webhook.');
        $t('No notifications yet. Add one to email the team, or the person who filled the form in, when it’s sent.');
        $t('No one: the answers gave no address.');
        $t('None of this form’s fields can be used');
        $t('None yet. Calls show here once the form is sent.');
        $t('None yet. Emails show here once the form is sent.');
        $t('Not called yet');
        $t('Not sent');
        $t('Note');
        $t('Nothing found. The check looks for missing labels, placeholders used as labels, missing autocomplete, colour used alone, headings that skip a level and captchas with puzzles.');
        $t('Nothing is sent for answers caught as spam. If you mark one as not spam, its emails go then.');
        $t('Nothing is sent for answers caught as spam. If you mark one as not spam, it’s sent then.');
        $t('Nothing to set up.');
        $t('Notification {num}');
        $t('Notifications');
        $t('Numbers, + - * / % ^, brackets, comparisons such as > and ==, and the functions abs, round, floor, ceil, min, max, sum, avg, count, if, length, contains, number, today, year, month, day, weekday, days, addDays and age. For a group’s or repeater’s field, write {example}.');
        $t('Off');
        $t('On');
        $t('One that’s gone');
        $t('One thing to look at. It doesn’t stop you saving.');
        $t('Only admins can add integrations that create entries or users.');
        $t('Only admins can change integrations that create entries or users.');
        $t('Only people who may change advanced form settings can change hidden fields.');
        $t('Only people who may change advanced form settings can change payments.');
        $t('Only people who may change advanced form settings can change these.');
        $t('Only people who may change advanced form settings can change where the answers go.');
        $t('Only people who may change advanced form settings can change who gets emails.');
        $t('Only these lines are sent.');
        $t('Only when…');
        $t('Option {num}');
        $t('Optional. Where replies go: an address, or the answer to an email field.');
        $t('Page deleted. Its fields moved to the page before it.');
        $t('Page moved to place {num}.');
        $t('Page name');
        $t('Page {num}');
        $t('Page {page}, row {row} of {rows}');
        $t('Pages');
        $t('Phone');
        $t('Preview');
        $t('Preview of the form');
        $t('Preview with a recent submission');
        $t('Put down. {where}');
        $t('Recent calls');
        $t('Recent emails');
        $t('Redo');
        $t('Redone.');
        $t('Remove');
        $t('Remove choice {num}');
        $t('Remove condition {num}');
        $t('Remove group');
        $t('Remove the line for “{field}”');
        $t('Remove “{label}”');
        $t('Reply-To');
        $t('Required');
        $t('Restore');
        $t('Restoring a version loses your unsaved changes. Restore version {num}?');
        $t('Restoring…');
        $t('Result');
        $t('Row {num}');
        $t('Rule {num}');
        $t('Rules for a field or a page are in its settings, on the Logic tab.');
        $t('Save');
        $t('Save mine anyway');
        $t('Saved');
        $t('Saving…');
        $t('Score');
        $t('Score of choice {num}');
        $t('See what shows, and what calculations come to, for some answers. Every page shows at once here.');
        $t('Send a test to me');
        $t('Send to');
        $t('Send when');
        $t('Sending');
        $t('Sent');
        $t('Set autocomplete to “{value}”');
        $t('Settings');
        $t('Show it only when…');
        $t('Show the label');
        $t('Show with these answers');
        $t('Shown in the plain theme. Your site’s own styles may change how it looks. Nothing is sent from the preview.');
        $t('Shown in the progress bar of forms with more than one page.');
        $t('Shows on conditions');
        $t('Skip it when…');
        $t('Starts with https://, http:// or /. Answers can go in as placeholders, such as {example}.');
        $t('Status');
        $t('Stopped');
        $t('Stopped: the receiver said it’s gone. Fix the address, then turn it on again on the integration status screen.');
        $t('Subject');
        $t('Submission');
        $t('Such as “lead”, or {example}');
        $t('Tablet');
        $t('Templates use it, so only people who may change advanced form settings can change it.');
        $t('Text for “{field}”');
        $t('Text in the calculation needs a closing quotation mark.');
        $t('Text, or a mix…');
        $t('That row is full.');
        $t('The From address is always yours. A visitor’s address can only go in Reply-To.');
        $t('The calculation needs “{token}” here.');
        $t('The calculation stops before it’s complete.');
        $t('The calculation uses “{name}”, which isn’t one of its functions.');
        $t('The email’s message');
        $t('The first rule whose conditions hold sends people to its address. When none holds, the form’s own setting decides.');
        $t('The first rule whose conditions hold sets the status. When none holds, submissions get the default status.');
        $t('The form couldn’t be saved.');
        $t('The form couldn’t be saved. Check your connection, then try again.');
        $t('The heading “{name}” skips a level. Use level {level} here.');
        $t('The last call failed: {error}');
        $t('The preview couldn’t be made.');
        $t('The site has no user groups. New users get none.');
        $t('The standard layout');
        $t('The status of a new submission');
        $t('The test couldn’t be sent.');
        $t('The version couldn’t be restored.');
        $t('The versions couldn’t be loaded.');
        $t('Their documentation');
        $t('There’s no field with the handle “{handle}” to calculate with.');
        $t('There’s something unexpected in the calculation: “{token}”.');
        $t('This calculation has too many brackets inside each other.');
        $t('This kind of integration doesn’t exist in this version of the plugin.');
        $t('This page has no fields yet. Choose a field type, or drag one here.');
        $t('To');
        $t('Try answers');
        $t('Try now');
        $t('Trying again');
        $t('Two fields on one page are called “{name}”. Screen reader users can’t tell them apart.');
        $t('Type of the new field');
        $t('Undo');
        $t('Undone.');
        $t('Unsaved changes');
        $t('Untitled');
        $t('Up to {max} in all. Files past it are left out.');
        $t('Uploaded files');
        $t('Use level {level}');
        $t('Value');
        $t('Value of choice {num}');
        $t('Version');
        $t('Versions');
        $t('Waiting');
        $t('What a calculation can use');
        $t('What fills “{field}”');
        $t('What it says');
        $t('When');
        $t('When it’s sent');
        $t('When the send button shows');
        $t('When this field shows');
        $t('When this page shows');
        $t('Where people go after sending');
        $t('Where the data goes:');
        $t('Who gets it');
        $t('Width');
        $t('Working');
        $t('Working…');
        $t('Write a field in a calculation as its handle in curly brackets, such as {example}.');
        $t('Write the calculation.');
        $t('Your account has no email address to send a test to.');
        $t('Your unsaved changes will be lost.');
        $t('all of these are true');
        $t('any of these is true');
        $t('beside {fields}, place {index} of {count}');
        $t('bold text');
        $t('contains');
        $t('doesn’t contain');
        $t('doesn’t include');
        $t('ends with');
        $t('filled from');
        $t('hCaptcha can ask people to solve picture puzzles, which some can’t. Turnstile, Friendly Captcha and reCAPTCHA v3 don’t.');
        $t('has an answer');
        $t('has at least one item');
        $t('has no answer');
        $t('has no items');
        $t('includes');
        $t('is');
        $t('is after');
        $t('is at least');
        $t('is at most');
        $t('is before');
        $t('is checked');
        $t('is less than');
        $t('is more than');
        $t('is none of');
        $t('is on or after');
        $t('is on or before');
        $t('is one of');
        $t('isn’t');
        $t('isn’t checked');
        $t('italic text');
        $t('line {num}');
        $t('link text');
        $t('on its own');
        $t('opens in a new tab');
        $t('required');
        $t('rule {num}');
        $t('starts with');
        $t('version {num}');
        $t('{allAnswers} puts in every answer. **Bold**, _italic_, [a link](https://…) and lines that start with “- ” become formatting; answers are never read as formatting.');
        $t('{allAnswers} puts in every answer; {field:handle} puts in one.');
        $t('{count} things to look at. They don’t stop you saving.');
        $t('{label} (copy)');
        $t('{name} field');
        $t('{type} inside “{label}”');
        $t('{width} px');
        $t('“{name}” doesn’t say what it asks for, so browsers can’t fill it in.');
        $t('“{name}” has no label.');
        $t('“{name}” in the calculation has the wrong number of values.');
        $t('“{name}” shows only a placeholder, which disappears as people type. Show its label.');
        $t('“{name}” uses colour alone to say something. Say it in words too.');
        // BUILDER MESSAGES END

        return $messages;
    }
}
