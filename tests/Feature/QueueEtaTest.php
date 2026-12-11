<?php

use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Livewire\TenantProducts;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Support\QueueEta;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta'));
});

/** An order of $tenant with one item per entry of $preps (minutes). Walk-in when $user is null. */
function etaOrder(?Tenant $tenant, string $status, int $queue, array $preps, $user = null): Order
{
    $tenant ??= makeTenant();
    $order = Order::create([
        'user_id' => $user?->id, 'tenant_id' => $tenant->id, 'kode' => 'ORD-'.Str::upper(Str::random(8)),
        'payment_group' => 'G-'.Str::random(8), 'items' => [], 'total' => 10000, 'status' => 'pending', 'payment_status' => 'paid',
        'order_date' => now(), 'queue_date' => today(), 'queue_number' => $queue,
        'source' => $user ? 'online' : 'walk_in', 'customer_name' => $user ? null : 'Tamu',
    ]);
    foreach ($preps as $i => $m) {
        OrderItem::create(['order_id' => $order->id, 'product_type' => 'makanan', 'product_id' => 1, 'name' => "Item $i", 'price' => 10000, 'qty' => 1, 'subtotal' => 10000, 'prep_minutes' => $m]);
    }
    if ($status !== 'pending') {
        $order->update(['status' => $status]); // through the hook, so processing_at is stamped like production
    }

    return $order->fresh();
}

function etaOf(Order $o): ?int
{
    $orders = Order::with('orderItems')->where('tenant_id', $o->tenant_id)->get();
    QueueEta::attach($orders, ['pending', 'diproses']); // pending too, so the rule can be checked before an order starts

    return $orders->firstWhere('id', $o->id)->eta_minutes;
}

// --- processing_at (the hook) -------------------------------------------------

test('processing_at is stamped on diproses, kept when ready, cleared when moved back', function () {
    $o = etaOrder(null, 'pending', 1, [10]);
    expect($o->processing_at)->toBeNull();

    $o->update(['status' => 'diproses']);
    expect($o->fresh()->processing_at->equalTo(now()))->toBeTrue();

    $this->travel(5)->minutes();
    $o->update(['status' => 'selesai']);
    expect($o->fresh()->processing_at)->not->toBeNull();

    $o->update(['status' => 'pending']);
    expect($o->fresh()->processing_at)->toBeNull();
});

// --- the ETA rule ---------------------------------------------------------------

test("Big Boss's example: A (10 min, diproses) then B (5 min, pending) -> B waits 15; four minutes later 11", function () {
    $t = makeTenant();
    $a = etaOrder($t, 'diproses', 1, [10], makeUser());
    $b = etaOrder($t, 'pending', 2, [5], makeUser());

    expect(etaOf($a))->toBe(10);
    expect(etaOf($b))->toBe(15); // A 10 + B 5

    $this->travel(4)->minutes();
    expect(etaOf($a))->toBe(6)->and(etaOf($b))->toBe(11); // A has 6 left, B 5
});

test('an order overdue for its prep time keeps a minimum of one minute ("Sebentar lagi")', function () {
    $a = etaOrder(null, 'diproses', 1, [10]);
    $this->travel(45)->minutes();

    expect(etaOf($a))->toBe(1)->and(QueueEta::label(1))->toBe('Sebentar lagi');
    expect(QueueEta::label(15))->toBe('Estimasi siap ± 15 menit')->and(QueueEta::label(null))->toBeNull();
});

test('an order lasts as long as its slowest item (items are prepared together)', function () {
    $o = etaOrder(null, 'diproses', 1, [3, 12, 7]);
    expect(QueueEta::duration($o->load('orderItems')))->toBe(12)->and(etaOf($o))->toBe(12);
});

test('legacy items without prep_minutes fall back to njajan.default_prep_minutes', function () {
    config(['njajan.default_prep_minutes' => 9]);
    $o = etaOrder(null, 'diproses', 1, [null]);
    expect(etaOf($o))->toBe(9);
});

test('queues are per tenant: another tenant\'s orders never add to the wait', function () {
    $a = makeTenant();
    $b = makeTenant();
    etaOrder($b, 'diproses', 1, [30]);
    $mine = etaOrder($a, 'diproses', 2, [5]); // queue number 2, but tenant A has nobody ahead

    expect(etaOf($mine))->toBe(5);
});

test('walk-in orders share the queue; only orders ahead, only unfinished, only today count', function () {
    $t = makeTenant();
    etaOrder($t, 'diproses', 1, [8]);                      // walk-in, ahead
    etaOrder($t, 'selesai', 2, [20], makeUser());          // ready: not waiting anymore
    etaOrder($t, 'dibatalkan', 3, [20], makeUser());        // cancelled
    $old = etaOrder($t, 'pending', 4, [20], makeUser());
    $old->forceFill(['queue_date' => today()->subDay()])->save(); // yesterday's leftover
    $mine = etaOrder($t, 'diproses', 5, [4], makeUser());
    etaOrder($t, 'pending', 6, [50], makeUser());           // behind me

    expect(etaOf($mine))->toBe(8 + 4);
});

test('the ETA is capped at 180 minutes', function () {
    $t = makeTenant();
    foreach (range(1, 5) as $q) {
        etaOrder($t, 'pending', $q, [120]);
    }
    $mine = etaOrder($t, 'diproses', 6, [120]);

    expect(etaOf($mine))->toBe(180);
});

// --- where it is shown ----------------------------------------------------------

test('customers see the ETA only while diproses (home, /pesanan, status payload)', function () {
    $u = makeUser();
    $t = makeTenant();
    $o = etaOrder($t, 'pending', 1, [10], $u);

    $show = function () use ($u) {
        return [
            'pesanan' => $this->actingAs($u)->get('/pesanan')->getContent(),
            'home' => $this->actingAs($u)->get('/home')->getContent(),
            'row' => collect($this->actingAs($u)->getJson('/pesanan/status')->json('orders'))->first(),
        ];
    };

    foreach (['pending', 'selesai', 'dibatalkan'] as $status) {
        $o->forceFill(['status' => $status, 'ready_at' => $status === 'selesai' ? now() : null])->save();
        $r = $show();
        expect($r['pesanan'])->not->toContain('Estimasi siap')->and($r['row']['eta'])->toBeNull();
    }

    $o->forceFill(['status' => 'diproses', 'ready_at' => null, 'processing_at' => now()])->save();
    $r = $show();
    expect($r['pesanan'])->toContain('Estimasi siap ± 10 menit')
        ->and($r['home'])->toContain('Estimasi siap ± 10 menit')
        ->and($r['row']['eta'])->toBe('Estimasi siap ± 10 menit');

    $this->travel(4)->minutes();
    expect($show()['row']['eta'])->toBe('Estimasi siap ± 6 menit'); // recomputed server-side on every poll
});

test('the tenant queue shows "± N mnt" on diproses cards', function () {
    $t = makeTenant();
    etaOrder($t, 'diproses', 1, [10], makeUser());
    etaOrder($t, 'diproses', 2, [5], makeUser());
    etaOrder($t, 'pending', 3, [5], makeUser());

    Livewire::actingAs(makeKasir($t))->test(TenantOrders::class)->assertSeeText('± 10 mnt')->assertSeeText('± 15 mnt');
});

test('ETA lookup costs a constant number of queries, however many orders', function () {
    $u = makeUser();
    $t = makeTenant();
    $t2 = makeTenant();
    foreach (range(1, 12) as $q) {
        etaOrder($q % 2 ? $t : $t2, 'diproses', $q, [5, 9], $u);
    }
    $orders = Order::where('user_id', $u->id)->get();

    DB::enableQueryLog();
    QueueEta::attach($orders);
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($n)->toBeLessThanOrEqual(2);
});

// --- prep_minutes input & snapshot --------------------------------------------------

test('the product form requires "Estimasi waktu siap" 1–120 and saves it', function () {
    $t = makeTenant();
    $form = fn () => Livewire::actingAs(makeKasir($t))->test(TenantProducts::class)->call('create')
        ->set('name', 'Mie Ayam')->set('price', '15000')->set('calories', '400');

    $form()->call('save')->assertHasErrors(['prepMinutes' => 'required']);
    foreach (['0', '121', 'abc', '1.5'] as $bad) {
        $form()->set('prepMinutes', $bad)->call('save')->assertHasErrors(['prepMinutes']);
    }
    foreach (['1', '120'] as $ok) {
        $f = $form()->set('name', "Mie $ok")->set('prepMinutes', $ok)->call('save')->assertHasNoErrors();
    }
    expect(Makanan::where('name', 'Mie 120')->value('prep_minutes'))->toBe(120);
});

test('quick add requires the prep time too', function () {
    $t = makeTenant();
    $c = Livewire::actingAs(makeKasir($t))->test(TenantProducts::class);
    makeMakanan($t); // quick add only renders once the tenant has a menu

    $c->set('qaName', 'Es Jeruk')->set('qaPrice', '7000')->set('qaCalories', '90')->set('qaCategory', 'minuman')->call('quickAdd')
        ->assertHasErrors(['qaPrepMinutes' => 'required']);
    $c->set('qaPrepMinutes', '3')->call('quickAdd')->assertHasNoErrors();
    expect(Minuman::where('name', 'Es Jeruk')->value('prep_minutes'))->toBe(3);
});

test('editing a legacy item (null prep) forces the tenant to fill it in', function () {
    $t = makeTenant();
    $p = makeMakanan($t, ['calories' => 100, 'prep_minutes' => null]);
    Livewire::actingAs(makeKasir($t))->test(TenantProducts::class)->call('edit', 'makanan', $p->id)
        ->assertSet('prepMinutes', '')->call('save')->assertHasErrors(['prepMinutes' => 'required']);
});

test('checkout snapshots prep_minutes on the order item (menu edits do not change a running ETA); legacy uses the default', function () {
    $t = makeTenant();
    $slow = makeMakanan($t, ['prep_minutes' => 14]);
    $legacy = makeMinuman($t, ['prep_minutes' => null]);
    $u = makeUser();

    $this->actingAs($u)->postJson('/checkout', ['items' => [
        ['product_type' => 'makanan', 'id' => $slow->id, 'qty' => 1],
        ['product_type' => 'minuman', 'id' => $legacy->id, 'qty' => 1],
    ]])->assertOk();
    $slow->update(['prep_minutes' => 2]);

    $items = OrderItem::orderBy('id')->get();
    expect($items->pluck('prep_minutes')->all())->toBe([14, 10]);
});

test('kasir (walk-in) orders snapshot prep_minutes as well', function () {
    $t = makeTenant();
    $nasi = makeMakanan($t, ['prep_minutes' => 6]);
    Livewire::actingAs(makeKasir($t))->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]])
        ->set('method', 'cash')->set('cashReceived', 20000)->call('pay')->assertHasNoErrors();

    expect(OrderItem::sole()->prep_minutes)->toBe(6);
});
