<?php

use craft\db\Table as CraftTable;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Emails;
use wedevstudios\quickforms\services\Forms as FormsService;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Markup, script and Twig in every field type's label, instructions, options and texts, in the answers, a note and an
 * email, stay text on every screen of the control panel an admin can reach from the plugin's section, in the
 * submission's slide-out, and on the site's page.
 */

/** A form with a field of every type, a notification, and a submission whose answers hold the payload too. */
function everywhereForm(): array
{
    $plugin = Plugin::getInstance();
    $p = Inert::PAYLOAD;
    $document = Inert::everyField();
    // Payments need the script; the answers below don't go through a post.
    $document['settings']['acceptWithoutScript'] = false;
    $document['notifications'] = [[
        'uid' => StringHelper::UUID(), 'name' => $p, 'to' => 'team@example.com', 'subject' => $p, 'body' => "$p\n\n{allAnswers}",
    ]];
    $form = $plugin->getForms()->save($document, FormsService::SOURCE_CONSOLE, $p);

    $input = [];
    foreach ($form->document['pages'][0]['rows'] as $row) {
        $field = $row['fields'][0];
        $inner = $field['settings']['fields'][0]['handle'] ?? null;
        $input[$field['handle']] = match ($field['type']) {
            'text', 'textarea', 'hidden', 'phone', 'dropdown', 'radios' => $p,
            'checkboxes' => [$p, 'second'],
            'email' => 'ada@example.com',
            'website' => 'https://example.com/?q=<script>alert(1)</script>',
            'number' => '5',
            'date' => '2026-12-01',
            'scale' => '3',
            'consent' => '1',
            'group' => [$inner => $p],
            'repeater', 'table' => [[$inner => $p], [$inner => "$p 2"]],
            default => null,
        };
    }
    $site = Craft::$app->getSites()->getPrimarySite();
    $values = $plugin->getSubmit()->answersFrom($form->document, array_filter($input, static fn($value): bool => $value !== null));
    $submission = $plugin->getSubmit()->import($form, $values, ['page' => 'https://test.example.test/<script>alert(1)</script>'], $site, null, null, new DateTime());

    // The notification's email, as the log shows it.
    $email = $plugin->getNotifications()->render($form->document, $form->document['notifications'][0], $values, $site, $submission);
    $emailId = $plugin->getEmails()->create([
        'formId' => $form->id, 'submissionId' => $submission->id, 'notificationUid' => $form->document['notifications'][0]['uid'],
        'kind' => Emails::KIND_NOTIFICATION, 'state' => Emails::SENT, 'siteId' => $site->id, 'language' => $site->language,
        'fromName' => $p, 'fromEmail' => 'site@example.com', 'recipients' => $email['recipients'], 'replyTo' => null,
        'subject' => $email['subject'], 'htmlBody' => $email['html'], 'textBody' => $email['text'],
    ]);

    return [$form, $submission, $emailId];
}

beforeEach(function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $this->volume = Plugin::getInstance()->getSettings()->uploadVolume;
    Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['uploadVolume' => useUploadsVolume()]);
});

afterEach(function() {
    Db::delete(CraftTable::ELEMENTS, ['type' => Submission::class]);
    Forms::removeAll();
    Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['uploadVolume' => $this->volume]);
});

it('builds a field of every type there is', function() {
    $types = array_keys(array_filter(Plugin::getInstance()->getFieldTypes()->all(), static fn(string $class): bool => $class::isAvailable()));
    $built = array_map(static fn(array $row): string => $row['fields'][0]['type'], Inert::everyField()['pages'][0]['rows']);

    expect($built)->toBe($types)
        ->and(Plugin::getInstance()->getDocuments()->check(Inert::everyField() + ['settings' => []]))->not->toHaveKey('pages');
});

it('shows the payload as text on every screen an admin reaches from the section', function() {
    [$form, $submission, $emailId] = everywhereForm();
    $plugin = Plugin::getInstance();
    $plugin->getInbox()->addNote($submission, User::find()->admin()->one() ?? new User(), Inert::PAYLOAD);

    asAdmin(function(string $name) use ($form, $submission, $emailId) {
        $queue = ['quick-forms', "quick-forms/forms/{$form->id}", "quick-forms/submissions/{$submission->id}", "quick-forms/submissions/{$submission->id}/edit", 'quick-forms/exports', 'quick-forms/exports/new',
            // Craft 6 draws the section's navigation itself, so its screens are named here too.
            'quick-forms/overview', 'quick-forms/forms', 'quick-forms/submissions', 'quick-forms/spam', 'quick-forms/emails', 'quick-forms/integrations',
            'quick-forms/privacy', 'quick-forms/health', 'quick-forms/settings', ];
        $seen = [];
        $problems = [];
        while ($queue !== [] && count($seen) < 120) {
            // The control panel adds the site to its links; it's the same screen.
            $path = rtrim((string)preg_replace('~([?&])site=default(&|$)~', '$1', (string)array_shift($queue)), '?&');
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $response = Web::cp($name, $path);
            $html = (string)$response->getBody();
            // The section's own address sends people on to the first screen they may see.
            if (in_array($response->getStatusCode(), [301, 302], true) && preg_match('~/admin/(quick-forms[^#]*)$~', $response->getHeaderLine('Location'), $to)) {
                $queue[] = $to[1];
                continue;
            }
            if ($response->getStatusCode() !== 200) {
                $problems[$path] = $response->getStatusCode();
                continue;
            }
            if (($ran = Inert::ranIn($html)) !== []) {
                $problems[$path] = $ran;
            }
            preg_match_all('~href="(?:https?://[^/"]+)?/(?:index\.php\?p=)?admin/(quick-forms[^"#]*)"~', Inert::readable($html), $links);
            foreach ($links[1] as $link) {
                $link = html_entity_decode($link);
                // Downloads, files and the PDF aren't screens; leave the delete and export actions alone.
                if (!preg_match('~/(download|pdf)(\?|$)|forms/export|/delete|uploads/~', $link)) {
                    $queue[] = $link;
                }
            }
        }

        // The slide-out the inbox opens.
        $panel = Web::cp($name, "quick-forms/submissions/{$submission->id}?panel=1", headers: ['Accept' => 'application/json']);
        if (($ran = Inert::ranIn((string)$panel->getBody())) !== []) {
            $problems['slide-out'] = $ran;
        }

        expect($problems)->toBe([])
            ->and(count($seen))->toBeGreaterThan(25)
            ->and($seen)->toHaveKeys(["quick-forms/submissions/{$submission->id}", "quick-forms/forms/{$form->id}/settings", 'quick-forms/settings', "quick-forms/emails/$emailId", 'quick-forms/exports/new']);
    });
});

it('shows the payload as text on the site’s page', function() {
    [$form] = everywhereForm();
    $html = (string)Web::get("https://test.example.test/qf/form?form={$form->handle}", [], 'visitors')->getBody();

    expect(Inert::ranIn($html))->toBe([])
        ->and($html)->toContain(htmlspecialchars('<script>alert(1)</script>', ENT_QUOTES));
});
