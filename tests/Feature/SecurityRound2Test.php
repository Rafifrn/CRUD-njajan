<?php

// Round-2 security gate probes, kept as regressions. "OK ..." = behaviour verified good by the gate;
// "M1/M1b/L1/M2/M2b regression" = former findings, now fixed (total cap, builder limits, lazy /order options).

use App\Livewire\AdminTenants;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Livewire\TenantProducts;
use App\Livewire\TenantShop;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function sTea(?Tenant $tenant = null, array $attrs = []): array
{
    $tenant ??= makeTenant();
    $p = makeMinuman($tenant, $attrs + ['name' => 'Tea '.fake()->unique()->word(), 'price' => 10000, 'calories' => 100]);
    $g = ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $p->id, 'name' => 'Ukuran', 'selection' => 'single', 'is_required' => false, 'sort' => 0]);
    $a = $g->options()->create(['name' => 'Kecil', 'price_delta' => 0, 'sort' => 0]);
    $b = $g->options()->create(['name' => 'Besar', 'price_delta' => 3000, 'sort' => 1]);

    return [$tenant, $p, $g, $a, $b];
}

function sCo(array $items)
{
    return test()->actingAs(makeUser())->postJson('/checkout', ['items' => $items]);
}

// ---------------------------------------------------------------- pricing / tampering (OK)

test('OK option id of a sibling product (same tenant) is rejected 422', function () {
    [$t, $p1] = sTea();
    [, , , , $foreignOpt] = sTea($t);

    sCo([['product_type' => 'minuman', 'id' => $p1->id, 'qty' => 1, 'options' => [$foreignOpt->id]]])->assertStatus(422);
    expect(Order::count())->toBe(0);
});

test('OK option id of another tenant is rejected 422', function () {
    [, $p1] = sTea();
    [, , , , $other] = sTea();

    sCo([['product_type' => 'minuman', 'id' => $p1->id, 'qty' => 1, 'options' => [$other->id]]])->assertStatus(422);
});

test('OK same option id repeated 50x counts once', function () {
    [, $p, , , $b] = sTea();

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => array_fill(0, 30, $b->id)]])->assertOk();
    expect((int) OrderItem::first()->price)->toBe(13000);
});

test('OK single group with two picks is rejected', function () {
    [, $p, , $a, $b] = sTea();

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$a->id, $b->id]]])->assertStatus(422);
});

test('OK client-sent price / unit_price / price_delta are ignored', function () {
    [, $p, , , $b] = sTea();

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'price' => 1, 'unit_price' => 1, 'subtotal' => 1, 'price_delta' => -5000,
        'options' => [$b->id]]])->assertOk();
    expect((int) Order::first()->total)->toBe(13000);
});

test('OK malformed option ids give 422, never 500 / never coerced', function (mixed $bad) {
    [, $p] = sTea();

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => $bad]])->assertStatus(422);
})->with([[['1abc']], [[[1]]], [[-1]], [[1.5]], [['99999999999999999999']], [[null]], ['notarray']]);

test('OK split lines of same product+options cannot exceed qty 99 total', function () {
    [, $p, , , $b] = sTea();

    sCo([
        ['product_type' => 'minuman', 'id' => $p->id, 'qty' => 99, 'options' => [$b->id]],
        ['product_type' => 'minuman', 'id' => $p->id, 'qty' => 99, 'options' => [$b->id]],
    ])->assertStatus(422);
});

test('OK soft-deleted product / unavailable product cannot be ordered with options', function () {
    [, $p, , , $b] = sTea();
    $p->update(['is_available' => false]);

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$b->id]]])->assertStatus(422);
    $p->update(['is_available' => true]);
    $p->delete();
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$b->id]]])->assertStatus(422);
});

test('OK snapshot survives option rename / delete / group delete', function () {
    [, $p, $g, , $b] = sTea();
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$b->id]]])->assertOk();

    $b->update(['name' => 'HACK', 'price_delta' => 1]);
    $g->delete(); // cascades product_options
    $item = OrderItem::first();
    expect($item->options)->toBe([['group' => 'Ukuran', 'option' => 'Besar', 'price_delta' => 3000]])
        ->and((int) $item->price)->toBe(13000);
});

test('OK kasir: foreign/duplicate/overpicked options rejected, price server-side', function () {
    [$t, $p, , $a, $b] = sTea();
    [, , , , $foreign] = sTea();
    $page = Livewire::actingAs(makeKasir($t))->test(TenantKasir::class)->set('method', 'cash')->set('cashReceived', 1000000);

    $page->set('cart', [['type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$foreign->id]]])->call('pay')->assertHasErrors();
    $page->set('cart', [['type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$a->id, $b->id]]])->call('pay')->assertHasErrors();
    $page->set('cart', [['type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$b->id, $b->id, $b->id], 'price' => 1]])->call('pay');
    expect((int) Order::first()->total)->toBe(13000);
});

// ---------------------------------------------------------------- FINDING M1: no total cap -> decimal overflow

test('M1 regression: checkout must refuse totals that do not fit orders.total decimal(10,2) (max 99,999,999.99)', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['name' => 'Mahal', 'price' => 10_000_000, 'calories' => 1]); // allowed by productRules (max 10.000.000)

    $res = sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 99]]);

    // sqlite has no range check, MySQL strict would 500 / non-strict would clamp. Either way the app must reject up-front.
    expect($res->status())->toBe(422);
});

test('M1b regression: option deltas pushing a line to Rp120M are refused with 422', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['name' => 'Bomb', 'price' => 10_000_000, 'calories' => 1]);
    $ids = [];
    for ($g = 0; $g < ProductOptionGroup::MAX_GROUPS; $g++) {
        $grp = ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $p->id, 'name' => "G$g", 'selection' => 'multiple', 'is_required' => false, 'sort' => $g]);
        for ($o = 0; $o < ProductOptionGroup::MAX_OPTIONS; $o++) {
            $ids[] = $grp->options()->create(['name' => "O$o", 'price_delta' => ProductOption::MAX_DELTA, 'sort' => $o])->id;
        }
    }

    $ids = array_slice($ids, 0, 30); // checkout caps option ids per line at 30 => unit Rp40M
    $res = sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 3, 'options' => $ids]]);
    expect($res->status())->toBe(422);
});

// ---------------------------------------------------------------- XSS (OK)

const XSS_NAME = '</script><img src=x onerror=alert(1)>';

test('OK XSS: group/option names never reach the DOM unescaped (/order @json, kasir @js, struk, queue)', function () {
    [$t, $p, $g, , $b] = sTea();
    $g->update(['name' => XSS_NAME]);
    $b->update(['name' => XSS_NAME]);
    $user = makeUser();

    $html = $this->actingAs($user)->get('/order')->assertOk()->getContent();
    expect($html)->not->toContain(XSS_NAME)->not->toContain('<img src=x onerror');
    // options now arrive lazily as JSON (never as HTML); the sheet builds its DOM with esc()
    $json = $this->actingAs($user)->getJson("/item/minuman/{$p->id}/options")->assertOk();
    expect($json->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($json->json('groups.0.name'))->toBe(XSS_NAME);

    $kasir = makeKasir($t);
    $k = Livewire::actingAs($kasir)->test(TenantKasir::class)->html();
    expect($k)->not->toContain('</script><img')->not->toContain('<img src=x onerror');

    // checkout with the tricky option, then render every place the snapshot is listed
    $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1, 'options' => [$b->id]]]])->assertOk();
    $order = Order::first();
    foreach ([route('struk', $order->payment_group), route('pesanan'), route('history')] as $url) {
        $body = $this->actingAs($user)->get($url)->getContent();
        expect($body)->not->toContain(XSS_NAME)->not->toContain('<img src=x onerror');
    }
    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertDontSeeHtml('<img src=x onerror');
    $admin = makeUser('admin');
    $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertDontSeeHtml('<img src=x onerror');
});

// ---------------------------------------------------------------- opening hours (OK)

test('OK direct POST /checkout to a closed tenant (hours + temp-close) is 422 and creates nothing', function () {
    $t = makeTenant();
    $t->update(['opens_at' => '08:00', 'closes_at' => '17:00']);
    $p = makeMinuman($t, ['price' => 10000, 'calories' => 1]);
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00', 'Asia/Jakarta'));

    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1]])->assertStatus(422);
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    $t->update(['is_temporarily_closed' => true]);
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1]])->assertStatus(422);
    expect(Order::count())->toBe(0);
    Carbon::setTestNow();
});

test('OK mixed cart: one closed tenant blocks the whole checkout (no partial orders)', function () {
    $open = makeTenant();
    $closed = makeTenant();
    $closed->update(['is_temporarily_closed' => true]);
    $a = makeMinuman($open, ['price' => 10000, 'calories' => 1]);
    $b = makeMinuman($closed, ['price' => 10000, 'calories' => 1]);

    sCo([['product_type' => 'minuman', 'id' => $a->id, 'qty' => 1], ['product_type' => 'minuman', 'id' => $b->id, 'qty' => 1]])->assertStatus(422);
    expect(Order::count())->toBe(0);
});

test('OK kasir pay() on a closed tenant is rejected even with a stale (pre-close) component', function () {
    [$t, $p] = sTea();
    $page = Livewire::actingAs(makeKasir($t))->test(TenantKasir::class)->set('method', 'cash')->set('cashReceived', 100000)
        ->set('cart', [['type' => 'minuman', 'id' => $p->id, 'qty' => 1]]);
    $t->update(['is_temporarily_closed' => true]); // closes after the page was loaded

    $page->call('pay')->assertHasErrors('pay');
    expect(Order::count())->toBe(0);
});

test('OK toggle / hours authz: customer, admin and tenantless user cannot use TenantShop; tenant only touches own tenant', function () {
    $mine = makeTenant();
    $other = makeTenant();

    foreach ([makeUser(), makeUser('admin'), makeUser('tenant', ['tenant_id' => null])] as $u) {
        $threw = false;
        try {
            Livewire::actingAs($u)->test(TenantShop::class)->call('toggleClosed');
        } catch (Throwable $e) {
            $threw = true;
        }
        expect($threw)->toBeTrue();
    }
    Livewire::actingAs(makeKasir($mine))->test(TenantShop::class)->call('toggleClosed');
    expect($mine->fresh()->is_temporarily_closed)->toBeTrue()->and($other->fresh()->is_temporarily_closed)->toBeFalse();
    $this->actingAs(makeUser())->get('/tenant/toko')->assertForbidden();
});

test('OK /tenant/toko requires login', function () {
    $this->get('/tenant/toko')->assertRedirect();
});

test('OK AdminTenants (hours/closed) is admin-only incl. tampered livewire calls', function () {
    $t = makeTenant();
    foreach ([makeUser(), makeKasir($t)] as $u) {
        $threw = false;
        try {
            Livewire::actingAs($u)->test(AdminTenants::class)->call('edit', $t->id)->set('isTemporarilyClosed', true)->call('save');
        } catch (Throwable $e) {
            $threw = true;
        }
        expect($threw)->toBeTrue();
    }
    expect($t->fresh()->is_temporarily_closed)->toBeFalse();
});

test('OK hours input validation rejects junk', function (string $o, string $c) {
    $t = makeTenant();
    Livewire::actingAs(makeKasir($t))->test(TenantShop::class)->set('opensAt', $o)->set('closesAt', $c)->call('saveHours')->assertHasErrors();
    expect($t->fresh()->opens_at)->toBeNull();
})->with([['25:00', '10:00'], ['08:00', '08:00'], ['08:00', ''], ['<b>', '10:00'], ['08:00:00', '17:00:00']]);

// ---------------------------------------------------------------- queue numbers

test('OK unique index (tenant, date, number) is a hard backstop', function () {
    $t = makeTenant();
    $mk = fn () => Order::create(['kode' => 'K'.uniqid(), 'tenant_id' => $t->id, 'items' => [], 'total' => 1, 'status' => 'pending', 'payment_status' => 'unpaid', 'order_date' => now(), 'queue_date' => '2026-12-10', 'queue_number' => 1]);
    $mk();
    expect(fn () => $mk())->toThrow(QueryException::class);
});

test('OK queue numbers: online + walk-in share one sequence, cancelled keeps number, other tenant independent', function () {
    [$t, $p] = sTea();
    [$t2, $p2] = sTea();
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1]])->assertOk();
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1]])->assertOk();
    Order::first()->update(['status' => 'cancelled']);
    sCo([['product_type' => 'minuman', 'id' => $p->id, 'qty' => 1], ['product_type' => 'minuman', 'id' => $p2->id, 'qty' => 1]])->assertOk();

    expect(Order::where('tenant_id', $t->id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2, 3])
        ->and(Order::where('tenant_id', $t2->id)->pluck('queue_number')->all())->toBe([1]);
});

// ---------------------------------------------------------------- Livewire builder tampering (OK)

function sBuilder(Tenant $t)
{
    return Livewire::actingAs(makeKasir($t))->test(TenantProducts::class);
}

test('OK builder: foreign group/option ids in state are never adopted or edited', function () {
    [$victimT, $victimP, $vg, $va] = sTea();
    $victimOptsBefore = ProductOption::pluck('name', 'id')->all();
    $attT = makeTenant();
    $mine = makeMinuman($attT, ['price' => 10000, 'calories' => 1]);

    $c = sBuilder($attT)->call('edit', 'minuman', $mine->id)
        ->set('groups', [['id' => $vg->id, 'k' => 'x', 'name' => 'PWNED', 'selection' => 'single', 'required' => true,
            'options' => [['id' => $va->id, 'k' => 'y', 'name' => 'PWNED-OPT', 'delta' => '5']]]])
        ->call('save')->assertHasNoErrors();

    expect(ProductOptionGroup::find($vg->id)->name)->toBe('Ukuran')
        ->and(ProductOption::find($va->id)->name)->toBe('Kecil')
        ->and(ProductOptionGroup::where('product_id', $mine->id)->where('name', 'PWNED')->count())->toBe(1)
        ->and(ProductOptionGroup::where('product_id', $victimP->id)->count())->toBe(1);
});

test('OK builder: editId/editType tampering to another tenant product is refused', function () {
    [, $victimP] = sTea();
    $attT = makeTenant();
    $c = sBuilder($attT);
    $threw = false;
    try {
        $c->call('edit', 'minuman', $victimP->id);
        $c->set('name', 'Hijack')->set('price', '100')->set('calories', '1')->set('prepMinutes', '10')->set('groups', [])->call('save');
    } catch (Throwable $e) {
        $threw = true;
    }
    expect(Minuman::find($victimP->id)->name)->not->toBe('Hijack')->and(ProductOptionGroup::where('product_id', $victimP->id)->count())->toBe(1);
});

test('OK builder: >10 groups, >20 options, negative/huge delta, unknown selection, non-array junk rejected', function () {
    $t = makeTenant();
    $row = fn ($n = 'G', $opts = null, $sel = 'single') => ['id' => null, 'k' => 'k', 'name' => $n, 'selection' => $sel, 'required' => false,
        'options' => $opts ?? [['id' => null, 'k' => 'o', 'name' => 'A', 'delta' => '0']]];
    $mine = fn () => makeMinuman($t, ['price' => 10000, 'calories' => 1, 'name' => 'M'.uniqid()]);

    $cases = [
        array_map(fn ($i) => $row("G$i"), range(1, 11)),
        [$row('G', array_map(fn ($i) => ['id' => null, 'k' => 'o', 'name' => "O$i", 'delta' => '0'], range(1, 21)))],
        [$row('G', [['id' => null, 'k' => 'o', 'name' => 'A', 'delta' => '-1']])],
        [$row('G', [['id' => null, 'k' => 'o', 'name' => 'A', 'delta' => '1000001']])],
        [$row('G', null, 'both')],
    ];
    foreach ($cases as $groups) {
        $p = $mine();
        sBuilder($t)->call('edit', 'minuman', $p->id)->set('groups', $groups)->call('save')->assertHasErrors();
        expect(ProductOptionGroup::where('product_id', $p->id)->count())->toBe(0);
    }
});

// ---------------------------------------------------------------- DoS

test('L1 regression: builder rejects a 3000-option array fast (bounded before cleanGroups and the validator)', function () {
    $t = makeTenant();
    $p = makeMinuman($t, ['price' => 10000, 'calories' => 1]);
    $opts = array_map(fn ($i) => ['id' => null, 'k' => 'o', 'name' => "Opsi $i", 'delta' => '0'], range(1, 3000));
    $c = sBuilder($t)->call('edit', 'minuman', $p->id);

    $t0 = microtime(true);
    $c->set('groups', [['id' => null, 'k' => 'g', 'name' => 'G', 'selection' => 'single', 'required' => false, 'options' => $opts]]);
    $c->call('save')->assertHasErrors();
    $dt = microtime(true) - $t0;

    expect($dt)->toBeLessThan(1.0); // a bounded input check (reject count > max before per-element rules) would be ~ms
});

test('M2 regression: /order size stays small with 25 products x 200 options', function () {
    $t = makeTenant();
    $perProduct = ProductOptionGroup::MAX_GROUPS * ProductOptionGroup::MAX_OPTIONS;
    $now = now();
    for ($i = 0; $i < 25; $i++) {
        $p = makeMinuman($t, ['price' => 10000, 'calories' => 1, 'name' => "Prod $i"]);
        $groups = [];
        for ($g = 0; $g < ProductOptionGroup::MAX_GROUPS; $g++) {
            $gid = DB::table('product_option_groups')->insertGetId(['product_type' => 'minuman', 'product_id' => $p->id, 'name' => "Grup $g", 'selection' => 'multiple', 'is_required' => 0, 'sort' => $g, 'created_at' => $now, 'updated_at' => $now]);
            $rows = [];
            for ($o = 0; $o < ProductOptionGroup::MAX_OPTIONS; $o++) {
                $rows[] = ['group_id' => $gid, 'name' => "Opsi panjang nomor $o xxxxxxxxxxxxxxxxx", 'price_delta' => 1000, 'sort' => $o, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('product_options')->insert($rows);
        }
    }
    DB::enableQueryLog();
    $res = $this->actingAs(makeUser())->get('/order');
    $bytes = strlen($res->getContent());

    expect($bytes)->toBeLessThan(500 * 1024);
});

test('M2b regression: /order stays small with 100 products x 200 options', function () {
    $t = makeTenant();
    $now = now();
    for ($i = 0; $i < 100; $i++) {
        $p = makeMinuman($t, ['price' => 10000, 'calories' => 1, 'name' => "Prod $i"]);
        for ($g = 0; $g < 10; $g++) {
            $gid = DB::table('product_option_groups')->insertGetId(['product_type' => 'minuman', 'product_id' => $p->id, 'name' => "Grup $g", 'selection' => 'multiple', 'is_required' => 0, 'sort' => $g, 'created_at' => $now, 'updated_at' => $now]);
            $rows = [];
            for ($o = 0; $o < 20; $o++) {
                $rows[] = ['group_id' => $gid, 'name' => "Opsi panjang nomor $o xxxxxxxxxxxxxxxxx", 'price_delta' => 1000, 'sort' => $o, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('product_options')->insert($rows);
        }
    }
    $u = makeUser();
    memory_reset_peak_usage();
    $res = $this->actingAs($u)->get('/order');
    expect(strlen($res->getContent()))->toBeLessThan(500 * 1024);
});
