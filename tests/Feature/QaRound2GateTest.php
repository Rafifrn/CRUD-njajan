<?php

// QA gate (round 2) — gap tests added on top of the developer suite. Helpers are prefixed qa2* to avoid clashes.

use App\Livewire\TenantKasir;
use App\Livewire\TenantProducts;
use App\Models\Makanan;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Tenant;
use App\Services\WalkInOrderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function qa2Tea(?Tenant $tenant = null, array $groupAttrs = []): array
{
    $tenant ??= makeTenant();
    $tea = makeMinuman($tenant, ['name' => 'Milk Tea', 'price' => 15000, 'calories' => 450]);
    $size = ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $tea->id, 'name' => 'Ukuran', 'selection' => 'single', 'is_required' => true, 'sort' => 0]);
    $kecil = $size->options()->create(['name' => 'Kecil', 'price_delta' => 0, 'sort' => 0]);
    $besar = $size->options()->create(['name' => 'Besar', 'price_delta' => 3000, 'sort' => 1]);
    $top = ProductOptionGroup::create($groupAttrs + ['product_type' => 'minuman', 'product_id' => $tea->id, 'name' => 'Topping', 'selection' => 'multiple', 'is_required' => false, 'sort' => 1]);
    $boba = $top->options()->create(['name' => 'Boba', 'price_delta' => 2000, 'sort' => 0]);
    $pudding = $top->options()->create(['name' => 'Pudding', 'price_delta' => 2000, 'sort' => 1]);

    return [$tenant, $tea, compact('kecil', 'besar', 'boba', 'pudding', 'size', 'top')];
}

function qa2Line($p, int $qty, array $opts = [], string $type = 'minuman'): array
{
    return ['product_type' => $type, 'id' => $p->id, 'qty' => $qty, 'options' => array_map(fn ($o) => $o->id, $opts)];
}

function qa2Checkout(array $items, $user = null)
{
    return test()->actingAs($user ?? makeUser())->postJson('/checkout', ['items' => $items]);
}

function qa2Walkin($kasir, array $lines, ?string $name = null)
{
    return app(WalkInOrderService::class)->create(
        $kasir,
        array_map(fn ($l) => ['type' => $l['product_type'], 'id' => $l['id'], 'qty' => $l['qty'], 'options' => $l['options'] ?? []], $lines),
        $name, null, 'qris_static', null, (string) Str::uuid(),
    );
}

afterEach(fn () => Carbon::setTestNow());

// --- F1 queue rollover ------------------------------------------------------

test('QA queue: lewat 00:00 WIB nomor TIDAK reset (pesanan masih aktif), queue_date tetap tercatat; nama "Walk-in #N" tetap reset harian', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $p = makeMakanan($tenant);
    $line = [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]];

    Carbon::setTestNow('2026-12-10 23:59:30');
    qa2Walkin($kasir, $line);
    qa2Checkout($line)->assertOk();
    Order::all()->each->changeStatus('diproses', null); // started before midnight: a still-Menunggu order would be Tertunda after it
    Carbon::setTestNow('2026-12-11 00:00:00');
    qa2Checkout($line)->assertOk();
    qa2Walkin($kasir, $line);
    qa2Walkin($kasir, $line, 'Budi');

    expect(Order::orderBy('id')->get()->map(fn ($o) => $o->queue_date->toDateString().'#'.$o->queue_number)->all())
        ->toBe(['2026-12-10#1', '2026-12-10#2', '2026-12-11#3', '2026-12-11#4', '2026-12-11#5']);
    // the anonymous "Walk-in #N" counter (a name, not the queue number) still restarts with the day
    expect(Order::where('customer_name', 'like', 'Walk-in #%')->orderBy('id')->pluck('customer_name')->all())
        ->toBe(['Walk-in #1', 'Walk-in #1']);
});

test('QA queue: tenant B tidak ikut nomor tenant A, juga lewat tengah malam', function () {
    $a = makeTenant();
    $b = makeTenant();
    $pa = makeMakanan($a);
    $pb = makeMakanan($b);
    Carbon::setTestNow('2026-12-10 23:59:59');
    qa2Checkout([['product_type' => 'makanan', 'id' => $pa->id, 'qty' => 1], ['product_type' => 'makanan', 'id' => $pb->id, 'qty' => 1]])->assertOk();
    Order::all()->each->changeStatus('diproses', null); // started before midnight: a still-Menunggu order would be Tertunda after it
    Carbon::setTestNow('2026-12-11 00:00:01');
    qa2Checkout([['product_type' => 'makanan', 'id' => $pb->id, 'qty' => 1]])->assertOk();

    expect(Order::where('tenant_id', $b->id)->orderBy('id')->pluck('queue_number')->all())->toBe([1, 2])
        ->and(Order::where('tenant_id', $a->id)->pluck('queue_number')->all())->toBe([1]);
});

// --- F3 overnight hours via the real checkout + kasir -------------------------

test('QA hours: 18:00–02:00 di batas, lewat checkout dan kasir', function (string $when, bool $open) {
    $tenant = makeTenant();
    $tenant->update(['opens_at' => '18:00', 'closes_at' => '02:00']);
    $kasir = makeKasir($tenant);
    $p = makeMakanan($tenant);
    $line = [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]];

    Carbon::setTestNow(Carbon::parse($when, 'Asia/Jakarta'));
    $r = qa2Checkout($line);
    $open ? $r->assertOk() : $r->assertStatus(422);

    $k = fn () => qa2Walkin($kasir->fresh(), $line);
    if ($open) {
        expect($k())->toBeInstanceOf(Order::class);
    } else {
        expect($k)->toThrow(ValidationException::class);
    }
})->with([
    'wib 01:59 (buka)' => ['2026-12-11 01:59:00', true],
    'wib 02:00 (tutup)' => ['2026-12-11 02:00:00', false],
    'wib 17:59 (tutup)' => ['2026-12-10 17:59:00', false],
    'wib 18:00 (buka)' => ['2026-12-10 18:00:00', true],
    'wib 00:00 (buka)' => ['2026-12-11 00:00:00', true],
    'utc 18:30 = wib 01:30 (buka)' => ['2026-12-10 18:30:00 UTC', true],
]);

test('QA hours: toko tutup dengan item sudah di keranjang → 422, tidak ada order/pembayaran/nomor terpakai', function () {
    $tenant = makeTenant();
    $p = makeMakanan($tenant);
    $user = makeUser();
    $line = [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 2]];

    qa2Checkout($line, $user)->assertOk(); // #1, shop open
    $tenant->update(['is_temporarily_closed' => true]); // closes while "in cart"

    qa2Checkout($line, $user)->assertStatus(422)->assertJsonFragment(['message' => "Toko {$tenant->name} sedang tutup."]);
    expect(Order::count())->toBe(1)->and(OrderItem::count())->toBe(1);

    $tenant->update(['is_temporarily_closed' => false]);
    qa2Checkout($line, $user)->assertOk();
    expect(Order::orderBy('id')->pluck('queue_number')->all())->toBe([1, 2]); // rejected attempt burnt no number
});

test('QA hours: keranjang campuran — satu toko tutup, tidak ada order sama sekali (atomik)', function () {
    $open = makeTenant();
    $closed = makeTenant();
    $closed->update(['is_temporarily_closed' => true]);
    $r = qa2Checkout([
        ['product_type' => 'makanan', 'id' => makeMakanan($open)->id, 'qty' => 1],
        ['product_type' => 'makanan', 'id' => makeMakanan($closed)->id, 'qty' => 1],
    ]);
    $r->assertStatus(422);
    expect(Order::count())->toBe(0);
});

// --- F2 option snapshot immutability -------------------------------------------

test('QA options: ubah nama/harga/grup setelah order — riwayat (order, item, struk, pesanan, kasir, admin) tidak berubah', function () {
    [$tenant, $tea, $o] = qa2Tea();
    $user = makeUser();
    qa2Checkout([qa2Line($tea, 2, [$o['besar'], $o['boba']])], $user)->assertOk();
    $order = Order::firstOrFail();
    $before = [$order->items, OrderItem::first()->options, (int) OrderItem::first()->unit_price, (int) $order->total];

    // tenant edits: rename option, change delta, change base price, rename group, rename product
    $o['besar']->update(['name' => 'Jumbo', 'price_delta' => 9000]);
    $o['boba']->update(['price_delta' => 5000]);
    $o['size']->update(['name' => 'Porsi']);
    $tea->update(['price' => 20000, 'name' => 'Milk Tea v2']);

    $order->refresh();
    expect($order->items)->toEqual($before[0])
        ->and(OrderItem::first()->options)->toEqual($before[1])
        ->and((int) OrderItem::first()->unit_price)->toBe($before[2])
        ->and((int) $order->total)->toBe($before[3])
        ->and($before[3])->toBe(2 * (15000 + 3000 + 2000));

    $this->actingAs($user)->get('/pesanan')->assertSee('Besar')->assertDontSee('Jumbo');
    $this->actingAs($user)->get(route('struk', $order->payment_group))->assertSee('Besar')->assertDontSee('Jumbo');
});

test('QA options: grup dihapus tenant (dipakai order lama) — snapshot utuh, halaman riwayat tetap render, opsi lama ditolak', function () {
    [$tenant, $tea, $o] = qa2Tea();
    $user = makeUser();
    qa2Checkout([qa2Line($tea, 1, [$o['besar'], $o['boba']])], $user)->assertOk();
    $order = Order::firstOrFail();
    $kasir = makeKasir($tenant);

    // delete the Topping group (index 1) and the Ukuran group (index 0) via the real builder
    Livewire::actingAs($kasir)->test(TenantProducts::class)->call('edit', 'minuman', $tea->id)
        ->call('removeGroup', 1)->call('save')->assertHasNoErrors();
    expect(ProductOptionGroup::find($o['top']->id))->toBeNull()->and(ProductOption::find($o['boba']->id))->toBeNull();

    $item = OrderItem::first();
    expect($item->options)->toBe([
        ['group' => 'Ukuran', 'option' => 'Besar', 'price_delta' => 3000],
        ['group' => 'Topping', 'option' => 'Boba', 'price_delta' => 2000],
    ]);

    $this->actingAs($user)->get('/history')->assertOk(); // Riwayat lists no items (pre-existing), must still render
    foreach (['/pesanan', route('struk', $order->payment_group)] as $url) {
        $this->actingAs($user)->get($url)->assertOk()->assertSee('Boba');
    }
    $this->actingAs($kasir)->get('/tenant/orders')->assertOk()->assertSee('Boba');
    $this->actingAs(makeUser('admin'))->get(route('admin.orders.show', $order->id))->assertOk()->assertSee('Boba');

    // the deleted option can no longer be bought
    qa2Checkout([qa2Line($tea, 1, [$o['besar'], $o['boba']])], $user)->assertStatus(422);
    qa2Checkout([qa2Line($tea, 1, [$o['besar']])], $user)->assertOk();
});

test('QA options: produk dihapus (soft delete) — order lama tetap tampil dengan opsi', function () {
    [$tenant, $tea, $o] = qa2Tea();
    $user = makeUser();
    qa2Checkout([qa2Line($tea, 1, [$o['kecil']])], $user)->assertOk();
    Livewire::actingAs(makeKasir($tenant))->test(TenantProducts::class)->call('delete', 'minuman', $tea->id);

    $this->actingAs($user)->get('/pesanan')->assertOk()->assertSee('Milk Tea')->assertSee('Kecil');
});

// --- F2 validation edge cases ----------------------------------------------------

test('QA options: grup multiple wajib dengan nol pilihan ditolak (checkout + kasir), satu pilihan lolos', function () {
    [$tenant, $tea, $o] = qa2Tea(null, ['is_required' => true]);
    $kasir = makeKasir($tenant);

    qa2Checkout([qa2Line($tea, 1, [$o['kecil']])])->assertStatus(422)->assertJsonFragment(['message' => 'Topping wajib dipilih untuk Milk Tea.']);
    expect(fn () => qa2Walkin($kasir, [qa2Line($tea, 1, [$o['kecil']])]))->toThrow(ValidationException::class, 'Topping wajib');
    expect(Order::count())->toBe(0);

    qa2Checkout([qa2Line($tea, 1, [$o['kecil'], $o['boba']])])->assertOk();
    qa2Checkout([qa2Line($tea, 1, [$o['kecil'], $o['boba'], $o['pudding']])])->assertOk(); // multiple: many ok
    expect(Order::count())->toBe(2);
});

test('QA options: qty opsi identik digabung dan dibatasi 99 per baris (checkout)', function () {
    [, $tea, $o] = qa2Tea();

    // 98 + 1 identical set (different order of ids) = 99 → one line
    qa2Checkout([qa2Line($tea, 98, [$o['besar'], $o['boba']]), qa2Line($tea, 1, [$o['boba'], $o['besar']])])->assertOk();
    expect(OrderItem::count())->toBe(1)->and(OrderItem::first()->qty)->toBe(99)
        ->and((int) Order::first()->total)->toBe(99 * 20000);

    // 99 + 1 identical = 100 → rejected, nothing saved
    qa2Checkout([qa2Line($tea, 99, [$o['kecil']]), qa2Line($tea, 1, [$o['kecil']])])->assertStatus(422);
    expect(Order::count())->toBe(1);

    // different option sets are separate lines, each may hold 99
    qa2Checkout([qa2Line($tea, 99, [$o['kecil']]), qa2Line($tea, 99, [$o['besar']])])->assertOk();
    expect(OrderItem::count())->toBe(3);

    // qty 100 in a single line fails validation
    qa2Checkout([qa2Line($tea, 100, [$o['kecil']])])->assertStatus(422);
});

test('QA options: qty opsi identik digabung dan dibatasi 99 (kasir)', function () {
    [$tenant, $tea, $o] = qa2Tea();
    $kasir = makeKasir($tenant);

    $order = qa2Walkin($kasir, [qa2Line($tea, 60, [$o['besar'], $o['boba']]), qa2Line($tea, 39, [$o['boba'], $o['besar']])]);
    expect($order->orderItems)->toHaveCount(1)->and($order->orderItems[0]->qty)->toBe(99);

    expect(fn () => qa2Walkin($kasir, [qa2Line($tea, 60, [$o['kecil']]), qa2Line($tea, 40, [$o['kecil']])]))
        ->toThrow(ValidationException::class);
});

test('QA options: delta maksimum 1.000.000 dihitung benar dan tersimpan (checkout, kasir)', function () {
    $tenant = makeTenant();
    $p = makeMakanan($tenant, ['price' => 10000]);
    $g = ProductOptionGroup::create(['product_type' => 'makanan', 'product_id' => $p->id, 'name' => 'Mahal', 'selection' => 'single', 'is_required' => false, 'sort' => 0]);
    $max = $g->options()->create(['name' => 'Emas', 'price_delta' => 1_000_000, 'sort' => 0]);

    qa2Checkout([qa2Line($p, 3, [$max], 'makanan')])->assertOk();
    expect((int) Order::first()->total)->toBe(3 * 1_010_000)
        ->and((int) OrderItem::first()->unit_price)->toBe(1_010_000);

    $o = qa2Walkin(makeKasir($tenant), [qa2Line($p, 2, [$max], 'makanan')]);
    expect((int) $o->total)->toBe(2_020_000);
});

test('QA options: delta di builder 0 dan 1.000.000 diterima, 1.000.001 ditolak', function () {
    $tenant = makeTenant();
    $mk = fn (string $delta) => Livewire::actingAs(makeKasir($tenant))->test(TenantProducts::class)->call('create')
        ->set('category', 'minuman')->set('name', 'Es '.Str::random(5))->set('price', '5000')->set('calories', '10')->set('prepMinutes', '10')
        ->set('groups', [['id' => null, 'k' => 'a', 'name' => 'X', 'selection' => 'single', 'required' => false, 'options' => [['id' => null, 'k' => 'a1', 'name' => 'Y', 'delta' => $delta]]]])
        ->call('save');
    $mk('0')->assertHasNoErrors();
    $mk('1000000')->assertHasNoErrors();
    $mk('1.000.000')->assertHasNoErrors();
    $mk('1000001')->assertHasErrors('groups.0.options.0.delta');
});

test('QA calories: batas 0 dan 5000 diterima (0 tersimpan sebagai 0, bukan null), -1 / 5001 / kosong / desimal ditolak', function () {
    $tenant = makeTenant();
    $try = fn (string $kcal) => Livewire::actingAs(makeKasir($tenant))->test(TenantProducts::class)->call('create')
        ->set('category', 'makanan')->set('name', 'Menu '.Str::random(6))->set('price', '5000')->set('calories', $kcal)->set('prepMinutes', '10')->call('save');

    $try('0')->assertHasNoErrors();
    $try('5000')->assertHasNoErrors();
    expect(Makanan::where('tenant_id', $tenant->id)->orderBy('id')->pluck('calories')->all())->toBe([0, 5000]);

    foreach (['-1', '5001', '', '12.5', 'abc'] as $bad) {
        $try($bad)->assertHasErrors('calories');
    }
    expect(Makanan::where('tenant_id', $tenant->id)->count())->toBe(2);

    // 0 renders as "0 kkal", never "— kkal"
    $html = test()->actingAs(makeUser())->get('/order')->getContent();
    expect($html)->toContain('data-kcal="0 kkal"')->toContain('data-kcal="5.000 kkal"');
});

test('QA calories: produk lama dengan calories NULL tetap bisa dipesan pelanggan dan kasir', function () {
    $tenant = makeTenant();
    $legacy = makeMakanan($tenant, ['name' => 'Nasi Lama', 'calories' => null]);
    expect($legacy->fresh()->calories)->toBeNull();

    test()->actingAs(makeUser())->get('/order')->assertOk()->assertSee('Nasi Lama')->assertSee('— kkal');
    qa2Checkout([['product_type' => 'makanan', 'id' => $legacy->id, 'qty' => 1]])->assertOk();
    $o = qa2Walkin(makeKasir($tenant), [['product_type' => 'makanan', 'id' => $legacy->id, 'qty' => 1]]);
    expect($o->queue_number)->toBe(2);
    Livewire::actingAs(makeKasir($tenant))->test(TenantKasir::class)->assertSee('Nasi Lama');
});

// --- known-gap probes (documented in QA.md) ----------------------------------------

test('QA regression: total pesanan besar tidak boleh melebihi kolom orders.total decimal(10,2) (harus 422, bukan 500 di MySQL)', function () {
    $tenant = makeTenant();
    $p = makeMakanan($tenant, ['price' => 5_000_000]);
    $g = ProductOptionGroup::create(['product_type' => 'makanan', 'product_id' => $p->id, 'name' => 'G', 'selection' => 'single', 'is_required' => false, 'sort' => 0]);
    $opt = $g->options()->create(['name' => 'Mahal', 'price_delta' => 1_000_000, 'sort' => 0]);

    $r = qa2Checkout([qa2Line($p, 99, [$opt], 'makanan')]); // 594.000.000 > 99.999.999,99
    expect($r->status())->toBe(422);
})->group('known-gap');
