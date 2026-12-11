<?php

use App\Livewire\AdminOrders;
use App\Livewire\TenantKasir;
use App\Livewire\TenantOrders;
use App\Livewire\TenantProducts;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/** Boba-tea style product: Ukuran (single, required) + Topping (multiple, optional). */
function optionProduct(?Tenant $tenant = null, array $attrs = []): array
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
    Livewire::actingAs(makeKasir($tenant))->test(TenantOrders::class)->assertSee('Ukuran: Besar');
    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)->call('showDetail', $order->id)->assertSee('Topping: Boba banyak');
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

// --- tenant builder (TenantProducts) -------------------------------------------

function builder($kasir)
{
    return Livewire::actingAs($kasir)->test(TenantProducts::class);
}

function fillBasics($c, string $name = 'Milk Tea')
{
    return $c->set('category', 'minuman')->set('name', $name)->set('price', '15000')->set('calories', '450')->set('prepMinutes', '10');
}

function teaGroups(): array
{
    return [
        ['id' => null, 'k' => 'a', 'name' => 'Ukuran', 'selection' => 'single', 'required' => true, 'options' => [
            ['id' => null, 'k' => 'a1', 'name' => 'Kecil', 'delta' => '0'],
            ['id' => null, 'k' => 'a2', 'name' => 'Besar', 'delta' => '3.000'],
        ]],
        ['id' => null, 'k' => 'b', 'name' => 'Topping', 'selection' => 'multiple', 'required' => false, 'options' => [
            ['id' => null, 'k' => 'b1', 'name' => 'Boba banyak', 'delta' => '2000'],
            ['id' => null, 'k' => 'b2', 'name' => 'Pudding', 'delta' => '2000'],
        ]],
    ];
}

test('tenant membuat menu dengan kalori dan dua grup opsi', function () {
    $tenant = makeTenant();

    fillBasics(builder(makeKasir($tenant))->call('create'))->set('groups', teaGroups())->call('save')->assertHasNoErrors();

    $tea = Minuman::firstWhere('tenant_id', $tenant->id);
    $groups = $tea->optionGroups()->with('options')->get();
    expect($tea->calories)->toBe(450)
        ->and($groups->pluck('name')->all())->toBe(['Ukuran', 'Topping'])
        ->and($groups[0]->is_required)->toBeTrue()->and($groups[1]->selection)->toBe('multiple')
        ->and($groups[0]->options->pluck('price_delta')->all())->toBe([0, 3000]);
});

test('kalori wajib 0..5000 (form dan tambah cepat)', function () {
    $kasir = makeKasir(makeTenant());

    foreach (['', 'abc', '-1', '5001', '12.5'] as $bad) {
        fillBasics(builder($kasir)->call('create'))->set('calories', $bad)->set('prepMinutes', '10')->call('save')->assertHasErrors('calories');
    }
    fillBasics(builder($kasir)->call('create'))->set('calories', '0')->set('prepMinutes', '10')->call('save')->assertHasNoErrors();

    builder($kasir)->set('qaName', 'Es Jeruk')->set('qaPrice', '7000')->set('qaCalories', '')->set('qaPrepMinutes', '10')->call('quickAdd')->assertHasErrors('qaCalories');
    builder($kasir)->set('qaName', 'Es Jeruk')->set('qaPrice', '7000')->set('qaCalories', '120')->set('qaPrepMinutes', '10')->call('quickAdd')->assertHasNoErrors();
    expect(Minuman::where('name', 'Es Jeruk')->first())->toBeNull(); // category default is makanan
    expect(Makanan::where('name', 'Es Jeruk')->first()->calories)->toBe(120);
});

test('tombol tambah/hapus grup dan opsi mengubah daftar', function () {
    $c = builder(makeKasir(makeTenant()))->call('create')->call('addGroup', 'Ukuran');
    expect($c->get('groups'))->toHaveCount(1)->and($c->get('groups.0.name'))->toBe('Ukuran')->and($c->get('groups.0.options'))->toHaveCount(1);

    $c->call('addOption', 0)->call('addOption', 0)->call('removeOption', 0, 0);
    expect($c->get('groups.0.options'))->toHaveCount(2);

    $c->call('removeGroup', 0);
    expect($c->get('groups'))->toBe([]);
});

test('batas: maks 10 grup dan 20 opsi per grup', function () {
    $c = builder(makeKasir(makeTenant()))->call('create');
    foreach (range(1, 12) as $_) {
        $c->call('addGroup');
    }
    expect($c->get('groups'))->toHaveCount(10);

    foreach (range(1, 25) as $_) {
        $c->call('addOption', 0);
    }
    expect($c->get('groups.0.options'))->toHaveCount(20);

    $groups = $c->get('groups');
    $groups[] = $groups[0];
    $c->set('groups', $groups);
    fillBasics($c)->call('save')->assertHasErrors('groups');
});

test('validasi grup: nama wajib, minimal 1 opsi, harga delta, duplikat (tanpa beda huruf besar)', function () {
    $kasir = makeKasir(makeTenant());
    $try = fn (array $groups) => fillBasics(builder($kasir)->call('create'))->set('groups', $groups)->call('save');
    $g = fn (array $over = []) => array_replace(teaGroups()[0], $over);

    $try([$g(['name' => ' '])])->assertHasErrors('groups.0.name');
    $try([$g(['options' => []])])->assertHasErrors('groups.0.options');
    $try([$g(['selection' => 'banyak'])])->assertHasErrors('groups.0.selection');
    $try([$g(['name' => str_repeat('x', 41)])])->assertHasErrors('groups.0.name');
    $try([$g(), $g(['name' => ' ukuran '])])->assertHasErrors('groups.1.name');

    $opt = fn (string $n, string $d) => ['id' => null, 'k' => 'z'.$n, 'name' => $n, 'delta' => $d];
    $try([$g(['options' => [$opt('', '0')]])])->assertHasErrors('groups.0.options.0.name');
    $try([$g(['options' => [$opt('A', '-1')]])])->assertHasErrors('groups.0.options.0.delta');
    $try([$g(['options' => [$opt('A', '1000001')]])])->assertHasErrors('groups.0.options.0.delta');
    $try([$g(['options' => [$opt('A', 'abc')]])])->assertHasErrors('groups.0.options.0.delta');
    $try([$g(['options' => [$opt('Besar', '0'), $opt('BESAR', '0')]])])->assertHasErrors('groups.0.options.1.name');
    expect(Minuman::count())->toBe(0);
});

test('ubah menu: opsi dimuat, id dipertahankan, hapus yang dibuang', function () {
    $tenant = makeTenant();
    [, $tea, $o] = optionProduct($tenant);
    $c = builder(makeKasir($tenant))->call('edit', 'minuman', $tea->id);

    expect($c->get('calories'))->toBe('450')->and($c->get('groups'))->toHaveCount(2)
        ->and($c->get('groups.0.options.1.name'))->toBe('Besar');

    $c->call('removeOption', 1, 1)->set('groups.0.options.1.delta', '4000')->call('save')->assertHasNoErrors();

    expect(ProductOption::find($o['besar']->id)->price_delta)->toBe(4000)       // same row updated, id kept
        ->and(ProductOption::find($o['pudding']->id))->toBeNull()
        ->and(ProductOption::find($o['boba']->id))->not->toBeNull();

    builder(makeKasir($tenant))->call('edit', 'minuman', $tea->id)->call('removeGroup', 1)->call('save')->assertHasNoErrors();
    expect($tea->optionGroups()->count())->toBe(1)->and(ProductOption::find($o['boba']->id))->toBeNull();
});

test('isolasi tenant: id grup/opsi dari produk lain tidak bisa disisipkan atau diubah', function () {
    $mine = makeTenant();
    [, , $theirs] = optionProduct(); // another tenant's product
    $victimGroupId = $theirs['besar']->group_id;
    $kasir = makeKasir($mine);

    fillBasics(builder($kasir)->call('create'))->set('groups', [
        ['id' => $victimGroupId, 'k' => 'x', 'name' => 'Hijack', 'selection' => 'single', 'required' => false, 'options' => [
            ['id' => $theirs['besar']->id, 'k' => 'y', 'name' => 'Hacked', 'delta' => '0'],
        ]],
    ])->call('save')->assertHasNoErrors();

    expect(ProductOptionGroup::find($victimGroupId)->name)->toBe('Ukuran')
        ->and(ProductOption::find($theirs['besar']->id))->toMatchArray(['name' => 'Besar', 'price_delta' => 3000])
        ->and(Minuman::firstWhere('tenant_id', $mine->id)->optionGroups()->pluck('name')->all())->toBe(['Hijack']);

    // cannot even open another tenant's product to edit its groups
    [, $otherTea] = optionProduct();
    expect(fn () => builder($kasir)->call('edit', 'minuman', $otherTea->id))->toThrow(ModelNotFoundException::class);
});

test('daftar menu menampilkan chip grup opsi dan kalori', function () {
    $tenant = makeTenant();
    optionProduct($tenant);
    makeMakanan($tenant, ['name' => 'Tanpa Kalori']);

    builder(makeKasir($tenant))->assertSee('2 grup opsi')->assertSee('450 kkal')->assertSee('— kkal');
});

test('menu lama tanpa kalori: form kosong dan wajib diisi sebelum simpan', function () {
    $tenant = makeTenant();
    $legacy = makeMakanan($tenant);

    $c = builder(makeKasir($tenant))->call('edit', 'makanan', $legacy->id);
    expect($c->get('calories'))->toBe('');
    $c->call('save')->assertHasErrors('calories');
    $c->set('calories', '320')->set('prepMinutes', '10')->call('save')->assertHasNoErrors();
    expect($legacy->fresh()->calories)->toBe(320);
});

test('/order: produk dengan opsi membuka sheet (flag + kalori; opsi dimuat lewat endpoint), produk biasa tetap Tambah', function () {
    [$tenant, $tea] = optionProduct();
    makeMakanan($tenant, ['name' => 'Roti Bakar', 'calories' => null]);
    $u = makeUser();

    $this->actingAs($u)->get('/order')
        ->assertOk()
        ->assertSee('data-options="1"', false)
        ->assertSee('450 kkal')->assertSee('— kkal')
        ->assertDontSee('Boba banyak')->assertSee('id="opt-sheet"', false);

    $this->actingAs($u)->getJson("/item/minuman/{$tea->id}/options")->assertOk()->assertSee('Boba banyak');
});

test('kasir: produk membawa grup opsi + kalori untuk sheet', function () {
    [$tenant, $tea] = optionProduct();

    $products = Livewire::actingAs(makeKasir($tenant))->test(TenantKasir::class)->assertSee('id="kopt-t"', false)->instance()->products();

    expect($products[0]['calories'])->toBe(450)
        ->and($products[0]['groups'][0]['options'][1])->toBe(['id' => $products[0]['groups'][0]['options'][1]['id'], 'name' => 'Besar', 'delta' => 3000]);
});
