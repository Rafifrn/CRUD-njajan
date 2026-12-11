<?php

test('menu cards show a clamped description right under the product title', function () {
    $t = makeTenant();
    makeMakanan($t, ['name' => 'Nasi Goreng Kampung', 'description' => 'Nasi goreng dengan telur ceplok dan kerupuk renyah.']);

    $html = $this->actingAs(makeUser())->get('/order')->assertOk()->getContent();

    expect($html)->toContain('data-card-desc')
        ->and($html)->toMatch('/line-clamp-1[^"]*md:line-clamp-2/') // 1 line on the 2-column phone grid, 2 lines from md up
        ->and(strpos($html, 'Nasi goreng dengan telur ceplok dan kerupuk renyah.</p>'))->toBeGreaterThan(strpos($html, 'Nasi Goreng Kampung</button>'))
        ->and(strpos($html, 'Nasi goreng dengan telur ceplok dan kerupuk renyah.</p>'))->toBeLessThan(strpos($html, $t->name.'</p>')); // title, description, then the shop
});

test('a product without a description gets no empty line', function () {
    $t = makeTenant();
    makeMakanan($t, ['name' => 'Es Teh', 'description' => null]);
    makeMakanan($t, ['name' => 'Es Jeruk', 'description' => "  \n "]);

    $this->actingAs(makeUser())->get('/order')->assertOk()->assertDontSee('data-card-desc', false);
});

test('descriptions are escaped (a tenant cannot inject markup into the grid)', function () {
    $t = makeTenant();
    makeMakanan($t, ['name' => 'Bakso', 'description' => '<img src=x onerror=alert(1)>']);

    $this->actingAs(makeUser())->get('/order')->assertOk()->assertDontSee('<img src=x onerror', false)->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
});
