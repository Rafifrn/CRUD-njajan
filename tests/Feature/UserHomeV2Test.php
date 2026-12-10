<?php

use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/** Round 3b: Progress (shadcn) for active orders + image-rich tenant cards without Buka/Tutup labels. */
function activeOrder($user, Tenant $tenant, string $status = 'pending', array $items = []): Order
{
    $order = Order::create([
        'user_id' => $user->id, 'tenant_id' => $tenant->id, 'kode' => 'ORD-'.strtoupper(fake()->unique()->bothify('????##')),
        'total' => 15000, 'status' => $status, 'payment_status' => 'paid', 'order_date' => now(), 'queue_number' => fake()->unique()->numberBetween(1, 900),
        'queue_date' => today(), 'items' => [],
    ]);
    foreach ($items as $i) {
        $order->orderItems()->create($i + ['product_type' => 'minuman', 'product_id' => 1, 'price' => 10000, 'subtotal' => 10000 * ($i['qty'] ?? 1)]);
    }

    return $order;
}

function tenantSection(string $html): string
{
    preg_match('#<section[^>]*aria-labelledby="toko-h".*?</section>#s', $html, $m);

    return $m[0] ?? '';
}

dataset('progress', [
    'pending' => ['pending', 33, 'Menunggu diproses'],
    'diproses' => ['diproses', 66, 'Sedang diproses'],
    'selesai' => ['selesai', 100, 'Siap diambil'],
]);

test('home: progressbar shadcn per status dengan aria-valuenow, valuetext dan indikator translateX', function (string $status, int $value, string $text) {
    $user = makeUser();
    $order = activeOrder($user, makeTenant(), $status);
    $html = $this->actingAs($user)->get('/home')->assertOk()->getContent();

    expect($html)->toContain('role="progressbar"')
        ->toContain('aria-valuemin="0"')->toContain('aria-valuemax="100"')
        ->toContain('aria-valuenow="'.$value.'"')
        ->toContain('aria-valuetext="'.$text.'"')
        ->toContain('translateX(-'.(100 - $value).'%)')
        ->toContain('data-live-order="'.$order->id.'"');
    // the old 3-segment stepper is gone
    expect($html)->not->toContain('grid-cols-3 gap-1.5');
})->with('progress');

test('home: kartu pesanan menampilkan nomor antrian, ringkasan item dengan opsi, dan CTA detail', function () {
    $user = makeUser();
    $order = activeOrder($user, makeTenant(), 'diproses', [
        ['name' => 'Milk Tea', 'qty' => 2, 'options' => [['group' => 'Ukuran', 'option' => 'Besar'], ['group' => 'Topping', 'option' => 'Boba']]],
        ['name' => 'Es Jeruk', 'qty' => 1],
    ]);
    $this->actingAs($user)->get('/home')->assertOk()
        ->assertSee('Milk Tea (Besar, Boba) ×2', false)
        ->assertSee('+1 lainnya')
        ->assertSee('Lihat detail')
        ->assertSee('data-queue-number', false)
        ->assertSee('>'.$order->queue_number.'<', false);
});

test('home: tanpa pesanan aktif tampil empty state dengan CTA pesan', function () {
    $html = $this->actingAs(makeUser())->get('/home')->assertOk()->assertSee('data-active-empty', false)->assertSee('Belum ada pesanan aktif')->getContent();
    expect($html)->not->toContain('role="progressbar"');
    expect($html)->toContain(route('order'));
});

test('home: kartu toko tidak memuat label Buka/Tutup, hanya jam operasional', function () {
    Tenant::create(['name' => 'Toko Jam', 'slug' => 'toko-jam', 'is_active' => true, 'opens_at' => '08:00', 'closes_at' => '21:00']);
    Tenant::create(['name' => 'Toko Rehat', 'slug' => 'toko-rehat', 'is_active' => true, 'is_temporarily_closed' => true, 'opens_at' => '07:00', 'closes_at' => '15:00']);
    Tenant::create(['name' => 'Toko Bebas', 'slug' => 'toko-bebas', 'is_active' => true]);

    $section = tenantSection($this->actingAs(makeUser())->get('/home')->assertOk()->getContent());

    expect($section)->not->toBeEmpty()
        ->not->toMatch('/\b(Buka|Tutup|buka sekarang|sementara)\b/i')
        ->not->toContain('data-tenant-closed')
        ->toContain('08:00 – 21:00')->toContain('07:00 – 15:00')
        ->toContain('Jam belum diatur');
});

test('home: toko buka tetap diurutkan lebih dulu secara diam-diam', function () {
    Tenant::create(['name' => 'AAA Tutup', 'slug' => 'aaa', 'is_active' => true, 'is_temporarily_closed' => true]);
    Tenant::create(['name' => 'ZZZ Buka', 'slug' => 'zzz', 'is_active' => true]);

    $this->actingAs(makeUser())->get('/home')->assertOk()
        ->assertSeeInOrder(['ZZZ Buka', 'AAA Tutup'])
        ->assertSee('order?tenant=zzz', false);
});

test('home: cover memakai logo jika ada, kalau tidak cover generatif dengan monogram', function () {
    Tenant::create(['name' => 'Berlogo', 'slug' => 'berlogo', 'is_active' => true, 'logo' => 'tenants/berlogo.jpg']);
    Tenant::create(['name' => 'Polos', 'slug' => 'polos', 'is_active' => true]);

    $section = tenantSection($this->actingAs(makeUser())->get('/home')->assertOk()->getContent());

    expect($section)->toContain('storage/tenants/berlogo.jpg')
        ->and(substr_count($section, 'data-cover'))->toBe(2) // generated cover sits under every photo as its fallback
        ->and($section)->toContain('data-monogram');
});

test('home: harga mulai, jumlah menu dan thumbnail menu per toko', function () {
    $tenant = makeTenant();
    makeMakanan($tenant, ['price' => 12000, 'image' => 'menu/a.jpg']);
    makeMakanan($tenant, ['price' => 8000]);
    makeMinuman($tenant, ['price' => 6500, 'image' => 'https://img.example/b.jpg']);
    makeMinuman($tenant, ['price' => 1000, 'is_available' => false]); // not orderable: ignored for "mulai"

    $section = tenantSection($this->actingAs(makeUser())->get('/home')->assertOk()->getContent());

    expect($section)->toContain('mulai Rp6.500')->toContain('4 menu')
        ->toContain('storage/menu/a.jpg')->toContain('https://img.example/b.jpg');
});

test('home: jumlah query tetap untuk grid toko dengan thumbnail dan harga (tanpa N+1)', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs(makeUser())->get('/home')->assertOk();

        return count(DB::getQueryLog());
    };
    $seed = function () {
        $t = makeTenant();
        foreach (range(1, 4) as $_) {
            makeMakanan($t, ['image' => 'menu/'.fake()->unique()->word().'.jpg']);
            makeMinuman($t, ['image' => 'menu/'.fake()->unique()->word().'.jpg']);
        }
    };
    $seed();
    $few = $count();
    foreach (range(1, 6) as $_) {
        $seed();
    }

    expect($count())->toBe($few);
});

test('home: hero menampilkan jumlah pesanan aktif', function () {
    $user = makeUser();
    $tenant = makeTenant();
    activeOrder($user, $tenant, 'pending');
    activeOrder($user, $tenant, 'diproses');
    activeOrder($user, $tenant, 'selesai');

    $this->actingAs($user)->get('/home')->assertOk()->assertSeeInOrder(['data-active-count', '>2<'], false);
});
