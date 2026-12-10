<?php

use App\Livewire\AdminTenants;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Livewire\TenantShop;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\WalkInOrderService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function hoursTenant(?string $opens, ?string $closes, bool $temp = false): Tenant
{
    $t = makeTenant();
    $t->update(['opens_at' => $opens, 'closes_at' => $closes, 'is_temporarily_closed' => $temp]);

    return $t->fresh();
}

function hoursCheckout($user, $product)
{
    $type = $product instanceof Minuman ? 'minuman' : 'makanan';

    return test()->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => $type, 'id' => $product->id, 'qty' => 1]]]);
}

afterEach(fn () => Carbon::setTestNow());

// --- Tenant::isOpenAt ---------------------------------------------------------

test('isOpenAt: jam harian biasa (batas buka inklusif, tutup eksklusif)', function (string $time, bool $open) {
    $t = hoursTenant('08:00', '17:00');

    expect($t->isOpenAt(Carbon::parse("2026-12-10 $time", 'Asia/Jakarta')))->toBe($open);
})->with([['07:59', false], ['08:00', true], ['12:00', true], ['16:59', true], ['17:00', false], ['23:30', false], ['00:00', false]]);

test('isOpenAt: jam menyeberang tengah malam (18:00–02:00)', function (string $time, bool $open) {
    $t = hoursTenant('18:00', '02:00');

    expect($t->isOpenAt(Carbon::parse("2026-12-10 $time", 'Asia/Jakarta')))->toBe($open);
})->with([['17:59', false], ['18:00', true], ['23:59', true], ['00:00', true], ['01:59', true], ['02:00', false], ['12:00', false]]);

test('isOpenAt: jam belum diatur dianggap buka', function () {
    expect(hoursTenant(null, null)->isOpenAt(Carbon::parse('2026-12-10 03:00', 'Asia/Jakarta')))->toBeTrue();
});

test('isOpenAt: tutup sementara menang atas jam buka', function () {
    expect(hoursTenant('08:00', '17:00', true)->isOpenAt(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta')))->toBeFalse()
        ->and(hoursTenant(null, null, true)->isOpenAt(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta')))->toBeFalse();
});

test('isOpenAt membaca waktu dalam WIB walau Carbon bertimezone lain', function () {
    $t = hoursTenant('08:00', '17:00');

    // 02:00 UTC = 09:00 WIB (buka); 11:00 UTC = 18:00 WIB (tutup)
    expect($t->isOpenAt(Carbon::parse('2026-12-10 02:00', 'UTC')))->toBeTrue()
        ->and($t->isOpenAt(Carbon::parse('2026-12-10 11:00', 'UTC')))->toBeFalse();
});

test('isOpenNow memakai jam sekarang dan nextOpeningLabel menjelaskan', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00', 'Asia/Jakarta'));
    $t = hoursTenant('08:00:00', '17:00:00');

    expect($t->isOpenNow())->toBeFalse()
        ->and($t->nextOpeningLabel())->toBe('Buka 08:00')
        ->and(hoursTenant('08:00', '17:00', true)->nextOpeningLabel())->toBe('Tutup sementara')
        ->and(hoursTenant(null, null)->nextOpeningLabel())->toBeNull();

    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00', 'Asia/Jakarta'));
    expect($t->isOpenNow())->toBeTrue()->and($t->nextOpeningLabel())->toBeNull();
});

// --- checkout -----------------------------------------------------------------

test('checkout ditolak 422 bila toko tutup (di luar jam)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00', 'Asia/Jakarta'));
    $t = hoursTenant('08:00', '17:00');
    $p = makeMakanan($t);

    hoursCheckout(makeUser(), $p)->assertStatus(422)->assertJsonPath('message', "Toko {$t->name} sedang tutup.");
    expect(Order::count())->toBe(0);
});

test('checkout ditolak bila tutup sementara walau dalam jam buka', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    $t = hoursTenant('08:00', '17:00', true);

    hoursCheckout(makeUser(), makeMakanan($t))->assertStatus(422)->assertJsonPath('message', "Toko {$t->name} sedang tutup.");
});

test('checkout campuran: satu toko tutup menolak seluruh keranjang', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    $open = hoursTenant('08:00', '17:00');
    $closed = hoursTenant(null, null, true);

    test()->actingAs(makeUser())->postJson('/checkout', ['items' => [
        ['product_type' => 'makanan', 'id' => makeMakanan($open)->id, 'qty' => 1],
        ['product_type' => 'minuman', 'id' => makeMinuman($closed)->id, 'qty' => 1],
    ]])->assertStatus(422)->assertJsonPath('message', "Toko {$closed->name} sedang tutup.");
    expect(Order::count())->toBe(0);
});

test('checkout berhasil saat buka, juga saat jam belum diatur', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));

    hoursCheckout(makeUser(), makeMakanan(hoursTenant('08:00', '17:00')))->assertOk();
    hoursCheckout(makeUser(), makeMakanan(hoursTenant(null, null)))->assertOk();
    hoursCheckout(makeUser(), makeMakanan(hoursTenant('22:00', '03:00')))->assertStatus(422);
});

// --- kasir --------------------------------------------------------------------

test('kasir tertutup: halaman menjelaskan dan menautkan Pengaturan Toko', function () {
    $kasir = makeKasir(hoursTenant(null, null, true));
    makeMakanan($kasir->tenant, ['name' => 'Nasi Rahasia']);

    $this->actingAs($kasir)->get('/tenant/kasir')->assertOk()
        ->assertSee('Toko sedang tutup')
        ->assertSee('Pengaturan Toko')
        ->assertSee(route('tenant.toko'), false)
        ->assertDontSee('Nasi Rahasia');
});

test('kasir terbuka tetap menampilkan POS', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    makeMakanan($kasir->tenant, ['name' => 'Nasi Terbuka']);

    $this->actingAs($kasir)->get('/tenant/kasir')->assertOk()->assertSee('Nasi Terbuka')->assertDontSee('Toko sedang tutup');
});

test('walk-in ditolak server-side saat toko tutup (service dan komponen)', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    $p = makeMakanan($kasir->tenant);
    $kasir->tenant->update(['is_temporarily_closed' => true]); // closed after the page was loaded

    Livewire::actingAs($kasir->fresh())->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->set('method', 'qris_static')->set('qrisConfirmed', true)
        ->call('pay')->assertSet('lastOrderId', null);

    expect(fn () => app(WalkInOrderService::class)->create($kasir->fresh(), [['type' => 'makanan', 'id' => $p->id, 'qty' => 1]], null, null, 'qris_static', null, 'k1'))
        ->toThrow(ValidationException::class, 'tutup');
    expect(Order::count())->toBe(0);
});

test('ulangan idempoten tetap mengembalikan pesanan walau toko sudah tutup', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    $p = makeMakanan($kasir->tenant);
    $svc = app(WalkInOrderService::class);
    $cart = [['type' => 'makanan', 'id' => $p->id, 'qty' => 1]];

    $first = $svc->create($kasir, $cart, null, null, 'qris_static', null, 'same-key');
    $kasir->tenant->update(['is_temporarily_closed' => true]);

    expect($svc->create($kasir->fresh(), $cart, null, null, 'qris_static', null, 'same-key')->id)->toBe($first->id);
});

test('antrian tenant tetap bisa dipakai saat toko tutup', function () {
    $kasir = makeKasir(hoursTenant(null, null, true));
    $order = Order::create(['tenant_id' => $kasir->tenant_id, 'kode' => 'ORD-CLOSED1', 'items' => [], 'total' => 1, 'status' => 'pending', 'payment_status' => 'paid', 'order_date' => now()]);

    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertSee('ORD-CLOSED1')->call('updateStatus', $order->id, 'selesai');

    expect($order->fresh()->status)->toBe('selesai');
});

// --- Pengaturan Toko ----------------------------------------------------------

test('halaman Pengaturan Toko hanya untuk tenant dan ada di navigasi', function () {
    $kasir = makeKasir(hoursTenant('08:00', '17:00'));

    $this->actingAs($kasir)->get('/tenant/toko')->assertOk()->assertSee('Pengaturan Toko')->assertSee('Jam buka')->assertSee(route('tenant.toko'), false);
    $this->actingAs(makeUser())->get('/tenant/toko')->assertForbidden();
    $this->actingAs(makeUser('admin'))->get('/tenant/toko')->assertForbidden();
    auth()->logout();
    $this->get('/tenant/toko')->assertRedirect('/login');
});

test('tenant menyimpan jam buka/tutup miliknya sendiri', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    $other = hoursTenant('09:00', '10:00');

    Livewire::actingAs($kasir)->test(TenantShop::class)
        ->set('opensAt', '08:30')->set('closesAt', '21:00')->call('saveHours')->assertHasNoErrors();

    expect(substr($kasir->tenant->fresh()->opens_at, 0, 5))->toBe('08:30')
        ->and(substr($kasir->tenant->fresh()->closes_at, 0, 5))->toBe('21:00')
        ->and(substr($other->fresh()->opens_at, 0, 5))->toBe('09:00');
});

test('jam menyeberang tengah malam diterima, jam sama ditolak', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    $c = Livewire::actingAs($kasir)->test(TenantShop::class);

    $c->set('opensAt', '18:00')->set('closesAt', '02:00')->call('saveHours')->assertHasNoErrors();
    $c->set('opensAt', '08:00')->set('closesAt', '08:00')->call('saveHours')->assertHasErrors(['closesAt']);
    expect(substr($kasir->tenant->fresh()->opens_at, 0, 5))->toBe('18:00');
});

test('validasi jam: format salah dan hanya salah satu terisi ditolak; kosong keduanya = belum diatur', function () {
    $kasir = makeKasir(hoursTenant('08:00', '17:00'));
    $c = Livewire::actingAs($kasir)->test(TenantShop::class);

    $c->set('opensAt', '25:00')->set('closesAt', '17:00')->call('saveHours')->assertHasErrors(['opensAt']);
    $c->set('opensAt', 'abc')->set('closesAt', '17:00')->call('saveHours')->assertHasErrors(['opensAt']);
    $c->set('opensAt', '08:00')->set('closesAt', '')->call('saveHours')->assertHasErrors(['closesAt']);
    $c->set('opensAt', '')->set('closesAt', '17:00')->call('saveHours')->assertHasErrors(['opensAt']);
    $c->set('opensAt', '')->set('closesAt', '')->call('saveHours')->assertHasNoErrors();

    expect($kasir->tenant->fresh()->opens_at)->toBeNull()->and($kasir->tenant->fresh()->closes_at)->toBeNull();
});

test('toggle Tutup sementara tersimpan langsung dan memberi umpan balik', function () {
    $kasir = makeKasir(hoursTenant(null, null));
    $c = Livewire::actingAs($kasir)->test(TenantShop::class)->assertSee('Buka');

    $c->call('toggleClosed')->assertSee('Toko ditutup sementara');
    expect($kasir->tenant->fresh()->is_temporarily_closed)->toBeTrue();

    $c->call('toggleClosed')->assertSee('Toko dibuka kembali');
    expect($kasir->tenant->fresh()->is_temporarily_closed)->toBeFalse();
});

test('Pengaturan Toko menunjukkan petunjuk bila jam belum diatur', function () {
    $this->actingAs(makeKasir(hoursTenant(null, null)))->get('/tenant/toko')->assertSee('Jam buka belum diatur');
});

// --- admin --------------------------------------------------------------------

test('admin mengedit jam dan tutup sementara tenant', function () {
    $t = hoursTenant(null, null);

    Livewire::actingAs(makeUser('admin'))->test(AdminTenants::class)
        ->call('edit', $t->id)
        ->set('opensAt', '07:00')->set('closesAt', '15:00')->set('isTemporarilyClosed', true)
        ->call('save')->assertHasNoErrors();

    $t = $t->fresh();
    expect(substr($t->opens_at, 0, 5))->toBe('07:00')->and(substr($t->closes_at, 0, 5))->toBe('15:00')->and($t->is_temporarily_closed)->toBeTrue();
});

test('admin: jam sama ditolak', function () {
    $t = hoursTenant(null, null);

    Livewire::actingAs(makeUser('admin'))->test(AdminTenants::class)
        ->call('edit', $t->id)->set('opensAt', '07:00')->set('closesAt', '07:00')->call('save')->assertHasErrors(['closesAt']);
});

// --- badges -------------------------------------------------------------------

test('/home: toko tutup tetap tampil, berlabel, dan terurut setelah yang buka (toko buka tanpa label)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00', 'Asia/Jakarta'));
    $byHours = hoursTenant('08:00', '17:00');
    $byHours->update(['name' => 'Warung Jam']);
    $temp = hoursTenant(null, null, true);
    $temp->update(['name' => 'Warung Libur']);
    hoursTenant(null, null)->update(['name' => 'Warung Selalu']);

    $html = $this->actingAs(makeUser())->get('/home')->assertOk()
        ->assertDontSee('Tutup · Buka 08:00')->assertSee('Sudah tutup')->assertSee('Tutup sementara')
        ->assertSee('08:00 – 17:00')->assertSee('Jam belum diatur')
        ->assertSeeInOrder(['Warung Selalu', 'Warung Jam', 'Warung Libur'])->getContent();

    expect(substr_count($html, 'data-closed'))->toBe(2); // Warung Jam + Warung Libur; Warung Selalu has none
});

test('/order: produk toko tutup disembunyikan di tampilan umum; ?tenant=slug menampilkannya read-only (tombol tambah nonaktif)', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    $closed = hoursTenant(null, null, true);
    makeMakanan($closed, ['name' => 'Bakso Tutup']);
    makeMakanan(hoursTenant(null, null), ['name' => 'Bakso Buka']);

    $this->actingAs(makeUser())->get('/order')->assertOk()->assertSee('Bakso Buka')->assertDontSee('Bakso Tutup');

    $html = $this->actingAs(makeUser())->get('/order?tenant='.$closed->slug)->assertOk()->assertSee('Bakso Tutup')->assertDontSee('Bakso Buka')->getContent();

    expect(substr_count($html, 'data-closed="1"'))->toBe(2) // article + add button
        ->and($html)->toMatch('/<button[^>]*add-btn[^>]*data-closed="1"[^>]*disabled|<button[^>]*add-btn[^>]*disabled[^>]*data-closed="1"/s')
        ->and($html)->toContain('Tutup');
});
