<?php

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Dom;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\SeedProject;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The add-to-cart field with Craft Commerce, on Craft 5 (Commerce 6 isn't out yet): the seed project's ticket
 * product has a standard and a concession variant.
 */

const SHOP_PAGE = 'https://test.example.test/qf/form?form=tickets';

/**
 * A ticket order form: a name, a ticket with how many, and a message.
 *
 * @param array<string, mixed> $product The product field's settings
 */
function ticketForm(array $product = []): Form
{
    $type = Commerce::getInstance()->getProductTypes()->getProductTypeByHandle('qfTickets');
    $document = Forms::contact('tickets', ['name' => 'Tickets', 'settings' => ['acceptWithoutScript' => true]]);
    $document['pages'][0]['rows'] = [
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('text', 'firstName', 'Your name', [], true)]],
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('product', 'ticket', 'Ticket', ['productType' => $type->uid, 'quantity' => true, 'maxQuantity' => 4, 'placeholder' => 'Choose a ticket', ...$product], true)]],
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('textarea', 'message', 'Message')]],
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('email', 'email', 'Email', ['encrypt' => false])]],
    ];

    return Plugin::getInstance()->getForms()->save($document, 'console');
}

/** A variant of the ticket, by its SKU. */
function ticketVariant(string $sku): int
{
    foreach (SeedProject::element('ticket')->getVariants()->all() as $variant) {
        if ($variant->sku === $sku) {
            return (int)$variant->id;
        }
    }
    throw new RuntimeException("No variant $sku.");
}

/**
 * Posts the ticket form as a browser without JavaScript.
 *
 * @param array<string, mixed> $answers
 */
function postTickets(Form $form, array $answers, string $cookie = ''): Psr\Http\Message\ResponseInterface
{
    return Web::get(SHOP_PAGE, array_filter([
        'Sec-Fetch-Site' => 'same-origin',
        'Origin' => 'https://test.example.test',
        'Cookie' => $cookie,
    ]), 'visitors', 'POST', ['form_params' => ['action' => 'quick-forms/submit', 'qf' => ['form' => $form->uid], ...$answers]]);
}

/** The cookies a response sets, as a browser sends them back. */
function cookiesOf(Psr\Http\Message\ResponseInterface $response): string
{
    return implode('; ', array_map(static fn(string $cookie): string => explode(';', $cookie)[0], $response->getHeader('Set-Cookie')));
}

beforeEach(function() {
    if (!SeedProject::hasCommerce()) {
        $this->markTestSkipped('Craft Commerce isn’t installed here.');
    }
});

it('offers the variants on sale, with their price, and checks the choice', function() {
    $form = ticketForm();
    $field = Plugin::getInstance()->getDocuments()->fieldByHandle($form->document, 'ticket');
    $type = Plugin::getInstance()->getFieldTypes()->of($field);
    $siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;

    $labels = array_column($type->variants($siteId), 'label');
    expect($labels)->toHaveCount(2)
        ->and($labels[0])->toStartWith('Workshop ticket – Standard, ')->toContain('25')
        ->and($labels[1])->toStartWith('Workshop ticket – Concession, ')->toContain('15');

    $value = $type->normalizeValue(['variant' => (string)ticketVariant('TICKET-CONCESSION'), 'qty' => '2']);
    expect($value)->toMatchArray(['variant' => ticketVariant('TICKET-CONCESSION'), 'qty' => 2, 'name' => 'Workshop ticket – Concession', 'sku' => 'TICKET-CONCESSION'])
        ->and($type->validateValue($value))->toBe([])
        ->and($type->valueAsText($value))->toBe('Workshop ticket – Concession × 2')
        ->and($type->validateValue($type->normalizeValue(['variant' => '999999', 'qty' => '1'])))->toBe(['Choose one of the products in “Ticket”.'])
        // A post that names a product of its own, with its own price, is refused all the same.
        ->and($type->validateValue($type->normalizeValue(['variant' => '999999', 'qty' => '1', 'name' => 'Gold package', 'price' => '$0.00'])))->toBe(['Choose one of the products in “Ticket”.'])
        ->and($type->validateValue($type->normalizeValue(['variant' => (string)ticketVariant('TICKET-STANDARD'), 'qty' => '5'])))->toBe(['Choose between 1 and 4 in “Ticket”.'])
        ->and($type->validateValue($type->normalizeValue(['variant' => '', 'qty' => '1'])))->toBe(['Enter an answer for “Ticket”.']);

    // Only the product type chosen: a variant of another type isn't offered.
    $none = Plugin::getInstance()->getCart()->variants(StringHelper::UUID(), $siteId);
    expect($none)->toBe([]);
});

it('checks the product type in the builder, and lists the types to choose from', function() {
    $errors = Plugin::getInstance()->getDocuments()->check(ticketFormDocument(['productType' => StringHelper::UUID()]));
    expect(implode(' ', $errors))->toContain('This product type is gone.');

    $types = Plugin::getInstance()->getBuilder()->types();
    expect($types['product']['offered'])->toBeTrue()
        ->and($types['product']['settings']['productType']['choices'])->toContain('Tickets');
});

it('puts the chosen ticket into the visitor’s cart, with the answers as options, and keeps the order number', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = ticketForm();
    try {
        // The page lists the variants, and asks how many.
        $page = new Dom((string)Web::get(SHOP_PAGE, [], 'visitors')->getBody());
        $options = array_map(static fn(DOMElement $option): string => Dom::text($option), $page->all('//select[@name="ticket[variant]"]/option'));
        expect($options[0])->toBe('Choose a ticket')
            ->and($options)->toHaveCount(3)
            ->and($page->one('//input[@name="ticket[qty]"]')->getAttribute('max'))->toBe('4')
            ->and(Dom::text($page->one('//label[@for="' . $page->one('//input[@name="ticket[qty]"]')->getAttribute('id') . '"]')))->toBe('How many');

        $concession = ticketVariant('TICKET-CONCESSION');
        $response = postTickets($form, ['firstName' => 'Ada', 'ticket' => ['variant' => (string)$concession, 'qty' => '2'], 'message' => 'Front row, please.', 'email' => 'ada@example.com']);
        expect($response->getStatusCode())->toBe(200);
        $submission = Submission::find()->formId($form->id)->one();
        $meta = $submission->getMeta();
        expect($meta['cart']['number'] ?? null)->toBeString();

        $order = Order::find()->number($meta['cart']['number'])->isCompleted(false)->one();
        $lineItems = $order->getLineItems();
        expect($lineItems)->toHaveCount(1)
            ->and((int)$lineItems[0]->purchasableId)->toBe($concession)
            ->and((int)$lineItems[0]->qty)->toBe(2)
            ->and($lineItems[0]->getOptions())->toBe(['Your name' => 'Ada', 'Message' => 'Front row, please.', 'Email' => 'ada@example.com'])
            ->and($lineItems[0]->note)->toBe('Tickets')
            ->and($submission->title)->not->toBe('');

        // The same visitor again: the same cart, with another line for other answers.
        $again = postTickets($form, ['firstName' => 'Grace', 'ticket' => ['variant' => (string)ticketVariant('TICKET-STANDARD'), 'qty' => '1']], cookiesOf($response));
        expect($again->getStatusCode())->toBe(200);
        $second = Submission::find()->formId($form->id)->orderBy(['elements.id' => SORT_DESC])->one();
        expect($second->getMeta()['cart']['number'])->toBe($meta['cart']['number'])
            ->and(Order::find()->number($meta['cart']['number'])->isCompleted(false)->one()->getLineItems())->toHaveCount(2);

        // The submission's page shows the order.
        asUser([Permissions::VIEW_FORMS, Permissions::VIEW_SUBMISSIONS], function(string $name) use ($submission, $meta): void {
            $html = (string)Web::cp($name, "quick-forms/submissions/{$submission->id}")->getBody();
            expect($html)->toContain('Commerce cart')->toContain('Order ' . substr($meta['cart']['number'], 0, 7));
        });
    } finally {
        Db::delete(CraftTable::ELEMENTS, ['type' => [Submission::class, Order::class]]);
        Forms::removeAll();
    }
});

it('refuses a variant that isn’t one of the field’s, and puts nothing in a cart', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = ticketForm();
    try {
        $orders = Order::find()->isCompleted(null)->count();
        $response = postTickets($form, ['firstName' => 'Ada', 'ticket' => ['variant' => '999999', 'qty' => '1']]);
        $dom = new Dom((string)$response->getBody());
        expect(Dom::text($dom->one('//*[@id="' . $dom->one('//select[@name="ticket[variant]"]')->getAttribute('id') . '-error"]')))->toContain('Choose one of the products in “Ticket”.')
            ->and(Submission::find()->formId($form->id)->count())->toEqual(0)
            ->and(Order::find()->isCompleted(null)->count())->toBe($orders);
    } finally {
        Db::delete(CraftTable::ELEMENTS, ['type' => [Submission::class, Order::class]]);
        Forms::removeAll();
    }
});

/**
 * The ticket form's document, unsaved.
 *
 * @param array<string, mixed> $product
 * @return array<string, mixed>
 */
function ticketFormDocument(array $product = []): array
{
    $document = Forms::contact('tickets', ['name' => 'Tickets']);
    $document['pages'][0]['rows'] = [
        ['uid' => StringHelper::UUID(), 'fields' => [Forms::field('product', 'ticket', 'Ticket', $product)]],
    ];

    return $document;
}
