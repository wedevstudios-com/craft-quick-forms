<?php

use craft\elements\User;
use wedevstudios\quickforms\tests\Support\SeedProject;

it('seeds three sites in two languages', function() {
    $sites = Craft::$app->getSites()->getAllSites();
    $languages = array_unique(array_map(static fn($site) => substr($site->language, 0, 2), $sites));
    sort($languages);
    expect($sites)->toHaveCount(3)->and($languages)->toBe(['de', 'en']);
});

it('seeds pages, events, users in groups and a private upload volume', function() {
    expect(SeedProject::element('contact')->title)->toBe('Contact us')
        ->and(SeedProject::element('contact', SeedProject::SITE_DE)->title)->toBe('Kontakt')
        ->and(SeedProject::element('springWorkshop')->title)->toBe('Spring workshop')
        ->and(SeedProject::element('image')->alt)->toContain('front desk');
    $alice = SeedProject::element('alice');
    expect($alice)->toBeInstanceOf(User::class)
        ->and(array_map(static fn($group) => $group->handle, $alice->getGroups()))->toBe(['qfEditors']);
    $uploads = Craft::$app->getVolumes()->getVolumeByHandle('qfUploads');
    expect($uploads)->not->toBeNull()
        ->and($uploads->getFs()->hasUrls && $uploads->getRootUrl() !== null)->toBeFalse();
});

it('seeds a ticket product with two variants where Commerce is installed', function() {
    if (!SeedProject::hasCommerce()) {
        expect(Craft::$app->getPlugins()->isPluginInstalled('commerce'))->toBeFalse();

        return;
    }
    $ticket = SeedProject::element('ticket');
    expect($ticket->title)->toBe('Workshop ticket')
        ->and(array_map(static fn($variant) => $variant->sku, $ticket->getVariants()->all()))->toBe(['TICKET-STANDARD', 'TICKET-CONCESSION']);
});
