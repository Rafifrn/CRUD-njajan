<?php

use App\Livewire\AdminDashboard;
use App\Livewire\AdminOrders;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Services\WalkInOrderService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

function kasirSetup(): array
{
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $teh = makeMinuman($tenant, ['name' => 'Es Teh Manis', 'price' => 5000]);

    return [$tenant, $kasir, $nasi, $teh];
}

function line($product, int $qty): array
{
    return ['type' => $product instanceof Minuman ? 'minuman' : 'makanan', 'id' => $product->id, 'qty' => $qty];
}

// --- access ------------------------------------------------------------------

test('halaman kasir hanya untuk tenant', function () {
    [, $kasir] = kasirSetup();

    $this->actingAs($kasir)->get('/tenant/kasir')->assertOk()->assertSee('Kasir');
    $this->actingAs(makeUser())->get('/tenant/kasir')->assertForbidden();
    $this->actingAs(makeUser('admin'))->get('/tenant/kasir')->assertForbidden();
    $this->actingAs(makeUser('tenant'))->get('/tenant/kasir')->assertForbidden();

    Livewire::actingAs(makeUser())->test(TenantKasir::class)->assertForbidden();
    Livewire::actingAs(makeUser('admin'))->test(TenantKasir::class)->assertForbidden();
});

test('tenant nonaktif tidak bisa memakai kasir', function () {
    $kasir = makeKasir(makeTenant(false));

    Livewire::actingAs($kasir)->test(TenantKasir::class)->assertForbidden();
});

test('kasir hanya melihat menu tokonya sendiri', function () {
    [, $kasir] = kasirSetup();
    makeMakanan(makeTenant(), ['name' => 'Menu Toko Lain']);

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->assertSee('Nasi Goreng')
        ->assertDontSee('Menu Toko Lain');
});

test('navigasi tenant punya link Kasir', function () {
    [, $kasir] = kasirSetup();

    $this->actingAs($kasir)->get('/tenant/orders')->assertSee(route('tenant.kasir'));
});

// --- happy paths ---------------------------------------------------------------

test('bayar tunai membuat order walk-in lunas dengan kembalian dihitung server', function () {
    [$tenant, $kasir, $nasi, $teh] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 2), line($teh, 1)])
        ->set('customerName', 'Pak Budi')
        ->set('customerPhone', '081234567890')
        ->set('method', 'cash')
        ->set('cashReceived', 50000)
        ->call('pay')
        ->assertHasNoErrors()
        ->assertSee('Pembayaran diterima')
        ->assertSee('Rp15.000'); // kembalian

    $order = Order::sole();
    expect($order->source)->toBe('walk_in')
        ->and($order->tenant_id)->toBe($tenant->id)
        ->and($order->user_id)->toBeNull()
        ->and($order->created_by)->toBe($kasir->id)
        ->and($order->customer_name)->toBe('Pak Budi')
        ->and($order->customer_phone)->toBe('081234567890')
        ->and($order->status)->toBe('pending')
        ->and($order->payment_status)->toBe('paid')
        ->and((int) $order->total)->toBe(35000)
        ->and($order->orderItems)->toHaveCount(2);

    $payment = $order->payment;
    expect($payment->method)->toBe('cash')
        ->and($payment->status)->toBe('paid')
        ->and((int) $payment->amount)->toBe(35000)
        ->and((int) $payment->cash_received)->toBe(50000)
        ->and((int) $payment->change_amount)->toBe(15000)
        ->and($payment->received_by)->toBe($kasir->id)
        ->and($payment->paid_at)->not->toBeNull();

    $log = OrderStatusLog::sole();
    expect($log->order_id)->toBe($order->id)
        ->and($log->from_status)->toBeNull()
        ->and($log->to_status)->toBe('pending')
        ->and($log->by_user_id)->toBe($kasir->id);
});

test('bayar QRIS statis butuh konfirmasi kasir', function () {
    [, $kasir, $nasi] = kasirSetup();

    $c = Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1)])
        ->set('method', 'qris_static')
        ->call('pay')
        ->assertHasErrors('qrisConfirmed');
    expect(Order::count())->toBe(0);

    $c->set('qrisConfirmed', true)->call('pay')->assertHasNoErrors();

    $payment = Order::sole()->payment;
    expect($payment->method)->toBe('qris_static')
        ->and($payment->cash_received)->toBeNull()
        ->and($payment->change_amount)->toBeNull();
});

test('harga dihitung ulang dari database, bukan dari klien', function () {
    [, $kasir, $nasi] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1) + ['price' => 1, 'total' => 1]])
        ->set('cashReceived', 15000)
        ->call('pay')
        ->assertHasNoErrors();

    expect((int) Order::sole()->total)->toBe(15000);
});

// --- rejections -----------------------------------------------------------------

test('uang tunai kurang ditolak', function () {
    [, $kasir, $nasi] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 2)])
        ->set('cashReceived', 29999)
        ->call('pay')
        ->assertHasErrors('cashReceived');

    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0);
});

test('produk toko lain ditolak', function () {
    [, $kasir] = kasirSetup();
    $lain = makeMakanan(makeTenant(), ['price' => 1000]);

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($lain, 1)])
        ->set('cashReceived', 100000)
        ->call('pay')
        ->assertHasErrors('cart');

    expect(Order::count())->toBe(0);
});

test('produk habis ditolak dengan nama menunya', function () {
    [$tenant, $kasir] = kasirSetup();
    $habis = makeMakanan($tenant, ['name' => 'Sate Ayam', 'is_available' => false]);

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($habis, 1)])
        ->set('cashReceived', 100000)
        ->call('pay')
        ->assertHasErrors('cart')
        ->assertSee('Sate Ayam');

    expect(Order::count())->toBe(0);
});

test('qty kasir dibatasi 1..99', function ($qty) {
    [, $kasir, $nasi] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1)])
        ->set('cart.0.qty', $qty)
        ->set('cashReceived', 99999999)
        ->call('pay')
        ->assertHasErrors();

    expect(Order::count())->toBe(0);
})->with([0, -3, 100, 'x']);

test('baris duplikat digabung dan totalnya tetap dibatasi 99', function () {
    [, $kasir, $nasi] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 60), line($nasi, 60)])
        ->set('cashReceived', 99999999)
        ->call('pay')
        ->assertHasErrors('cart');

    expect(Order::count())->toBe(0);
});

test('keranjang kosong ditolak', function () {
    [, $kasir] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cashReceived', 1000)
        ->call('pay')
        ->assertHasErrors('cart');
});

// --- idempotency / rate limit ------------------------------------------------------

test('double submit hanya membuat satu order', function () {
    [, $kasir, $nasi] = kasirSetup();

    $c = Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1)])
        ->set('cashReceived', 20000);
    $c->call('pay');
    $c->call('pay');

    expect(Order::count())->toBe(1)->and(Payment::count())->toBe(1);
});

test('idempotency key yang sama dari request terpisah tidak membuat order kedua', function () {
    [, $kasir, $nasi] = kasirSetup();
    $service = app(WalkInOrderService::class);

    $a = $service->create($kasir, [line($nasi, 1)], null, null, 'cash', 20000, 'same-key');
    $b = $service->create($kasir, [line($nasi, 1)], null, null, 'cash', 20000, 'same-key');

    expect($b->id)->toBe($a->id)->and(Order::count())->toBe(1);
});

test('pesanan baru memakai idempotency key baru', function () {
    [, $kasir, $nasi] = kasirSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1)])->set('cashReceived', 20000)->call('pay')
        ->call('newOrder')
        ->set('cart', [line($nasi, 1)])->set('cashReceived', 20000)->call('pay');

    expect(Order::count())->toBe(2);
});

test('kasir dibatasi rate limit', function () {
    [, $kasir, $nasi] = kasirSetup();
    foreach (range(1, 30) as $i) {
        RateLimiter::hit('kasir:'.$kasir->id);
    }

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [line($nasi, 1)])->set('cashReceived', 20000)
        ->call('pay')
        ->assertHasErrors('pay');

    expect(Order::count())->toBe(0);
});

// --- Walk-in #N ---------------------------------------------------------------------

test('nama kosong jadi Walk-in #N per tenant per hari (WIB); pesanan bernama tidak memakai nomor', function () {
    [$tenant, $kasir, $nasi] = kasirSetup();
    $service = app(WalkInOrderService::class);
    $buat = fn ($k, $p, $name = null) => $service->create($k, [line($p, 1)], $name, null, 'cash', 100000, (string) Str::uuid());

    $this->travelTo(now('Asia/Jakarta')->setTime(23, 50));
    expect($buat($kasir, $nasi)->customer_name)->toBe('Walk-in #1')
        ->and($buat($kasir, $nasi, 'Rina')->customer_name)->toBe('Rina')
        ->and($buat($kasir, $nasi)->customer_name)->toBe('Walk-in #2');

    // another tenant has its own counter
    $lainTenant = makeTenant();
    expect($buat(makeKasir($lainTenant), makeMakanan($lainTenant))->customer_name)->toBe('Walk-in #1');

    // next day (WIB) restarts at #1
    $this->travelTo(now('Asia/Jakarta')->addDay()->setTime(0, 5));
    expect($buat($kasir, $nasi)->customer_name)->toBe('Walk-in #1');
});

// --- receipt ----------------------------------------------------------------------

test('struk walk-in bisa dibuka tenant pemilik saja', function () {
    [, $kasir, $nasi] = kasirSetup();
    $order = app(WalkInOrderService::class)
        ->create($kasir, [line($nasi, 2)], 'Pak Budi', null, 'cash', 50000, 'k1');

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $order->kode))
        ->assertOk()
        ->assertSee($order->kode)
        ->assertSee('WALK-IN')
        ->assertSee('Pak Budi')
        ->assertSee('Rp20.000'); // kembalian

    $this->actingAs(makeKasir())->get(route('tenant.kasir.struk', $order->kode))->assertNotFound();
});

// --- queue + cancel ---------------------------------------------------------------

test('order walk-in muncul di antrian tenant dengan badge dan nama pelanggan', function () {
    [, $kasir, $nasi] = kasirSetup();
    app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], 'Bu Sari', null, 'qris_static', null, 'k2');

    Livewire::actingAs($kasir)->test(TenantOrders::class)
        ->assertSee('Walk-in')
        ->assertSee('Bu Sari')
        ->assertSee('QRIS');
});

test('walk-in mengikuti alur status yang sama dan tercatat di log', function () {
    [, $kasir, $nasi] = kasirSetup();
    $order = app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], null, null, 'cash', 15000, 'k3');

    Livewire::actingAs($kasir)->test(TenantOrders::class)
        ->call('updateStatus', $order->id, 'diproses')
        ->call('updateStatus', $order->id, 'selesai');

    expect($order->fresh()->status)->toBe('selesai')
        ->and(OrderStatusLog::where('order_id', $order->id)->pluck('to_status')->all())
        ->toBe(['pending', 'diproses', 'selesai']);
});

test('tenant tidak bisa membatalkan pesanan dan tombol Batalkan hilang', function () {
    [, $kasir, $nasi] = kasirSetup();
    $order = app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], null, null, 'cash', 15000, 'k4');

    Livewire::actingAs($kasir)->test(TenantOrders::class)
        ->assertDontSee('Batalkan')
        ->call('updateStatus', $order->id, 'dibatalkan');

    expect($order->fresh()->status)->toBe('pending');
});

test('tenant tidak bisa mengubah status pesanan toko lain', function () {
    [, $kasir, $nasi] = kasirSetup();
    $order = app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], null, null, 'cash', 15000, 'k5');

    expect(fn () => Livewire::actingAs(makeKasir())->test(TenantOrders::class)->call('updateStatus', $order->id, 'selesai'))
        ->toThrow(ModelNotFoundException::class);
    expect($order->fresh()->status)->toBe('pending');
});

test('admin membatalkan pesanan wajib alasan dan tercatat', function () {
    [, $kasir, $nasi] = kasirSetup();
    $admin = makeUser('admin');
    $order = app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], null, null, 'cash', 15000, 'k6');

    $c = Livewire::actingAs($admin)->test(AdminOrders::class)
        ->call('cancel', $order->id, '')
        ->assertHasErrors('cancelReason');
    expect($order->fresh()->status)->toBe('pending');

    $c->call('cancel', $order->id, 'Salah input menu')->assertHasNoErrors();

    expect($order->fresh()->status)->toBe('dibatalkan');
    $log = OrderStatusLog::where('order_id', $order->id)->latest('id')->first();
    expect($log->from_status)->toBe('pending')
        ->and($log->to_status)->toBe('dibatalkan')
        ->and($log->by_user_id)->toBe($admin->id)
        ->and($log->reason)->toBe('Salah input menu');
});

test('admin tidak bisa membatalkan lewat dropdown status tanpa alasan', function () {
    [, $kasir, $nasi] = kasirSetup();
    $order = app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], null, null, 'cash', 15000, 'k7');

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)
        ->call('updateStatus', $order->id, 'dibatalkan');
    expect($order->fresh()->status)->toBe('pending');

    $this->actingAs(makeUser('admin'))
        ->patch(route('admin.orders.updateStatus', $order), ['status' => 'dibatalkan'])
        ->assertSessionHasErrors('reason');
    expect($order->fresh()->status)->toBe('pending');
});

test('halaman admin merender order walk-in tanpa user', function () {
    [, $kasir, $nasi] = kasirSetup();
    app(WalkInOrderService::class)->create($kasir, [line($nasi, 1)], 'Pak Joko', null, 'cash', 15000, 'k8');

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)->assertSee('Pak Joko')->assertSee('Walk-in');
    Livewire::actingAs(makeUser('admin'))->test(AdminDashboard::class)->assertSee('Pak Joko');
});
