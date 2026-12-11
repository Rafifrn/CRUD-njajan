<?php

use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

function checkoutAt(Tenant $tenant, $user, string $name = 'Nasi Goreng')
{
    $item = makeMakanan($tenant, ['name' => $name, 'price' => 15000]);

    return test()->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $item->id, 'qty' => 1]]]);
}

function bootJson($response): array
{
    preg_match('#<script type="application/json" id="toast-boot">(.*?)</script>#s', $response->getContent(), $m);

    return json_decode($m[1] ?? 'null', true) ?? [];
}

// ---------- GET /pesanan/status ----------

test('status: tamu ditolak (401 untuk XHR, redirect ke login untuk browser)', function () {
    $this->getJson('/pesanan/status')->assertUnauthorized();
    $this->get('/pesanan/status')->assertRedirect(route('login'));
});

test('status: hanya pesanan hari ini milik sendiri, field di-whitelist, tanpa PII', function () {
    $me = makeUser();
    $other = makeUser();
    $tenant = makeTenant();
    checkoutAt($tenant, $me)->assertOk();
    checkoutAt($tenant, $other)->assertOk();
    $mine = Order::where('user_id', $me->id)->first();
    $mine->update(['status' => 'diproses']);
    // pesanan kemarin tidak ikut
    Order::where('user_id', $me->id)->first()->replicate()->fill(['kode' => 'ORD-LAMA', 'order_date' => now()->subDay(), 'queue_number' => 99])->save();

    $res = $this->actingAs($me)->getJson('/pesanan/status')->assertOk();

    expect($res->headers->get('Cache-Control'))->toContain('no-store');
    $rows = $res->json('orders');
    expect($rows)->toHaveCount(1);
    expect(array_keys($rows[0]))->toEqualCanonicalizing(['id', 'kode', 'status', 'queue_number', 'tenant', 'eta_seconds', 'eta_deadline', 'updated_at']);
    expect($rows[0])->toMatchArray(['id' => $mine->id, 'kode' => $mine->kode, 'status' => 'diproses', 'tenant' => $tenant->name, 'queue_number' => $mine->queue_number]);
    expect($res->getContent())->not->toContain($other->name)->not->toContain($me->phone)->not->toContain('ORD-LAMA');
});

test('status: poll tidak menghabiskan flash toast yang menunggu halaman berikutnya', function () {
    $user = makeUser();
    checkoutAt(makeTenant(), $user)->assertOk();
    expect(session('toast'))->not->toBeNull();

    $this->actingAs($user)->getJson('/pesanan/status')->assertOk();

    $this->actingAs($user)->get(route('payment.success', Order::where('user_id', $user->id)->value('payment_group')))
        ->assertSee('id="toast-boot"', false)->assertSee('Pesanan dibuat');
});

// ---------- checkout flash + safe rendering ----------

test('checkout: flash toast memuat nomor antrian & nama toko, aksi ke /pesanan, dan benih status', function () {
    $user = makeUser();
    $tenant = makeTenant();
    checkoutAt($tenant, $user)->assertOk();
    $order = Order::where('user_id', $user->id)->first();

    $toast = session('toast');
    expect($toast)->toHaveCount(1);
    expect($toast[0])->toMatchArray(['title' => 'Pesanan dibuat', 'variant' => 'default', 'description' => "No. antrian {$order->queue_number} · {$tenant->name}"]);
    expect($toast[0]['action'])->toBe(['label' => 'Lihat pesanan', 'href' => '/pesanan']);
    expect($toast[0]['seed'])->toBe([['id' => $order->id, 'status' => 'pending']]);
});

test('checkout multi-tenant: satu toast gabungan', function () {
    $user = makeUser();
    $a = makeTenant();
    $b = makeTenant();
    $x = makeMakanan($a);
    $y = makeMinuman($b);
    $this->actingAs($user)->postJson('/checkout', ['items' => [
        ['product_type' => 'makanan', 'id' => $x->id, 'qty' => 1], ['product_type' => 'minuman', 'id' => $y->id, 'qty' => 1],
    ]])->assertOk();

    $toast = session('toast');
    expect($toast)->toHaveCount(1);
    expect($toast[0]['title'])->toBe('2 pesanan dibuat');
    expect($toast[0]['description'])->toContain($a->name)->toContain($b->name);
    expect($toast[0]['seed'])->toHaveCount(2);
});

test('flash toast dirender sekali dan aman dari XSS (nama toko berisi </script>)', function () {
    $user = makeUser();
    $tenant = makeTenant();
    $tenant->update(['name' => 'Evil</script><script>alert(1)</script>']);
    $res = checkoutAt($tenant, $user)->assertOk();
    $url = $res->json('redirect_url');

    $page = $this->actingAs($user)->get($url)->assertOk();
    $html = $page->getContent();
    expect($html)->not->toContain('</script><script>alert(1)')->not->toContain('<script>alert(1)');
    $boot = bootJson($page);
    expect($boot['flash'][0]['description'])->toContain('Evil</script><script>alert(1)</script>'); // data survives, markup does not

    // tidak muncul lagi saat reload
    expect(bootJson($this->actingAs($user)->get($url)->assertOk())['flash'] ?? [])->toBe([]);
});

// ---------- layout boot: orders + poll only when active ----------

test('layout user: poll hanya aktif jika ada pesanan pending/diproses/siap diambil hari ini', function () {
    $user = makeUser();
    $tenant = makeTenant();

    expect(bootJson($this->actingAs($user)->get('/home')->assertOk())['poll'] ?? null)->toBeNull();

    checkoutAt($tenant, $user)->assertOk();
    $boot = bootJson($this->actingAs($user)->get('/home')->assertOk());
    expect($boot['poll'])->toBe('/pesanan/status')->and($boot['orders'])->toHaveCount(1);

    // ready for pickup: keep polling so the card can leave /home when it auto-completes
    Order::where('user_id', $user->id)->update(['status' => 'selesai']);
    $boot = bootJson($this->actingAs($user)->get('/home')->assertOk());
    expect($boot['poll'])->toBe('/pesanan/status')->and($boot['orders'])->toHaveCount(1);

    // completed: gone from the boot data, nothing left to wait for
    Order::where('user_id', $user->id)->update(['status' => 'diambil']);
    $boot = bootJson($this->actingAs($user)->get('/home')->assertOk());
    expect($boot['poll'] ?? null)->toBeNull()->and($boot['orders'])->toHaveCount(0);
});

test('toaster: satu region notifikasi dan satu announcer aria-live', function () {
    $html = $this->actingAs(makeUser())->get('/home')->assertOk()->getContent();
    expect(substr_count($html, 'id="live-status"'))->toBe(1);
    expect($html)->toContain('role="region" aria-label="Notifikasi"');
});

// ---------- /home ----------

test('home: kartu pesanan aktif hanya ada jika ada pesanan (selain itu empty state)', function () {
    $user = makeUser();
    $tenant = makeTenant();
    $this->actingAs($user)->get('/home')->assertOk()->assertDontSee('data-live-order', false)->assertSee('data-active-empty', false);

    checkoutAt($tenant, $user)->assertOk();
    $order = Order::where('user_id', $user->id)->first();
    $this->actingAs($user)->get('/home')->assertOk()
        ->assertSee('data-active-orders', false)
        ->assertSee('data-live-order="'.$order->id.'"', false)
        ->assertSee('data-status="pending"', false)
        ->assertSee('data-queue-number>'.$order->queue_number.'<', false);
});

test('home: pesanan dibatalkan, kemarin, dan milik orang lain tidak muncul di strip', function () {
    $user = makeUser();
    $tenant = makeTenant();
    checkoutAt($tenant, $user)->assertOk();
    Order::where('user_id', $user->id)->update(['status' => 'dibatalkan']);
    checkoutAt($tenant, makeUser())->assertOk();

    $this->actingAs($user)->get('/home')->assertOk()->assertDontSee('data-live-order', false)->assertSee('data-active-empty', false);
});

test('home: toko tutup diurutkan setelah toko buka (tanpa label), tiap kartu menautkan menu toko', function () {
    $closed = Tenant::create(['name' => 'AAA Tutup', 'slug' => 'aaa-tutup', 'is_active' => true, 'is_temporarily_closed' => true]);
    $open = Tenant::create(['name' => 'ZZZ Buka', 'slug' => 'zzz-buka', 'is_active' => true]);

    $this->actingAs(makeUser())->get('/home')->assertOk()
        ->assertSeeInOrder(['ZZZ Buka', 'AAA Tutup'])
        ->assertSee('order?tenant=zzz-buka', false)
        ->assertDontSee('data-tenant-closed', false);
});

test('home: nama depan di sapaan dan empty state tanpa toko', function () {
    $user = makeUser('user', ['name' => 'Budi Santoso']);
    $res = $this->actingAs($user)->get('/home')->assertOk()->assertSee('Belum ada toko');
    expect($res->getContent())->toMatch('/<h1[^>]*>\s*Selamat (pagi|siang|sore|malam), <span[^>]*>Budi<\/span>\s*<\/h1>/');
});

test('home: jumlah query tidak tumbuh dengan jumlah toko (tanpa N+1)', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs(makeUser())->get('/home')->assertOk();

        return count(DB::getQueryLog());
    };
    makeTenant();
    $few = $count();
    foreach (range(1, 6) as $_) {
        makeTenant();
    }

    expect($count())->toBe($few);
});
