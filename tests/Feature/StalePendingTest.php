<?php

use App\Livewire\TenantOrders;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Services\QueueNumber;
use App\Support\QueueEta;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

// "Tertunda": a pending order created before today (Asia/Jakarta) – see GLOSSARY.md and docs/adr/0002, 0003.

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-12-11 10:00:00', 'Asia/Jakarta')));

/** An order created at $createdAt; $prep is the item snapshot (null = legacy row). */
function stOrder(Tenant $t, string $status, int $queue, ?int $prep, string $createdAt = 'now', array $item = []): Order
{
    $at = Carbon::parse($createdAt, 'Asia/Jakarta');
    $order = (new Order)->forceFill([
        'user_id' => makeUser()->id, 'tenant_id' => $t->id, 'kode' => 'ORD-'.Str::upper(Str::random(8)),
        'payment_group' => 'G-'.Str::random(8), 'items' => [], 'total' => 10000, 'status' => 'pending', 'payment_status' => 'paid',
        'order_date' => $at, 'queue_date' => $at->toDateString(), 'queue_number' => $queue, 'source' => 'online',
        'created_at' => $at, 'updated_at' => $at,
    ]);
    $order->save();
    OrderItem::create($item + ['order_id' => $order->id, 'product_type' => 'makanan', 'product_id' => 999999, 'name' => 'Item', 'price' => 10000, 'qty' => 1, 'subtotal' => 10000, 'prep_minutes' => $prep]);
    if ($status !== 'pending') {
        $order->update(['status' => $status]);
    }

    return $order->fresh();
}

function stEta(Order $o): ?int
{
    $orders = Order::with('orderItems')->where('tenant_id', $o->tenant_id)->get();
    QueueEta::attach($orders, ['pending', 'diproses']);

    return $orders->firstWhere('id', $o->id)->eta_seconds;
}

test("Big Boss's case: yesterday's unprocessed pending order no longer inflates today's countdown (3 min, not 13)", function () {
    $t = makeTenant();
    stOrder($t, 'pending', 2, null, '2026-12-10 20:24:00'); // legacy snapshot NULL -> would count 10 min
    $mine = stOrder($t, 'diproses', 3, 3);

    expect(stEta($mine))->toBe(180);
});

test('a pending order from today still waits ahead of you (only yesterday is Tertunda)', function () {
    $t = makeTenant();
    stOrder($t, 'pending', 1, 10, '2026-12-11 00:00:00');
    $mine = stOrder($t, 'diproses', 2, 3);

    expect(stEta($mine))->toBe(780);
});

test('a Tertunda order that is processed rejoins the queue ahead of later arrivals', function () {
    $t = makeTenant();
    $old = stOrder($t, 'pending', 2, 5, '2026-12-10 20:24:00');
    $mine = stOrder($t, 'diproses', 3, 3);
    expect(stEta($mine))->toBe(180);

    $old->update(['status' => 'diproses']); // processing_at = now (today)
    expect(stEta($mine))->toBe(480); // 5 + 3
});

test('a Tertunda order frees its queue number: only stale -> next is 1', function () {
    $t = makeTenant();
    stOrder($t, 'pending', 2, 5, '2026-12-10 20:24:00');

    expect(QueueNumber::next($t->id)['number'])->toBe(1);
});

test("a Tertunda order does not hold its number while today's orders do", function () {
    $t = makeTenant();
    stOrder($t, 'pending', 7, 5, '2026-12-10 20:24:00');
    stOrder($t, 'diproses', 1, 5);

    expect(QueueNumber::next($t->id)['number'])->toBe(2);
});

test('a diproses order from yesterday is not Tertunda: it keeps its number and its place', function () {
    $t = makeTenant();
    stOrder($t, 'diproses', 4, 5, '2026-12-10 20:24:00');

    expect(QueueNumber::next($t->id)['number'])->toBe(5);
});

test('midnight boundary (Asia/Jakarta): 23:59 pending is queueing, at 00:00 it is Tertunda', function () {
    $t = makeTenant();
    $this->travelTo(Carbon::parse('2026-12-10 23:59:00', 'Asia/Jakarta'));
    $o = stOrder($t, 'pending', 3, 5);
    expect(Order::queueing()->whereKey($o->id)->exists())->toBeTrue()->and($o->isStale())->toBeFalse();

    $this->travelTo(Carbon::parse('2026-12-11 00:00:00', 'Asia/Jakarta'));
    expect(Order::queueing()->whereKey($o->id)->exists())->toBeFalse()->and($o->fresh()->isStale())->toBeTrue()
        ->and(QueueNumber::next($t->id)['number'])->toBe(1);
});

test('queueing() leaves ready orders and everything else active() has, minus stale pending', function () {
    $t = makeTenant();
    $ready = stOrder($t, 'selesai', 1, 5, '2026-12-10 20:00:00'); // ready from yesterday still waiting for pickup
    $stale = stOrder($t, 'pending', 2, 5, '2026-12-10 20:24:00');
    $today = stOrder($t, 'pending', 3, 5);

    expect(Order::queueing()->pluck('id')->sort()->values()->all())->toBe([$ready->id, $today->id])
        ->and(Order::active()->count())->toBe(3)
        ->and($stale->isStale())->toBeTrue()->and($today->isStale())->toBeFalse();
});

test('tenant queue shows the stale order with "Tertunda sejak kemarin" and it can still be processed', function () {
    $t = makeTenant();
    $old = stOrder($t, 'pending', 2, null, '2026-12-10 20:24:00');
    stOrder($t, 'diproses', 3, 3);

    Livewire::actingAs(makeKasir($t))->test(TenantOrders::class)
        ->assertSee('Tertunda sejak kemarin')
        ->assertSeeHtml('data-stale-pending')
        ->assertSee('Aktif (2)')
        ->call('updateStatus', $old->id, 'diproses');

    expect($old->fresh()->status)->toBe('diproses');
});

test('older than yesterday reads "Tertunda sejak 8 Des"; a pending order from today has no label', function () {
    $t = makeTenant();
    stOrder($t, 'pending', 1, 5, '2026-12-08 12:00:00');
    $kasir = makeKasir($t);

    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertSee('Tertunda sejak 8 Des')->assertDontSee('Tertunda sejak kemarin');

    Order::query()->delete();
    stOrder($t, 'pending', 1, 5);
    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertDontSee('Tertunda')->assertSeeHtml('data-primary-action="proses"');
});

test('another tenant never sees the stale order', function () {
    $t = makeTenant();
    stOrder($t, 'pending', 2, 5, '2026-12-10 20:24:00');

    Livewire::actingAs(makeKasir(makeTenant()))->test(TenantOrders::class)->assertDontSee('Tertunda');
});

// --- legacy NULL prep snapshot ----------------------------------------------

test('NULL snapshot falls back to the CURRENT product prep time, then to the config default', function () {
    $t = makeTenant();
    $p = makeMakanan($t, ['prep_minutes' => 4]);
    $withProduct = stOrder($t, 'diproses', 1, null, 'now', ['product_id' => $p->id]);
    expect(stEta($withProduct))->toBe(240);

    $gone = stOrder(makeTenant(), 'diproses', 1, null); // product 999999 does not exist
    expect(stEta($gone))->toBe(600);

    $noPrep = makeMakanan($t, ['prep_minutes' => null]);
    expect(stEta(stOrder(makeTenant(), 'diproses', 1, null, 'now', ['product_id' => $noPrep->id])))->toBe(600);
});

test('a snapshot wins over the current product prep time; minuman is looked up in its own table', function () {
    $t = makeTenant();
    $p = makeMakanan($t, ['prep_minutes' => 4]);
    expect(stEta(stOrder($t, 'diproses', 1, 7, 'now', ['product_id' => $p->id])))->toBe(420);

    $m = makeMinuman($t, ['prep_minutes' => 2]);
    expect(stEta(stOrder(makeTenant(), 'diproses', 1, null, 'now', ['product_type' => 'minuman', 'product_id' => $m->id])))->toBe(120);
});

test('the product fallback does not add a query per order (no N+1)', function () {
    $t = makeTenant();
    $p = makeMakanan($t, ['prep_minutes' => 4]);
    $count = function () use ($t) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $orders = Order::where('tenant_id', $t->id)->get();
        QueueEta::attach($orders);

        return count(DB::getQueryLog());
    };
    stOrder($t, 'diproses', 1, null, 'now', ['product_id' => $p->id]);
    $few = $count();
    foreach (range(2, 8) as $q) {
        stOrder($t, 'diproses', $q, null, 'now', ['product_id' => $p->id]);
    }

    expect($count())->toBe($few);
});

test('a legacy pending row without created_at is not Tertunda and stays in the queue', function () {
    $t = makeTenant();
    $o = stOrder($t, 'pending', 4, 5);
    DB::table('orders')->where('id', $o->id)->update(['created_at' => null]);

    expect(Order::queueing()->whereKey($o->id)->exists())->toBeTrue()->and($o->fresh()->isStale())->toBeFalse()
        ->and(QueueNumber::next($t->id)['number'])->toBe(5);
});
