<?php

namespace wedevstudios\quickforms\mcp;

use Craft;
use craft\elements\User;
use craft\helpers\UrlHelper;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use ReflectionClass;
use ReflectionMethod;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms;

/**
 * Tools for AI assistants, served by Craft's own MCP server.
 *
 * Each runs as the user the assistant acts for, and checks that user's permission again before it does anything. The
 * tools that change forms stay hidden and refused until an admin turns them on, and submissions come without their
 * answers unless an admin allows that too; encrypted answers never go out. Forms an assistant makes start off, and
 * its saves show as the assistant's in each form's history.
 */
final class Tools
{
    private const MAX_LIMIT = 50;

    private const LIMIT = ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT];
    private const OFFSET = ['type' => 'integer', 'minimum' => 0];

    /** The methods that change something, shown only with the `mcpWriteTools` setting. */
    public const WRITES = ['createForm', 'updateForm'];

    /**
     * Whether a method shows to assistants now.
     */
    public static function shows(string $method): bool
    {
        return !in_array($method, self::WRITES, true) || Plugin::getInstance()->getSettings()->mcpWriteTools;
    }

    /**
     * What there is, for people: the attributes below are for assistants.
     *
     * @return list<array{name: string, title: string, writes: bool, permission: string, on: bool}>
     */
    public static function list(): array
    {
        $tools = [];
        foreach ((new ReflectionClass(self::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $tool = ($method->getAttributes(McpTool::class)[0] ?? null)?->newInstance();
            if ($tool === null) {
                continue;
            }
            $permission = '';
            foreach ($method->getAttributes() as $attribute) {
                if (str_ends_with($attribute->getName(), '\\RequiresPermission')) {
                    $permission = (string)$attribute->getArguments()[0];
                }
            }
            $tools[] = [
                'name' => (string)$tool->name,
                'title' => Craft::t('quick-forms', (string)$tool->annotations?->title),
                'writes' => $tool->annotations?->readOnlyHint !== true,
                'permission' => $permission,
                'on' => self::shows($method->getName()),
            ];
        }

        return $tools;
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_forms_list',
        description: 'Lists the site’s forms: handle, name, whether each is live, its version, and how many pages and fields it has.',
        annotations: new ToolAnnotations(title: 'List forms', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    public function listForms(): array
    {
        return $this->run(Permissions::VIEW_FORMS, function(): array {
            $plugin = Plugin::getInstance();

            return ['forms' => array_map(static fn(Form $form): array => [
                'handle' => $form->handle,
                'name' => $form->name,
                'live' => $form->isEnabled(),
                'version' => $form->version,
                'pages' => count($form->document['pages'] ?? []),
                'fields' => count($plugin->getDocuments()->fieldsOf($form->document)),
                'editUrl' => UrlHelper::cpUrl("quick-forms/forms/$form->id"),
            ], $plugin->getForms()->all())];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_form_read',
        description: 'Reads one form as its JSON document: pages with rows of fields, settings, notifications, integrations and conditions. The same document quick_forms_form_update takes back. Notifications and integrations are left out for people who may not edit forms.',
        annotations: new ToolAnnotations(title: 'Read a form', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    public function readForm(
        #[Schema(description: 'The form’s handle.')]
        string $handle,
    ): array {
        return $this->run(Permissions::VIEW_FORMS, function() use ($handle): array {
            $form = $this->form($handle);
            $document = $form->document;
            // Who gets emails and where answers go are shown to people who may edit forms, as in the control panel.
            if (!Permissions::can(Permissions::EDIT_FORMS, $this->user())) {
                $document['notifications'] = [];
                $document['integrations'] = [];
            }

            return ['handle' => $form->handle, 'live' => $form->isEnabled(), 'version' => $form->version, 'document' => $document];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_field_types',
        description: 'Lists the field types a form document can use, with each type’s settings, their kinds and defaults. Read this before writing a document.',
        annotations: new ToolAnnotations(title: 'List field types', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    public function fieldTypes(): array
    {
        return $this->run(Permissions::VIEW_FORMS, static fn(): array => ['types' => Plugin::getInstance()->getBuilder()->types()]);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_form_create',
        description: 'Makes a form from a JSON document (see quick_forms_field_types and quick_forms_form_read for its shape). The form starts off: a person turns it on in the control panel.',
        annotations: new ToolAnnotations(title: 'Make a form', readOnlyHint: false),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::CREATE_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::CREATE_FORMS)]
    public function createForm(
        #[Schema(type: 'object', description: 'The form’s document, with its name and handle. Its UIDs are made new.')]
        array $document,
    ): array {
        return $this->run(Permissions::CREATE_FORMS, function() use ($document): array {
            $plugin = Plugin::getInstance();
            $documents = $plugin->getDocuments();
            $document = $documents->withNewUids($document);
            $blank = $documents->blank((string)($document['name'] ?? ''), (string)($document['handle'] ?? ''));
            $this->mayChange($blank, $document);
            $form = $this->save($document, Craft::t('quick-forms', 'Made by an AI assistant'), ['status' => 'disabled']);

            return ['handle' => $form->handle, 'version' => $form->version, 'live' => false, 'editUrl' => UrlHelper::cpUrl("quick-forms/forms/$form->id")];
        });
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_form_update',
        description: 'Saves a changed document as the form’s next version. Give the version you read: if someone saved since, nothing is saved. Every version stays in the form’s history, where a person can restore an earlier one.',
        annotations: new ToolAnnotations(title: 'Change a form', readOnlyHint: false),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::EDIT_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::EDIT_FORMS)]
    public function updateForm(
        #[Schema(description: 'The form’s handle.')]
        string $handle,
        #[Schema(type: 'object', description: 'The whole changed document, as quick_forms_form_read gave it.')]
        array $document,
        #[Schema(description: 'The version quick_forms_form_read gave.')]
        int $version,
    ): array {
        return $this->run(Permissions::EDIT_FORMS, function() use ($handle, $document, $version): array {
            $form = $this->form($handle);
            if (strtolower((string)($document['uid'] ?? '')) !== $form->uid) {
                throw new ToolCallException('This document is another form’s: keep the uid quick_forms_form_read gave.');
            }
            if ($version !== $form->version) {
                throw new ToolCallException("Someone saved this form since version $version: read it again and redo the change on version $form->version.");
            }
            $this->mayChange($form->document, $document);
            $saved = $this->save($document, Craft::t('quick-forms', 'Changed by an AI assistant'));

            return ['handle' => $saved->handle, 'version' => $saved->version, 'changed' => $saved->version !== $form->version];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_submissions_list',
        description: 'Lists a form’s submissions, newest first: ID, date, status and site. Answers come only if the site allows assistants to read them, and never those of encrypted fields.',
        annotations: new ToolAnnotations(title: 'List submissions', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    public function listSubmissions(
        #[Schema(description: 'The form’s handle.')]
        string $handle,
        #[Schema(definition: self::LIMIT)]
        int $limit = 25,
        #[Schema(definition: self::OFFSET)]
        int $offset = 0,
    ): array {
        return $this->run(Permissions::VIEW_SUBMISSIONS, function() use ($handle, $limit, $offset): array {
            $plugin = Plugin::getInstance();
            $form = $this->form($handle);
            $query = Submission::find()->formId($form->id)->newestFirst();
            $total = (int)(clone $query)->count();
            $answers = $plugin->getSettings()->mcpAnswers;
            $fields = $plugin->getDocuments()->fieldsOf($form->document);
            $rows = [];
            foreach ($query->limit(max(1, min(self::MAX_LIMIT, $limit)))->offset(max(0, $offset))->all() as $submission) {
                /** @var Submission $submission */
                $status = $plugin->getStatuses()->of($submission->statusUid);
                $row = [
                    'id' => (int)$submission->id,
                    'sent' => $submission->dateCreated?->format(DATE_ATOM),
                    'status' => $status['name'] ?? null,
                    'site' => $submission->fromSiteId !== null ? Craft::$app->getSites()->getSiteById($submission->fromSiteId, true)?->handle : null,
                    'byAgent' => (bool)($submission->getMeta()['agent'] ?? false),
                ];
                if ($answers) {
                    $encrypted = $submission->encryptedFields();
                    $values = $submission->getAnswers();
                    $row['answers'] = (object)array_filter(array_map(
                        static fn(array $field): ?string => !in_array($field['uid'], $encrypted, true) && array_key_exists($field['uid'], $values)
                            ? $plugin->getFieldTypes()->of($field)->valueAsText($values[$field['uid']])
                            : null,
                        array_column(array_values($fields), null, 'handle'),
                    ), static fn(?string $text): bool => $text !== null && $text !== '');
                }
                $rows[] = $row;
            }

            return ['form' => $form->handle, 'total' => $total, 'answersIncluded' => $answers, 'submissions' => $rows];
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_figures',
        description: 'The last seven days against the seven before: forms sent, spam caught, emails and integration calls done and failed, starts not finished, and each form’s figures.',
        annotations: new ToolAnnotations(title: 'Form figures', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    public function figures(): array
    {
        return $this->run(Permissions::VIEW_SUBMISSIONS, static function(): array {
            $figures = Plugin::getInstance()->getOverview()->figures();
            $figures['forms'] = array_map(static fn(array $row): array => ['last' => $row['last']?->format(DATE_ATOM)] + $row, $figures['forms']);

            return $figures;
        });
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_attention',
        description: 'What needs attention now: emails or integration calls that fail, forms gone quiet, a scheduler that stopped, a sender domain without SPF or DMARC. Each with what to do.',
        annotations: new ToolAnnotations(title: 'What needs attention', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_FORMS)]
    public function attention(): array
    {
        return $this->run(Permissions::VIEW_FORMS, static fn(): array => ['items' => array_map(static fn(array $item): array => [
            'kind' => $item['kind'],
            'title' => $item['title'],
            'text' => $item['text'],
            'action' => $item['actionLabel'],
            'url' => $item['actionUrl'],
            'since' => $item['dateOpened']->format(DATE_ATOM),
        ], Plugin::getInstance()->getHealth()->open())]);
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'quick_forms_results',
        description: 'Counts of a form’s answers to its choice, rating and scale fields, and quiz scores, as on its Results screen. Counts only: no single answer.',
        annotations: new ToolAnnotations(title: 'A form’s results', readOnlyHint: true),
    )]
    #[\craft\mcp\attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    #[\CraftCms\Cms\Mcp\Attributes\RequiresPermission(Permissions::VIEW_SUBMISSIONS)]
    public function results(
        #[Schema(description: 'The form’s handle.')]
        string $handle,
    ): array {
        return $this->run(Permissions::VIEW_SUBMISSIONS, function() use ($handle): array {
            $form = $this->form($handle);

            return ['form' => $form->handle] + Plugin::getInstance()->getResults()->of($form);
        });
    }

    /**
     * @param callable(): array<string, mixed> $do
     * @return array<string, mixed>
     */
    private function run(string $permission, callable $do): array
    {
        $user = $this->user();
        if (!Permissions::can($permission, $user)) {
            throw new ToolCallException('You don’t have permission for this.');
        }
        $method = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';
        if (!self::shows($method)) {
            throw new ToolCallException('The site doesn’t let assistants change forms. An admin can allow it in Quick Forms’ settings.');
        }

        return $do();
    }

    /**
     * Refuses what only some people may change, as the builder does.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private function mayChange(array $old, array $new): void
    {
        $documents = Plugin::getInstance()->getDocuments();
        $errors = $documents->check($new);
        if ($errors !== []) {
            throw new ToolCallException('The document needs fixing: ' . json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $old = $documents->normalize($old);
        $new = $documents->normalize($new);
        if ($documents->advancedChanges($old, $new) !== [] && !Permissions::can(Permissions::EDIT_ADVANCED, $this->user())) {
            throw new ToolCallException('Only people who may change advanced form settings can change handles, hidden fields, payments, spam protection, privacy settings, redirects or who gets emails.');
        }
        if ($documents->adminChanges($old, $new) !== [] && !$this->user()->admin) {
            throw new ToolCallException('Only admins can add, change or remove integrations that create entries or users, or use environment variables in a notification’s sender.');
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array{status?: string} $attributes
     */
    private function save(array $document, string $note, array $attributes = []): Form
    {
        try {
            return Plugin::getInstance()->getForms()->save($document, Forms::SOURCE_MCP, $note, (int)$this->user()->id, $attributes);
        } catch (InvalidFormException $e) {
            throw new ToolCallException('The form wasn’t saved: ' . json_encode($e->errors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    private function form(string $handle): Form
    {
        return Plugin::getInstance()->getForms()->getByHandle($handle)
            ?? throw new ToolCallException("No form has the handle “{$handle}”. quick_forms_forms_list lists them.");
    }

    private function user(): User
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            throw new ToolCallException('Sign in to use Quick Forms’ tools.');
        }

        return $user;
    }
}
