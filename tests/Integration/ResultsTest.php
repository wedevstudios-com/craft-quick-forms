<?php

use craft\helpers\StringHelper;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\helpers\Schema;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * Surveys, polls and quizzes: the rating and scale field, choices with scores, each submission's score, results
 * counted for the control panel, and a poll's results shown after a post.
 */

/**
 * A quiz with two scored questions and a rating.
 *
 * @param array<string, mixed> $settings
 */
function quizForm(string $handle = 'quiz', array $settings = []): Form
{
    $row = static fn(array $field): array => ['uid' => StringHelper::UUID(), 'fields' => [$field]];

    return Plugin::getInstance()->getForms()->save([
        'uid' => StringHelper::UUID(),
        'handle' => $handle,
        'name' => 'Capital quiz',
        'settings' => ['scoring' => true] + $settings,
        'pages' => [[
            'uid' => StringHelper::UUID(),
            'label' => 'Questions',
            'rows' => [
                $row(Forms::field('radios', 'france', 'Capital of France', ['options' => [
                    ['label' => 'Paris', 'value' => 'paris', 'score' => 1],
                    ['label' => 'Lyon', 'value' => 'lyon', 'score' => 0],
                    ['label' => 'Nice', 'value' => 'nice'],
                ]])),
                $row(Forms::field('checkboxes', 'italy', 'Cities in Italy', ['options' => [
                    ['label' => 'Rome', 'value' => 'rome', 'score' => 1],
                    ['label' => 'Milan', 'value' => 'milan', 'score' => 1],
                    ['label' => 'Madrid', 'value' => 'madrid', 'score' => -1],
                ]])),
                $row(Forms::field('scale', 'enjoyed', 'How much did you enjoy it?', ['from' => 1, 'to' => 5, 'lowLabel' => 'Not at all', 'highLabel' => 'A lot'])),
            ],
        ]],
    ], 'console');
}

/** @param array<string, mixed> $answers */
function quizSend(Form $form, array $answers): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $answers + ['qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
}

/** @return array<string, array<string, mixed>> Results' fields by handle */
function resultFields(array $results): array
{
    return array_column($results['fields'], null, 'handle');
}

beforeEach(function() {
    Plugin::getInstance()->set('renderer', Renderer::class);
});

it('renders a scale as radio buttons, with the end words in the first and last buttons’ names', function() {
    quizForm();
    $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render('quiz', ['includeJs' => false, 'includeCss' => false]));

    $inputs = $dom->all("//div[@data-qf-field='enjoyed']//input[@type='radio']");
    expect($inputs)->toHaveCount(5)
        ->and(array_map(static fn($input) => $input->getAttribute('value'), $inputs))->toBe(['1', '2', '3', '4', '5'])
        ->and(Dom::text($dom->one("//div[@data-qf-field='enjoyed']//legend")))->toBe('How much did you enjoy it?')
        ->and(Dom::text($dom->one("//label[@for='qf-quiz-enjoyed-1']")))->toBe('1 (Not at all)')
        ->and(Dom::text($dom->one("//label[@for='qf-quiz-enjoyed-3']")))->toBe('3')
        ->and(Dom::text($dom->one("//label[@for='qf-quiz-enjoyed-5']")))->toBe('5 (A lot)');

    // Stars: a star for the eye, and the number in words for screen readers.
    $document = Plugin::getInstance()->getForms()->getByHandle('quiz')->document;
    $document['pages'][0]['rows'][2]['fields'][0]['settings']['style'] = 'stars';
    Plugin::getInstance()->getForms()->save($document, 'console');
    Plugin::getInstance()->set('renderer', Renderer::class);
    $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render('quiz', ['includeJs' => false, 'includeCss' => false]));
    $label = $dom->one("//label[@for='qf-quiz-enjoyed-3']");
    expect($dom->all("//label[@for='qf-quiz-enjoyed-3']/span[@aria-hidden='true']"))->toHaveCount(1)
        ->and(Dom::text($dom->one("//label[@for='qf-quiz-enjoyed-3']/span[not(@aria-hidden)]")))->toBe('3 stars')
        ->and(Dom::text($label))->toContain('★');
});

it('accepts a number on the scale, and refuses others', function() {
    $form = quizForm();
    $bad = quizSend($form, ['enjoyed' => '9']);
    $uid = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'enjoyed')['uid'];
    expect($bad->success)->toBeFalse()
        ->and($bad->errors[$uid][0])->toBe('Choose one of the numbers for “How much did you enjoy it?”.');

    $good = quizSend($form, ['enjoyed' => '4']);
    expect($good->success)->toBeTrue()
        ->and($good->submission->getAnswers()[$uid])->toBe(4)
        ->and(Plugin::getInstance()->getFieldTypes()->of(Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'enjoyed'))->valueAsText(4))
        ->toBe('4 on a scale of 1 to 5');
});

it('keeps a choice’s score only when it has one, and refuses scores that aren’t numbers', function() {
    $schema = ['options' => ['type' => 'options', 'max' => 10]];
    $normalized = Schema::normalize($schema, ['options' => [
        ['label' => 'A', 'value' => 'a', 'score' => '2.5'],
        ['label' => 'B', 'value' => 'b', 'score' => ''],
        ['label' => 'C', 'value' => 'c'],
    ]]);
    expect($normalized['options'][0])->toBe(['label' => 'A', 'value' => 'a', 'selected' => false, 'score' => 2.5])
        ->and($normalized['options'][1])->toBe(['label' => 'B', 'value' => 'b', 'selected' => false])
        ->and($normalized['options'][2])->not->toHaveKey('score')
        ->and(Schema::validate($schema, $normalized, 'settings'))->toBe([]);

    foreach (['lots', 1001, 0.125] as $score) {
        $errors = Schema::validate($schema, ['options' => [['label' => 'A', 'value' => 'a', 'selected' => false, 'score' => $score]]], 'settings');
        expect($errors['settings.options'] ?? null)->toBe('A choice’s score is a number from -1000 to 1000, with two decimals at most.', (string)$score);
    }
});

it('scores each submission on the server, and fills in the score placeholders', function() {
    $form = quizForm('quiz', ['successMessage' => 'You scored {submission.score} of {submission.maxScore}.']);

    // Paris 1, Rome 1 and Madrid -1: 1. The most is 1 for France and 2 for Italy.
    $result = quizSend($form, ['france' => 'paris', 'italy' => ['rome', 'madrid']]);
    expect($result->success)->toBeTrue()
        ->and($result->message)->toBe('You scored 1 of 3.')
        ->and($result->submission->getMeta())->toMatchArray(['score' => 1, 'maxScore' => 3]);

    // What the browser sends about scores counts for nothing: only the choices do.
    $result = quizSend($form, ['france' => 'paris', 'italy' => ['rome', 'milan'], 'score' => 99, 'qf' => Visitor::qf($form) + ['score' => 99]]);
    expect($result->message)->toBe('You scored 3 of 3.');

    // A form that doesn't score has neither.
    $plain = Forms::save('plainQuiz', ['settings' => ['successMessage' => 'Score: {submission.score}.']]);
    $sent = quizSend($plain, ['firstName' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hi', 'agree' => '1']);
    expect($sent->message)->toBe('Score: .')
        ->and($sent->submission->getMeta())->not->toHaveKey('score');
});

it('only counts the questions that showed towards the most possible score', function() {
    $form = quizForm();
    $results = Plugin::getInstance()->getResults();
    $uids = array_keys(Plugin::getInstance()->getDocuments()->fieldsOf($form->document));
    [$france] = $uids;

    expect($results->score($form->document, [$france => 'paris'], [$france]))->toBe(['score' => 1, 'maxScore' => 1])
        ->and($results->score($form->document, [$france => 'paris']))->toBe(['score' => 1, 'maxScore' => 3]);
});

it('counts each choice and rating across submissions, leaving out those in the trash', function() {
    $form = quizForm();
    foreach ([
        ['france' => 'paris', 'italy' => ['rome', 'milan'], 'enjoyed' => '5'],
        ['france' => 'paris', 'italy' => ['rome'], 'enjoyed' => '4'],
        ['france' => 'lyon', 'enjoyed' => '3'],
        ['france' => 'nice'],
    ] as $answers) {
        expect(quizSend($form, $answers)->success)->toBeTrue();
    }
    $trashed = quizSend($form, ['france' => 'lyon', 'enjoyed' => '1'])->submission;
    Craft::$app->getElements()->deleteElement($trashed);

    $results = Plugin::getInstance()->getResults()->of($form, null, false);
    $fields = resultFields($results);
    expect($results['total'])->toBe(4)
        ->and(array_column($fields['france']['rows'], 'count', 'value'))->toBe(['paris' => 2, 'lyon' => 1, 'nice' => 1])
        ->and(array_column($fields['france']['rows'], 'percent', 'value'))->toBe(['paris' => 50.0, 'lyon' => 25.0, 'nice' => 25.0])
        ->and($fields['italy']['answered'])->toBe(2)
        ->and($fields['italy']['many'])->toBeTrue()
        ->and(array_column($fields['italy']['rows'], 'percent', 'value'))->toBe(['rome' => 100.0, 'milan' => 50.0, 'madrid' => 0.0])
        ->and($fields['enjoyed']['answered'])->toBe(3)
        ->and($fields['enjoyed']['average'])->toBe(4.0)
        ->and($results['score']['count'])->toBe(4)
        ->and($results['score']['average'])->toEqual(1.25)
        ->and($results['score']['scores'])->toBe([['score' => '0', 'count' => 2], ['score' => '2', 'count' => 1], ['score' => '3', 'count' => 1]]);

    // A choice taken out of the form: its answers are counted together as "Other".
    $document = $form->document;
    array_pop($document['pages'][0]['rows'][0]['fields'][0]['settings']['options']);
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    $rows = resultFields(Plugin::getInstance()->getResults()->of($form, null, false))['france']['rows'];
    expect(end($rows))->toMatchArray(['value' => null, 'label' => 'Other (choices no longer in the form)', 'count' => 1]);
});

it('shows a poll’s results after a post once enough people have answered, with the post itself counted', function() {
    $form = quizForm('poll', ['scoring' => false, 'showResults' => true, 'resultsMinimum' => 2]);
    $first = quizSend($form, ['france' => 'paris']);
    expect($first->success)->toBeTrue()
        ->and($first->results)->toBeNull();

    // The counts are kept for a while: the second post is added to them, not lost.
    $second = quizSend($form, ['france' => 'lyon']);
    $france = resultFields($second->results)['france'];
    expect($second->results['total'])->toBe(2)
        ->and($second->results['score'])->toBeNull()
        ->and(array_column($france['rows'], 'count', 'value'))->toBe(['paris' => 1, 'lyon' => 1, 'nice' => 0]);

    $json = Plugin::getInstance()->getSubmit()->json($form, $second);
    expect($json['results']['title'])->toBe('Results so far, from 2 people')
        ->and($json['results']['fields'][0]['label'])->toBe('Capital of France')
        ->and($json['results']['fields'][0]['rows'][0])->toMatchArray(['label' => 'Paris', 'percent' => 50.0, 'share' => '50%']);

    // Without the script: the results under the message, as a table for each question.
    Plugin::getInstance()->getRenderer()->remember($form->uid, $second);
    $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render('poll', ['includeJs' => false, 'includeCss' => false]));
    expect(Dom::text($dom->one('//section[@data-qf-results]/h2')))->toBe('Results so far, from 2 people')
        ->and(Dom::text($dom->one('(//section[@data-qf-results]//caption)[1]')))->toBe('Capital of France (2 answers)')
        ->and(Dom::text($dom->one('(//section[@data-qf-results]//caption)[3]')))->toBe('How much did you enjoy it? (0 answers)')
        ->and(Dom::text($dom->one('(//section[@data-qf-results]//tbody)[3]/tr[1]/th')))->toBe('1 (Not at all)')
        ->and($dom->all('//section[@data-qf-results]//progress[@aria-hidden="true"]'))->toHaveCount(11);

    // Forms that keep no answers have no results to show.
    $document = $form->document;
    $document['settings']['storeData'] = false;
    $form = Plugin::getInstance()->getForms()->save($document, 'console');
    expect(quizSend($form, ['france' => 'paris'])->results)->toBeNull();
});

it('shows the results screen to people who may see submissions, and no one else', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = quizForm('resultsWeb');
    try {
        expect(quizSend($form, ['france' => 'paris', 'enjoyed' => '5'])->success)->toBeTrue();
        asUser([Permissions::VIEW_FORMS], function(string $name) use ($form) {
            expect(Web::cp($name, "quick-forms/forms/$form->id/results")->getStatusCode())->toBe(403);
        });
        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($form) {
            $screen = Web::cp($name, "quick-forms/forms/$form->id/results");
            $html = Inert::readable((string)$screen->getBody());
            expect($screen->getStatusCode())->toBe(200)
                ->and($html)->toContain('Results of “Capital quiz”')
                ->and($html)->toContain('From 1 submission')
                ->and($html)->toContain('Average score 1.00 of 3')
                ->and($html)->toContain('Capital of France')
                ->and($html)->toContain('How much did you enjoy it?');
        });
    } finally {
        foreach (Submission::find()->formId($form->id)->status(null)->trashed(null)->all() as $submission) {
            Craft::$app->getElements()->deleteElement($submission, true);
        }
        Forms::removeAll();
    }
});
