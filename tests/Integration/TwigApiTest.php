<?php

use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * `craft.quickForms` and `quickForms()`, as a site's templates use them, on a page of the test site.
 */

beforeEach(function() {
    $this->withoutTransaction();
    Forms::removeAll();
});

afterEach(function() {
    Forms::removeAll();
});

it('gives templates the forms that are on, one by handle, and draws them', function() {
    Forms::save();
    $off = Forms::save('quote');
    Plugin::getInstance()->getForms()->setStatus($off, 'disabled');

    $response = Web::get('https://test.example.test/qf/twig-api?form=contact');
    $api = json_decode((string)$response->getBody(), true);
    expect($response->getStatusCode())->toBe(200)
        ->and($api)->toBe([
            'forms' => ['contact'],
            'form' => 'Contact us',
            'missing' => null,
            'rendered' => true,
            'function' => true,
            'public' => [],
            'publicCount' => 0,
        ]);

    // A form that's off draws nothing, and isn't given.
    $api = json_decode((string)Web::get('https://test.example.test/qf/twig-api?form=quote')->getBody(), true);
    expect($api['form'])->toBeNull()->and($api['rendered'])->toBeFalse();
});
