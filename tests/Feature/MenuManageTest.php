<?php

use App\Livewire\TenantProducts;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(fn () => Storage::fake('public'));

function menuPage($kasir)
{
    return Livewire::actingAs($kasir)->test(TenantProducts::class);
}

// --- create / validation ---------------------------------------------------------

test('tenant menambah menu dengan foto dan kategori jajanan, langsung tampil di /order', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);

    menuPage($kasir)
        ->call('create')
        ->set('category', 'jajanan')
        ->set('name', '  Cilok Bumbu  ')
        ->set('price', '8.000')->set('calories', '300')->set('prepMinutes', '10')
        ->set('image', UploadedFile::fake()->image('cilok.jpg', 400, 300))
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    $item = Makanan::firstWhere('tenant_id', $tenant->id);
    expect($item->name)->toBe('Cilok Bumbu')
        ->and($item->category)->toBe('jajanan')
        ->and((int) $item->price)->toBe(8000);
    Storage::disk('public')->assertExists($item->image);

    $this->actingAs(makeUser())->get('/order')->assertSee('Cilok Bumbu');
});

test('kategori Minuman disimpan di tabel minumen', function () {
    $tenant = makeTenant();

    menuPage(makeKasir($tenant))->call('create')
        ->set('category', 'minuman')->set('name', 'Es Jeruk')->set('price', '7000')->set('calories', '300')->set('prepMinutes', '10')
        ->call('save')->assertHasNoErrors();

    expect(Minuman::where('tenant_id', $tenant->id)->where('name', 'Es Jeruk')->exists())->toBeTrue()
        ->and(Makanan::count())->toBe(0);
});

test('nama wajib dan unik per tenant (tanpa beda huruf besar/spasi, lintas kategori)', function () {
    $tenant = makeTenant();
    makeMakanan($tenant, ['name' => 'Nasi Goreng']);
    makeMakanan(makeTenant(), ['name' => 'Es Teh']);

    menuPage(makeKasir($tenant))->call('create')
        ->set('name', '')->set('price', '5000')->set('calories', '300')->set('prepMinutes', '10')->call('save')
        ->assertHasErrors(['name' => 'required'])
        ->assertDispatched('form-invalid')
        ->set('category', 'minuman')->set('name', '  nasi GORENG ')->call('save')
        ->assertHasErrors('name')
        ->assertSee('sudah ada');

    // same name at another tenant is fine
    menuPage(makeKasir($tenant))->call('create')
        ->set('category', 'minuman')->set('name', 'Es Teh')->set('price', '5000')->set('calories', '300')->set('prepMinutes', '10')
        ->call('save')->assertHasNoErrors();
});

test('mengubah menu tanpa ganti nama tidak bentrok dengan dirinya sendiri', function () {
    $tenant = makeTenant();
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);

    menuPage(makeKasir($tenant))->call('edit', 'makanan', $nasi->id)
        ->set('price', '17000')->set('calories', '300')->set('prepMinutes', '10')->call('save')->assertHasNoErrors();

    expect((int) $nasi->fresh()->price)->toBe(17000);
});

test('menu yang dihapus tidak menghalangi nama yang sama', function () {
    $tenant = makeTenant();
    makeMakanan($tenant, ['name' => 'Sate Ayam'])->delete();

    menuPage(makeKasir($tenant))->call('create')
        ->set('name', 'Sate Ayam')->set('price', '20000')->set('calories', '300')->set('prepMinutes', '10')->call('save')->assertHasNoErrors();
});

test('harga harus bilangan bulat Rp100 sampai Rp10.000.000', function (string $price, bool $ok) {
    $page = menuPage(makeKasir())->call('create')
        ->set('name', 'Menu Uji')->set('price', $price)->set('calories', '300')->set('prepMinutes', '10')->call('save');

    $ok ? $page->assertHasNoErrors() : $page->assertHasErrors('price');
})->with([
    'di bawah minimum' => ['99', false],
    'nol' => ['0', false],
    'desimal' => ['15000,5', false],
    'huruf' => ['abc', false],
    'di atas maksimum' => ['10000001', false],
    'minimum' => ['100', true],
    'maksimum' => ['10.000.000', true],
]);

// --- image upload ----------------------------------------------------------------

test('file bukan gambar memberi pesan inline, bukan error 500', function () {
    menuPage(makeKasir())->call('create')
        ->set('image', UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf'))
        ->assertHasErrors('image')
        ->assertSee('bukan gambar')
        ->assertSet('image', null)
        ->assertOk();
});

test('foto HEIC ditolak dengan pesan jelas', function () {
    menuPage(makeKasir())->call('create')
        ->set('image', UploadedFile::fake()->create('IMG_0001.HEIC', 500, 'image/heic'))
        ->assertHasErrors('image')
        ->assertSee('HEIC')
        ->assertSet('image', null);
});

test('mengganti foto menghapus file lama', function () {
    $tenant = makeTenant();
    Storage::disk('public')->put('produk/lama.jpg', 'x');
    $nasi = makeMakanan($tenant, ['image' => 'produk/lama.jpg', 'calories' => 100]);

    menuPage(makeKasir($tenant))->call('edit', 'makanan', $nasi->id)
        ->set('image', UploadedFile::fake()->image('baru.png', 300, 300))
        ->call('save')->assertHasNoErrors();

    Storage::disk('public')->assertMissing('produk/lama.jpg');
    Storage::disk('public')->assertExists($nasi->fresh()->image);
});

// --- list actions ----------------------------------------------------------------

test('toggle habis langsung tersimpan dan memberi toast', function () {
    $tenant = makeTenant();
    $teh = makeMinuman($tenant, ['name' => 'Es Teh Manis']);

    menuPage(makeKasir($tenant))
        ->call('toggleAvailable', 'minuman', $teh->id)
        ->assertDispatched('toast');

    expect($teh->fresh()->is_available)->toBeFalse();
    $this->actingAs(makeUser())->get('/order')->assertDontSee('Es Teh Manis');
});

test('hapus = soft delete, file foto dihapus, riwayat pesanan tetap', function () {
    $tenant = makeTenant();
    Storage::disk('public')->put('produk/sate.jpg', 'x');
    $sate = makeMakanan($tenant, ['name' => 'Sate Ayam', 'image' => 'produk/sate.jpg']);
    $order = Order::create(['tenant_id' => $tenant->id, 'kode' => 'ORD-SATE01', 'items' => [], 'total' => 20000,
        'status' => 'selesai', 'payment_status' => 'paid', 'order_date' => now()]);
    OrderItem::create(['order_id' => $order->id, 'product_type' => 'makanan', 'product_id' => $sate->id,
        'name' => 'Sate Ayam', 'price' => 20000, 'qty' => 1, 'subtotal' => 20000]);

    menuPage(makeKasir($tenant))->call('delete', 'makanan', $sate->id)->assertDispatched('toast');

    expect(Makanan::find($sate->id))->toBeNull()
        ->and(Makanan::withTrashed()->find($sate->id)->trashed())->toBeTrue()
        ->and(OrderItem::where('product_id', $sate->id)->value('name'))->toBe('Sate Ayam');
    Storage::disk('public')->assertMissing('produk/sate.jpg');
});

test('tenant lain tidak bisa mengubah, toggle, atau menghapus menu', function (string $action, array $extra) {
    $nasi = makeMakanan(makeTenant(), ['name' => 'Nasi Milik A']);

    expect(fn () => menuPage(makeKasir())->call($action, 'makanan', $nasi->id, ...$extra))
        ->toThrow(ModelNotFoundException::class);

    $fresh = $nasi->fresh();
    expect($fresh)->not->toBeNull()->and($fresh->is_available)->toBeTrue();
})->with([
    'edit' => ['edit', []],
    'toggle' => ['toggleAvailable', []],
    'delete' => ['delete', []],
]);

test('menyimpan dengan editId milik tenant lain ditolak', function () {
    $nasi = makeMakanan(makeTenant(), ['name' => 'Nasi Milik A', 'price' => 15000]);
    $kasirB = makeKasir();
    $own = makeMakanan($kasirB->tenant, ['name' => 'Punya B']);

    expect(fn () => menuPage($kasirB)->call('edit', 'makanan', $own->id)
        ->set('editId', $nasi->id)->set('price', '100')->set('calories', '300')->set('prepMinutes', '10')->call('save'))
        ->toThrow(Exception::class);

    expect((int) $nasi->fresh()->price)->toBe(15000);
});

test('tipe produk tidak dikenal ditolak', function () {
    $nasi = makeMakanan(makeTenant());
    expect(fn () => menuPage(makeKasir())->call('toggleAvailable', 'users', $nasi->id))->toThrow(Exception::class);
});

test('tenant nonaktif tidak bisa menyimpan menu', function () {
    $tenant = makeTenant(false);

    menuPage(makeKasir($tenant))->call('create')
        ->set('name', 'Menu Baru')->set('price', '5000')->set('calories', '300')->set('prepMinutes', '10')->call('save')
        ->assertDispatched('toast');

    expect(Makanan::count())->toBe(0);
});

test('tambah cepat: nama + harga + kategori', function () {
    $tenant = makeTenant();

    menuPage(makeKasir($tenant))
        ->set('qaName', 'Pisang Goreng')->set('qaPrice', '6000')->set('qaCalories', '300')->set('qaPrepMinutes', '10')->set('qaCategory', 'jajanan')
        ->call('quickAdd')
        ->assertHasNoErrors()
        ->assertSet('qaName', '')
        ->assertSee('Pisang Goreng');

    expect(Makanan::where('tenant_id', $tenant->id)->where('category', 'jajanan')->count())->toBe(1);

    menuPage(makeKasir($tenant))
        ->set('qaName', 'pisang goreng')->set('qaPrice', '50')->set('qaCalories', '300')->set('qaPrepMinutes', '10')->call('quickAdd')
        ->assertHasErrors(['qaName', 'qaPrice']);
});

test('pencarian, filter habis, dan empty state', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);

    menuPage($kasir)->assertSee('Belum ada menu');

    makeMakanan($tenant, ['name' => 'Bakso Urat']);
    makeMinuman($tenant, ['name' => 'Es Campur', 'is_available' => false]);

    menuPage($kasir)
        ->set('search', 'bakso')->assertSee('Bakso Urat')->assertDontSee('Es Campur')
        ->set('search', 'rendang')->assertSee('Tidak ada menu yang cocok')
        ->set('search', '')->set('filter', 'habis')->assertSee('Es Campur')->assertDontSee('Bakso Urat');
});

test('halaman produk tidak memakai wire:poll dan memuat dengan skeleton', function () {
    $kasir = makeKasir();
    $html = $this->actingAs($kasir)->get('/tenant/products')->assertOk()->getContent();

    expect($html)->not->toContain('wire:poll')->toContain('Memuat menu');
});
