<?php

use App\Livewire\AdminOrders;
use App\Livewire\TenantOrders;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\RevenueReport;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-10-01']);
});

/** An online order of $user at $tenant, paid, with one item. */
function acOrder($user, ?Tenant $tenant, string $status, array $attrs = []): Order
{
    $tenant ??= makeTenant();
    $group = 'GRP-'.Str::upper(Str::random(10));
    Payment::create(['group_code' => $group, 'status' => 'paid', 'amount' => 15000, 'method' => 'xendit_bypass']);
    $order = Order::create($attrs + [
        'user_id' => $user->id, 'tenant_id' => $tenant->id, 'kode' => 'ORD-'.Str::upper(Str::random(8)),
        'payment_group' => $group, 'items' => [], 'total' => 15000, 'status' => $status, 'payment_status' => 'paid',
        'order_date' => now(), 'source' => 'online', 'queue_date' => today(), 'queue_number' => random_int(1, 999),
    ]);
    OrderItem::create(['order_id' => $order->id, 'product_type' => 'makanan', 'product_id' => 1,
        'name' => 'Nasi Goreng', 'price' => 15000, 'qty' => 1, 'subtotal' => 15000]);

    return $order;
}

/** An order that became ready $minutes ago. */
function readyAgo($user, int $minutes, ?Tenant $tenant = null): Order
{
    $o = acOrder($user, $tenant, 'selesai');
    $o->forceFill(['ready_at' => now()->subMinutes($minutes)])->saveQuietly();

    return $o->fresh();
}

// --- ready_at lifecycle (one place: Order saving hook) ---------------------------------

test('transition to selesai sets ready_at on every path; moving back clears it', function () {
    $o = acOrder(makeUser(), null, 'diproses');
    expect($o->ready_at)->toBeNull();

    $o->changeStatus('selesai', null);
    expect($o->fresh()->ready_at->toIso8601String())->toBe(now()->toIso8601String());

    $this->travel(5)->minutes();
    $o->update(['status' => 'selesai', 'payment_status' => 'paid']); // no transition: ready_at untouched
    expect($o->fresh()->ready_at->toIso8601String())->not->toBe(now()->toIso8601String());

    $o->changeStatus('diproses', null);
    expect($o->fresh()->ready_at)->toBeNull();
});

test('creating an order directly as selesai also stamps ready_at; diambil keeps ready_at and stamps completed_at', function () {
    $o = acOrder(makeUser(), null, 'selesai');
    expect($o->ready_at)->not->toBeNull();

    $o->changeStatus('diambil', null);
    $o = $o->fresh();
    expect($o->ready_at)->not->toBeNull()->and($o->completed_at->toIso8601String())->toBe(now()->toIso8601String());
});

test('tenant, admin component and admin controller all stamp ready_at', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $o1 = acOrder(makeUser(), $tenant, 'diproses');
    Livewire::actingAs($kasir)->test(TenantOrders::class)->call('updateStatus', $o1->id, 'selesai');

    $o2 = acOrder(makeUser(), $tenant, 'diproses');
    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)->call('updateStatus', $o2->id, 'selesai');

    $o3 = acOrder(makeUser(), $tenant, 'diproses');
    $this->actingAs(makeUser('admin'))->patch(route('admin.orders.updateStatus', $o3->id), ['status' => 'selesai'])->assertRedirect();

    foreach ([$o1, $o2, $o3] as $o) {
        expect($o->fresh()->status)->toBe('selesai')->and($o->fresh()->ready_at)->not->toBeNull();
    }
});

// --- orders:complete-ready ----------------------------------------------------------------

test('command completes only selesai orders ready for 60 minutes or more (59:59 vs 60:00)', function () {
    $u = makeUser();
    $edge = acOrder($u, null, 'selesai', ['ready_at' => now()->subMinutes(60)]);
    $almost = acOrder($u, null, 'selesai', ['ready_at' => now()->subMinutes(60)->addSecond()]);
    $old = acOrder($u, null, 'selesai', ['ready_at' => now()->subHours(5)]);
    $pending = acOrder($u, null, 'pending');
    $cancelled = acOrder($u, null, 'dibatalkan');

    $this->artisan('orders:complete-ready')->assertSuccessful();

    expect($edge->fresh()->status)->toBe('diambil')
        ->and($old->fresh()->status)->toBe('diambil')
        ->and($almost->fresh()->status)->toBe('selesai')
        ->and($pending->fresh()->status)->toBe('pending')
        ->and($cancelled->fresh()->status)->toBe('dibatalkan');
});

test('command sets completed_at = ready_at + 60 min, writes an audit row, and is idempotent', function () {
    $o = readyAgo(makeUser(), 90);
    $readyAt = $o->ready_at->copy();

    $this->artisan('orders:complete-ready')->expectsOutputToContain('1')->assertSuccessful();
    $this->artisan('orders:complete-ready')->expectsOutputToContain('0')->assertSuccessful();

    $o = $o->fresh();
    expect($o->completed_at->toIso8601String())->toBe($readyAt->addMinutes(60)->toIso8601String());
    $logs = OrderStatusLog::where('order_id', $o->id)->where('to_status', 'diambil')->get();
    expect($logs)->toHaveCount(1)->and($logs->first()->from_status)->toBe('selesai')->and($logs->first()->by_user_id)->toBeNull();
});

test('window is configurable (njajan.auto_complete_minutes)', function () {
    $o = readyAgo(makeUser(), 20);
    config(['njajan.auto_complete_minutes' => 15]);

    $this->artisan('orders:complete-ready')->assertSuccessful();

    expect($o->fresh()->status)->toBe('diambil');
});

test('the command is scheduled every minute without overlapping on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'orders:complete-ready'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});

// --- read-time correctness (no command run) -------------------------------------------------

test('scopes: expired selesai counts as completed, not active', function () {
    $u = makeUser();
    $fresh = readyAgo($u, 59);
    $expired = readyAgo($u, 61);
    $picked = acOrder($u, null, 'diambil');
    $cooking = acOrder($u, null, 'diproses');

    expect(Order::active()->pluck('id')->sort()->values()->all())->toBe(collect([$fresh, $cooking])->pluck('id')->sort()->values()->all())
        ->and(Order::completed()->pluck('id')->sort()->values()->all())->toBe(collect([$expired, $picked])->pluck('id')->sort()->values()->all());
});

test('/pesanan, /pesanan/status and /home leave out completed and expired orders without the command', function () {
    $u = makeUser();
    $ready = readyAgo($u, 10);
    $expired = readyAgo($u, 75);
    $picked = acOrder($u, null, 'diambil');

    $this->actingAs($u)->get('/pesanan')->assertOk()
        ->assertSee('data-order-id="'.$ready->id.'"', false)
        ->assertDontSee('data-order-id="'.$expired->id.'"', false)
        ->assertDontSee('data-order-id="'.$picked->id.'"', false);

    $ids = collect($this->actingAs($u)->getJson('/pesanan/status')->assertOk()->json('orders'))->pluck('id')->all();
    expect($ids)->toBe([$ready->id]);

    $this->actingAs($u)->get('/home')->assertOk()
        ->assertSee('data-live-order="'.$ready->id.'"', false)
        ->assertDontSee('data-live-order="'.$expired->id.'"', false)
        ->assertDontSee('data-live-order="'.$picked->id.'"', false);
});

test('empty /pesanan points to Riwayat', function () {
    $u = makeUser();
    acOrder($u, null, 'diambil');

    $this->actingAs($u)->get('/pesanan')->assertOk()
        ->assertSeeText('Pesanan yang sudah selesai ada di Riwayat')
        ->assertSee(route('history'), false);
});

test('the auto-complete time is never shown, but the behaviour stays (and the payload has no auto_complete_at)', function () {
    $u = makeUser();
    $o = readyAgo($u, 10);

    $this->actingAs($u)->get('/pesanan')->assertOk()->assertDontSee('Otomatis selesai')->assertDontSee('data-auto-complete', false);
    $this->actingAs($u)->get('/home')->assertOk()->assertDontSee('Otomatis selesai')->assertDontSee('data-auto-complete', false);
    $row = collect($this->actingAs($u)->getJson('/pesanan/status')->json('orders'))->first();
    expect($row)->not->toHaveKey('auto_complete_at');
    $kasir = makeKasir($o->tenant);
    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertDontSee('Otomatis selesai');

    $this->travel(51)->minutes(); // ready 61 min ago: the command still completes it
    $this->artisan('orders:complete-ready')->assertSuccessful();
    expect($o->fresh()->status)->toBe('diambil');
});

test('today\'s cancelled orders stay on /pesanan', function () {
    $u = makeUser();
    $c = acOrder($u, null, 'dibatalkan');

    $this->actingAs($u)->get('/pesanan')->assertSee('data-order-id="'.$c->id.'"', false);
});

test('Riwayat: labels and newest-first order', function () {
    $u = makeUser();
    acOrder($u, null, 'diambil', ['order_date' => now()->subDays(2), 'kode' => 'ORD-AAA']);
    acOrder($u, null, 'selesai', ['order_date' => now()->subHours(3), 'kode' => 'ORD-BBB', 'ready_at' => now()->subHours(2)]);
    acOrder($u, null, 'selesai', ['order_date' => now()->subMinutes(5), 'kode' => 'ORD-CCC']);

    $res = $this->actingAs($u)->get('/history')->assertOk()->assertSeeInOrder(['ORD-CCC', 'ORD-BBB', 'ORD-AAA']);
    // AAA (diambil) and BBB (expired selesai) read "Selesai"; only CCC is still "Siap diambil"
    expect(preg_match_all('/data-status-badge>\s*(?:<svg.*?<\/svg>)?\s*Selesai\s*<\/span>/s', $res->getContent()))->toBe(2)
        ->and(preg_match_all('/data-status-badge>\s*(?:<svg.*?<\/svg>)?\s*Siap diambil\s*<\/span>/s', $res->getContent()))->toBe(1);
});

// --- tenant ---------------------------------------------------------------------------------

test('tenant queue keeps ready orders until auto-complete, then moves them to the done tab', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $ready = acOrder(makeUser(), $tenant, 'selesai', ['kode' => 'ORD-READY1']);
    $expired = readyAgo(makeUser(), 70, $tenant);
    $expired->update(['kode' => 'ORD-EXP1']);

    $c = Livewire::actingAs($kasir)->test(TenantOrders::class);
    expect($c->get('ordersAktif')->pluck('id')->all())->toBe([$ready->id])
        ->and($c->get('ordersNonaktif')->pluck('id')->all())->toBe([$expired->id]);
    $c->assertSee('Sudah diambil')->assertSee('Siap diambil');
});

test('tenant "Sudah diambil": only selesai -> diambil, sets completed_at now, logs the tenant user', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $pending = acOrder(makeUser(), $tenant, 'pending');
    $ready = acOrder(makeUser(), $tenant, 'selesai');

    $c = Livewire::actingAs($kasir)->test(TenantOrders::class);
    $c->call('updateStatus', $pending->id, 'diambil'); // not ready yet: ignored
    expect($pending->fresh()->status)->toBe('pending');

    $c->call('updateStatus', $ready->id, 'diambil');
    $ready = $ready->fresh();
    expect($ready->status)->toBe('diambil')
        ->and($ready->completed_at->toIso8601String())->toBe(now()->toIso8601String())
        ->and(OrderStatusLog::where('order_id', $ready->id)->where('to_status', 'diambil')->value('by_user_id'))->toBe($kasir->id);

    $c->call('updateStatus', $ready->id, 'diproses'); // a picked-up order never goes back
    expect($ready->fresh()->status)->toBe('diambil');
});

test('tenant cannot complete another tenant\'s order (404, status untouched)', function () {
    $mine = makeKasir(makeTenant());
    $theirs = acOrder(makeUser(), makeTenant(), 'selesai');

    expect(fn () => Livewire::actingAs($mine)->test(TenantOrders::class)->call('updateStatus', $theirs->id, 'diambil'))
        ->toThrow(ModelNotFoundException::class);
    expect($theirs->fresh()->status)->toBe('selesai');
});

test('customers cannot reach the tenant component or the admin status route', function () {
    $o = acOrder($u = makeUser(), null, 'selesai');

    $this->actingAs($u)->get('/tenant/orders')->assertStatus(403);
    $this->actingAs($u)->patch(route('admin.orders.updateStatus', $o->id), ['status' => 'diambil'])->assertForbidden();
    expect($o->fresh()->status)->toBe('selesai');
});

// --- admin / labels ---------------------------------------------------------------------------

test('labels: selesai reads Siap diambil, diambil reads Selesai, everywhere', function () {
    expect(Order::statusLabel('selesai'))->toBe('Siap diambil')
        ->and(Order::statusLabel('diambil'))->toBe('Selesai')
        ->and(view('partials.order-status', ['status' => 'diambil'])->render())->toContain('Selesai')
        ->and(view('partials.order-status', ['status' => 'selesai'])->render())->toContain('Siap diambil')
        ->and(view('user.partials.status-badge', ['status' => 'diambil'])->render())->toContain('Selesai');
});

test('admin can set diambil and filter by it; filter "Siap diambil" excludes expired', function () {
    $admin = makeUser('admin');
    $u = makeUser();
    $ready = acOrder($u, null, 'selesai', ['kode' => 'ORD-RDY']);
    $expired = readyAgo($u, 80);
    $expired->update(['kode' => 'ORD-EXPD']);
    $picked = acOrder($u, null, 'diambil', ['kode' => 'ORD-PKD']);

    Livewire::actingAs($admin)->test(AdminOrders::class)->call('updateStatus', $ready->id, 'diambil');
    expect($ready->fresh()->status)->toBe('diambil');

    $ready2 = acOrder($u, null, 'selesai', ['kode' => 'ORD-RDY2']);
    Livewire::actingAs($admin)->test(AdminOrders::class)->set('filterStatus', 'selesai')
        ->assertSee('ORD-RDY2')->assertDontSee('ORD-EXPD')->assertDontSee('ORD-PKD');
    Livewire::actingAs($admin)->test(AdminOrders::class)->set('filterStatus', 'diambil')
        ->assertSee('ORD-EXPD')->assertSee('ORD-PKD')->assertDontSee('ORD-RDY2');
});

// --- revenue, struk ---------------------------------------------------------------------------

test('revenue still counts diambil orders', function () {
    $tenant = makeTenant();
    acOrder(makeUser(), $tenant, 'diambil', ['total' => 25000, 'order_date' => now()]);
    acOrder(makeUser(), $tenant, 'dibatalkan', ['total' => 99000, 'order_date' => now()]);

    expect((int) RevenueReport::today())->toBe(25000);
});

test('struk stays reachable for a completed order (owner only)', function () {
    $u = makeUser();
    $o = acOrder($u, null, 'diambil');

    $this->actingAs($u)->get(route('struk', $o->payment_group))->assertOk();
    $this->actingAs(makeUser())->get(route('struk', $o->payment_group))->assertForbidden();
});
