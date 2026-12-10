<?php

/*
 * Regression tests for the QA / Security gate findings (BUG-1..4, GAP-1, INFO-1).
 */

use App\Livewire\AdminOrders;
use App\Livewire\TenantProducts;
use App\Models\Order;
use App\Services\RevenueReport;
use App\Services\WalkInOrderService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-11-01']);
});

function gfWalkIn($kasir, $product, ?string $name = null, string $method = 'cash', ?int $cash = 20000)
{
    return app(WalkInOrderService::class)->create(
        $kasir, [['type' => 'makanan', 'id' => $product->id, 'qty' => 1]], $name, null, $method, $method === 'cash' ? $cash : null, (string) str()->uuid());
}

// --- BUG-1: sold-out switch state follows the server after toggle + undo ----------------------

test('BUG-1: sold-out switch is a role=switch button whose aria-checked follows the DB after undo', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $switch = fn (bool $on) => 'role="switch" aria-checked="'.($on ? 'true' : 'false').'"';

    $c = Livewire::actingAs($kasir)->test(TenantProducts::class)->assertSeeHtml($switch(true));

    $c->call('toggleAvailable', 'makanan', $nasi->id)->assertSeeHtml($switch(false))->assertDontSeeHtml($switch(true));
    expect($nasi->fresh()->is_available)->toBeFalse();

    // "Urungkan" calls the same action
    $c->call('toggleAvailable', 'makanan', $nasi->id)->assertSeeHtml($switch(true))->assertDontSeeHtml($switch(false));
    expect($nasi->fresh()->is_available)->toBeTrue();
});

// --- BUG-3: validation attribute names ------------------------------------------------------

test('BUG-3: checkout validation errors use Indonesian attribute names, not raw keys', function () {
    $tenant = makeTenant();
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $user = makeUser();

    $res = $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 100]]]);
    $res->assertStatus(422);
    expect($res->json('errors')['items.0.qty'][0])->toBe('Jumlah maksimal 99.');

    $res = $this->actingAs($user)->postJson('/checkout', ['items' => []]);
    expect($res->json('errors')['items'][0])->toBe('Pesanan wajib diisi.');
});

test('BUG-3: kasir / menu generic errors read "jumlah" / "harga" / "nama menu"', function () {
    $errors = validator(
        ['cart' => [['qty' => 0]], 'qaName' => '', 'qaPrice' => 'abc', 'items' => [['product_type' => 'x']]],
        ['cart.*.qty' => 'integer|min:1', 'qaName' => 'required', 'qaPrice' => 'integer', 'items.*.product_type' => 'in:makanan'],
    )->errors();

    expect($errors->first('cart.0.qty'))->toBe('Jumlah minimal 1.')
        ->and($errors->first('qaName'))->toBe('Nama menu wajib diisi.')
        ->and($errors->first('qaPrice'))->toStartWith('Harga ')
        ->and($errors->first('items.0.product_type'))->toStartWith('Jenis menu ');
});

// --- BUG-4: Walk-in #N counts only anonymous walk-ins ----------------------------------------

test('BUG-4: named walk-in orders do not consume Walk-in numbers', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);

    $a = gfWalkIn($kasir, $nasi);
    gfWalkIn($kasir, $nasi, 'Bu Ani');
    gfWalkIn($kasir, $nasi, 'Pak Budi');
    $b = gfWalkIn($kasir, $nasi);

    // another tenant's anonymous orders don't count either
    $other = makeTenant();
    $kasir2 = makeKasir($other);
    $mie = makeMakanan($other, ['name' => 'Mie', 'price' => 10000]);
    $c = gfWalkIn($kasir2, $mie);

    expect($a->customer_name)->toBe('Walk-in #1')
        ->and($b->customer_name)->toBe('Walk-in #2')
        ->and($c->customer_name)->toBe('Walk-in #1');
});

// --- GAP-1: admin sees order detail + audit trail; receipt localised -------------------------

test('GAP-1: admin order detail shows source, cashier, cash/change and the cancel log with reason and actor', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $kasir->update(['name' => 'Kasir Rina']);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $admin = makeUser('admin', ['name' => 'Admin Dewi']);
    $order = gfWalkIn($kasir, $nasi, null, 'cash', 20000);

    Livewire::actingAs($admin)->test(AdminOrders::class)
        ->call('cancel', $order->id, 'salah input menu oleh kasir')
        ->call('showDetail', $order->id)
        ->assertSet('detailId', $order->id)
        ->assertSee('Walk-in (kasir)')
        ->assertSee('Walk-in #1')
        ->assertSee('Kasir Rina')
        ->assertSee('Tunai')
        ->assertSee('Rp20.000')   // uang diterima
        ->assertSee('Rp5.000')    // kembalian
        ->assertSee('salah input menu oleh kasir')
        ->assertSee('Admin Dewi')
        ->assertSee('Dibatalkan')
        ->call('closeDetail')
        ->assertSet('detailId', null);
});

test('GAP-1: online order detail shows Online source and the account name', function () {
    $tenant = makeTenant();
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $user = makeUser('user', ['name' => 'Budi Online']);
    $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]]])->assertOk();
    $order = Order::firstOrFail();

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)
        ->call('showDetail', $order->id)
        ->assertSee('Online')
        ->assertSee('Budi Online')
        ->assertDontSee('Uang diterima');
});

test('GAP-1: showDetail is admin-only (tenant replaying the component gets 403)', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $order = gfWalkIn($kasir, $nasi);

    $this->actingAs($kasir);
    Livewire::test(AdminOrders::class)->assertForbidden();
    expect($order->fresh()->status)->toBe('pending');
});

test('GAP-1: admin receipt shows localised status, cash details and a clear cancelled state', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $admin = makeUser('admin');
    $order = gfWalkIn($kasir, $nasi, null, 'cash', 20000);

    $this->actingAs($admin)->get(route('struk', $order->payment_group))
        ->assertOk()->assertSee('Lunas')->assertDontSee('PAID')
        ->assertSee('Uang diterima')->assertSee('Rp20.000')->assertSee('Rp5.000');

    $order->changeStatus('dibatalkan', $admin, 'pelanggan batal');

    $this->actingAs($admin)->get(route('struk', $order->payment_group))
        ->assertOk()->assertSee('DIBATALKAN')->assertSee('pelanggan batal')->assertDontSee('PAID');
});

// --- INFO-1: RevenueReport requires an explicit tenant scope --------------------------------

test('INFO-1: all-tenant omzet has its own method; the tenant method requires a tenant id', function () {
    $t1 = makeTenant();
    $t2 = makeTenant();
    gfWalkIn(makeKasir($t1), makeMakanan($t1, ['price' => 15000]));
    gfWalkIn(makeKasir($t2), makeMakanan($t2, ['price' => 10000]));

    expect(RevenueReport::summaryAll('2026-12')['total'])->toBe(25000)
        ->and(RevenueReport::summary($t1->id, '2026-12')['total'])->toBe(15000)
        ->and(fn () => RevenueReport::summary(null, '2026-12'))->toThrow(TypeError::class)
        ->and(fn () => RevenueReport::orders(null, '2026-12'))->toThrow(TypeError::class);
});
