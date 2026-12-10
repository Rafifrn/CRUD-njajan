<?php

use App\Livewire\AdminOrders;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Models\Minuman;
use App\Models\Order;
use App\Services\QueueNumber;
use App\Services\WalkInOrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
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

test('nomor antrian berurutan per tenant dalam sehari', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();

    foreach ([1, 2, 3] as $n) {
        qCheckout($user, [$p])->assertOk();
    }

    expect(Order::where('tenant_id', $t->id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2, 3])
        ->and(Order::first()->queue_date->toDateString())->toBe('2026-12-10');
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

test('urutan reset tepat pukul 00:00 WIB', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    $user = makeUser();

    Carbon::setTestNow('2026-12-10 23:59:00');
    qCheckout($user, [$p]);
    qCheckout($user, [$p]);
    Carbon::setTestNow('2026-12-11 00:00:00');
    qCheckout($user, [$p]);

    expect(Order::orderBy('id')->get()->map(fn ($o) => $o->queue_date->toDateString().'#'.$o->queue_number)->all())
        ->toBe(['2026-12-10#1', '2026-12-10#2', '2026-12-11#1']);
});

test('batas hari mengikuti WIB, bukan UTC', function () {
    // 2026-12-10 17:30 UTC = 2026-12-11 00:30 WIB
    Carbon::setTestNow(Carbon::parse('2026-12-10 17:30:00', 'UTC'));
    $t = makeTenant();
    qCheckout(makeUser(), [makeMakanan($t)]);

    expect(Order::first()->queue_date->toDateString())->toBe('2026-12-11');
});

test('pesanan dibatalkan tetap memegang nomornya', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    qCheckout(makeUser(), [$p]);
    Order::first()->changeStatus('dibatalkan', makeUser('admin'), 'salah pesan');
    qCheckout(makeUser(), [$p]);

    expect(Order::orderBy('id')->pluck('queue_number')->all())->toBe([1, 2]);
});

test('constraint unik menolak nomor ganda per tenant per hari', function () {
    $t = makeTenant();
    $p = makeMakanan($t);
    qCheckout(makeUser(), [$p]);
    $o = Order::first();

    expect(fn () => Order::create(['tenant_id' => $t->id, 'kode' => 'ORD-DUP', 'items' => [], 'total' => 1, 'status' => 'pending',
        'payment_status' => 'paid', 'order_date' => now(), 'queue_date' => $o->queue_date->toDateString(), 'queue_number' => 1]))
        ->toThrow(UniqueConstraintViolationException::class);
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

test('antrian tenant diurutkan menurut nomor dan menampilkannya', function () {
    $kasir = makeKasir();
    $p = makeMakanan($kasir->tenant);
    qCheckout(makeUser(), [$p]);
    qWalkIn($kasir);
    // simulate a clock-skewed older order_date on #2: queue order must still follow the number
    Order::where('queue_number', 2)->update(['order_date' => now()->subHour()]);

    Livewire::actingAs($kasir)->test(TenantOrders::class)
        ->assertSeeInOrder(['No. 1', 'No. 2'])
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
