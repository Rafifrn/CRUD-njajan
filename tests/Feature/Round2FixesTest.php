<?php

// Regression tests for the round-2 gate fixes: order total cap, lazy /order options, builder limits, malformed input.

use App\Livewire\TenantKasir;
use App\Livewire\TenantProducts;
use App\Models\Order;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function r2Group($product, string $type, string $name, int $options, int $delta = 0, string $selection = 'multiple'): ProductOptionGroup
{
    $g = ProductOptionGroup::create(['product_type' => $type, 'product_id' => $product->id, 'name' => $name, 'selection' => $selection, 'is_required' => false, 'sort' => 0]);
    $rows = [];
    for ($i = 0; $i < $options; $i++) {
        $rows[] = ['group_id' => $g->id, 'name' => "Opsi $i", 'price_delta' => $delta, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()];
    }
    DB::table('product_options')->insert($rows);

    return $g->load('options');
}

function r2Checkout(array $items)
{
    return test()->actingAs(makeUser())->postJson('/checkout', ['items' => $items]);
}

// ---------------------------------------------------------------- M1: order total cap

test('cap: constant default is Rp99.999.999', function () {
    expect(config('njajan.max_order_total'))->toBe(99_999_999);
});

test('cap checkout: base price x qty above the cap is 422 with the shop name, nothing written', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['price' => 10_000_000, 'calories' => 1]);

    $res = r2Checkout([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 99]]); // 990M

    $res->assertStatus(422)->assertJson(['success' => false, 'message' => "Total pesanan untuk {$t->name} melebihi batas Rp99.999.999."]);
    expect(Order::count())->toBe(0);
});

test('cap checkout: option deltas push the total over the cap', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['price' => 5_000_000, 'calories' => 1]);
    $ids = r2Group($p, 'minuman', 'Topping', 20, ProductOption::MAX_DELTA)->options->pluck('id')->all(); // +20M per unit

    // 5M + 20M = 25M x 3 = 75M fits, x 4 = 100M does not
    r2Checkout([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 3, 'options' => $ids]])->assertOk();
    expect((int) Order::first()->total)->toBe(75_000_000);

    r2Checkout([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 4, 'options' => $ids]])
        ->assertStatus(422)->assertJsonPath('message', "Total pesanan untuk {$t->name} melebihi batas Rp99.999.999.");
    expect(Order::count())->toBe(1);
});

test('cap checkout: exactly the cap passes; the cap is per tenant order, not per cart', function () {
    $a = makeTenant();
    $b = makeTenant();
    $pa = makeMinuman($a, ['price' => 99_999_999, 'calories' => 1]); // price set directly, above the builder's max
    $pb = makeMinuman($b, ['price' => 60_000_000, 'calories' => 1]);
    $pb2 = makeMinuman($b, ['price' => 60_000_000, 'calories' => 1]);

    // two lines of one tenant that together exceed the cap, though each line alone fits
    r2Checkout([['product_type' => 'minuman', 'id' => $pb->id, 'qty' => 1], ['product_type' => 'minuman', 'id' => $pb2->id, 'qty' => 1]])
        ->assertStatus(422)->assertJsonPath('message', "Total pesanan untuk {$b->name} melebihi batas Rp99.999.999.");

    r2Checkout([['product_type' => 'minuman', 'id' => $pa->id, 'qty' => 1], ['product_type' => 'minuman', 'id' => $pb->id, 'qty' => 1]])->assertOk();
    expect(Order::count())->toBe(2)->and((int) Order::where('tenant_id', $a->id)->value('total'))->toBe(99_999_999);
});

test('cap kasir: base price and option deltas over the cap give a cart error, no order', function () {
    $t = makeTenant();
    $big = makeMinuman($t, ['price' => 10_000_000, 'calories' => 1]);
    $tea = makeMinuman($t, ['price' => 5_000_000, 'calories' => 1]);
    $ids = r2Group($tea, 'minuman', 'Topping', 20, ProductOption::MAX_DELTA)->options->pluck('id')->all();
    $page = Livewire::actingAs(makeKasir($t))->test(TenantKasir::class)->set('method', 'cash')->set('cashReceived', 100_000_000);

    $page->set('cart', [['type' => 'minuman', 'id' => $big->id, 'qty' => 99]])->call('pay')->assertHasErrors('cart');
    expect($page->errors()->first('cart'))->toContain('melebihi batas Rp99.999.999');

    $page->set('cart', [['type' => 'minuman', 'id' => $tea->id, 'qty' => 4, 'options' => $ids]])->call('pay')->assertHasErrors('cart');
    expect(Order::count())->toBe(0);

    $page->set('cart', [['type' => 'minuman', 'id' => $tea->id, 'qty' => 3, 'options' => $ids]])->call('pay')->assertHasNoErrors();
    expect((int) Order::first()->total)->toBe(75_000_000);
});

// ---------------------------------------------------------------- M2: lazy options endpoint

test('options endpoint: shape, only groups with options, ordered', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['calories' => 1]);
    $g = r2Group($p, 'minuman', 'Ukuran', 2, 3000, 'single');
    ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $p->id, 'name' => 'Kosong', 'selection' => 'single', 'is_required' => false, 'sort' => 1]);

    $this->actingAs(makeUser())->getJson("/item/minuman/{$p->id}/options")->assertOk()->assertExactJson(['groups' => [[
        'id' => $g->id, 'name' => 'Ukuran', 'selection' => 'single', 'required' => false,
        'options' => [
            ['id' => $g->options[0]->id, 'name' => 'Opsi 0', 'delta' => 3000],
            ['id' => $g->options[1]->id, 'name' => 'Opsi 1', 'delta' => 3000],
        ],
    ]]]);
});

test('options endpoint: requires login', function () {
    $p = makeMinuman(makeTenant(), ['calories' => 1]);
    $this->getJson("/item/minuman/{$p->id}/options")->assertUnauthorized();
});

test('options endpoint: 404 for deleted, sold-out, inactive tenant, wrong category, unknown and non-numeric ids', function () {
    $t = makeTenant();
    $deleted = makeMinuman($t, ['calories' => 1]);
    $soldOut = makeMinuman($t, ['calories' => 1, 'is_available' => false]);
    $inactive = makeMinuman(makeTenant(false), ['calories' => 1]);
    $food = makeMakanan($t, ['calories' => 1]);
    foreach ([$deleted, $soldOut, $inactive] as $p) {
        r2Group($p, 'minuman', 'Ukuran', 1);
    }
    r2Group($food, 'makanan', 'Level', 1);
    $deleted->delete();
    $u = makeUser();

    foreach ([$deleted, $soldOut, $inactive] as $p) {
        $this->actingAs($u)->getJson("/item/minuman/{$p->id}/options")->assertNotFound();
    }
    $this->actingAs($u)->getJson("/item/minuman/{$food->id}/options")->assertNotFound(); // a makanan id under the minuman category
    $this->actingAs($u)->getJson("/item/makanan/{$food->id}/options")->assertOk();
    $this->actingAs($u)->getJson('/item/minuman/999999/options')->assertNotFound();
    $this->actingAs($u)->getJson('/item/minuman/abc/options')->assertNotFound();
    $this->actingAs($u)->getJson("/item/dessert/{$food->id}/options")->assertNotFound();
});

test('/order does not embed options: html size is independent of option count, groups only load via the endpoint', function () {
    $t = makeTenant();
    $plain = makeMinuman($t, ['name' => 'Polos', 'calories' => 1]);
    $rich = makeMinuman($t, ['name' => 'Kaya', 'calories' => 1]);
    $u = makeUser();

    $before = $this->actingAs($u)->get('/order')->getContent();

    for ($g = 0; $g < 10; $g++) {
        r2Group($rich, 'minuman', "Grup unik $g", 20, 1000);
    }
    $res = $this->actingAs($u)->get('/order');
    $after = $res->getContent();

    $res->assertOk()->assertDontSee('Grup unik')->assertDontSee('Opsi 19');
    expect(substr_count($after, 'data-options="1"'))->toBe(1)                // only the flag
        ->and(abs(strlen($after) - strlen($before)))->toBeLessThan(500);   // 200 options added, page grew by the flag text only
});

// ---------------------------------------------------------------- L1: builder limits / I1: malformed shape

function r2Builder(string $name = 'Tea')
{
    $t = makeTenant();
    $p = makeMinuman($t, ['name' => $name, 'price' => 10000, 'calories' => 1]);

    return [Livewire::actingAs(makeKasir($t))->test(TenantProducts::class)->call('edit', 'minuman', $p->id), $p];
}

test('builder: 3000 options in one group are rejected fast, nothing saved', function () {
    [$c, $p] = r2Builder();
    $opts = array_map(fn ($i) => ['id' => null, 'k' => "o$i", 'name' => "Opsi $i", 'delta' => '0'], range(1, 3000));

    $t0 = microtime(true);
    $c->set('groups', [['id' => null, 'k' => 'g', 'name' => 'G', 'selection' => 'single', 'required' => false, 'options' => $opts]]);
    $c->call('save')->assertHasErrors('groups');
    $dt = microtime(true) - $t0;

    expect($dt)->toBeLessThan(1.0)
        ->and(ProductOptionGroup::count())->toBe(0)
        ->and(count($c->get('groups')[0]['options']))->toBe(ProductOptionGroup::MAX_OPTIONS); // state was bounded, not processed
});

test('builder: 500 groups are rejected and bounded to the limit', function () {
    [$c] = r2Builder();
    $groups = array_map(fn ($i) => ['id' => null, 'k' => "g$i", 'name' => "G$i", 'selection' => 'single', 'required' => false, 'options' => [['id' => null, 'k' => "o$i", 'name' => 'A', 'delta' => '0']]], range(1, 500));

    $c->set('groups', $groups)->call('save')->assertHasErrors('groups');

    expect(count($c->get('groups')))->toBe(ProductOptionGroup::MAX_GROUPS)->and(ProductOptionGroup::count())->toBe(0);
});

test('builder: a valid tree after an oversized one saves normally again', function () {
    [$c, $p] = r2Builder();
    $opts = array_map(fn ($i) => ['id' => null, 'k' => "o$i", 'name' => "Opsi $i", 'delta' => '0'], range(1, 100));
    $c->set('groups', [['id' => null, 'k' => 'g', 'name' => 'G', 'selection' => 'single', 'required' => false, 'options' => $opts]]);

    $c->set('groups', [['id' => null, 'k' => 'g', 'name' => 'Ukuran', 'selection' => 'single', 'required' => false, 'options' => [['id' => null, 'k' => 'o', 'name' => 'Kecil', 'delta' => '0']]]])
        ->call('save')->assertHasNoErrors();

    expect(ProductOptionGroup::where('product_id', $p->id)->pluck('name')->all())->toBe(['Ukuran']);
});

test('builder: duplicate names are still caught (hash-set check) and a very long name is rejected, not processed whole', function () {
    [$c] = r2Builder();
    $g = fn (array $options, string $name = 'G') => [['id' => null, 'k' => 'g', 'name' => $name, 'selection' => 'single', 'required' => false, 'options' => $options]];
    $o = fn (string $n) => ['id' => null, 'k' => $n.rand(), 'name' => $n, 'delta' => '0'];

    $c->set('groups', $g([$o('Besar'), $o('Kecil'), $o('BESAR')]))->call('save')->assertHasErrors(['groups.0.options.2.name']);
    $c->set('groups', array_merge($g([$o('A')], 'Ukuran'), $g([$o('A')], 'ukuran')))->call('save')->assertHasErrors(['groups.1.name']);
    $c->set('groups', $g([$o(str_repeat('x', 5_000_000))]))->call('save')->assertHasErrors(['groups.0.options.0.name']);
});

test('builder: malformed groups shape never 500s (junk entries, wrong types, scalars)', function (array $junk) {
    [$c] = r2Builder();

    $c->set('groups', $junk)->assertOk();          // re-render survives
    $c->call('save');                              // may be a validation error, never an exception
    expect(ProductOptionGroup::count())->toBe(0);
})->with([
    'scalars' => [['junk', 5, null, true]],
    'nested scalars' => [[['options' => 'x', 'name' => 7], ['options' => [1, 'a', null], 'name' => ['a']]]],
    'array name' => [[['id' => 'x', 'k' => [], 'name' => ['a' => 1], 'selection' => [], 'required' => 'yes', 'options' => [['name' => ['z'], 'delta' => [1], 'k' => null]]]]],
    'empty' => [[]],
]);

test('builder: setting a nested key to junk does not 500', function () {
    [$c] = r2Builder();
    $c->call('addGroup', 'Ukuran')->set('groups.0.options', 'junk')->assertOk()->set('groups.0', 'junk')->assertOk();
    $c->call('save');
    expect(ProductOptionGroup::count())->toBe(0);
});

// ---------------------------------------------------------------- Low fixes: money format, badge contrast, kasir sheet

test('admin order detail uses Indonesian thousands separators', function () {
    $p = makeMinuman(makeTenant(), ['price' => 22_500, 'calories' => 1]);
    r2Checkout([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 2]])->assertOk();

    $this->actingAs(makeUser('admin'))->get(route('admin.orders.show', Order::first()))
        ->assertSee('2 x Rp22.500 = Rp45.000', false)->assertSee('Rp45.000')->assertDontSee('Rp22,500')->assertDontSee('Rp45,000');
});

test('/order closed card: the badge is not inside a dimmed (opacity) container', function () {
    $t = makeTenant();
    $t->update(['is_temporarily_closed' => true]);
    makeMinuman($t, ['name' => 'Es Tutup', 'calories' => 1, 'image' => 'https://example.test/a.jpg']);

    $html = $this->actingAs(makeUser())->get('/order')->assertOk()->assertSee('Tutup sementara')->getContent();

    preg_match('/<article[^>]*>/', $html, $article);
    expect($article[0])->not->toContain('opacity-')                       // the card itself is not dimmed
        ->and($html)->toMatch('/badge bg-red-100 text-red-800[^>]*>Tutup sementara/')
        ->and($html)->toContain('object-cover opacity-60');                // only the photo is
});

test('kasir options sheet button never evaluates opt.qty while no product is open', function () {
    $t = makeTenant();
    $html = Livewire::actingAs(makeKasir($t))->test(TenantKasir::class)->html();

    expect($html)->toContain('x-text="!opt ? ')->not->toContain("x-text=\"optMissing ? 'Pilih '");
});
