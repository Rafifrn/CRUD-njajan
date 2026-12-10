<?php

use App\Livewire\TenantKasir;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/** Boba-tea style product: Ukuran (single, required) + Topping (multiple, optional). */
function optionProduct(?App\Models\Tenant $tenant = null, array $attrs = []): array
{
    $tenant ??= makeTenant();
    $tea = makeMinuman($tenant, $attrs + ['name' => 'Milk Tea', 'price' => 15000, 'calories' => 450]);
    $size = ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $tea->id, 'name' => 'Ukuran', 'selection' => 'single', 'is_required' => true, 'sort' => 0]);
    $kecil = $size->options()->create(['name' => 'Kecil', 'price_delta' => 0, 'sort' => 0]);
    $besar = $size->options()->create(['name' => 'Besar', 'price_delta' => 3000, 'sort' => 1]);
    $top = ProductOptionGroup::create(['product_type' => 'minuman', 'product_id' => $tea->id, 'name' => 'Topping', 'selection' => 'multiple', 'is_required' => false, 'sort' => 1]);
    $boba = $top->options()->create(['name' => 'Boba banyak', 'price_delta' => 2000, 'sort' => 0]);
    $pudding = $top->options()->create(['name' => 'Pudding', 'price_delta' => 2000, 'sort' => 1]);

    return [$tenant, $tea, compact('kecil', 'besar', 'boba', 'pudding')];
}

function co(array $items)
{
    return test()->actingAs(makeUser())->postJson('/checkout', ['items' => $items]);
}

function opLine($p, int $qty, array $opts, string $type = 'minuman'): array
{
    return ['product_type' => $type, 'id' => $p->id, 'qty' => $qty, 'options' => array_map(fn ($o) => $o->id, $opts)];
}

// --- checkout pricing & validation ---------------------------------------------

test('checkout: harga = dasar + delta opsi dari DB, snapshot tersimpan di order_items', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 2, [$o['besar'], $o['boba'], $o['pudding']])])->assertOk();

    $item = OrderItem::firstOrFail();
    expect((int) $item->price)->toBe(22000)      // 15000 + 3000 + 2000 + 2000
        ->and((int) $item->unit_price)->toBe(22000)
        ->and((int) $item->subtotal)->toBe(44000)
        ->and((int) Order::first()->total)->toBe(44000)
        ->and($item->options)->toBe([
            ['group' => 'Ukuran', 'option' => 'Besar', 'price_delta' => 3000],
            ['group' => 'Topping', 'option' => 'Boba banyak', 'price_delta' => 2000],
            ['group' => 'Topping', 'option' => 'Pudding', 'price_delta' => 2000],
        ]);
});

test('checkout: produk sama dengan opsi beda = baris terpisah, total benar', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 2, [$o['besar'], $o['boba'], $o['pudding']]), opLine($tea, 1, [$o['kecil']])])->assertOk();

    expect(OrderItem::count())->toBe(2)
        ->and((int) Order::first()->total)->toBe(44000 + 15000);
});

test('checkout: baris dengan produk + opsi sama (urutan beda) digabung', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 1, [$o['boba'], $o['besar']]), opLine($tea, 2, [$o['besar'], $o['boba']])])->assertOk();

    expect(OrderItem::count())->toBe(1)->and(OrderItem::first()->qty)->toBe(3);
});

test('checkout: grup wajib harus dipilih', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 1, [])])->assertStatus(422)->assertJsonPath('message', 'Ukuran wajib dipilih untuk Milk Tea.');
    co([opLine($tea, 1, [$o['boba']])])->assertStatus(422);
    expect(Order::count())->toBe(0);
});

test('checkout: grup "pilih satu" menolak dua opsi', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 1, [$o['kecil'], $o['besar']])])->assertStatus(422)
        ->assertJsonPath('message', 'Pilih maksimal 1 Ukuran untuk Milk Tea.');
});

test('checkout: grup multiple wajib butuh minimal satu', function () {
    [, $tea, $o] = optionProduct();
    ProductOptionGroup::where('name', 'Topping')->update(['is_required' => true]);

    co([opLine($tea, 1, [$o['kecil']])])->assertStatus(422);
    co([opLine($tea, 1, [$o['kecil'], $o['boba']])])->assertOk();
});

test('checkout: opsi milik produk lain / tidak ada ditolak 422', function () {
    [, $tea, $o] = optionProduct();
    [, , $other] = optionProduct();

    co([opLine($tea, 1, [$other['besar']])])->assertStatus(422)->assertJsonPath('message', 'Pilihan opsi Milk Tea tidak valid. Muat ulang halaman.');
    co([['product_type' => 'minuman', 'id' => $tea->id, 'qty' => 1, 'options' => [$o['kecil']->id, 999999]]])->assertStatus(422);
    expect(Order::count())->toBe(0);
});

test('checkout: opsi pada produk tanpa grup ditolak', function () {
    [, , $o] = optionProduct();
    $plain = makeMakanan(makeTenant());

    co([opLine($plain, 1, [$o['besar']], 'makanan')])->assertStatus(422);
});

test('checkout: harga dari klien diabaikan, opsi bukan array ditolak', function () {
    [, $tea, $o] = optionProduct();

    co([opLine($tea, 1, [$o['besar']]) + ['price' => 1, 'unit_price' => 1, 'price_delta' => -5000]])->assertOk();
    expect((int) Order::first()->total)->toBe(18000);

    co([['product_type' => 'minuman', 'id' => $tea->id, 'qty' => 1, 'options' => 'abc']])->assertStatus(422);
    co([['product_type' => 'minuman', 'id' => $tea->id, 'qty' => 1, 'options' => ['x']]])->assertStatus(422);
});

test('snapshot tidak berubah ketika tenant mengubah opsi sesudahnya', function () {
    [, $tea, $o] = optionProduct();
    co([opLine($tea, 1, [$o['besar']])])->assertOk();

    $o['besar']->update(['name' => 'Jumbo', 'price_delta' => 9000]);
    $o['besar']->delete();

    $item = OrderItem::first();
    expect((int) $item->price)->toBe(18000)
        ->and($item->options[0]['option'])->toBe('Besar')
        ->and($item->options_label)->toBe('Ukuran: Besar');
});

test('produk tanpa grup tetap bisa dipesan seperti biasa', function () {
    $p = makeMakanan(makeTenant());

    co([['product_type' => 'makanan', 'id' => $p->id, 'qty' => 2]])->assertOk();

    expect(OrderItem::first()->options)->toBeNull()->and((int) OrderItem::first()->price)->toBe(15000);
});

test('halaman sukses, pesanan, struk dan antrian menampilkan opsi terpilih', function () {
    [$tenant, $tea, $o] = optionProduct();
    $user = makeUser();
    $res = $this->actingAs($user)->postJson('/checkout', ['items' => [opLine($tea, 1, [$o['besar'], $o['boba']])]])->assertOk();
    $order = Order::first();

    $this->actingAs($user)->get('/pesanan')->assertSee('Ukuran: Besar')->assertSee('Topping: Boba banyak');
    $this->actingAs($user)->get(route('struk', $order->payment_group))->assertSee('Ukuran: Besar');
    $this->actingAs(makeKasir($tenant))->get('/tenant/orders')->assertOk();
    Livewire::actingAs(makeKasir($tenant))->test(App\Livewire\TenantOrders::class)->assertSee('Ukuran: Besar');
    Livewire::actingAs(makeUser('admin'))->test(App\Livewire\AdminOrders::class)->call('showDetail', $order->id)->assertSee('Topping: Boba banyak');
    $this->actingAs(makeUser('admin'))->get(route('admin.orders.show', $order))->assertSee('Boba banyak');
});

// --- closed shop re-checked inside the transaction -----------------------------

test('toko yang tutup di tengah checkout (setelah validasi, sebelum kunci) tidak lolos', function () {
    $tenant = makeTenant();
    $p = makeMakanan($tenant);
    Event::listen(TransactionBeginning::class, fn () => $tenant->forceFill(['is_temporarily_closed' => true])->saveQuietly());

    co([['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->assertStatus(422)->assertJsonPath('message', "Toko {$tenant->name} sedang tutup.");

    expect(Order::count())->toBe(0);
});

// --- kasir -------------------------------------------------------------------

function kasirOptionLine($p, int $qty, array $opts, string $type = 'minuman'): array
{
    return ['type' => $type, 'id' => $p->id, 'qty' => $qty, 'options' => array_map(fn ($o) => $o->id, $opts)];
}

test('kasir: harga dengan opsi dihitung server, dua baris terpisah, snapshot tersimpan', function () {
    [$tenant, $tea, $o] = optionProduct();
    $kasir = makeKasir($tenant);

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [kasirOptionLine($tea, 2, [$o['besar'], $o['boba'], $o['pudding']]), kasirOptionLine($tea, 1, [$o['kecil']])])
        ->set('method', 'cash')->set('cashReceived', 100000)
        ->call('pay')->assertHasNoErrors();

    $order = Order::first();
    expect((int) $order->total)->toBe(59000)
        ->and($order->orderItems)->toHaveCount(2)
        ->and($order->orderItems->firstWhere('qty', 2)->options[0])->toBe(['group' => 'Ukuran', 'option' => 'Besar', 'price_delta' => 3000]);

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $order->kode))->assertSee('Ukuran: Besar')->assertSee('Topping: Boba banyak, Pudding');
});

test('kasir: grup wajib, pilih-satu dan opsi asing ditolak', function () {
    [$tenant, $tea, $o] = optionProduct();
    [, , $foreign] = optionProduct();
    $page = Livewire::actingAs(makeKasir($tenant))->test(TenantKasir::class)->set('method', 'cash')->set('cashReceived', 100000);

    $page->set('cart', [kasirOptionLine($tea, 1, [])])->call('pay')->assertHasErrors('cart');
    $page->set('cart', [kasirOptionLine($tea, 1, [$o['kecil'], $o['besar']])])->call('pay')->assertHasErrors('cart');
    $page->set('cart', [kasirOptionLine($tea, 1, [$foreign['besar']])])->call('pay')->assertHasErrors('cart');
    expect(Order::count())->toBe(0);
});

test('kasir: tidak bisa memakai opsi produk tenant lain', function () {
    [$tenant] = optionProduct();
    [, $otherTea, $other] = optionProduct();

    Livewire::actingAs(makeKasir($tenant))->test(TenantKasir::class)
        ->set('cart', [kasirOptionLine($otherTea, 1, [$other['kecil']])])
        ->set('method', 'cash')->set('cashReceived', 100000)
        ->call('pay')->assertHasErrors('cart');
    expect(Order::count())->toBe(0);
});
