<?php

/*
 * QA gate — extra edge-case tests, kept as regression tests.
 * Covers gaps listed in the QA brief: month boundary + revenue_start cutoff, cash == total,
 * qty 99 merges, soft-deleted product in history/receipt/omzet/CSV, admin cancel effect on omzet,
 * locale messages, CSV special chars, idempotency key reuse with a different payload.
 */

use App\Livewire\AdminOrders;
use App\Livewire\TenantKasir;
use App\Livewire\TenantProducts;
use App\Models\Makanan;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Services\RevenueReport;
use App\Services\WalkInOrderService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function qaSetup(): array
{
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);
    $teh = makeMinuman($tenant, ['name' => 'Es Teh Manis', 'price' => 5000]);

    return [$tenant, $kasir, $nasi, $teh];
}

function qaLine($product, int $qty, ?string $type = null): array
{
    return ['type' => $type ?? ($product instanceof Makanan ? 'makanan' : 'minuman'), 'id' => $product->id, 'qty' => $qty];
}

/** Parse the ';' CSV produced by App\Support\Csv (strip BOM). */
function qaParseCsv(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $csv);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, ';', '"', '')) !== false) {
        $rows[] = $r;
    }
    fclose($fh);

    return $rows;
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-11-15']);
});

// --- money / kasir ------------------------------------------------------------------

test('QA: tunai pas (uang = total) diterima, kembalian 0, struk menampilkan Rp0', function () {
    [, $kasir, $nasi, $teh] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [qaLine($nasi, 1), qaLine($teh, 1)])
        ->set('cashReceived', 20000)
        ->call('pay')
        ->assertHasNoErrors();

    $order = Order::sole();
    expect((int) $order->total)->toBe(20000)
        ->and((int) $order->payment->cash_received)->toBe(20000)
        ->and((int) $order->payment->change_amount)->toBe(0);

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $order->kode))
        ->assertOk()->assertSee('Kembali')->assertSee('Rp0');
});

test('QA: tunai kurang Rp1 ditolak', function () {
    [, $kasir, $nasi] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [qaLine($nasi, 1)])
        ->set('cashReceived', 14999)
        ->call('pay')
        ->assertHasErrors('cashReceived');
    expect(Order::count())->toBe(0);
});

test('QA: baris duplikat 50 + 49 = 99 diterima, total = 99 x harga', function () {
    [, $kasir, $nasi] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [qaLine($nasi, 50), qaLine($nasi, 49)])
        ->set('cashReceived', 99 * 15000)
        ->call('pay')
        ->assertHasNoErrors();

    $order = Order::sole();
    expect($order->orderItems)->toHaveCount(1)
        ->and($order->orderItems->first()->qty)->toBe(99)
        ->and((int) $order->total)->toBe(1485000);
});

test('QA: baris duplikat 50 + 50 = 100 ditolak tanpa order', function () {
    [, $kasir, $nasi] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [qaLine($nasi, 50), qaLine($nasi, 50)])
        ->set('cashReceived', 2000000)
        ->call('pay')
        ->assertHasErrors('cart');
    expect(Order::count())->toBe(0);
});

test('QA: tipe produk tidak dikenal ditolak di service', function () {
    [, $kasir, $nasi] = qaSetup();
    expect(fn () => app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 1, 'paket')], null, null, 'qris_static', null, 'k-type'))
        ->toThrow(ValidationException::class);
});

test('QA: qty negatif lewat service langsung ditolak', function () {
    [, $kasir, $nasi, $teh] = qaSetup();

    expect(fn () => app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 2), qaLine($teh, -1)], null, null, 'qris_static', null, 'k-neg'))
        ->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0);
});

test('QA: idempotency key sama + payload berbeda mengembalikan order pertama (payload kedua diabaikan)', function () {
    [, $kasir, $nasi, $teh] = qaSetup();
    $s = app(WalkInOrderService::class);

    $a = $s->create($kasir, [qaLine($nasi, 1)], 'Bu Ani', null, 'cash', 20000, 'reuse');
    $b = $s->create($kasir, [qaLine($teh, 3)], 'Pak Lain', null, 'qris_static', null, 'reuse');

    expect($b->id)->toBe($a->id)
        ->and(Order::count())->toBe(1)
        ->and(Payment::count())->toBe(1)
        ->and((int) $b->total)->toBe(15000)
        ->and($b->customer_name)->toBe('Bu Ani');
});

test('QA: idempotency key sama dari dua kasir berbeda (toko sama) membuat dua order', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $kasir2 = makeKasir($tenant);
    $s = app(WalkInOrderService::class);

    $s->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'shared');
    $s->create($kasir2, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'shared');

    expect(Order::count())->toBe(2)
        ->and(Order::orderBy('id')->pluck('customer_name')->all())->toBe(['Walk-in #1', 'Walk-in #2']);
});

test('QA: Walk-in #N reset di tengah malam WIB', function () {
    [, $kasir, $nasi] = qaSetup();
    $s = app(WalkInOrderService::class);

    $this->travelTo(Carbon::parse('2026-12-10 23:59:00', 'Asia/Jakarta'));
    $s->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'n1');
    $s->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'n2');
    $this->travelTo(Carbon::parse('2026-12-11 00:00:30', 'Asia/Jakarta'));
    $third = $s->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'n3');

    expect($third->customer_name)->toBe('Walk-in #1');
});

test('QA: nama pelanggan berisi HTML di-escape di struk dan antrian', function () {
    [, $kasir, $nasi] = qaSetup();
    $o = app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 1)], '<script>alert(1)</script>', null, 'cash', 15000, 'xss');

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $o->kode))
        ->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    $this->actingAs($kasir)->get('/tenant/orders')
        ->assertOk()->assertDontSee('<script>alert(1)</script>', false);
});

// --- soft delete & history ---------------------------------------------------------------

test('QA: produk yang dihapus (soft delete) tetap tampil di struk kasir, struk user, omzet & CSV', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $user = makeUser();

    $walk = app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 2)], null, null, 'cash', 30000, 'sd');
    $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]]])
        ->assertOk();
    $online = Order::where('source', 'online')->sole();

    Livewire::actingAs($kasir)->test(TenantProducts::class)->call('delete', 'makanan', $nasi->id);
    expect(Makanan::withTrashed()->find($nasi->id)->trashed())->toBeTrue();

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $walk->kode))->assertOk()->assertSee('Nasi Goreng');
    $this->actingAs($user)->get(route('struk', $online->payment_group))->assertOk()->assertSee('Nasi Goreng');
    $this->actingAs($user)->get('/pesanan')->assertOk()->assertSee('Nasi Goreng');
    $this->actingAs($user)->get('/history')->assertOk();

    $r = RevenueReport::summary($tenant->id, '2026-12');
    expect($r['total'])->toBe(45000)->and($r['top'][0]['name'])->toBe('Nasi Goreng');

    $csv = $this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-12')->streamedContent();
    expect($csv)->toContain('2x Nasi Goreng')->toContain('1x Nasi Goreng');

    // deleted product no longer orderable anywhere
    $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]]])
        ->assertStatus(422);
    expect(fn () => app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'sd2'))
        ->toThrow(ValidationException::class);
});

// --- revenue -------------------------------------------------------------------------------

test('QA: revenue_start di tengah bulan memotong tepat di 00:00 WIB, bulan sebelumnya tidak bisa dipilih', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $mk = function (string $at, int $total) use ($tenant) {
        $g = 'G'.uniqid();
        Payment::create(['group_code' => $g, 'status' => 'paid', 'amount' => $total, 'method' => 'cash']);

        return Order::create(['tenant_id' => $tenant->id, 'kode' => 'ORD-'.strtoupper(uniqid()), 'payment_group' => $g,
            'items' => [], 'total' => $total, 'status' => 'selesai', 'payment_status' => 'paid',
            'order_date' => Carbon::parse($at, 'Asia/Jakarta'), 'source' => 'walk_in']);
    };
    $mk('2026-11-14 23:59:59', 1000);   // before start
    $mk('2026-11-15 00:00:00', 2000);   // first counted second
    $mk('2026-11-30 23:59:59', 4000);   // last second of Nov
    $mk('2026-12-01 00:00:00', 8000);   // first second of Dec

    expect(RevenueReport::summary($tenant->id, '2026-11')['total'])->toBe(6000)
        ->and(RevenueReport::summary($tenant->id, '2026-12')['total'])->toBe(8000)
        ->and(RevenueReport::isValidMonth('2026-10'))->toBeFalse()
        ->and(RevenueReport::isValidMonth('2026-11'))->toBeTrue()
        ->and(RevenueReport::isValidMonth('2027-01'))->toBeFalse()
        ->and(RevenueReport::summary($tenant->id, '2026-11')['daily'][14]['before_start'])->toBeTrue();

    $this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-10')->assertNotFound();
    $csv = $this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-11')->streamedContent();
    expect($csv)->not->toContain('14/11/2026')->toContain('15/11/2026 00:00');
});

test('QA: admin membatalkan walk-in bulan berjalan langsung mengurangi omzet tenant, admin & dashboard', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $s = app(WalkInOrderService::class);
    $a = $s->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'c1');
    $s->create($kasir, [qaLine($nasi, 2)], null, null, 'qris_static', null, 'c2');

    expect(RevenueReport::summary($tenant->id, '2026-12')['total'])->toBe(45000);

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)->call('cancel', $a->id, 'Pelanggan batal beli');

    $r = RevenueReport::summary($tenant->id, '2026-12');
    expect($r['total'])->toBe(30000)
        ->and($r['split']['kasir']['total'])->toBe(30000)
        ->and($r['split']['cash']['total'])->toBe(0)
        ->and($r['split']['qris']['total'])->toBe(30000)
        ->and(RevenueReport::perTenant('2026-12')['total'])->toBe(30000)
        ->and(RevenueReport::today())->toBe(30000);

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $a->kode))->assertSee('DIBATALKAN');
    $csv = $this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-12')->streamedContent();
    expect($csv)->not->toContain($a->kode);

    // cancelling twice does not add a second log row
    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)->call('cancel', $a->id, 'Pelanggan batal beli');
    expect(OrderStatusLog::where('order_id', $a->id)->where('to_status', 'dibatalkan')->count())->toBe(1);
});

test('QA (info): pembatalan order bulan lalu baru terlihat setelah cache 10 menit habis', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));
    $o = app(WalkInOrderService::class)->create($kasir, [qaLine($nasi, 1)], null, null, 'cash', 15000, 'old');
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Asia/Jakarta'));

    expect(RevenueReport::summary($tenant->id, '2026-11')['total'])->toBe(15000);
    $o->changeStatus('dibatalkan', makeUser('admin'), 'Batal telat');
    $stale = RevenueReport::summary($tenant->id, '2026-11')['total'];
    $this->travel(11)->minutes();
    $fresh = RevenueReport::summary($tenant->id, '2026-11')['total'];

    expect($stale)->toBe(15000)->and($fresh)->toBe(0);
});

test('QA: checkout online (bypass, MIDTRANS_ENABLED=false) masih jalan dan masuk omzet sebagai Online', function () {
    [$tenant, , $nasi, $teh] = qaSetup();
    $user = makeUser();

    $this->actingAs($user)->postJson('/checkout', ['items' => [
        ['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 2],
        ['product_type' => 'minuman', 'id' => $teh->id, 'qty' => 1],
    ]])->assertOk()->assertJson(['success' => true]);

    $order = Order::sole();
    expect($order->payment_status)->toBe('paid')->and($order->source)->toBe('online')
        ->and($order->payment->method)->toBe('bypass')->and($order->payment->provider)->toBe('bypass');
    $r = RevenueReport::summary($tenant->id, '2026-12');
    expect($r['split']['online']['total'])->toBe(35000)->and($r['split']['kasir']['total'])->toBe(0);
});

test('QA: tenant tidak bisa mengunduh CSV tenant lain lewat ?tenant=', function () {
    [$tenant, $kasir, $nasi] = qaSetup();
    $other = makeTenant();
    $otherKasir = makeKasir($other);
    $o = app(WalkInOrderService::class)->create($otherKasir, [qaLine(makeMakanan($other, ['name' => 'Rahasia Lain']), 1)], null, null, 'cash', 15000, 'ot');

    $csv = $this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-12&tenant='.$other->id)->streamedContent();
    expect($csv)->not->toContain($o->kode)->not->toContain('Rahasia Lain');
    $this->actingAs($kasir)->get('/admin/omzet/export?bulan=2026-12&tenant='.$other->id)->assertForbidden();
});

// --- CSV special characters ---------------------------------------------------------------

test('QA: CSV aman untuk koma, titik koma, kutip, dan baris baru di nama', function () {
    [$tenant, $kasir] = qaSetup();
    $weird = makeMakanan($tenant, ['name' => 'Mie "Spesial"; pedas, level 5', 'price' => 10000]);
    app(WalkInOrderService::class)->create($kasir, [qaLine($weird, 1)], "Bu Siti;\nRT 03, \"Blok A\"", null, 'cash', 10000, 'csv');
    $tenant->update(['name' => "Warung; \"Enak\",\nJaya"]);

    $rows = qaParseCsv($this->actingAs($kasir)->get('/tenant/omzet/export?bulan=2026-12')->streamedContent());
    expect($rows)->toHaveCount(3)                // header + 1 order + total
        ->and($rows[1])->toHaveCount(8)
        ->and($rows[1][2])->toBe("Bu Siti;\nRT 03, \"Blok A\"")
        ->and($rows[1][5])->toBe('1x Mie "Spesial"; pedas, level 5')
        ->and($rows[1][6])->toBe('10000');

    $admin = qaParseCsv($this->actingAs(makeUser('admin'))->get('/admin/omzet/export?bulan=2026-12')->streamedContent());
    $names = array_column($admin, 1);
    expect($names)->toContain("Warung; \"Enak\",\nJaya")
        ->and(collect($admin)->every(fn ($r) => count($r) === 8))->toBeTrue();
});

// --- locale --------------------------------------------------------------------------------

test('QA: locale default id; pesan validasi & auth dalam Bahasa Indonesia', function () {
    expect(app()->getLocale())->toBe('id')
        ->and(__('validation.required', ['attribute' => 'nama']))->not->toContain('field is required')
        ->and(__('auth.failed'))->not->toBe('These credentials do not match our records.')
        ->and(__('auth.failed'))->not->toBe('auth.failed');

    $res = $this->actingAs(makeUser())->postJson('/checkout', ['items' => []]);
    $res->assertStatus(422);
    expect(json_encode($res->json('errors')))->not->toContain('field is required');
});

test('QA: harga dengan titik desimal "10.5" ditolak, tidak diam-diam jadi Rp105', function (string $price) {
    [, $kasir] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantProducts::class)
        ->set('qaName', 'Kerupuk')->set('qaPrice', $price)->set('qaCalories', '300')->set('qaPrepMinutes', '10')->set('qaCategory', 'jajanan')
        ->call('quickAdd')
        ->assertHasErrors('qaPrice');

    expect(Makanan::where('name', 'Kerupuk')->value('price'))->toBeNull();
})->with(['10.5', '1.50', '15.000,5', '1.5000', '15,000']);

test('QA: harga format Indonesia (ribuan pakai titik) diterima sebagai Rupiah bulat', function (string $price, int $expected) {
    [, $kasir] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantProducts::class)
        ->set('qaName', 'Kerupuk')->set('qaPrice', $price)->set('qaCalories', '300')->set('qaPrepMinutes', '10')->set('qaCategory', 'jajanan')
        ->call('quickAdd')
        ->assertHasNoErrors();

    expect((int) Makanan::where('name', 'Kerupuk')->value('price'))->toBe($expected);
})->with([
    ['15000', 15000],
    ['15.000', 15000],
    ['Rp 15.000', 15000],
    ['15.000,00', 15000],
    ['1.250.000', 1250000],
    ['500', 500],
]);

test('QA: harga desimal di form Ubah juga ditolak (save)', function () {
    [, $kasir, $nasi] = qaSetup();

    Livewire::actingAs($kasir)->test(TenantProducts::class)
        ->call('edit', 'makanan', $nasi->id)->set('price', '10.5')->set('calories', '300')->set('prepMinutes', '10')->call('save')
        ->assertHasErrors('price');

    expect((int) $nasi->fresh()->price)->toBe(15000);
});
