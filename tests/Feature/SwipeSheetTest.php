<?php

// The gestures themselves are verified in a real touch-emulated browser (round6/PR-NOTES.md); this pins the markup contract
// resources/js/sheet.js relies on, and that dragging stays an extra (WCAG 2.2 · 2.5.7 needs a single-pointer alternative).

test('both phone sheets are .sheet dialogs the gesture script can find, with a close button and a header/body/foot layout', function () {
    $t = makeTenant();
    makeMakanan($t);

    $html = $this->actingAs(makeUser())->get('/order')->assertOk()->getContent();

    foreach (['cart-sheet' => 'cs-close', 'opt-sheet' => 'os-close'] as $dialog => $close) {
        expect($html)->toMatch('/<dialog id="'.$dialog.'" class="sheet"/')
            ->and($html)->toContain('id="'.$close.'"') // "x" stays: not everyone can or wants to drag
            ->and($html)->toContain('aria-label=');
    }
    expect(substr_count($html, 'sheet__grip'))->toBe(2)->and($html)->toContain('sheet__body')->and($html)->toContain('sheet__foot');
});

test('the sticky cart bar still opens the cart by tap and names the sheet it opens by swipe-up', function () {
    $t = makeTenant();
    makeMakanan($t);

    $html = $this->actingAs(makeUser())->get('/order')->assertOk()->getContent();

    expect($html)->toContain('id="cart-open"')->and($html)->toMatch('/id="cart-bar" data-swipe-opens="cart-sheet"/')
        ->and($html)->toContain('id="cart-sheet"');
});

test('the gesture script is a Vite entry and only the menu page asks for it', function () {
    // Vite is faked in tests, so check the wiring itself: a missing entry would only show up in a production build
    expect(file_get_contents(base_path('vite.config.js')))->toContain("'resources/js/sheet.js'")
        ->and(file_get_contents(resource_path('views/user/order.blade.php')))->toContain("@vite('resources/js/sheet.js')")
        ->and(file_get_contents(resource_path('views/layouts/user.blade.php')))->not->toContain('sheet.js');
});
