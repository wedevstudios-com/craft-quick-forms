<?php

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Forms;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Visitor;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The privacy centre's screen and actions over HTTP, as people with and without the permission: the screen, a
 * search, the ZIP export and the erase with its typed confirmation.
 */

const PW_ADDRESS = 'lin@example.com';

/** @return array{int, array<string, mixed>} */
function privacyPost(string $username, string $action, array $data): array
{
    $response = Web::cp($username, "actions/quick-forms/privacy/$action", form: $data, headers: ['Accept' => 'application/json']);

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? []];
}

it('finds, exports and erases a person for people who may, and for no one else', function() {
    $this->withoutTransaction();
    Forms::removeAll();
    $form = Plugin::getInstance()->getForms()->save(Forms::contact('privacyWeb', ['name' => 'Privacy web form', 'settings' => ['submitLabel' => 'Send']]), 'console');
    try {
        $result = Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Lin', 'email' => PW_ADDRESS, 'message' => 'Hello.', 'agree' => '1', 'qf' => Visitor::qf($form),
        ], Craft::$app->getSites()->getPrimarySite());
        expect($result->success)->toBeTrue();

        asUser([Permissions::VIEW_FORMS], function(string $name) {
            expect(Web::cp($name, 'quick-forms/privacy')->getStatusCode())->toBe(403)
                ->and(privacyPost($name, 'find', ['email' => PW_ADDRESS])[0])->toBe(403)
                ->and(privacyPost($name, 'erase', ['email' => PW_ADDRESS, 'confirm' => PW_ADDRESS])[0])->toBe(403);
        });

        // Searching sits under managing the plugin's settings.
        asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
            expect(Web::cp($name, 'quick-forms/privacy')->getStatusCode())->toBe(403);
        });

        asUser([Permissions::MANAGE_SETTINGS, Permissions::MANAGE_PRIVACY], function(string $name) use ($result) {
            $screen = Web::cp($name, 'quick-forms/privacy');
            $html = Inert::readable((string)$screen->getBody());
            expect($screen->getStatusCode())->toBe(200)
                ->and($html)->toContain('Find a person’s data')
                ->and($html)->toContain('Privacy web form')
                ->and($html)->toContain('365 days');

            $found = Inert::readable((string)Web::cp($name, 'actions/quick-forms/privacy/find', form: ['email' => ' LIN@example.com '])->getBody());
            expect($found)->toContain('one submission in one form')
                ->and($found)->toContain('one consent record')
                ->and($found)->toContain('Export everything (ZIP)');

            $zip = Web::cp($name, 'actions/quick-forms/privacy/export', form: ['email' => PW_ADDRESS]);
            expect($zip->getStatusCode())->toBe(200)
                ->and($zip->getHeaderLine('Content-Type'))->toContain('application/zip')
                ->and(substr((string)$zip->getBody(), 0, 2))->toBe('PK');

            [$status, $data] = privacyPost($name, 'erase', ['email' => PW_ADDRESS, 'confirm' => 'someone@example.com']);
            expect($status)->toBe(400)
                ->and($data['message'] ?? '')->toBe('Type the address again to confirm the erase.')
                ->and(Submission::find()->id($result->submission->id)->status(null)->exists())->toBeTrue();

            [$status, $data] = privacyPost($name, 'erase', ['email' => PW_ADDRESS, 'confirm' => 'Lin@Example.com']);
            expect($status)->toBe(200)
                ->and($data['submissions'] ?? null)->toBe(1)
                ->and(Submission::find()->id($result->submission->id)->status(null)->trashed(null)->exists())->toBeFalse();
        });
    } finally {
        Forms::removeAll();
    }
});
