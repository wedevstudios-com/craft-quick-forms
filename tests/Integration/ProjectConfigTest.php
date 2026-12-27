<?php

use wedevstudios\quickforms\errors\InvalidFormException;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\EmailLayouts;
use wedevstudios\quickforms\services\Statuses;
use wedevstudios\quickforms\tests\Support\Web;

it('starts with three statuses, the first the default', function() {
    $statuses = Plugin::getInstance()->getStatuses();

    expect(array_column($statuses->all(), 'handle'))->toBe(['new', 'inProgress', 'done'])
        ->and($statuses->default()['handle'])->toBe('new');
});

it('keeps one default status', function() {
    $statuses = Plugin::getInstance()->getStatuses();
    $uid = $statuses->save(['name' => 'Waiting', 'handle' => 'waiting', 'color' => 'yellow', 'isDefault' => true]);

    expect($statuses->default()['uid'])->toBe($uid)
        ->and(array_filter(array_column($statuses->all(), 'isDefault')))->toHaveCount(1)
        ->and(fn() => $statuses->delete($uid))->toThrow(InvalidFormException::class)
        ->and(fn() => $statuses->save(['name' => 'Again', 'handle' => 'waiting']))->toThrow(InvalidFormException::class)
        ->and(fn() => $statuses->save(['name' => 'Odd', 'handle' => 'odd', 'color' => '#f00']))->toThrow(InvalidFormException::class);

    $statuses->delete($statuses->getByHandle('done')['uid']);
    expect($statuses->getByHandle('done'))->toBeNull();
});

it('picks up statuses and layouts that project config brings', function() {
    // As if `project-config/apply` brought them from another environment.
    $uid = 'a1b2c3d4-0000-4000-8000-000000000001';
    $statuses = Plugin::getInstance()->getStatuses();
    $layouts = Plugin::getInstance()->getEmailLayouts();
    $statuses->all();
    $layouts->all();
    Craft::$app->getProjectConfig()->set(Statuses::CONFIG_PATH . ".$uid", ['name' => 'Archived', 'handle' => 'archived', 'color' => 'grey', 'sortOrder' => 9, 'isDefault' => false]);
    Craft::$app->getProjectConfig()->set(EmailLayouts::CONFIG_PATH . ".$uid", ['name' => 'Brand', 'handle' => 'brand', 'template' => '_emails/brand.twig']);

    expect($statuses->getByHandle('archived')['uid'])->toBe($uid)
        ->and($layouts->getByHandle('brand')['template'])->toBe('_emails/brand.twig');
});

it('keeps what it has in project config when project config is rebuilt', function() {
    $layouts = Plugin::getInstance()->getEmailLayouts();
    $layouts->save(['name' => 'Brand', 'handle' => 'brand', 'template' => '_emails/brand']);
    // As in another request, which reads what this one saved.
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $before = Craft::$app->getProjectConfig()->get('quickForms');

    Craft::$app->getProjectConfig()->rebuild();

    expect(Craft::$app->getProjectConfig()->get('quickForms'))->toEqual($before);
});

it('only takes layout templates inside the templates folder', function(string $path, bool $ok) {
    expect(EmailLayouts::isTemplatePath($path))->toBe($ok);
})->with([
    ['_emails/form.twig', true],
    ['emails/form', true],
    ['form.html', true],
    ['../config/general.php', false],
    ['/etc/passwd', false],
    ['_emails/../../x', false],
    ['.env', false],
    ['_emails/.hidden', false],
    ['a b', false],
    ['', false],
]);

it('saves the settings, unless admin changes are off', function() {
    $this->withoutTransaction();
    asUser(['quick-forms:managesettings'], fn(string $name) => lettingTheServerSave(function() use ($name) {
        $save = static fn(array $settings, string $environment = 'production'): int => Web::cp($name, 'actions/quick-forms/settings/save', json: ['settings' => $settings], environment: $environment)->getStatusCode();
        $stored = static fn(): array => (array)(new craft\db\Query())->select(['value'])->from('{{%projectconfig}}')->where(['path' => array_map(static fn(string $name) => "plugins.quick-forms.settings.$name", ['defaultRetentionDays', 'storeIpAddresses', 'theme', 'includeCss'])])->column();
        $before = Plugin::getInstance()->getSettings()->getAttributes();
        try {
            expect($save(['defaultRetentionDays' => 90, 'storeIpAddresses' => true, 'theme' => 'bootstrap', 'includeCss' => false]))->toBe(200)
                ->and($stored())->toEqualCanonicalizing(['90', 'true', '"bootstrap"', 'false'])
                ->and($save(['defaultRetentionDays' => 0, 'theme' => 'plain']))->toBe(400)
                ->and($save(['defaultRetentionDays' => 90, 'theme' => '../evil']))->toBe(400)
                ->and($save(['defaultRetentionDays' => 30, 'theme' => 'plain'], 'locked'))->toBe(403)
                ->and($stored())->toEqualCanonicalizing(['90', 'true', '"bootstrap"', 'false']);

            // The spam settings. Keys, the virus scanner and the private-network switch aren't this user's to change.
            $spam = ['blockedWords' => "casino\ncheap pills", 'maxLinks' => 5, 'turnstileSiteKey' => '$CRAFT_SECURITY_KEY', 'virusScanner' => 'tcp://scanner.example.com:3310', 'allowPrivateWebhooks' => true];
            expect($save(['defaultRetentionDays' => 90, 'theme' => 'plain'] + $spam))->toBe(200)
                ->and($save(['defaultRetentionDays' => 90, 'theme' => 'plain', 'spamRetentionDays' => 0]))->toBe(400);
            $values = (new craft\db\Query())->select(['path', 'value'])->from('{{%projectconfig}}')->where(['like', 'path', 'plugins.quick-forms.settings.%', false])->pairs();
            expect(json_decode($values['plugins.quick-forms.settings.blockedWords']))->toBe("casino\ncheap pills")
                ->and(json_decode($values['plugins.quick-forms.settings.maxLinks']))->toBe(5)
                ->and(json_decode($values['plugins.quick-forms.settings.turnstileSiteKey']))->toBe($before['turnstileSiteKey'])
                ->and(json_decode($values['plugins.quick-forms.settings.virusScanner']))->toBe($before['virusScanner'])
                ->and(json_decode($values['plugins.quick-forms.settings.allowPrivateWebhooks']))->toBeFalse();
            // Nor are payment providers.
            expect(Web::cp($name, 'actions/quick-forms/settings/save-payments', json: ['gateways' => []])->getStatusCode())->toBe(403);
        } finally {
            expect($save($before))->toBe(200);
        }
    }));
});

it('lets admins set keys, as environment variables only, but never the private-network switch', function() {
    $this->withoutTransaction();
    asAdmin(fn(string $name) => lettingTheServerSave(function() use ($name) {
        $save = static fn(array $settings): int => Web::cp($name, 'actions/quick-forms/settings/save', json: ['settings' => $settings])->getStatusCode();
        $before = Plugin::getInstance()->getSettings()->getAttributes();
        try {
            expect($save(['turnstileSiteKey' => '0x4AAA', 'turnstileSecretKey' => '$TURNSTILE_SECRET', 'allowPrivateWebhooks' => true]))->toBe(200)
                ->and($save(['turnstileSecretKey' => 'written-out']))->toBe(400);
            // Without JavaScript, the screen comes back with what was typed and the reason it wasn't saved.
            $page = (string)Web::cp($name, 'quick-forms/settings', form: ['action' => 'quick-forms/settings/save', 'settings' => ['turnstileSecretKey' => 'written-out']])->getBody();
            expect($page)->toContain('such as $TURNSTILE_SECRET_KEY')
                ->and($page)->toContain('written-out');
            $values = (new craft\db\Query())->select(['path', 'value'])->from('{{%projectconfig}}')->where(['like', 'path', 'plugins.quick-forms.settings.%', false])->pairs();
            expect(json_decode($values['plugins.quick-forms.settings.turnstileSecretKey']))->toBe('$TURNSTILE_SECRET')
                ->and(json_decode($values['plugins.quick-forms.settings.turnstileSiteKey']))->toBe('0x4AAA')
                ->and(json_decode($values['plugins.quick-forms.settings.allowPrivateWebhooks']))->toBeFalse();
        } finally {
            expect($save($before))->toBe(200);
        }
    }));
});
