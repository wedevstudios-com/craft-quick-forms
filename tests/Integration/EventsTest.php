<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\events\FormEvent;
use wedevstudios\quickforms\events\NotifyEvent;
use wedevstudios\quickforms\events\RegisterIntegrationsEvent;
use wedevstudios\quickforms\events\RenderEvent;
use wedevstudios\quickforms\events\SubmitEvent;
use wedevstudios\quickforms\events\ValidateEvent;
use wedevstudios\quickforms\integrations\Call;
use wedevstudios\quickforms\integrations\Outcome;
use wedevstudios\quickforms\integrations\Provider;
use wedevstudios\quickforms\integrations\providers\Webhook;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\services\Integrations;
use wedevstudios\quickforms\services\Notifications;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\services\Submit;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/*
 * The events other plugins and modules listen for: what they get, and what they can change.
 */

/** A module's own integration, as a third party would write it. */
final class ExampleCrm extends Provider
{
    public function handle(): string
    {
        return 'exampleCrm';
    }

    public function name(): string
    {
        return 'Example CRM';
    }

    public function group(): string
    {
        return self::CRM;
    }

    public function send(Call $call): Outcome
    {
        return Outcome::ok('Sent');
    }
}

/** One that tries to take a built-in integration's handle. */
final class FakeWebhook extends Provider
{
    public function handle(): string
    {
        return 'webhook';
    }

    public function name(): string
    {
        return 'Not the webhook';
    }

    public function group(): string
    {
        return self::AUTOMATION;
    }

    public function send(Call $call): Outcome
    {
        return Outcome::ok('Sent');
    }
}

function eventsSend(Form $form, array $changes = []): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, [
        'firstName' => 'Ada',
        'email' => 'ada@example.com',
        'topic' => 'support',
        'message' => 'Hello there.',
        'agree' => '1',
        ...$changes,
        'qf' => Visitor::qf($form),
    ], Craft::$app->getSites()->getPrimarySite());
}

afterEach(function() {
    $plugin = Plugin::getInstance();
    $plugin->getSubmit()->off(Submit::EVENT_VALIDATE);
    $plugin->getSubmit()->off(Submit::EVENT_AFTER_SUBMIT);
    $plugin->getNotifications()->off(Notifications::EVENT_BEFORE_NOTIFY);
    $plugin->getRenderer()->off(Renderer::EVENT_BEFORE_RENDER);
    $plugin->getForms()->off(FormsService::EVENT_AFTER_SAVE_FORM);
    $plugin->getForms()->off(FormsService::EVENT_AFTER_DELETE_FORM);
    $plugin->set('integrations', Integrations::class);
});

it('lets a module add errors beside fields, by handle, after the form’s own validation', function() {
    $form = Forms::save();
    $seen = [];
    Plugin::getInstance()->getSubmit()->on(Submit::EVENT_VALIDATE, function(ValidateEvent $event) use (&$seen): void {
        $seen = [$event->form->handle, $event->value('email'), array_keys($event->uids)];
        if (str_ends_with((string)$event->value('email'), '@example.com')) {
            $event->addError('email', 'Use your work address.');
        }
        // A field that doesn't exist or doesn't show is left alone.
        $event->addError('nope', 'Never shown.');
    });

    $result = eventsSend($form);
    $uids = array_flip(array_map(static fn(array $field): string => $field['handle'], Plugin::getInstance()->getDocuments()->fieldsOf($form->document)));
    expect($result->success)->toBeFalse()
        ->and($result->errors)->toBe([$uids['email'] => ['Use your work address.']])
        ->and($seen[0])->toBe('contact')
        ->and($seen[1])->toBe('ada@example.com')
        ->and($seen[2])->toContain('firstName', 'email', 'message')
        ->and(Submission::find()->formId($form->id)->count())->toEqual(0);

    expect(eventsSend($form, ['email' => 'ada@company.test'])->success)->toBeTrue();
});

it('tells a module about each post the form accepted, with its submission, and not about spam', function() {
    $form = Forms::save();
    $heard = [];
    Plugin::getInstance()->getSubmit()->on(Submit::EVENT_AFTER_SUBMIT, function(SubmitEvent $event) use (&$heard): void {
        $heard[] = [$event->form->handle, $event->submission?->id, $event->site?->handle, count($event->values)];
    });

    $result = eventsSend($form);
    expect($result->success)->toBeTrue()
        ->and($heard)->toHaveCount(1)
        ->and($heard[0][0])->toBe('contact')
        ->and($heard[0][1])->toBe($result->submission->id)
        ->and($heard[0][2])->toBe(Craft::$app->getSites()->getPrimarySite()->handle)
        ->and($heard[0][3])->toBeGreaterThan(3);

    // A bot that fills the honeypot goes to the spam folder: no event.
    Plugin::getInstance()->getSubmit()->submit($form, ['firstName' => 'Bot', 'email' => 'bot@example.com', 'message' => 'Hi', 'agree' => '1', 'qf' => ['url' => 'https://spam.example'] + Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
    expect($heard)->toHaveCount(1);
});

it('lets a module change a notification’s email, or send nothing', function() {
    $form = Plugin::getInstance()->getForms()->save(Forms::contact('contact', ['notifications' => [
        ['uid' => StringHelper::UUID(), 'name' => 'To the team', 'to' => 'team@example.com', 'subject' => 'New message', 'body' => 'Hello'],
        ['uid' => StringHelper::UUID(), 'name' => 'Copy', 'to' => 'copy@example.com', 'subject' => 'Copy', 'body' => 'Hello'],
    ]]), 'console');
    Plugin::getInstance()->getNotifications()->on(Notifications::EVENT_BEFORE_NOTIFY, function(NotifyEvent $event): void {
        if ($event->notification['name'] === 'Copy') {
            $event->isValid = false;

            return;
        }
        $event->email['subject'] .= ' [' . $event->form->handle . ']';
        $event->email['recipients'][] = ['email' => 'sales@example.com', 'visitor' => false];
        $event->email['recipients'][] = ['email' => 'not an address', 'visitor' => false];
    });

    $result = eventsSend($form);
    $rows = Plugin::getInstance()->getEmails()->find(['formId' => $form->id], 10);
    expect($result->success)->toBeTrue()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['subject'])->toBe('New message [contact]')
        ->and(array_column($rows[0]['recipients'], 'email'))->toBe(['team@example.com', 'sales@example.com']);
});

it('adds a module’s integrations after the built-in ones, which keep their handles', function() {
    $plugin = Plugin::getInstance();
    $plugin->set('integrations', Integrations::class);
    $plugin->getIntegrations()->on(Integrations::EVENT_REGISTER_INTEGRATIONS, function(RegisterIntegrationsEvent $event): void {
        $event->types[] = ExampleCrm::class;
        $event->types[] = FakeWebhook::class;
        $event->types[] = stdClass::class;
    });
    $providers = $plugin->getIntegrations()->providers();

    expect(array_key_last($providers))->toBe('exampleCrm')
        ->and($providers['exampleCrm'])->toBeInstanceOf(ExampleCrm::class)
        ->and($providers['webhook'])->toBeInstanceOf(Webhook::class);
});

it('lets a module change how a form is drawn', function() {
    Forms::save();
    Plugin::getInstance()->getRenderer()->on(Renderer::EVENT_BEFORE_RENDER, function(RenderEvent $event): void {
        $event->options['classes'] = ['button' => 'my-button'];
        $event->options['includeCss'] = false;
    });
    $html = (string)Plugin::getInstance()->getRenderer()->render('contact');

    expect($html)->toContain('class="my-button"');
});

it('tells a module when a form is saved, made, or moved to the trash', function() {
    $heard = [];
    $forms = Plugin::getInstance()->getForms();
    $forms->on(FormsService::EVENT_AFTER_SAVE_FORM, function(FormEvent $event) use (&$heard): void {
        $heard[] = ['saved', $event->form->handle, $event->isNew];
    });
    $forms->on(FormsService::EVENT_AFTER_DELETE_FORM, function(FormEvent $event) use (&$heard): void {
        $heard[] = ['deleted', $event->form->handle, $event->isNew];
    });

    $form = Forms::save();
    $document = $form->document;
    $document['name'] = 'Contact us';
    $form = $forms->save($document, 'console');
    $forms->delete($form);

    expect($heard)->toBe([['saved', 'contact', true], ['saved', 'contact', false], ['deleted', 'contact', false]]);
});

it('runs each scheduled task on its own, and all of them in order', function() {
    $plugin = Plugin::getInstance();
    $tasks = array_keys($plugin->scheduledTasks());
    expect($tasks)->toBe(['emails', 'deliveries', 'payments', 'exports', 'digest', 'retention', 'cleanup', 'health']);

    $keys = [];
    foreach ($tasks as $task) {
        $counts = $plugin->runScheduledTask($task);
        expect($counts)->not->toBe([])->and(array_filter($counts, 'is_int'))->toBe($counts);
        $keys = [...$keys, ...array_keys($counts)];
    }
    expect(array_keys($plugin->runScheduled()))->toBe($keys)
        ->and(fn() => $plugin->runScheduledTask('nope'))->toThrow(InvalidArgumentException::class);
});
