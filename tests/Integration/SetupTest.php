<?php

use wedevstudios\quickforms\controllers\SetupController;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\helpers\Permissions;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\tests\Support\Inert;
use wedevstudios\quickforms\tests\Support\Web;

/*
 * The setup: it opens once, from the section, for people who may change the settings; its steps; the volume chosen
 * in it; and its test email. These requests see only committed rows.
 */

const SETUP_MANAGER = [Permissions::VIEW_FORMS, Permissions::MANAGE_SETTINGS];

beforeEach(function() {
    $this->withoutTransaction();
    $this->seen = Plugin::getInstance()->getHealth()->state(SetupController::STATE_SEEN);
});

afterEach(function() {
    Plugin::getInstance()->getHealth()->setState(SetupController::STATE_SEEN, $this->seen);
});

it('opens the setup once, from the section, for someone who may change the settings', function() {
    Plugin::getInstance()->getHealth()->setState(SetupController::STATE_SEEN, null);

    asUser([Permissions::VIEW_FORMS], function(string $name) {
        $response = Web::cp($name, 'quick-forms');
        // Someone who may not change the settings never gets it, nor does it count as opened.
        expect($response->getStatusCode())->toBe(302)
            ->and($response->getHeaderLine('Location'))->not->toContain('quick-forms/setup');
    });
    asUser(SETUP_MANAGER, function(string $name) {
        $first = Web::cp($name, 'quick-forms');
        expect($first->getHeaderLine('Location'))->toEndWith('/quick-forms/setup');

        $overview = Inert::readable((string)Web::cp($name, 'quick-forms/overview')->getBody());
        expect($overview)->toContain('Set up Quick Forms');

        expect(Plugin::getInstance()->getHealth()->state(SetupController::STATE_SEEN))->toBeNull()
            ->and(Web::cp($name, 'quick-forms/setup')->getStatusCode())->toBe(200);
        expect(Web::cp($name, 'quick-forms')->getHeaderLine('Location'))->not->toContain('quick-forms/setup')
            ->and(Inert::readable((string)Web::cp($name, 'quick-forms/overview')->getBody()))->not->toContain('Five short steps');
    });
});

it('shows every step to people who may change the settings, and none to others', function() {
    asUser(SETUP_MANAGER, function(string $name) {
        foreach (array_keys(SetupController::steps()) as $number => $step) {
            $response = Web::cp($name, "quick-forms/setup/$step");
            $text = Inert::readable((string)$response->getBody());
            expect($response->getStatusCode())->toBe(200)
                ->and($text)->toContain('Step ' . ($number + 1) . ': ' . SetupController::steps()[$step]);
        }
        expect(Web::cp($name, 'quick-forms/setup/nowhere')->getStatusCode())->toBe(404);
    });
    asUser([Permissions::VIEW_FORMS, Permissions::EDIT_FORMS], function(string $name) {
        expect(Web::cp($name, 'quick-forms/setup/uploads')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-forms/setup/test-email', form: [], headers: ['Accept' => 'application/json'])->getStatusCode())->toBe(403);
    });
});

it('offers only volumes without public URLs for uploads, and saves the one chosen', function() {
    $private = (string)Craft::$app->getVolumes()->getVolumeByHandle('qfUploads')?->uid;
    $public = array_map(static fn($volume) => (string)$volume->uid, array_filter(Craft::$app->getVolumes()->getAllVolumes(), static fn($volume) => Compat::volumeHasUrls($volume)));

    asUser(SETUP_MANAGER, fn(string $name) => lettingTheServerSave(function() use ($name, $private, $public) {
        $save = static fn(string $volume): int => Web::cp($name, 'actions/quick-forms/settings/save', form: ['settings' => ['uploadVolume' => $volume]], headers: ['Accept' => 'application/json'])->getStatusCode();
        $before = (string)Plugin::getInstance()->getSettings()->uploadVolume;
        try {
            expect($save(''))->toBe(200);
            preg_match_all('/<option value="([^"]*)"/', Inert::readable((string)Web::cp($name, 'quick-forms/setup/uploads')->getBody()), $values);
            expect($values[1])->toContain($private)
                ->and(array_values(array_intersect($values[1], $public)))->toBe([]);

            expect($save($private))->toBe(200)
                ->and(Inert::readable((string)Web::cp($name, 'quick-forms/setup/uploads')->getBody()))->toMatch('/<option value="' . preg_quote($private, '/') . '" selected/');
        } finally {
            expect($save($before))->toBe(200);
        }
    }));
});

it('sends a test email to the person who asks, from the site’s sender', function() {
    asUser(SETUP_MANAGER, function(string $name) {
        $response = Web::cp($name, 'actions/quick-forms/setup/test-email', form: [], headers: ['Accept' => 'application/json']);
        $answer = json_decode((string)$response->getBody(), true);

        expect($response->getStatusCode())->toBe(200)
            ->and($answer['message'] ?? '')->toContain("$name@example.test");
    });
});
