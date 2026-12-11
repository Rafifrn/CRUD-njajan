<?php

use App\Livewire\AdminOrders;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\QueueNumber;
use App\Services\WalkInOrderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function qCheckout($user, array $products)
{
    return test()->actingAs($user)->postJson('/checkout', ['items' => array_map(
        fn ($p) => ['product_type' => $p instanceof Minuman ? 'minuman' : 'makanan', 'id' => $p->id, 'qty' => 1],
        $products,
    )]);
}

function qWalkIn($kasir)
{
    $p = $kasir->tenant->makanans()->first() ?? makeMakanan($kasir->tenant);

    return app(WalkInOrderService::class)->create($kasir, [['type' => 'makanan', 'id' => $p->id, 'qty' => 1]], null, null, 'qris_static', null, (string) Str::uuid());
}

beforeEach(fn () => Carbon::setTestNow('2026-12-10 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** Number of the next order's queue for a tenant, as the app would hand it out. */
function qNext(Tenant $t): int
{
    return QueueNumber::next($t->id)['number'];
}

function qPlace($user, $product): Order
{
    qCheckout($user, [$product])->assertOk();

    return Order::latest('id')->first();
}

test('nomor antrian berurutan per tenant', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();

    foreach ([1, 2, 3] as $n) {
        qCheckout($user, [$p])->assertOk();
    }

    expect(Order::where('tenant_id', $t->id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2, 3])
        ->and(Order::first()->queue_date->toDateString())->toBe('2026-12-10');
});

test('contoh Big Boss: A=1 B=2 C=3, A selesai, D=4; semua selesai, E=1', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();

    [$a, $b, $c] = [qPlace($user, $p), qPlace($user, $p), qPlace($user, $p)];
    expect([$a->queue_number, $b->queue_number, $c->queue_number])->toBe([1, 2, 3]);

    $a->changeStatus('diambil', null);
    $d = qPlace($user, $p);
    expect($d->queue_number)->toBe(4); // terbesar yang aktif (3) + 1, bukan 'yang kosong'

    foreach ([$b, $c, $d] as $o) {
        $o->changeStatus('diambil', null);
    }
    expect(qPlace($user, $p)->queue_number)->toBe(1); // tidak ada pesanan aktif: mulai lagi dari 1
});

test('nomor pesanan tidak berubah setelah dibuat', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();
    [$a, $b] = [qPlace($user, $p), qPlace($user, $p)];

    $a->changeStatus('diambil', null);
    $b->changeStatus('diproses', null);

    expect($a->fresh()->queue_number)->toBe(1)->and($b->fresh()->queue_number)->toBe(2);
});

test('pesanan dibatalkan melepas nomornya', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();
    [$a, $b] = [qPlace($user, $p), qPlace($user, $p)];

    $b->changeStatus('dibatalkan', makeUser('admin'), 'salah pesan'); // 2 batal, 1 masih aktif
    expect(qNext($t))->toBe(2);

    $a->changeStatus('dibatalkan', makeUser('admin'), 'salah pesan');
    expect(qNext($t))->toBe(1);
});

test('siap diambil masih menahan nomor sampai diambil atau kedaluwarsa', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();
    $a = qPlace($user, $p);
    $b = qPlace($user, $p);
    $a->changeStatus('diambil', null);
    $b->changeStatus('selesai', null); // Siap diambil, ready_at = sekarang
    expect(qNext($t))->toBe(3);

    // scheduler belum jalan, tetapi jendela 60 menit sudah lewat: dibaca sebagai selesai, nomor bebas
    Carbon::setTestNow(now()->addMinutes(61));
    expect(Order::find($b->id)->status)->toBe('selesai')->and(qNext($t))->toBe(1);
});

test('dua tenant berjalan sendiri-sendiri', function () {
    [$a, $b] = [makeTenant(), makeTenant()];
    [$pa, $pb] = [makeMakanan($a), makeMakanan($b)];
    $user = makeUser();
    qPlace($user, $pa);
    $a2 = qPlace($user, $pa);
    $a2->changeStatus('diambil', null);

    expect(qNext($a))->toBe(2)->and(qNext($b))->toBe(1);
    expect(qPlace($user, $pb)->queue_number)->toBe(1);
});

test('lintas tengah malam: pesanan aktif tetap menahan nomornya, tidak ada reset harian', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();

    Carbon::setTestNow('2026-12-10 23:59:00');
    $late = qPlace($user, $p);
    $late->changeStatus('diproses', null); // started before midnight; a still-Menunggu order is Tertunda after it (StalePendingTest)
    Carbon::setTestNow('2026-12-11 00:00:00');
    $after = qPlace($user, $p);

    expect([$late->queue_number, $after->queue_number])->toBe([1, 2])
        ->and($after->queue_date->toDateString())->toBe('2026-12-11'); // queue_date tetap dicatat sebagai riwayat

    $late->changeStatus('diambil', null);
    $after->changeStatus('diambil', null);
    expect(qPlace($user, $p)->queue_number)->toBe(1);
});

test('batas hari WIB hanya memengaruhi queue_date (riwayat), bukan nomor', function () {
    // 2026-12-10 17:30 UTC = 2026-12-11 00:30 WIB
    Carbon::setTestNow(Carbon::parse('2026-12-10 17:30:00', 'UTC'));
    $t = makeTenant();
    qCheckout(makeUser(), [makeMakanan($t)]);

    expect(Order::first()->queue_date->toDateString())->toBe('2026-12-11');
});

test('nomor yang sama boleh muncul lagi di hari yang sama (indeks unik lama sudah dihapus)', function () {
    $t = makeTenant();
    $row = fn (string $kode) => ['tenant_id' => $t->id, 'kode' => $kode, 'items' => [], 'total' => 1, 'status' => 'diambil',
        'payment_status' => 'paid', 'order_date' => now(), 'queue_date' => '2026-12-10', 'queue_number' => 1];

    Order::create($row('ORD-ONE'));
    Order::create($row('ORD-TWO'));

    expect(Order::where('tenant_id', $t->id)->where('queue_number', 1)->count())->toBe(2);
});

test('penomoran terjadi di dalam transaksi setelah baris tenant dikunci (kunci tenant = satu-satunya mekanisme)', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $log = [];
    DB::listen(function ($q) use (&$log) {
        // grammar-agnostic: sqlite quotes identifiers with "…", MySQL with `…`
        $sql = str_replace(['"', '`'], '', strtolower($q->sql));
        if (str_contains($sql, 'from tenants') && str_contains($sql, 'select')) {
            $log[] = ['tenant', DB::transactionLevel()];
        }
        if (str_contains($sql, 'max(queue_number)')) {
            $log[] = ['max', DB::transactionLevel()];
        }
    });

    qCheckout(makeUser(), [$p])->assertOk();

    $kinds = array_column($log, 0);
    expect(array_search('tenant', $kinds))->toBeLessThan(array_search('max', $kinds))
        ->and(collect($log)->where(0, 'max')->every(fn ($e) => $e[1] >= 1))->toBeTrue();
});

test('dua pesanan berurutan untuk tenant yang sama tidak pernah mendapat nomor ganda (simulasi serial dari dua request)', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $u1 = makeUser();
    $u2 = makeUser();

    $numbers = [];
    foreach (range(1, 6) as $i) {
        $numbers[] = qPlace($i % 2 ? $u1 : $u2, $p)->queue_number;
        if ($i === 3) { // tengah jalan satu pesanan selesai
            Order::where('queue_number', 1)->first()->changeStatus('diambil', null);
        }
    }

    expect($numbers)->toBe([1, 2, 3, 4, 5, 6])
        ->and(Order::active()->pluck('queue_number')->duplicates()->all())->toBe([]);
});

test('tenant berbeda punya urutan sendiri-sendiri', function () {
    [$a, $b] = [makeTenant(), makeTenant()];
    $pa = makeMakanan($a);
    $pb = makeMakanan($b);
    $user = makeUser();

    qCheckout($user, [$pa]);
    qCheckout($user, [$pa]);
    qCheckout($user, [$pb]);

    expect(Order::where('tenant_id', $a->id)->pluck('queue_number')->all())->toBe([1, 2])
        ->and(Order::where('tenant_id', $b->id)->pluck('queue_number')->all())->toBe([1]);
});

test('checkout multi-tenant memberi satu nomor per tenant', function () {
    [$a, $b] = [makeTenant(), makeTenant()];
    $user = makeUser();
    qCheckout($user, [makeMakanan($a)]); // a: 1

    $res = qCheckout($user, [makeMakanan($a), makeMinuman($b)])->assertOk();

    expect(Order::where('tenant_id', $a->id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2])
        ->and(Order::where('tenant_id', $b->id)->pluck('queue_number')->all())->toBe([1])
        ->and(collect($res->json('orders'))->pluck('queue_number')->sort()->values()->all())->toBe([1, 2]);
});

test('walk-in dan online berbagi satu urutan', function () {
    $kasir = makeKasir();
    $p = makeMakanan($kasir->tenant);

    qCheckout(makeUser(), [$p]);
    $walk = qWalkIn($kasir);
    qCheckout(makeUser(), [$p]);

    expect($walk->queue_number)->toBe(2)
        ->and(Order::where('tenant_id', $kasir->tenant_id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2, 3]);
});

test('pesanan lama tanpa nomor tidak bentrok dan nomor baru mulai dari 1', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    foreach (['A', 'B'] as $k) {
        Order::create(['tenant_id' => $t->id, 'kode' => 'ORD-OLD'.$k, 'items' => [], 'total' => 1, 'status' => 'selesai', 'payment_status' => 'paid', 'order_date' => now()]);
    }
    qCheckout(makeUser(), [$p]);

    expect(Order::whereNotNull('queue_number')->value('queue_number'))->toBe(1)
        ->and(QueueNumber::next($t->id))->toBe(['date' => '2026-12-10', 'number' => 2]);
});

test('nomor tampil di kartu pesanan user, riwayat, struk, dan sukses pembayaran', function () {
    $t = makeTenant();
    $user = makeUser();
    qCheckout($user, [makeMakanan($t)]);
    $order = Order::first();

    $card = $this->actingAs($user)->get('/pesanan')->assertOk()
        ->assertSee('data-order-id="'.$order->id.'"', false)
        ->assertSee('data-queue-number', false)->assertSee('No. 1');
    $this->actingAs($user)->get('/history')->assertSee('No. 1');
    $this->actingAs($user)->get('/struk/'.$order->payment_group)->assertSee('No. 1');
    $this->actingAs($user)->get('/payment/'.$order->payment_group.'/success')->assertSee('No. 1');
});

test('pesanan lama tanpa nomor tidak menampilkan label nomor', function () {
    $t = makeTenant();
    $user = makeUser();
    Order::create(['user_id' => $user->id, 'tenant_id' => $t->id, 'kode' => 'ORD-LEGACY1', 'items' => [], 'total' => 1, 'status' => 'pending', 'payment_status' => 'paid', 'order_date' => now()]);

    $this->actingAs($user)->get('/pesanan')->assertOk()->assertSee('ORD-LEGACY1')->assertDontSee('data-queue-number', false);
});

test('antrian tenant diurutkan menurut kedatangan (created_at, id) dan menampilkan nomornya', function () {
    $kasir = makeKasir();
    $p = makeMakanan($kasir->tenant);
    qCheckout(makeUser(), [$p]);
    qWalkIn($kasir);
    // nomor bisa sama/berulang: urutan antrian mengikuti kedatangan, bukan nomor
    Order::where('queue_number', 1)->update(['queue_number' => 9, 'created_at' => now()->subMinutes(5)]);
    Order::where('queue_number', 2)->update(['queue_number' => 9, 'created_at' => now()->subMinutes(10)]);

    Livewire::actingAs($kasir)->test(TenantOrders::class)
        ->assertSeeInOrder([Order::where('created_at', now()->subMinutes(10))->value('kode'), Order::where('created_at', now()->subMinutes(5))->value('kode')])
        ->assertSeeHtml('data-queue-number');
});

test('kasir: layar sukses dan struk 58mm menampilkan nomor antrian', function () {
    $kasir = makeKasir();
    $p = makeMakanan($kasir->tenant);

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->set('method', 'qris_static')->set('qrisConfirmed', true)
        ->call('pay')->assertSee('No. 1');

    $this->actingAs($kasir)->get('/tenant/kasir/struk/'.Order::first()->kode)->assertSee('No. 1');
});

test('admin melihat nomor antrian di daftar dan detail', function () {
    $t = makeTenant();
    qCheckout(makeUser(), [makeMakanan($t)]);

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)
        ->assertSee('No. 1')
        ->call('showDetail', Order::first()->id)->assertSee('No. 1');
});
