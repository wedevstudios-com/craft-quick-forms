<?php

use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\SeedProject;

/**
 * Renders a form in this process, without the front-end files (there's no web root to publish them to).
 *
 * @param array<string, mixed> $options
 */
function renderForm(string $handle = 'contact', array $options = []): Dom
{
    return new Dom((string)Plugin::getInstance()->getRenderer()->render($handle, $options + ['includeJs' => false, 'includeCss' => false]));
}

beforeEach(function() {
    // Each test starts with a renderer that has rendered nothing and remembers no posts.
    Plugin::getInstance()->set('renderer', Renderer::class);
});

it('labels every input and links its instructions', function() {
    $document = Forms::withField(1, ['instructions' => 'We reply here.']);
    Plugin::getInstance()->getForms()->save($document, 'console');
    $dom = renderForm();

    foreach (['firstName', 'lastName', 'email', 'topic', 'message', 'people'] as $handle) {
        $input = $dom->id("qf-contact-$handle");
        expect($dom->all("//label[@for='qf-contact-$handle']"))->toHaveCount(1, $handle);
        expect($input->getAttribute('name'))->toBe($handle);
    }
    expect($dom->id('qf-contact-email')->getAttribute('aria-describedby'))->toBe('qf-contact-email-help')
        ->and(Dom::text($dom->id('qf-contact-email-help')))->toBe('We reply here.')
        ->and($dom->id('qf-contact-email')->getAttribute('type'))->toBe('email')
        ->and($dom->id('qf-contact-email')->getAttribute('autocomplete'))->toBe('email')
        ->and($dom->id('qf-contact-email')->hasAttribute('required'))->toBeTrue()
        ->and($dom->id('qf-contact-firstName')->getAttribute('autocomplete'))->toBe('given-name')
        ->and($dom->id('qf-contact-lastName')->hasAttribute('required'))->toBeFalse()
        ->and($dom->id('qf-contact-people')->getAttribute('min'))->toBe('1')
        ->and($dom->id('qf-contact-people')->getAttribute('max'))->toBe('20');
});

it('says once what the asterisk of required fields means, and only when there is one', function() {
    Plugin::getInstance()->getForms()->save(Forms::contact(), 'console');
    $notes = renderForm()->all('//*[@data-qf-required-note]');
    expect($notes)->toHaveCount(1)
        ->and(Dom::text($notes[0]))->toBe('Fields marked * are required.');

    $optional = Forms::contact('optional');
    foreach ($optional['pages'][0]['rows'] as $r => $row) {
        foreach ($row['fields'] as $f => $field) {
            $optional['pages'][0]['rows'][$r]['fields'][$f]['required'] = false;
        }
    }
    Plugin::getInstance()->getForms()->save($optional, 'console');
    expect(renderForm('optional')->all('//*[@data-qf-required-note]'))->toHaveCount(0);
});

it('puts groups of choices in a fieldset with a legend', function() {
    Forms::save();
    $dom = renderForm();

    $fieldset = $dom->one("//div[@data-qf-field='interests']/fieldset");
    expect(Dom::text($dom->one("//div[@data-qf-field='interests']//legend")))->toBe('Interests')
        ->and($dom->all("//div[@data-qf-field='interests']//input[@type='checkbox'][@name='interests[]']"))->toHaveCount(2)
        ->and($dom->all("//label[@for='qf-contact-interests-1']"))->toHaveCount(1)
        ->and($fieldset->hasAttribute('aria-describedby'))->toBeFalse();
    // The consent box is a group too, labelled by its text, and required.
    expect(Dom::text($dom->one("//div[@data-qf-field='agree']//legend")))->toBe('Privacy *')
        ->and($dom->id('qf-contact-agree')->hasAttribute('required'))->toBeTrue()
        ->and(Dom::text($dom->one("//label[@for='qf-contact-agree']")))->toContain('I agree');
});

it('renders the plugin’s own inputs, hidden fields and layout fields', function() {
    $document = Forms::contact();
    $document['pages'][0]['rows'][] = ['fields' => [
        Forms::field('hidden', 'campaign', 'Campaign', ['default' => 'spring']),
        Forms::field('heading', 'more', 'More about you', ['level' => 3]),
        Forms::field('paragraph', 'note', 'Note', ['text' => "First line\nsecond line\n\nNew paragraph"]),
    ]];
    $document['pages'][0]['rows'][] = ['fields' => [
        Forms::field('radios', 'contactBy', 'Contact me by', ['layout' => 'horizontal', 'options' => [
            ['label' => 'Email', 'value' => 'email', 'selected' => true],
            ['label' => 'Phone', 'value' => 'phone'],
        ]], true),
        Forms::field('date', 'when', 'When', ['min' => '2026-01-01']),
        Forms::field('number', 'budget', 'Budget', ['prefix' => '€', 'step' => 0.01]),
    ]];
    Plugin::getInstance()->getForms()->save($document, 'console');
    $dom = renderForm();

    expect($dom->one("//input[@type='hidden'][@name='campaign']")->getAttribute('value'))->toBe('spring')
        ->and(Dom::text($dom->one('//h3')))->toBe('More about you')
        ->and($dom->all("//div[@data-qf-field='note']//p"))->toHaveCount(2)
        ->and($dom->all("//div[@data-qf-field='note']//p[1]/br"))->toHaveCount(1)
        ->and($dom->id('qf-contact-contactBy-1')->hasAttribute('checked'))->toBeTrue()
        ->and($dom->id('qf-contact-contactBy-1')->hasAttribute('required'))->toBeTrue()
        ->and($dom->all("//div[@data-qf-field='contactBy']//div[contains(@class, 'qf-choice-horizontal')]"))->toHaveCount(2)
        ->and($dom->id('qf-contact-when')->getAttribute('type'))->toBe('date')
        ->and($dom->id('qf-contact-when')->getAttribute('min'))->toBe('2026-01-01')
        ->and($dom->id('qf-contact-budget')->getAttribute('inputmode'))->toBe('decimal')
        ->and(Dom::text($dom->one("//div[@data-qf-field='budget']//span[@aria-hidden='true']")))->toBe('€');
});

it('posts to its own page with the plugin’s action and the form’s UID, and no token', function() {
    $form = Forms::save();
    $dom = renderForm();

    $element = $dom->one('//form');
    expect($element->getAttribute('method'))->toBe('post')
        ->and($element->hasAttribute('action'))->toBeFalse()
        ->and($element->getAttribute('data-qf-form'))->toBe($form->uid)
        ->and($dom->one("//input[@name='qf[form]']")->getAttribute('value'))->toBe($form->uid)
        ->and($dom->all("//input[@name='CRAFT_CSRF_TOKEN']"))->toBe([])
        ->and($dom->one("//button[@type='submit']")->textContent)->toBe('Send message')
        // The error summary is there, hidden, for the front-end core to fill in.
        ->and($dom->one('//*[@data-qf-summary]')->hasAttribute('hidden'))->toBeTrue();
    // Craft 5 routes the post by its action; Craft 6 takes it on the page, as an action would start a session.
    $action = array_map(static fn($input) => $input->getAttribute('value'), $dom->all("//input[@name='action']"));
    expect($action)->toBe(Compat::isCraft6() ? [] : ['quick-forms/submit'])
        ->and($element->getAttribute('data-qf-context'))->toContain(Compat::isCraft6() ? '/_quick-forms/context?form=' : 'quick-forms/submit/context');
});

it('gives each theme its classes, and takes classes from the template', function(string $theme, string $input, string $hidden) {
    Forms::save();
    $dom = renderForm(options: ['theme' => $theme, 'classes' => ['button' => 'my-button', 'nope' => 'x', 'label' => ['not text']]]);

    expect($dom->id('qf-contact-email')->getAttribute('class'))->toBe($input)
        ->and($dom->one('//*[@data-qf-status]')->getAttribute('class'))->toBe($hidden)
        ->and($dom->one('//button')->getAttribute('class'))->toBe('my-button');
})->with([
    'plain' => ['plain', 'qf-input', 'qf-visually-hidden'],
    'tailwind' => ['tailwind', 'block w-full rounded-md border border-gray-500 bg-white px-3 py-2 text-gray-900', 'sr-only'],
    'bootstrap' => ['bootstrap', 'form-control', 'visually-hidden'],
    'an unknown one is plain' => ['../../secret', 'qf-input', 'qf-visually-hidden'],
]);

it('renders nothing for a form that doesn’t exist, is off or is in the trash', function() {
    $forms = Plugin::getInstance()->getForms();
    $off = Forms::save('off');
    $forms->setStatus($off, 'disabled');
    $trashed = Forms::save('trashed');
    $forms->delete($trashed);

    foreach (['nothing', 'off', 'trashed'] as $handle) {
        expect((string)Plugin::getInstance()->getRenderer()->render($handle))->toBe('', $handle);
    }
});

it('gives a form shown twice on a page its own IDs the second time', function() {
    Forms::save();
    $first = renderForm();
    $second = renderForm();

    expect($first->all("//*[@id='qf-contact-email']"))->toHaveCount(1)
        ->and($second->all("//*[@id='qf-contact-email']"))->toBe([])
        ->and($second->all("//*[@id='qf-contact-2-email']"))->toHaveCount(1)
        ->and($second->all("//label[@for='qf-contact-2-email']"))->toHaveCount(1);
});

it('shows a site its own translations', function() {
    $form = Forms::save();
    $firstName = $form->document['pages'][0]['rows'][0]['fields'][0];
    Plugin::getInstance()->getTranslations()->set($form->id, null, 'de', ["{$firstName['uid']}.label" => 'Vorname', "$form->uid.settings.submitLabel" => 'Senden']);
    $sites = Craft::$app->getSites();
    $previous = $sites->getCurrentSite();
    $sites->setCurrentSite(SeedProject::siteId(SeedProject::SITE_DE));
    try {
        $dom = renderForm();
    } finally {
        $sites->setCurrentSite($previous);
    }

    expect(Dom::text($dom->one("//label[@for='qf-contact-firstName']")))->toBe('Vorname *')
        ->and($dom->one('//button')->textContent)->toBe('Senden');
});

it('uses a project’s own templates for a form that asks for them', function() {
    Forms::save();
    $dom = renderForm(options: ['templates' => 'qf-custom']);

    expect($dom->all("//div[@class='custom-field']"))->toHaveCount(8)
        // What the folder doesn't have comes from the plugin.
        ->and($dom->all('//form[@data-qf]'))->toHaveCount(1)
        ->and($dom->all("//input[@id='qf-contact-email']"))->toHaveCount(1);
});

it('shows the answers and errors of a post without JavaScript', function() {
    $form = Forms::save();
    $fields = Plugin::getInstance()->getDocuments()->fieldsOf($form->document);
    $uid = array_column($fields, 'uid', 'handle');
    Plugin::getInstance()->getRenderer()->remember($form->uid, new SubmitResult(false, [
        $uid['firstName'] => 'Ada "<b>"',
        $uid['email'] => 'not an email',
        $uid['interests'] => ['support'],
        $uid['message'] => "Two\nlines",
    ], [
        $uid['email'] => ['Enter an email address for “Email”, like name@example.com.'],
        $uid['agree'] => ['Tick the box for “Privacy” to continue.'],
    ], 'There’s a problem with your answers.'));
    $dom = renderForm();

    $summary = $dom->one('//*[@data-qf-summary]');
    expect($summary->hasAttribute('hidden'))->toBeFalse()
        ->and(Dom::text($dom->one('//*[@data-qf-summary-title]')))->toBe('There’s a problem with your answers.')
        ->and(array_map(static fn($a) => $a->getAttribute('href'), $dom->all('//*[@data-qf-summary-list]//a')))->toBe(['#qf-contact-email', '#qf-contact-agree'])
        ->and($dom->id('qf-contact-firstName')->getAttribute('value'))->toBe('Ada "<b>"')
        ->and($dom->id('qf-contact-message')->textContent)->toBe("Two\nlines")
        ->and($dom->id('qf-contact-interests-2')->hasAttribute('checked'))->toBeTrue()
        ->and($dom->id('qf-contact-email')->getAttribute('aria-invalid'))->toBe('true')
        ->and($dom->id('qf-contact-email')->getAttribute('aria-describedby'))->toBe('qf-contact-email-error')
        ->and(Dom::text($dom->id('qf-contact-email-error')))->toBe('Error: Enter an email address for “Email”, like name@example.com.')
        ->and($dom->id('qf-contact-email-error')->hasAttribute('hidden'))->toBeFalse()
        ->and($dom->id('qf-contact-firstName')->hasAttribute('aria-invalid'))->toBeFalse()
        ->and($dom->id('qf-contact-firstName-error')->hasAttribute('hidden'))->toBeTrue()
        // A group describes itself by its error.
        ->and($dom->one("//div[@data-qf-field='agree']/fieldset")->getAttribute('aria-describedby'))->toBe('qf-contact-agree-error')
        ->and($dom->id('qf-contact-agree')->getAttribute('aria-invalid'))->toBe('true');
    expect($dom->html)->toContain('value="Ada &quot;&lt;b&gt;&quot;"');
});

it('shows the success message of a post without JavaScript in place of the form', function() {
    $form = Forms::save();
    Plugin::getInstance()->getRenderer()->remember($form->uid, new SubmitResult(true, message: "Thanks, <b>Ada</b>.\nWe’ll reply soon.\n\nYour reference is 42."));
    $dom = renderForm();

    expect($dom->all('//form'))->toBe([])
        ->and($dom->one('//*[@data-qf-success]')->getAttribute('tabindex'))->toBe('-1')
        ->and($dom->all('//*[@data-qf-success]/p'))->toHaveCount(2)
        ->and($dom->html)->toContain('Thanks, &lt;b&gt;Ada&lt;/b&gt;.<br>We’ll reply soon.');
});

it('splits a message into paragraphs of lines', function() {
    expect(Renderer::paragraphs("  One\r\ntwo  \n \n\nThree\n"))->toBe([['One', 'two'], ['Three']])
        ->and(Renderer::paragraphs(''))->toBe([]);
});

it('marks a form for AI agents in the browser only when it says so, and never sends it for them', function() {
    $document = Forms::withField(1, ['instructions' => 'We reply here.']);
    Plugin::getInstance()->getForms()->save($document, 'console');
    $dom = renderForm();
    expect($dom->one('//form')->hasAttribute('toolname'))->toBeFalse()
        ->and($dom->id('qf-contact-email')->hasAttribute('toolparamdescription'))->toBeFalse();

    $document['settings']['agentTool'] = true;
    $document['settings']['agentDescription'] = 'Sends a message to our team.';
    Plugin::getInstance()->getForms()->save($document, 'console');
    Plugin::getInstance()->set('renderer', Renderer::class);
    $dom = renderForm();
    $form = $dom->one('//form');
    expect($form->getAttribute('toolname'))->toBe('contact')
        ->and($form->getAttribute('tooldescription'))->toBe('Sends a message to our team.')
        ->and($form->hasAttribute('toolautosubmit'))->toBeFalse()
        ->and($dom->id('qf-contact-email')->getAttribute('toolparamdescription'))->toBe('Email. We reply here.')
        // A label says enough by itself.
        ->and($dom->id('qf-contact-firstName')->hasAttribute('toolparamdescription'))->toBeFalse();
});

it('keeps that an agent filled a submission in, only for forms that let agents', function() {
    $send = static function(wedevstudios\quickforms\models\Form $form): ?array {
        $result = Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com', 'topic' => 'support', 'message' => 'Hello.', 'agree' => '1',
            'qf' => ['agent' => '1'] + wedevstudios\quickforms\tests\Support\Visitor::qf($form),
        ], Craft::$app->getSites()->getPrimarySite());

        return $result->submission?->getMeta();
    };
    $form = Forms::save('contact');
    expect($send($form))->not->toHaveKey('agent');

    $form = Forms::save('agents', ['settings' => ['submitLabel' => 'Send', 'agentTool' => true]]);
    expect($send($form)['agent'] ?? null)->toBeTrue();
});
