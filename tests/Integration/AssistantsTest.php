<?php

use craft\db\Query;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\mcp\Tools;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Encryption;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\tests\Support\Forms;

/*
 * The tools for AI assistants on Craft's MCP server: each needs its permission, the ones that change forms stay hidden
 * and refused until an admin allows them, and answers stay out until an admin allows them, encrypted ones always.
 */

/** The permission each tool needs, and something to call it with. */
const QF_TOOLS = [
    'quick_forms_forms_list' => [Permissions::VIEW_FORMS, 'listForms', []],
    'quick_forms_form_read' => [Permissions::VIEW_FORMS, 'readForm', ['handle' => 'contact']],
    'quick_forms_field_types' => [Permissions::VIEW_FORMS, 'fieldTypes', []],
    'quick_forms_form_create' => [Permissions::CREATE_FORMS, 'createForm', ['document' => ['name' => 'X', 'handle' => 'x']]],
    'quick_forms_form_update' => [Permissions::EDIT_FORMS, 'updateForm', ['handle' => 'contact', 'document' => [], 'version' => 1]],
    'quick_forms_submissions_list' => [Permissions::VIEW_SUBMISSIONS, 'listSubmissions', ['handle' => 'contact']],
    'quick_forms_figures' => [Permissions::VIEW_SUBMISSIONS, 'figures', []],
    'quick_forms_attention' => [Permissions::VIEW_FORMS, 'attention', []],
    'quick_forms_results' => [Permissions::VIEW_SUBMISSIONS, 'results', ['handle' => 'contact']],
];

/** Signs in a saved user with these permissions. */
function assistantFor(string ...$permissions): craft\elements\User
{
    $user = savedUserWith('qf-assistant-' . bin2hex(random_bytes(3)), 'accessCp', 'accessPlugin-quick-forms', ...$permissions);
    Craft::$app->getUser()->setIdentity($user);

    return $user;
}

/** Whether Craft's MCP server would show a tool's method now. */
function toolShows(string $method): bool
{
    if (Compat::isCraft6()) {
        $event = new CraftCms\Cms\Mcp\Events\DiscoveringCapability(new Mcp\Server\Capability\Registry\ElementReference([Tools::class, $method]), null);
        event($event);

        return $event->allowed;
    }
    $event = new craft\mcp\events\DiscoveringCapability(['reference' => new Mcp\Capability\Registry\ElementReference([Tools::class, $method])]);
    Craft::$app->get('mcp')->trigger(craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY, $event);

    return $event->allowed;
}

it('refuses every tool without its permission', function() {
    Forms::save('contact');
    Plugin::getInstance()->getSettings()->mcpWriteTools = true;
    $tools = [];
    foreach ((new ReflectionClass(Tools::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isStatic()) {
            continue;
        }
        $tool = $method->getAttributes(McpTool::class)[0]->newInstance();
        $permissions = [];
        foreach ($method->getAttributes() as $attribute) {
            if (str_ends_with($attribute->getName(), '\RequiresPermission')) {
                $permissions[] = $attribute->getArguments()[0];
            }
        }
        $tools[$tool->name] = $method->getName();
        // Craft hides the tool, on both versions, with the permission the tool checks too.
        expect($permissions)->toBe([QF_TOOLS[$tool->name][0], QF_TOOLS[$tool->name][0]], $tool->name)
            ->and($tool->annotations->readOnlyHint)->toBe(!in_array($method->getName(), Tools::WRITES, true));
    }
    expect($tools)->toBe(array_map(static fn(array $tool): string => $tool[1], QF_TOOLS));

    // Nobody, and somebody who may do everything but this.
    foreach (QF_TOOLS as [$permission, $method, $arguments]) {
        Craft::$app->getUser()->setIdentity(null);
        expect(fn() => (new Tools())->$method(...$arguments))->toThrow(ToolCallException::class, 'Sign in');
        assistantFor(...array_diff(Permissions::all(), [$permission]));
        expect(fn() => (new Tools())->$method(...$arguments))->toThrow(ToolCallException::class, 'don’t have permission for this');
    }
});

it('is in Craft’s MCP server, which can read every tool', function() {
    if (Compat::isCraft6()) {
        expect(app(CraftCms\Cms\Mcp\CapabilityRegistry::class)->types())->toContain(Tools::class);

        return;
    }
    $event = new craft\events\RegisterComponentTypesEvent(['types' => []]);
    yii\base\Event::trigger(craft\services\Mcp::class, craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES, $event);
    expect($event->types)->toContain(Tools::class);
    $definitions = (new craft\mcp\CapabilityRegistry($event->types))->definitions();
    expect(array_intersect(array_keys(QF_TOOLS), array_map(static fn($tool): string => $tool->tool->name, array_values($definitions->getTools()))))->toHaveCount(count(QF_TOOLS));
});

it('hides and refuses the tools that change forms until an admin allows them', function() {
    Forms::save('contact');
    assistantFor(Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::EDIT_FORMS);
    expect(toolShows('listForms'))->toBeTrue()
        ->and(toolShows('createForm'))->toBeFalse()
        ->and(toolShows('updateForm'))->toBeFalse()
        ->and(fn() => (new Tools())->createForm(['name' => 'Feedback', 'handle' => 'feedback']))->toThrow(ToolCallException::class, 'doesn’t let assistants change forms');

    Plugin::getInstance()->getSettings()->mcpWriteTools = true;
    expect(toolShows('createForm'))->toBeTrue()
        ->and(toolShows('updateForm'))->toBeTrue();
});

it('makes a form that starts off, and changes it as a new version marked as the assistant’s', function() {
    Plugin::getInstance()->getSettings()->mcpWriteTools = true;
    assistantFor(Permissions::VIEW_FORMS, Permissions::CREATE_FORMS, Permissions::EDIT_FORMS);
    $tools = new Tools();
    $document = Forms::contact('feedback');
    $document['name'] = 'Feedback';

    $made = $tools->createForm($document);
    expect($made)->toMatchArray(['handle' => 'feedback', 'live' => false, 'version' => 1]);
    $read = $tools->readForm('feedback');
    expect($read['live'])->toBeFalse()
        ->and($read['document']['uid'])->not->toBe($document['uid']);

    $changed = $read['document'];
    $changed['name'] = 'Your feedback';
    expect($tools->updateForm('feedback', $changed, 1))->toMatchArray(['version' => 2, 'changed' => true])
        ->and(fn() => $tools->updateForm('feedback', $changed, 1))->toThrow(ToolCallException::class, 'Someone saved this form since version 1')
        ->and(fn() => $tools->updateForm('feedback', ['uid' => 'another'] + $changed, 2))->toThrow(ToolCallException::class, 'another form’s');
    $sources = (new Query())->select(['source'])->from(Table::FORM_VERSIONS)->where(['formId' => Plugin::getInstance()->getForms()->getByHandle('feedback')->id])->column();
    expect(array_unique($sources))->toBe([FormsService::SOURCE_MCP]);

    // Who gets emails is an advanced setting.
    $changed['notifications'] = [['uid' => '9c5c2f53-2f86-4f39-9a0c-1d2f0b6b8f11', 'name' => 'To us', 'to' => 'someone@example.com', 'subject' => 'New', 'body' => '{allAnswers}']];
    expect(fn() => $tools->updateForm('feedback', $changed, 2))->toThrow(ToolCallException::class, 'advanced form settings');
});

it('shows who gets emails and where answers go only to people who may edit forms', function() {
    Forms::save('contact', ['notifications' => [['name' => 'To us', 'to' => 'team@example.com', 'subject' => 'New', 'body' => '{allAnswers}']]]);
    assistantFor(Permissions::VIEW_FORMS);
    expect((new Tools())->readForm('contact')['document']['notifications'])->toBe([]);

    assistantFor(Permissions::VIEW_FORMS, Permissions::EDIT_FORMS);
    expect((new Tools())->readForm('contact')['document']['notifications'][0]['to'])->toBe('team@example.com');
});

it('lists submissions without answers unless allowed, and never encrypted ones', function() {
    // A key of the test's own, and the message kept encrypted.
    $key = Encryption::newKey();
    $_SERVER['QF_TEST_ENCRYPTION_KEY'] = $_ENV['QF_TEST_ENCRYPTION_KEY'] = $key;
    putenv("QF_TEST_ENCRYPTION_KEY=$key");
    Plugin::getInstance()->getSettings()->encryptionKey = '$QF_TEST_ENCRYPTION_KEY';
    Plugin::getInstance()->getEncryption()->reset();
    $document = Forms::contact('contact');
    foreach ($document['pages'][0]['rows'] as $r => $row) {
        foreach ($row['fields'] as $f => $field) {
            if ($field['handle'] === 'message') {
                $document['pages'][0]['rows'][$r]['fields'][$f]['settings']['encrypt'] = true;
            }
        }
    }
    $form = Plugin::getInstance()->getForms()->save($document, FormsService::SOURCE_CONSOLE);
    $result = Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'topic' => 'support', 'message' => 'Hello there.', 'agree' => '1',
        'qf' => wedevstudios\quickforms\tests\Support\Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
    expect($result->submission)->not->toBeNull();
    assistantFor(Permissions::VIEW_SUBMISSIONS);
    $tools = new Tools();

    $list = $tools->listSubmissions('contact');
    expect($list['total'])->toBe(1)
        ->and($list['answersIncluded'])->toBeFalse()
        ->and($list['submissions'][0])->not->toHaveKey('answers');

    Plugin::getInstance()->getSettings()->mcpAnswers = true;
    $answers = (array)$tools->listSubmissions('contact')['submissions'][0]['answers'];
    expect($answers['firstName'])->toBe('Ada')
        ->and($answers)->not->toHaveKey('message');

    unset($_SERVER['QF_TEST_ENCRYPTION_KEY'], $_ENV['QF_TEST_ENCRYPTION_KEY']);
    putenv('QF_TEST_ENCRYPTION_KEY');
    Plugin::getInstance()->getEncryption()->reset();
});

it('gives figures, results and what needs attention', function() {
    Forms::save('contact');
    assistantFor(Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS);
    $tools = new Tools();

    expect($tools->figures())->toHaveKeys(['sent', 'spam', 'emails', 'calls', 'forms'])
        ->and($tools->attention())->toHaveKey('items')
        ->and($tools->results('contact'))->toHaveKey('form')
        ->and($tools->fieldTypes()['types'])->toHaveKey('text')
        ->and(array_column($tools->listForms()['forms'], 'handle'))->toContain('contact');
});
