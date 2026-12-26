<?php

use wedevstudios\quickforms\web\Access;

it('reads in the control panel and changes only by POST there', function() {
    $view = Access::view('quick-forms:viewforms');
    $change = Access::change('quick-forms:viewforms', 'quick-forms:editforms');
    expect([$view->cp, $view->post, $view->visitors, $view->permissions])->toBe([true, false, false, ['quick-forms:viewforms']])
        ->and([$change->cp, $change->post, $change->visitors, $change->permissions])->toBe([true, true, false, ['quick-forms:viewforms', 'quick-forms:editforms']]);
});

it('opens actions to visitors only with a reason', function() {
    $visitors = Access::visitors('Submitting a form');
    expect([$visitors->visitors, $visitors->post, $visitors->cp, $visitors->permissions, $visitors->reason])->toBe([true, true, false, [], 'Submitting a form']);
    $signedIn = Access::signedIn('Their own file');
    expect([$signedIn->visitors, $signedIn->post, $signedIn->permissions])->toBe([false, false, []]);
});
