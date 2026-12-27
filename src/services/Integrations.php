<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use Throwable;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\RegisterIntegrationsEvent;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\integrations\Provider;
use wedevstudios\quickforms\integrations\providers;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;

/**
 * Where a form's answers go besides the inbox. A form's `integrations` are a list in its document: each has a type
 * (a {@see Provider}), settings (secrets only as environment variables), a mapping from the form's answers to the
 * provider's fields, and conditions. When the form is sent, each one that applies becomes a row in
 * `quickforms_deliveries`, sent by a queue job ({@see Deliveries}), so a slow or failing provider never holds up
 * the visitor.
 */
final class Integrations extends Component
{
    /**
     * Lets modules and plugins add integrations of their own.
     *
     * @see RegisterIntegrationsEvent
     */
    public const EVENT_REGISTER_INTEGRATIONS = 'registerIntegrations';

    public const MAX_INTEGRATIONS = 20;
    public const MAX_MAPPING = 100;
    public const MAX_TEMPLATE = 4000;

    /** An environment variable reference. */
    public const ENV = '/^\$[A-Z_][A-Z0-9_]*$/';

    /** A provider's field typed in: a custom property's name or ID. */
    private const CUSTOM_KEY = '/^[A-Za-z0-9_][A-Za-z0-9_.:\- ]{0,99}$/';

    /** @var array<string, Provider>|null */
    private ?array $providers = null;

    /**
     * Every provider, by handle, in the order the "Add an integration" dialog lists them.
     *
     * @return array<string, Provider>
     */
    public function providers(): array
    {
        if ($this->providers === null) {
            $this->providers = [];
            $types = [
                providers\Webhook::class, providers\Zapier::class, providers\Make::class, providers\N8n::class,
                providers\CreateEntry::class, providers\RegisterUser::class,
                providers\HubSpot::class, providers\Salesforce::class, providers\Pipedrive::class, providers\ZohoCrm::class, providers\Dynamics365::class,
                providers\Mailchimp::class, providers\Brevo::class, providers\ActiveCampaign::class, providers\Klaviyo::class, providers\CampaignMonitor::class,
                providers\ConstantContact::class, providers\MailerLite::class, providers\Kit::class,
                providers\GoogleSheets::class, providers\Airtable::class, providers\Notion::class, providers\Slack::class, providers\Teams::class,
            ];
            if ($this->hasEventHandlers(self::EVENT_REGISTER_INTEGRATIONS)) {
                $event = new RegisterIntegrationsEvent(['types' => $types]);
                $this->trigger(self::EVENT_REGISTER_INTEGRATIONS, $event);
                $types = $event->types;
            }
            foreach ($types as $class) {
                if (!is_string($class) || !is_subclass_of($class, Provider::class)) {
                    continue;
                }
                $provider = new $class();
                // The built-in ones come first and keep their handles.
                $this->providers[$provider->handle()] ??= $provider;
            }
        }

        return $this->providers;
    }

    public function provider(string $handle): ?Provider
    {
        return $this->providers()[$handle] ?? null;
    }

    /**
     * Integrations with every key in place, for a document that passed {@see check()}.
     *
     * @param array<mixed> $integrations
     * @return list<array<string, mixed>>
     */
    public function normalize(array $integrations): array
    {
        return array_values(array_map(static fn(array $integration): array => [
            'uid' => strtolower((string)($integration['uid'] ?? StringHelper::UUID())),
            'name' => $integration['name'] ?? '',
            'enabled' => $integration['enabled'] ?? true,
            'type' => $integration['type'] ?? '',
            'settings' => is_array($integration['settings'] ?? null) && !array_is_list($integration['settings']) ? $integration['settings'] : [],
            'mapping' => is_array($integration['mapping'] ?? null) ? array_values(array_map(static fn($item): mixed => is_array($item) ? [
                'to' => $item['to'] ?? '',
                'from' => $item['from'] ?? '',
            ] : $item, $integration['mapping'])) : [],
            'when' => $integration['when'] ?? null,
        ], array_filter($integrations, 'is_array')));
    }

    /**
     * An integration of a type as the builder starts it.
     *
     * @return array<string, mixed>
     */
    public function blank(Provider $provider): array
    {
        $settings = [];
        foreach ($provider->settings() as $setting) {
            $settings[$setting['key']] = $setting['default'] ?? ($setting['kind'] === Provider::BOOL ? false : '');
        }

        return $this->normalize([['name' => $provider->name(), 'type' => $provider->handle(), 'settings' => $settings]])[0];
    }

    /**
     * An integration of a document by its UID, normalised.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>|null
     */
    public function find(array $document, string $uid): ?array
    {
        foreach ($this->normalize(is_array($document['integrations'] ?? null) ? $document['integrations'] : []) as $integration) {
            if ($integration['uid'] === strtolower($uid)) {
                return $integration;
            }
        }

        return null;
    }

    /**
     * What's wrong with a document's integrations, by path. The rest of the document must have passed.
     *
     * @param array<string, mixed> $document Normalised
     * @param mixed $integrations As sent, before normalising
     * @return array<string, string>
     */
    public function check(array $document, mixed $integrations): array
    {
        if ($integrations === null || $integrations === []) {
            return [];
        }
        if (!is_array($integrations) || !array_is_list($integrations)) {
            return ['integrations' => Craft::t('quick-forms', 'This must be a list.')];
        }
        if (count($integrations) > self::MAX_INTEGRATIONS) {
            return ['integrations' => Craft::t('quick-forms', 'A form can have {max} integrations at most.', ['max' => self::MAX_INTEGRATIONS])];
        }
        $plugin = Plugin::getInstance();
        $placeholders = $plugin->getPlaceholders();
        $errors = [];
        $uids = [];
        foreach ($integrations as $i => $integration) {
            $path = "integrations.$i";
            if (!is_array($integration) || ($integration !== [] && array_is_list($integration))) {
                $errors[$path] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            foreach (array_diff(array_keys($integration), ['uid', 'name', 'enabled', 'type', 'settings', 'mapping', 'when']) as $key) {
                $errors["$path.$key"] = Craft::t('quick-forms', 'Unknown key “{key}”.', ['key' => $key]);
            }
            $uid = $integration['uid'] ?? null;
            if (!is_string($uid) || !StringHelper::isUUID($uid)) {
                $errors["$path.uid"] = Craft::t('quick-forms', 'This must be a UID.');
            } elseif (isset($uids[strtolower($uid)])) {
                $errors["$path.uid"] = Craft::t('quick-forms', 'Another integration has this UID.');
            } else {
                $uids[strtolower($uid)] = true;
            }
            $name = $integration['name'] ?? null;
            if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || preg_match('/[\r\n]/', $name) === 1) {
                $errors["$path.name"] = Craft::t('quick-forms', 'Give the integration a name of one line, 100 characters at most.');
            }
            if (!is_bool($integration['enabled'] ?? true)) {
                $errors["$path.enabled"] = Craft::t('quick-forms', 'This must be true or false.');
            }
            $provider = is_string($integration['type'] ?? null) ? $this->provider($integration['type']) : null;
            if ($provider === null) {
                $errors["$path.type"] = Craft::t('quick-forms', 'This kind of integration doesn’t exist.');
                continue;
            }
            $settings = $integration['settings'] ?? [];
            if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                $errors["$path.settings"] = Craft::t('quick-forms', 'This must be an object.');
                continue;
            }
            $errors += $this->checkSettings($document, $provider, $settings, "$path.settings");

            $mapping = $integration['mapping'] ?? [];
            if (!is_array($mapping) || !array_is_list($mapping)) {
                $errors["$path.mapping"] = Craft::t('quick-forms', 'This must be a list.');
                continue;
            }
            if (count($mapping) > self::MAX_MAPPING) {
                $errors["$path.mapping"] = Craft::t('quick-forms', 'An integration can map {max} fields at most.', ['max' => self::MAX_MAPPING]);
                continue;
            }
            $targets = array_column($provider->targets(), null, 'key');
            $mapped = [];
            foreach ($mapping as $m => $item) {
                $at = "$path.mapping.$m";
                $to = is_array($item) ? ($item['to'] ?? null) : null;
                $from = is_array($item) ? ($item['from'] ?? null) : null;
                if (!is_array($item) || array_diff(array_keys($item), ['to', 'from']) !== [] || !is_string($to) || !is_string($from)) {
                    $errors[$at] = Craft::t('quick-forms', 'Each line needs a field to fill and what fills it.');
                    continue;
                }
                if (!isset($targets[$to]) && !($provider->customTargets() && preg_match(self::CUSTOM_KEY, $to) === 1)) {
                    $errors["$at.to"] = $provider->customTargets()
                        ? Craft::t('quick-forms', 'Give the name or ID of a field, 100 characters at most.')
                        : Craft::t('quick-forms', 'Choose one of {name}’s fields.', ['name' => $provider->name()]);
                } elseif (isset($mapped[$to])) {
                    $errors["$at.to"] = Craft::t('quick-forms', 'This field is filled twice.');
                }
                $mapped[$to] = trim($from) !== '';
                if (mb_strlen($from) > self::MAX_TEMPLATE) {
                    $errors["$at.from"] = Craft::t('quick-forms', 'This can be {max} characters at most.', ['max' => self::MAX_TEMPLATE]);
                } elseif (($unknown = $placeholders->unknown($from, $document, true)) !== []) {
                    $errors["$at.from"] = Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)]);
                }
            }
            if ($mapping === [] && $provider->targets() === [] && !$provider->sendsEverything() && !$provider->sendsMessage()) {
                $errors["$path.mapping"] = Craft::t('quick-forms', 'Map at least one field.');
            }
            if (!($provider->sendsEverything() && $mapping === [])) {
                foreach ($targets as $key => $target) {
                    if (($target['required'] ?? false) && !($mapped[$key] ?? false)) {
                        $errors["$path.mapping"] ??= Craft::t('quick-forms', '{name} needs “{field}”.', ['name' => $provider->name(), 'field' => $target['label']]);
                    }
                }
            }
            $when = $integration['when'] ?? null;
            if ($when !== null) {
                $errors += $plugin->getLogic()->checkConditions($document, $when, "$path.when");
            }
        }

        return $errors;
    }

    /**
     * The integrations a change from one list to another adds, removes or changes. Any change is an advanced one:
     * it decides where the answers go.
     *
     * @param list<array<string, mixed>> $old Normalised
     * @param list<array<string, mixed>> $new Normalised
     * @return string[] UIDs
     */
    public function changes(array $old, array $new): array
    {
        $before = array_column($old, null, 'uid');
        $after = array_column($new, null, 'uid');
        $changed = [];
        foreach ($before + $after as $uid => $integration) {
            if (!isset($before[$uid], $after[$uid]) || json_encode($before[$uid]) !== json_encode($after[$uid])) {
                $changed[] = (string)$uid;
            }
        }

        return $changed;
    }

    /**
     * Of {@see changes()}, those that only admins may make: integrations that create users or entries.
     *
     * @param list<array<string, mixed>> $old Normalised
     * @param list<array<string, mixed>> $new Normalised
     * @return string[] UIDs
     */
    public function adminChanges(array $old, array $new): array
    {
        $types = array_column($old, 'type', 'uid') + array_column($new, 'type', 'uid');
        $newTypes = array_column($new, 'type', 'uid');

        return array_values(array_filter($this->changes($old, $new), function(string $uid) use ($types, $newTypes): bool {
            foreach ([$types[$uid] ?? null, $newTypes[$uid] ?? null] as $type) {
                if (is_string($type) && ($this->provider($type)?->adminOnly() ?? false)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Writes a delivery for each of a form's integrations that applies to a submission, and queues them. A
     * stopped integration gets a row that says so, and no job.
     *
     * @param array<string, mixed> $document In the site's language, normalised
     * @param array<string, mixed> $values Answers by field UID, as the rules left them
     * @return int[] The rows' IDs
     */
    public function queue(Form $form, array $document, array $values, Site $site, ?Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $deliveries = $plugin->getDeliveries();
        $ids = [];
        foreach ($document['integrations'] ?? [] as $integration) {
            $provider = $this->provider((string)$integration['type']);
            if ($provider === null || !$integration['enabled']) {
                continue;
            }
            if ($integration['when'] !== null && !$plugin->getLogic()->holds($document, $integration['when'], $values)) {
                continue;
            }
            $row = [
                'formId' => $form->id,
                'submissionId' => $submission?->id,
                'integrationUid' => $integration['uid'],
                'provider' => $provider->handle(),
                'target' => $provider->host($integration['settings']) ?: $provider->name(),
                'forget' => !$document['settings']['storeData'],
            ];
            try {
                $row['payload'] = $this->payload($document, $integration, $values, $site, $submission);
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
                $ids[] = $deliveries->create($row + ['state' => Deliveries::FAILED, 'error' => Craft::t('quick-forms', 'The answers couldn’t be put together: {message}', ['message' => $e->getMessage()])]);
                continue;
            }
            if ($this->isStopped((int)$form->id, $integration['uid'])) {
                $ids[] = $deliveries->create($row + ['state' => Deliveries::STOPPED, 'error' => Craft::t('quick-forms', 'The integration is stopped: the receiver said it’s gone. Turn it on again on the integration status screen.')]);
                continue;
            }
            $id = $deliveries->create($row);
            $deliveries->queue($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * What a delivery carries: the mapped answers, every answer by handle (for webhooks), the message (for chat),
     * and the form and submission it's from.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $integration Normalised
     * @param array<string, mixed> $values Answers by field UID
     * @return array<string, mixed>
     */
    public function payload(array $document, array $integration, array $values, ?Site $site, ?Submission $submission): array
    {
        $plugin = Plugin::getInstance();
        $placeholders = $plugin->getPlaceholders();
        $context = $plugin->getNotifications()->context($document, $values, $site, $submission);
        $fields = [];
        foreach ($integration['mapping'] as $item) {
            if (is_array($item) && is_string($item['to'] ?? null) && is_string($item['from'] ?? null) && $item['to'] !== '') {
                $fields[$item['to']] = $placeholders->resolve($item['from'], $context);
            }
        }
        $message = $integration['settings']['message'] ?? null;

        return [
            'fields' => $fields,
            'answers' => $this->answers($document, $values),
            'labels' => $this->labels($document),
            'message' => is_string($message) && $message !== '' ? $placeholders->resolve($message, $context, $this->provider((string)$integration['type'])?->messageFormat() ?? Placeholders::TEXT) : null,
            'form' => ['uid' => $document['uid'], 'handle' => $document['handle'], 'name' => $document['name']],
            'submission' => $submission !== null ? [
                'id' => (int)$submission->id,
                'uid' => (string)$submission->uid,
                'dateCreated' => ($submission->dateCreated ?? new DateTime())->format(DATE_ATOM),
                'url' => UrlHelper::cpUrl("quick-forms/submissions/$submission->id"),
            ] : null,
            'site' => $site !== null ? ['id' => (int)$site->id, 'handle' => $site->handle, 'name' => $site->getName(), 'language' => $submission?->language ?: $site->language] : null,
        ];
    }

    /**
     * Every answer by field handle, as values: numbers as numbers, lists as lists, files as their names (never
     * where they are), signatures as text.
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $values Answers by field UID
     * @return array<string, mixed>
     */
    public function answers(array $document, array $values): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $answers = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $uid => $field) {
            $type = $types->of($field);
            if (!$type::hasValue()) {
                continue;
            }
            $value = $values[$uid] ?? null;
            $answers[(string)$field['handle']] = match ($field['type']) {
                'file' => is_array($value) ? array_values(array_filter(array_map(static fn($file): ?string => is_array($file) ? (string)($file['name'] ?? '') : null, $value))) : [],
                'signature' => $type->valueAsText($value),
                default => in_array($type::valueKind(), ['number', 'calc'], true) && is_numeric($value) ? $value + 0 : $value,
            };
        }

        return $answers;
    }

    /**
     * Each field's label by handle, for messages and sheets.
     *
     * @param array<string, mixed> $document Normalised
     * @return array<string, string>
     */
    public function labels(array $document): array
    {
        $types = Plugin::getInstance()->getFieldTypes();
        $labels = [];
        foreach (Plugin::getInstance()->getDocuments()->fieldsOf($document) as $field) {
            if ($types->of($field)::hasValue()) {
                $labels[(string)$field['handle']] = trim((string)($field['label'] ?? '')) ?: (string)$field['handle'];
            }
        }

        return $labels;
    }

    /**
     * An integration's settings with environment variables resolved, the secrets among them, and the variables
     * that a required setting needs but aren't set.
     *
     * @param array<string, mixed> $settings As saved
     * @return array{0: array<string, mixed>, 1: string[], 2: string[]}
     */
    public function resolveSettings(Provider $provider, array $settings): array
    {
        $resolved = [];
        $secrets = [];
        $missing = [];
        foreach ($provider->settings() as $definition) {
            $key = $definition['key'];
            $value = $settings[$key] ?? ($definition['default'] ?? null);
            if (is_string($value) && preg_match(self::ENV, trim($value)) === 1) {
                $env = Compat::env(trim($value));
                if ($env === '' && ($definition['required'] ?? false)) {
                    $missing[] = substr(trim($value), 1);
                }
                // A secret, or an address kept in a variable (a Slack or Teams address is a password).
                if ($env !== '') {
                    $secrets[] = $env;
                }
                $value = $env;
            } elseif ($definition['kind'] === Provider::SECRET && is_string($value) && trim($value) !== '') {
                // Never used: secrets must be variables. Checked on save; kept out of the call in case.
                $value = '';
            }
            $resolved[$key] = $value;
        }

        return [$resolved, $secrets, $missing];
    }

    /**
     * Where an integration sends what, in one sentence, from its mapping and conditions, so it can't go out of
     * date: "Email, First name and Last name go to api.hubapi.com (HubSpot, United States) when “Keep me
     * informed” is ticked. Failed calls are tried again for 3 days."
     *
     * @param array<string, mixed> $document Normalised
     * @param array<string, mixed> $integration Normalised
     */
    public function whereDataGoes(array $document, array $integration): string
    {
        $provider = $this->provider((string)$integration['type']);
        if ($provider === null) {
            return '';
        }
        $labels = $this->labels($document);
        $templates = array_column($integration['mapping'], 'from');
        if (is_string($integration['settings']['message'] ?? null)) {
            $templates[] = $integration['settings']['message'];
        }
        $all = ($provider->sendsEverything() && $integration['mapping'] === []) || str_contains(implode(' ', $templates), '{allAnswers}');
        $used = [];
        if (!$all && preg_match_all('/\{field:([a-zA-Z0-9_]+)\}/', implode(' ', $templates), $matches) > 0) {
            foreach (array_unique($matches[1]) as $handle) {
                if (isset($labels[$handle])) {
                    $used[] = $labels[$handle];
                }
            }
        }
        $what = match (true) {
            $all => Craft::t('quick-forms', 'All the answers'),
            $used === [] => Craft::t('quick-forms', 'No answers, only fixed values,'),
            default => self::listOf($used),
        };
        $host = $provider->host($integration['settings']);
        $where = $provider->region() !== ''
            ? Craft::t('quick-forms', '{name}, {region}', ['name' => $provider->name(), 'region' => $provider->region()])
            : $provider->name();
        $sentence = $host !== ''
            ? Craft::t('quick-forms', '{what} go to {host} ({where})', ['what' => $what, 'host' => $host, 'where' => $where])
            : Craft::t('quick-forms', '{what} go to {where}', ['what' => $what, 'where' => $where]);
        if ($integration['when'] !== null) {
            // A sentence of its own, so languages that need a comma before "when" can have one.
            $sentence = Craft::t('quick-forms', '{sentence} {when}', ['sentence' => $sentence, 'when' => $this->describeWhen($document, $integration['when'])]);
        }

        return $sentence . '. ' . ($provider->group() === Provider::ELEMENTS
            ? Craft::t('quick-forms', 'It’s done in the background, once.')
            : Craft::t('quick-forms', 'Failed calls are tried again for 3 days.'));
    }

    /**
     * Whether an integration of a form stopped because its receiver said it's gone.
     */
    public function isStopped(int $formId, string $uid): bool
    {
        return (new Query())->from(Table::INTEGRATION_STATE)
            ->where(['formId' => $formId, 'integrationUid' => strtolower($uid)])
            ->andWhere(['not', ['stoppedAt' => null]])
            ->exists();
    }

    /**
     * Records how a call went: the last good one, or the last error, and a stop.
     */
    public function noteResult(int $formId, string $uid, bool $ok, ?string $error, bool $stop = false): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $columns = $ok
            ? ['lastOkAt' => $now]
            : ['lastErrorAt' => $now, 'lastError' => $error !== null ? mb_substr($error, 0, 255) : null] + ($stop ? ['stoppedAt' => $now] : []);
        $where = ['formId' => $formId, 'integrationUid' => strtolower($uid)];
        if (Db::update(Table::INTEGRATION_STATE, $columns, $where) === 0) {
            try {
                Db::insert(Table::INTEGRATION_STATE, $where + $columns + ['uid' => StringHelper::UUID()]);
            } catch (Throwable) {
                // Another job inserted it first.
                Db::update(Table::INTEGRATION_STATE, $columns, $where);
            }
        }
    }

    /**
     * Turns a stopped integration on again.
     */
    public function restart(int $formId, string $uid): bool
    {
        return Db::update(Table::INTEGRATION_STATE, ['stoppedAt' => null], ['formId' => $formId, 'integrationUid' => strtolower($uid)]) > 0;
    }

    /**
     * How each integration of some forms is doing, by form ID and integration UID.
     *
     * @param int[] $formIds
     * @return array<int, array<string, array{lastOkAt: ?string, lastErrorAt: ?string, lastError: ?string, stoppedAt: ?string}>>
     */
    public function states(array $formIds): array
    {
        $states = [];
        foreach ((new Query())->from(Table::INTEGRATION_STATE)->where(['formId' => $formIds])->all() as $row) {
            $states[(int)$row['formId']][(string)$row['integrationUid']] = [
                'lastOkAt' => $row['lastOkAt'],
                'lastErrorAt' => $row['lastErrorAt'],
                'lastError' => $row['lastError'],
                'stoppedAt' => $row['stoppedAt'],
            ];
        }

        return $states;
    }

    /**
     * How an integration is doing, in a word: `off`, `stopped`, `failing` (its last call failed), `working` or
     * `new` (not called yet).
     *
     * @param array{lastOkAt: ?string, lastErrorAt: ?string, lastError: ?string, stoppedAt: ?string}|null $state
     */
    public static function health(?array $state, bool $enabled): string
    {
        return match (true) {
            !$enabled => 'off',
            ($state['stoppedAt'] ?? null) !== null => 'stopped',
            ($state['lastErrorAt'] ?? null) !== null && ($state['lastOkAt'] === null || $state['lastErrorAt'] > $state['lastOkAt']) => 'failing',
            ($state['lastOkAt'] ?? null) !== null => 'working',
            default => 'new',
        };
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private function checkSettings(array $document, Provider $provider, array $settings, string $path): array
    {
        $errors = [];
        $definitions = array_column($provider->settings(), null, 'key');
        foreach (array_diff(array_keys($settings), array_keys($definitions)) as $key) {
            $errors["$path.$key"] = Craft::t('quick-forms', 'Unknown key “{key}”.', ['key' => $key]);
        }
        foreach ($definitions as $key => $definition) {
            $value = $settings[$key] ?? ($definition['default'] ?? null);
            $at = "$path.$key";
            $empty = $value === null || $value === '' || $value === [];
            if ($empty) {
                if ($definition['required'] ?? false) {
                    $errors[$at] = $definition['kind'] === Provider::SECRET
                        ? Craft::t('quick-forms', 'Give the environment variable that holds it, such as {example}.', ['example' => $definition['example'] ?? '$API_KEY'])
                        : Craft::t('quick-forms', 'This can’t be blank.');
                }
                continue;
            }
            $error = match ($definition['kind']) {
                Provider::SECRET => !is_string($value) || preg_match(self::ENV, trim($value)) !== 1
                    ? Craft::t('quick-forms', 'Put it in an environment variable and give its name, such as {example}. Secrets never go in the form.', ['example' => $definition['example'] ?? '$API_KEY'])
                    : null,
                Provider::URL => !is_string($value) || (preg_match(self::ENV, trim($value)) !== 1 && (mb_strlen($value) > 2000 || filter_var(trim($value), FILTER_VALIDATE_URL) === false || !in_array(strtolower((string)parse_url(trim($value), PHP_URL_SCHEME)), ['https', 'http'], true)))
                    ? Craft::t('quick-forms', 'Give an address that starts with https://, or an environment variable.')
                    : null,
                Provider::SELECT => !is_string($value) || !array_key_exists($value, $definition['options'] ?? [])
                    ? Craft::t('quick-forms', 'This must be one of: {values}.', ['values' => implode(', ', array_keys($definition['options'] ?? []))])
                    : null,
                Provider::BOOL => !is_bool($value) ? Craft::t('quick-forms', 'This must be true or false.') : null,
                'template' => !is_string($value) || mb_strlen($value) > self::MAX_TEMPLATE
                    ? Craft::t('quick-forms', 'This can be {max} characters at most.', ['max' => self::MAX_TEMPLATE])
                    : (($unknown = Plugin::getInstance()->getPlaceholders()->unknown($value, $document, true)) !== []
                        ? Craft::t('quick-forms', 'These placeholders don’t exist: {names}', ['names' => implode(', ', $unknown)])
                        : null),
                default => !is_string($value) || mb_strlen($value) > 500 || preg_match('/[\r\n]/', $value) === 1
                    ? Craft::t('quick-forms', 'This must be one line, 500 characters at most.')
                    : (isset($definition['pattern']) && preg_match(self::ENV, trim($value)) !== 1 && preg_match($definition['pattern'], trim($value)) !== 1
                        ? Craft::t('quick-forms', 'This doesn’t look right. It looks like {example}.', ['example' => $definition['example'] ?? ''])
                        : null),
            };
            if ($error !== null) {
                $errors[$at] = $error;
            }
        }
        if ($errors === []) {
            foreach ($provider->checkSettings($settings) as $key => $error) {
                $errors["$path.$key"] = $error;
            }
        }

        return $errors;
    }

    /**
     * Conditions in words: one condition says what it checks, several just that they must hold.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $when
     */
    private function describeWhen(array $document, array $when): string
    {
        $conditions = $when['conditions'] ?? [];
        $condition = is_array($conditions) && count($conditions) === 1 ? $conditions[0] : null;
        $fields = Plugin::getInstance()->getDocuments()->fieldsOf($document);
        if (!is_array($condition) || array_key_exists('match', $condition) || !isset($fields[strtolower((string)($condition['field'] ?? ''))])) {
            return Craft::t('quick-forms', 'when its conditions hold');
        }
        $field = $fields[strtolower((string)$condition['field'])];
        $label = trim((string)($field['label'] ?? '')) ?: (string)$field['handle'];
        $kind = Plugin::getInstance()->getFieldTypes()->of($field)::valueKind();
        $value = is_scalar($condition['value'] ?? null) ? (string)$condition['value'] : '';

        return match ([$kind, $condition['operator'] ?? '']) {
            ['bool', 'isNotEmpty'] => Craft::t('quick-forms', 'when “{label}” is ticked', ['label' => $label]),
            ['bool', 'isEmpty'] => Craft::t('quick-forms', 'when “{label}” isn’t ticked', ['label' => $label]),
            default => match ($condition['operator'] ?? '') {
                'isNotEmpty' => Craft::t('quick-forms', 'when “{label}” is answered', ['label' => $label]),
                'is' => Craft::t('quick-forms', 'when “{label}” is “{value}”', ['label' => $label, 'value' => $value]),
                default => Craft::t('quick-forms', 'when its conditions hold'),
            },
        };
    }

    /**
     * "A, B and C".
     *
     * @param string[] $items
     */
    private static function listOf(array $items): string
    {
        if (count($items) === 1) {
            return $items[0];
        }
        $last = array_pop($items);

        return Craft::t('quick-forms', '{items} and {last}', ['items' => implode(', ', $items), 'last' => $last]);
    }
}
