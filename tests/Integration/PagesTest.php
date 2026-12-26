<?php

use craft\db\Query;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Drafts;
use wedevstudios\quickforms\services\Renderer;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Visitor;

/**
 * A form of three pages: who you are, your order (with a calculation and a repeater), and a last page that shows
 * only for big orders. Business customers give a company name, which shows only for them.
 *
 * @param array<string, mixed> $settings
 * @param list<array<string, mixed>> $extraRules
 * @return array<string, mixed>
 */
function orderForm(array $settings = [], array $extraRules = []): array
{
    $type = Forms::field('radios', 'customer', 'Customer', ['options' => [
        ['label' => 'Person', 'value' => 'person'],
        ['label' => 'Business', 'value' => 'business'],
    ]], true);
    $company = Forms::field('text', 'company', 'Company', [], true);
    $email = Forms::field('email', 'email', 'Email', [], true);
    $quantity = Forms::field('number', 'quantity', 'Quantity', ['min' => 1, 'max' => 1000], true);
    $price = Forms::field('number', 'price', 'Price', ['min' => 0, 'step' => 0.01]);
    $total = Forms::field('calculation', 'total', 'Total', ['formula' => '{quantity} * {price}', 'format' => 'number', 'decimals' => 2]);
    $people = Forms::field('repeater', 'people', 'People', ['fields' => [
        Forms::field('text', 'name', 'Name', [], true),
        Forms::field('email', 'email', 'Email'),
    ], 'min' => 0, 'max' => 3, 'itemLabel' => 'Person']);
    $notes = Forms::field('textarea', 'delivery', 'Delivery notes', [], true);
    $pages = [
        ['uid' => StringHelper::UUID(), 'label' => 'You', 'rows' => [
            ['uid' => StringHelper::UUID(), 'fields' => [$type]],
            ['uid' => StringHelper::UUID(), 'fields' => [$company]],
            ['uid' => StringHelper::UUID(), 'fields' => [$email]],
        ]],
        ['uid' => StringHelper::UUID(), 'label' => 'Your order', 'rows' => [
            ['uid' => StringHelper::UUID(), 'fields' => [$quantity, $price]],
            ['uid' => StringHelper::UUID(), 'fields' => [$total]],
            ['uid' => StringHelper::UUID(), 'fields' => [$people]],
        ]],
        ['uid' => StringHelper::UUID(), 'label' => 'Delivery', 'rows' => [
            ['uid' => StringHelper::UUID(), 'fields' => [$notes]],
        ]],
    ];
    $rule = static fn(string $target, ?string $of, string $action, array $conditions, array $extra = []): array => [
        'uid' => StringHelper::UUID(),
        'target' => $target,
        'of' => $of,
        'action' => $action,
        'when' => ['match' => 'all', 'conditions' => $conditions],
        'url' => null,
        'status' => null,
        ...$extra,
    ];

    return [
        ...Forms::contact('order'),
        'name' => 'Order',
        'settings' => ['submitLabel' => 'Order', 'allowResume' => true, 'savePartials' => true, 'captureUtm' => true, 'captureParameters' => 'ref', ...$settings],
        'pages' => $pages,
        'rules' => [
            $rule('field', $company['uid'], 'show', [['field' => $type['uid'], 'operator' => 'is', 'value' => 'business']]),
            $rule('page', $pages[2]['uid'], 'show', [['field' => $total['uid'], 'operator' => 'gte', 'value' => 100]]),
            ...array_map(static fn(callable $make) => $make($rule, ['type' => $type, 'quantity' => $quantity, 'total' => $total]), $extraRules),
        ],
    ];
}

/**
 * @param array<string, mixed> $input
 */
function sendOrder(Form $form, array $input): SubmitResult
{
    return Plugin::getInstance()->getSubmit()->submit($form, $input + ['qf' => Visitor::qf($form)], Craft::$app->getSites()->getPrimarySite());
}

/**
 * @param array<string, mixed> $input
 * @return array{0: int, 1: array<string, mixed>}
 */
function act(Form $form, string $do, array $input = []): array
{
    $qf = ['form' => $form->uid, 'do' => $do, ...($input['qf'] ?? [])];
    $answer = Plugin::getInstance()->getSubmit()->act($form, $do, ['qf' => $qf] + $input, Craft::$app->getSites()->getPrimarySite());

    return [$answer[0], json_decode((string)json_encode($answer[1]), true)];
}

/**
 * @return array<string, string> Field UIDs by handle
 */
function uids(Form $form): array
{
    return array_column(Plugin::getInstance()->getDocuments()->fieldsOf($form->document), 'uid', 'handle');
}

beforeEach(function() {
    Plugin::getInstance()->set('renderer', Renderer::class);
});

it('accepts the order form, with its rules, calculation and repeater', function() {
    expect(Plugin::getInstance()->getDocuments()->check(orderForm()))->toBe([]);
});

it('ignores answers to fields a rule hides, and checks only what shows', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $result = sendOrder($form, ['customer' => 'person', 'company' => 'Ignored Ltd', 'email' => 'a@example.com', 'quantity' => '2', 'price' => '5']);

    expect($result->success)->toBeTrue();
    $answers = Submission::find()->id($result->submission->id)->one()->getAnswers();
    $uid = uids($form);
    expect($answers[$uid['company']] ?? null)->toBeNull()
        ->and($answers[$uid['delivery']] ?? null)->toBeNull()
        ->and($answers[$uid['total']])->toEqual(10.0);

    $business = sendOrder($form, ['customer' => 'business', 'email' => 'a@example.com', 'quantity' => '2', 'price' => '5']);
    expect($business->success)->toBeFalse()
        ->and(array_keys($business->errors))->toBe([$uid['company']]);
});

it('works calculations out again on the server, whatever the page sent', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $result = sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '30', 'price' => '4.5', 'total' => '1', 'delivery' => 'Back door']);

    expect($result->errors)->toBe([])
        ->and($result->success)->toBeTrue();
    $answers = Submission::find()->id($result->submission->id)->one()->getAnswers();
    expect($answers[uids($form)['total']])->toEqual(135.0)
        ->and($answers[uids($form)['delivery']])->toBe('Back door');

    // The last page shows for big orders, and its required field counts then.
    $missing = sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '30', 'price' => '4.5']);
    expect(array_keys($missing->errors))->toBe([uids($form)['delivery']]);
});

it('stores repeater items by their fields’ UIDs, and checks each item', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $people = Plugin::getInstance()->getDocuments()->fieldsOf($form->document)[uids($form)['people']];
    [$name, $email] = array_column($people['settings']['fields'], 'uid');
    $input = ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '1', 'price' => '1'];

    $bad = sendOrder($form, $input + ['people' => [['name' => '', 'email' => 'x@example.com'], ['name' => 'B', 'email' => 'not an email']]]);
    expect($bad->success)->toBeFalse()
        ->and($bad->errors[uids($form)['people']])->toHaveCount(2)
        ->and($bad->errors[uids($form)['people']][0])->toStartWith('Person 1: ');

    $good = sendOrder($form, $input + ['people' => [5 => ['name' => 'Ada', 'email' => 'ada@example.com'], 2 => ['name' => 'Bo']]]);
    expect($good->success)->toBeTrue();
    expect(Submission::find()->id($good->submission->id)->one()->getAnswers()[uids($form)['people']])->toEqual([
        [$name => 'Bo', $email => null],
        [$name => 'Ada', $email => 'ada@example.com'],
    ]);
});

it('refuses a post while a rule hides the submit button', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm([], [
        static fn(callable $rule, array $f) => $rule('submit', null, 'hide', [['field' => $f['quantity']['uid'], 'operator' => 'gt', 'value' => 500]]),
    ]), 'console');

    $result = sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '600', 'price' => '0']);
    expect($result->success)->toBeFalse()
        ->and($result->formError)->toBe('This form can’t be sent with these answers.')
        ->and(sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '6', 'price' => '0'])->success)->toBeTrue();
});

it('sends visitors where a redirect rule says and sets the status a status rule says', function() {
    $statuses = Plugin::getInstance()->getStatuses()->all();
    $last = end($statuses);
    expect(Plugin::getInstance()->getDocuments()->check(orderForm([], [
        static fn(callable $rule, array $f) => $rule('redirect', null, 'goTo', [['field' => $f['type']['uid'], 'operator' => 'is', 'value' => 'business']], ['url' => '/thanks/business?q={field:quantity}']),
        static fn(callable $rule, array $f) => $rule('status', null, 'set', [['field' => $f['total']['uid'], 'operator' => 'gte', 'value' => 50]], ['status' => $last['uid']]),
    ])))->toBe([]);
    $form = Plugin::getInstance()->getForms()->save(orderForm([], [
        static fn(callable $rule, array $f) => $rule('redirect', null, 'goTo', [['field' => $f['type']['uid'], 'operator' => 'is', 'value' => 'business']], ['url' => '/thanks/business?q={field:quantity}']),
        static fn(callable $rule, array $f) => $rule('status', null, 'set', [['field' => $f['total']['uid'], 'operator' => 'gte', 'value' => 50]], ['status' => $last['uid']]),
    ]), 'console');

    $business = sendOrder($form, ['customer' => 'business', 'company' => 'Acme', 'email' => 'a@example.com', 'quantity' => '7', 'price' => '1']);
    expect($business->success)->toBeTrue()
        ->and($business->redirect)->toEndWith('/thanks/business?q=7')
        ->and(Submission::find()->id($business->submission->id)->one()->statusUid)->not->toBe($last['uid']);

    $big = sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '50', 'price' => '1', 'delivery' => 'x']);
    expect($big->redirect)->toBeNull()
        ->and(Submission::find()->id($big->submission->id)->one()->statusUid)->toBe($last['uid']);
});

it('checks one page at a time for the Next button', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $pages = array_column($form->document['pages'], 'uid');

    [$status, $answer] = act($form, 'validate', ['qf' => ['page' => $pages[0]], 'customer' => 'business']);
    expect($status)->toBe(200)
        ->and($answer['success'])->toBeFalse()
        ->and(array_keys($answer['errors']))->toBe(['company', 'email']);

    [, $second] = act($form, 'validate', ['qf' => ['page' => $pages[1]], 'quantity' => '3']);
    expect($second)->toBe(['success' => true]);
});

it('keeps answers for a resume link, fills them in again, and forgets them once the form is sent', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $pages = array_column($form->document['pages'], 'uid');
    $answers = ['customer' => 'business', 'company' => 'Acme', 'email' => 'a@example.com', 'quantity' => '3', 'people' => [['name' => 'Ada']]];

    [$status, $saved] = act($form, 'save', ['qf' => ['page' => $pages[1]]] + $answers);
    expect($status)->toBe(200)
        ->and($saved['token'])->toMatch(Drafts::TOKEN_PATTERN)
        ->and($saved['expires'])->toBeString();

    $row = (new Query())->from(Table::DRAFTS)->where(['formId' => $form->id])->one();
    expect($row['kind'])->toBe('resume')
        ->and($row['tokenHash'])->not->toContain($saved['token'])
        ->and($row['answers'])->not->toContain('Acme')
        ->and($row['pageUid'])->toBe($pages[1]);

    [, $resumed] = act($form, 'resume', ['qf' => ['resume' => $saved['token']]]);
    expect($resumed['success'])->toBeTrue()
        ->and($resumed['page'])->toBe($pages[1])
        ->and($resumed['values'])->toMatchArray(['customer' => 'business', 'company' => 'Acme', 'quantity' => 3, 'people' => [['name' => 'Ada', 'email' => null]]])
        ->and($resumed['values'])->not->toHaveKey('total');

    // Saving again keeps the same link.
    [, $again] = act($form, 'save', ['qf' => ['resume' => $saved['token']]] + $answers);
    expect($again['token'])->toBe($saved['token'])
        ->and((int)(new Query())->from(Table::DRAFTS)->where(['formId' => $form->id])->count())->toBe(1);

    $result = sendOrder($form, $answers + ['price' => '1', 'qf' => [...Visitor::qf($form), 'resume' => $saved['token']]]);
    expect($result->success)->toBeTrue();
    [$gone, $answer] = act($form, 'resume', ['qf' => ['resume' => $saved['token']]]);
    expect($gone)->toBe(404)
        ->and($answer['message'])->toBe('This link to your saved answers has expired or was already used.');
});

it('refuses resume tokens that are wrong, expired or for another form', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $other = Plugin::getInstance()->getForms()->save([...orderForm(), 'handle' => 'other', 'uid' => StringHelper::UUID()], 'console');
    [, $saved] = act($form, 'save', ['email' => 'a@example.com']);

    expect(act($other, 'resume', ['qf' => ['resume' => $saved['token']]])[0])->toBe(404)
        ->and(act($form, 'resume', ['qf' => ['resume' => 'short']])[0])->toBe(404)
        ->and(act($form, 'resume', ['qf' => ['resume' => ['x']]])[0])->toBe(404);

    Craft::$app->getDb()->createCommand()->update(Table::DRAFTS, ['dateExpires' => '2000-01-01 00:00:00'])->execute();
    expect(act($form, 'resume', ['qf' => ['resume' => $saved['token']]])[0])->toBe(404)
        ->and(Plugin::getInstance()->getDrafts()->deleteExpired())->toBe(1);
});

it('keeps partial entries only for forms that ask for them, and removes them once sent', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $key = str_repeat('k', 32);

    expect(act($form, 'partial', ['qf' => ['partial' => $key], 'email' => 'a@example.com'])[0])->toBe(200)
        ->and(act($form, 'partial', ['qf' => ['partial' => $key], 'email' => 'b@example.com'])[0])->toBe(200)
        ->and(Plugin::getInstance()->getDrafts()->countPartials($form->id))->toBe(1)
        ->and(act($form, 'partial', ['qf' => ['partial' => 'bad key']])[0])->toBe(400);

    sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '1', 'price' => '1', 'qf' => [...Visitor::qf($form), 'partial' => $key]]);
    expect(Plugin::getInstance()->getDrafts()->countPartials($form->id))->toBe(0);

    $off = Plugin::getInstance()->getForms()->save([...orderForm(['savePartials' => false, 'allowResume' => false]), 'handle' => 'off', 'uid' => StringHelper::UUID()], 'console');
    expect(act($off, 'partial', ['qf' => ['partial' => $key]])[0])->toBe(400)
        ->and(act($off, 'save', [])[0])->toBe(400)
        ->and(act($off, 'nonsense')[0])->toBe(400);
});

it('counts the funnel per day without anything about the visitor', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $pages = array_column($form->document['pages'], 'uid');
    $funnel = Plugin::getInstance()->getFunnel();

    act($form, 'count', ['qf' => ['step' => 'view']]);
    act($form, 'count', ['qf' => ['step' => 'view']]);
    $funnel->count($form, 'start');
    act($form, 'count', ['qf' => ['step' => "page:$pages[1]"]]);
    expect(act($form, 'count', ['qf' => ['step' => 'submit']])[1])->toBe(['success' => false])
        ->and(act($form, 'count', ['qf' => ['step' => 'page:' . StringHelper::UUID()]])[1])->toBe(['success' => false]);
    sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '1', 'price' => '1']);

    expect(array_column($funnel->report($form), 'hits', 'step'))->toBe([
        'view' => 2,
        'start' => 1,
        "page:$pages[1]" => 1,
        "page:$pages[2]" => 0,
        'submit' => 1,
    ]);
    expect(array_keys((new Query())->from(Table::FUNNEL)->one()))->toBe(['id', 'formId', 'day', 'step', 'hits', 'dateCreated', 'dateUpdated', 'uid']);
});

it('keeps the URL parameters a form captures, and only those', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $result = sendOrder($form, ['customer' => 'person', 'email' => 'a@example.com', 'quantity' => '1', 'price' => '1', 'qf' => [...Visitor::qf($form), 'params' => [
        'utm_source' => 'newsletter',
        'utm_campaign' => "  spring\x01sale ",
        'ref' => str_repeat('r', 600),
        'gclid' => 'not kept',
        'utm_term' => ['not', 'text'],
    ]]]);

    expect(Submission::find()->id($result->submission->id)->one()->meta['parameters'] ?? null)->toBe([
        'ref' => str_repeat('r', 500),
        'utm_source' => 'newsletter',
        'utm_campaign' => 'spring sale',
    ]);
});

it('renders every page, with what the rules show at first, for the script to page through', function() {
    $form = Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render('order', ['includeJs' => false, 'includeCss' => false]));
    $pages = $dom->all('//*[@data-qf-page]');

    expect($pages)->toHaveCount(3)
        ->and($pages[0]->hasAttribute('hidden'))->toBeFalse()
        ->and($pages[2]->hasAttribute('hidden'))->toBeTrue()
        ->and($pages[2]->hasAttribute('data-qf-off'))->toBeTrue()
        ->and(Dom::text($dom->one('//*[@data-qf-page][1]//h2')))->toBe('You')
        ->and($pages[0]->getAttribute('aria-labelledby'))->toBe('qf-order-page-1')
        ->and($dom->one('//*[@data-qf-field="company"]')->hasAttribute('hidden'))->toBeTrue()
        ->and($dom->all('//*[@data-qf-next]'))->toHaveCount(1)
        ->and($dom->all('//*[@data-qf-save]'))->toHaveCount(1)
        ->and($dom->one('//output[@data-qf-calc="total"]')->getAttribute('id'))->toBe('qf-order-total')
        ->and($dom->all('//label[@for="qf-order-total"]'))->toHaveCount(1);

    $formElement = $dom->one('//form');
    $logic = json_decode($formElement->getAttribute('data-qf-logic'), true);
    expect(array_column($logic['fields'], 'handle'))->toContain('customer', 'total', 'people')
        ->and($logic['rules'])->toHaveCount(2)
        ->and(json_decode($formElement->getAttribute('data-qf-paged'), true))->toBe(['resume' => true, 'partials' => true])
        ->and(explode(',', $formElement->getAttribute('data-qf-capture')))->toBe(['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'ref']);
    // Nothing that differs per visitor, so the page can be cached.
    expect($dom->html)->not->toContain('qf-resume=');
});

it('renders a repeater’s items, and a template for the script to copy', function() {
    Plugin::getInstance()->getForms()->save(orderForm(), 'console');
    $dom = new Dom((string)Plugin::getInstance()->getRenderer()->render('order', ['includeJs' => false, 'includeCss' => false]));

    $field = $dom->one('//*[@data-qf-field="people"]');
    expect($dom->all('//*[@data-qf-field="people"]//fieldset[@data-qf-item][not(ancestor::template)]'))->toHaveCount(1)
        ->and($dom->id('qf-order-people-0-name')->getAttribute('name'))->toBe('people[0][name]')
        ->and($dom->all('//*[@data-qf-field="people"]//*[@data-qf-sub="name"][not(ancestor::template)]'))->toHaveCount(1)
        ->and($dom->all('//*[@data-qf-field="name"]'))->toHaveCount(0)
        ->and($field->getAttribute('data-qf-focus'))->toBe('qf-order-people-0-name');
    $template = $dom->one('//*[@data-qf-field="people"]//template');
    expect($template->ownerDocument->saveHTML($template))->toContain('name="people[__qfi__][name]"')
        ->and($template->ownerDocument->saveHTML($template))->toContain('Person __qfn__');
});
