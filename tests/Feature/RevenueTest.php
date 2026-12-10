<?php

use App\Livewire\AdminDashboard;
use App\Livewire\AdminRevenue;
use App\Livewire\TenantRevenue;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\RevenueReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-10-01']);
});

/** A counted sale unless overridden. $method: online | cash | qris_static */
function sale(?Tenant $tenant, int $total, string $at, array $attrs = [], string $method = 'online', array $items = []): Order
{
    $group = 'GRP-'.Str::upper(Str::random(10));
    Payment::create(['group_code' => $group, 'status' => 'paid', 'amount' => $total,
        'method' => $method === 'online' ? 'xendit_bypass' : $method]);
    $order = Order::create($attrs + [
        'tenant_id' => $tenant?->id, 'kode' => 'ORD-'.Str::upper(Str::random(8)), 'payment_group' => $group,
        'items' => [], 'total' => $total, 'status' => 'selesai', 'payment_status' => 'paid',
        'order_date' => Carbon::parse($at, 'Asia/Jakarta'), 'source' => $method === 'online' ? 'online' : 'walk_in',
    ]);
    foreach ($items as $name => [$qty, $price]) {
        OrderItem::create(['order_id' => $order->id, 'product_type' => 'makanan', 'product_id' => 1,
            'name' => $name, 'price' => $price, 'qty' => $qty, 'subtotal' => $qty * $price]);
    }

    return $order;
}

// --- definition --------------------------------------------------------------------

test('omzet = lunas dan tidak dibatalkan, hanya tenant itu', function () {
    $t = makeTenant();
    sale($t, 10000, '2026-12-02 10:00');
    sale($t, 20000, '2026-12-03 10:00', ['status' => 'pending']);           // paid, still cooking: counts
    sale($t, 40000, '2026-12-03 11:00', ['status' => 'dibatalkan']);        // cancelled
    sale($t, 80000, '2026-12-04 11:00', ['payment_status' => 'unpaid', 'status' => 'pending']);
    sale(makeTenant(), 160000, '2026-12-04 12:00');                         // other tenant

    $r = RevenueReport::summary($t->id, '2026-12');

    expect($r['total'])->toBe(30000)
        ->and($r['count'])->toBe(2)
        ->and($r['average'])->toBe(15000)
        ->and(RevenueReport::summary(null, '2026-12')['total'])->toBe(190000);
});

test('batas hari & bulan mengikuti WIB: 23:59:59 vs 00:00:00', function () {
    $t = makeTenant();
    sale($t, 1000, '2026-11-30 23:59:59');
    sale($t, 2000, '2026-12-01 00:00:00');
    sale($t, 4000, '2026-12-01 23:59:59');
    sale($t, 8000, '2026-12-02 00:00:00');

    $dec = RevenueReport::summary($t->id, '2026-12');
    expect(RevenueReport::summary($t->id, '2026-11')['total'])->toBe(1000)
        ->and($dec['total'])->toBe(14000)
        ->and($dec['daily'][1]['total'])->toBe(6000)
        ->and($dec['daily'][2]['total'])->toBe(8000)
        ->and($dec['best']['day'])->toBe(2);
});

test('NJAJAN_REVENUE_START memotong data dan bulan sebelumnya tidak bisa dipilih', function () {
    config(['njajan.revenue_start' => '2026-11-15']);
    $t = makeTenant();
    sale($t, 1000, '2026-11-14 23:59:59');
    sale($t, 2000, '2026-11-15 00:00:00');

    expect(RevenueReport::summary($t->id, '2026-11')['total'])->toBe(2000)
        ->and(array_keys(RevenueReport::months()))->toBe(['2026-12', '2026-11'])
        ->and(RevenueReport::isValidMonth('2026-10'))->toBeFalse()
        ->and(RevenueReport::isValidMonth('2027-01'))->toBeFalse()
        ->and(RevenueReport::isValidMonth('2026-11'))->toBeTrue()
        ->and(RevenueReport::isValidMonth('2026-1x'))->toBeFalse();
});

test('tanpa NJAJAN_REVENUE_START omzet dihitung mulai hari ini', function () {
    config(['njajan.revenue_start' => null]);
    $t = makeTenant();
    sale($t, 1000, '2026-12-09 20:00');
    sale($t, 2000, '2026-12-10 08:00');

    expect(RevenueReport::summary($t->id, '2026-12')['total'])->toBe(2000)
        ->and(array_keys(RevenueReport::months()))->toBe(['2026-12'])
        ->and(RevenueReport::start()->toDateString())->toBe('2026-12-10');
});

test('pemisahan Online vs Kasir (Tunai/QRIS)', function () {
    $t = makeTenant();
    sale($t, 30000, '2026-12-02 10:00');
    sale($t, 15000, '2026-12-02 11:00', [], 'cash');
    sale($t, 5000, '2026-12-02 12:00', [], 'qris_static');

    $s = RevenueReport::summary($t->id, '2026-12')['split'];

    expect($s['online'])->toBe(['total' => 30000, 'count' => 1])
        ->and($s['kasir'])->toBe(['total' => 20000, 'count' => 2])
        ->and($s['cash'])->toBe(['total' => 15000, 'count' => 1])
        ->and($s['qris'])->toBe(['total' => 5000, 'count' => 1]);
});

test('bulan berjalan dibandingkan dengan rentang tanggal yang sama bulan lalu', function () {
    $t = makeTenant();
    sale($t, 100000, '2026-11-05 10:00');
    sale($t, 500000, '2026-11-20 10:00'); // after day 10: not in the fair comparison
    sale($t, 150000, '2026-12-03 10:00');

    $r = RevenueReport::summary($t->id, '2026-12');
    expect($r['previous']['total'])->toBe(100000)
        ->and($r['previous']['label'])->toBe('1–10 November 2026')
        ->and($r['growth'])->toBe(50.0);

    $nov = RevenueReport::summary($t->id, '2026-11'); // closed month: full vs full, October empty
    expect($nov['previous']['total'])->toBe(0)
        ->and($nov['previous']['label'])->toBe('Oktober 2026')
        ->and($nov['growth'])->toBeNull();

    expect(RevenueReport::summary($t->id, '2026-10')['previous'])->toBeNull(); // before revenue start
});

test('5 menu terlaris diurutkan menurut omzet', function () {
    $t = makeTenant();
    sale($t, 0, '2026-12-02 10:00', [], 'online', ['Nasi Goreng' => [2, 15000], 'Es Teh' => [5, 3000]]);
    sale($t, 0, '2026-12-03 10:00', [], 'cash', ['Nasi Goreng' => [1, 15000], 'Sate' => [1, 20000]]);
    sale($t, 0, '2026-12-03 11:00', ['status' => 'dibatalkan'], 'cash', ['Sate' => [10, 20000]]);

    $top = RevenueReport::summary($t->id, '2026-12')['top'];

    expect(array_column($top, 'name'))->toBe(['Nasi Goreng', 'Sate', 'Es Teh'])
        ->and($top[0])->toMatchArray(['qty' => 3, 'total' => 45000]);
});

test('ranking admin memuat semua tenant termasuk nonaktif & nol, dengan porsi', function () {
    $a = makeTenant();
    $b = makeTenant();
    $off = makeTenant(false);
    sale($a, 75000, '2026-12-02 10:00');
    sale($b, 25000, '2026-12-02 10:00', [], 'cash');

    $r = RevenueReport::perTenant('2026-12');

    expect(collect($r['rows'])->pluck('id')->all())->toBe([$a->id, $b->id, $off->id])
        ->and($r['rows'][0]['share'])->toBe(75.0)
        ->and($r['rows'][2])->toMatchArray(['total' => 0, 'count' => 0, 'active' => false])
        ->and($r['total'])->toBe(100000)
        ->and($r['count'])->toBe(2)
        ->and($r['walk_in'])->toBe(1);
});

test('bulan lalu di-cache, bulan berjalan tidak', function () {
    $t = makeTenant();
    sale($t, 1000, '2026-11-02 10:00');
    sale($t, 1000, '2026-12-02 10:00');
    RevenueReport::summary($t->id, '2026-11');
    RevenueReport::summary($t->id, '2026-12');

    sale($t, 5000, '2026-11-03 10:00');
    sale($t, 5000, '2026-12-03 10:00');

    expect(RevenueReport::summary($t->id, '2026-11')['total'])->toBe(1000)
        ->and(RevenueReport::summary($t->id, '2026-12')['total'])->toBe(6000);
});

// --- pages & authorization -----------------------------------------------------------

test('tenant hanya melihat omzetnya sendiri, bulan tidak valid kembali ke bulan ini', function () {
    $t = makeTenant();
    $kasir = makeKasir($t);
    sale($t, 123000, '2026-12-02 10:00');
    sale(makeTenant(), 999000, '2026-12-02 10:00');

    $this->actingAs($kasir)->get('/tenant/omzet?tenant=999')->assertOk()
        ->assertSee('Rp123.000')->assertDontSee('Rp999.000')
        ->assertSee('Desember 2026')
        ->assertSee('pembayaran online belum terverifikasi (mode demo)');

    Livewire::actingAs($kasir)->withQueryParams(['bulan' => '2019-01'])->test(TenantRevenue::class)
        ->assertSet('bulan', '2026-12')
        ->set('bulan', '2030-05')->assertSet('bulan', '2026-12')
        ->call('shiftMonth', -1)->assertSet('bulan', '2026-11')
        ->call('shiftMonth', 1)->call('shiftMonth', 1)->assertSet('bulan', '2026-12');
});

test('halaman omzet tenant: empty state', function () {
    Livewire::actingAs(makeKasir())->test(TenantRevenue::class)->assertSee('Belum ada omzet di Desember 2026');
});

test('halaman omzet hanya untuk role yang benar', function () {
    $this->get('/admin/omzet')->assertRedirect('/login');
    $this->get('/tenant/omzet/export')->assertRedirect('/login');

    $this->actingAs(makeUser())->get('/tenant/omzet')->assertForbidden();
    $this->actingAs(makeUser('admin'))->get('/tenant/omzet')->assertForbidden();
    $this->actingAs(makeUser())->get('/admin/omzet')->assertForbidden();
    $this->actingAs(makeKasir())->get('/admin/omzet')->assertForbidden();
    $this->actingAs(makeKasir())->get('/admin/omzet/export')->assertForbidden();
    $this->actingAs(makeUser())->get('/tenant/omzet/export')->assertForbidden();

    Livewire::actingAs(makeKasir())->test(AdminRevenue::class)->assertForbidden();
    Livewire::actingAs(makeUser('admin'))->test(TenantRevenue::class)->assertForbidden();
});

test('admin melihat ranking dan drill-down tenant', function () {
    $a = makeTenant();
    $off = Tenant::create(['name' => 'Kedai Tutup', 'slug' => 'kedai-tutup', 'is_active' => false]);
    sale($a, 50000, '2026-12-02 10:00', [], 'online', ['Bakso Urat' => [2, 25000]]);

    Livewire::actingAs(makeUser('admin'))->test(AdminRevenue::class)
        ->assertSee($a->name)->assertSee('Kedai Tutup')->assertSee('Nonaktif')->assertSee('Rp50.000')
        ->call('open', $a->id)->assertSet('tenantId', $a->id)->assertSee('Bakso Urat')
        ->set('tenantId', 99999)->assertSet('tenantId', null);
});

// --- CSV ----------------------------------------------------------------------------

test('CSV tenant: BOM, pemisah titik koma, formula dinetralkan, tanpa no. HP, hanya tokonya', function () {
    $t = makeTenant();
    sale($t, 15000, '2026-12-02 10:00', ['customer_name' => '=HYPERLINK("http://x")', 'customer_phone' => '081299998888'], 'cash', ['Nasi; Goreng' => [1, 15000]]);
    sale($t, 7000, '2026-12-02 11:00', ['customer_name' => '-2+3', 'kode' => 'ORD-DASH01'], 'qris_static');
    sale($t, 9000, '2026-12-02 12:00', ['status' => 'dibatalkan', 'kode' => 'ORD-BATAL1']);
    $other = sale(makeTenant(), 5000, '2026-12-02 10:00');

    $res = $this->actingAs(makeKasir($t))->get('/tenant/omzet/export?bulan=2026-12');
    $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($res->headers->get('Content-Type'))->toContain('text/csv')
        ->and($res->headers->get('Content-Disposition'))->toContain('attachment')->toContain('2026-12');
    $csv = $res->streamedContent();

    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csv)->toContain('"Tanggal (WIB)";Kode;Pelanggan')
        ->toContain("\"'=HYPERLINK(\"\"http://x\"\")\"")
        ->toContain(";'-2+3;")
        ->toContain('"1x Nasi; Goreng"')
        ->toContain('Tunai')->toContain('QRIS')
        ->toContain('22000')
        ->not->toContain('081299998888')
        ->not->toContain('ORD-BATAL1')
        ->not->toContain($other->kode);
});

test('CSV: bulan di luar rentang ditolak', function () {
    $this->actingAs(makeKasir())->get('/tenant/omzet/export?bulan=2019-01')->assertNotFound();
    $this->actingAs(makeUser('admin'))->get('/admin/omzet/export?bulan=abc')->assertNotFound();
});

test('CSV admin: ranking semua tenant, atau rincian satu tenant', function () {
    $a = makeTenant();
    $b = makeTenant();
    sale($a, 30000, '2026-12-02 10:00', ['customer_name' => '@SUM(A1)', 'customer_phone' => '081211112222'], 'cash');
    $admin = makeUser('admin');

    $csv = $this->actingAs($admin)->get('/admin/omzet/export?bulan=2026-12')->assertOk()->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBF")->toContain('Peringkat;Tenant')->toContain($a->name)->toContain($b->name)->toContain('Total');

    $detail = $this->actingAs($admin)->get("/admin/omzet/export?bulan=2026-12&tenant={$a->id}")->assertOk()->streamedContent();
    expect($detail)->toContain("'@SUM(A1)")->not->toContain('081211112222');

    $this->actingAs($admin)->get('/admin/omzet/export?bulan=2026-12&tenant=99999')->assertNotFound();
});

// --- dashboard & nav -------------------------------------------------------------------

test('dashboard admin menampilkan omzet bulan ini dengan definisi yang sama', function () {
    $t = makeTenant();
    sale($t, 40000, '2026-12-10 09:00');
    sale($t, 10000, '2026-12-01 09:00', [], 'cash');
    sale($t, 99000, '2026-12-05 09:00', ['status' => 'dibatalkan']);
    sale($t, 77000, '2026-11-28 09:00');

    Livewire::actingAs(makeUser('admin'))->test(AdminDashboard::class)
        ->assertSee('Omzet bulan ini')->assertSee('Rp50.000')->assertSee('Hari ini: Rp40.000')
        ->assertDontSee('Keuntungan');
});

test('navigasi tenant dan admin punya link Omzet', function () {
    $this->actingAs(makeKasir())->get('/tenant/orders')->assertSee(route('tenant.omzet'));
    $this->actingAs(makeUser('admin'))->get('/admin/dashboard')->assertSee(route('admin.omzet'));
});
