<?php

use App\Livewire\AdminDashboard;
use App\Livewire\AdminOrders;
use App\Livewire\AdminTenants;
use App\Livewire\AdminUsers;
use App\Livewire\TenantOrders;
use App\Livewire\TenantProducts;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

function checkoutAs(User $user, array $items)
{
    return test()->actingAs($user)->postJson('/checkout', ['items' => $items]);
}

// --- 1. inactive tenant -------------------------------------------------

test('produk tenant nonaktif tidak tampil di /order', function () {
    $aktif = makeMakanan(makeTenant(), ['name' => 'Soto Aktif']);
    $mati = makeMakanan(makeTenant(false), ['name' => 'Soto Mati']);
    makeMinuman(makeTenant(false), ['name' => 'Es Mati']);

    $this->actingAs(makeUser())->get('/order')
        ->assertOk()
        ->assertSee($aktif->name)
        ->assertDontSee($mati->name)
        ->assertDontSee('Es Mati');
});

test('checkout produk tenant nonaktif ditolak 422 dengan nama produk', function () {
    $p = makeMakanan(makeTenant(false), ['name' => 'Bakso Tutup']);

    checkoutAs(makeUser(), [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->assertStatus(422)
        ->assertJsonFragment(['success' => false])
        ->assertSeeText('Bakso Tutup');

    expect(Order::count())->toBe(0);
});

// --- 2. tenant_id NULL + IsTenant ----------------------------------------

test('produk tanpa tenant tidak tampil dan tidak bisa dipesan', function () {
    $p = makeMakanan(null, ['name' => 'Yatim Piatu']);

    $this->actingAs(makeUser())->get('/order')->assertOk()->assertDontSee('Yatim Piatu');

    checkoutAs(makeUser(), [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->assertStatus(422)
        ->assertSeeText('Yatim Piatu');
});

test('detail item produk tenant nonaktif 404', function () {
    $p = makeMakanan(makeTenant(false));

    $this->actingAs(makeUser())->getJson("/item/makanan/{$p->id}")->assertNotFound();
});

test('akun tenant tanpa toko mendapat 403 yang jelas, bukan 500', function () {
    $kasir = makeUser('tenant');

    $this->actingAs($kasir)->get('/tenant/orders')
        ->assertForbidden()
        ->assertSee('belum terhubung ke toko');
    $this->actingAs($kasir)->get('/tenant/products')->assertForbidden();
});

// --- 3. qty validation / merge / generic errors ---------------------------

test('checkout menolak qty di luar 1..99 dan non-integer', function ($qty) {
    $p = makeMakanan(makeTenant());

    checkoutAs(makeUser(), [['product_type' => 'makanan', 'id' => $p->id, 'qty' => $qty]])
        ->assertStatus(422);

    expect(Order::count())->toBe(0);
})->with([0, -1, 100, 1.5, 'abc', 1000000]);

test('checkout menggabungkan baris duplikat', function () {
    $p = makeMakanan(makeTenant(), ['price' => 10000]);

    checkoutAs(makeUser(), [
        ['product_type' => 'makanan', 'id' => $p->id, 'qty' => 2],
        ['product_type' => 'makanan', 'id' => $p->id, 'qty' => 3],
    ])->assertOk();

    $order = Order::sole();
    expect($order->orderItems)->toHaveCount(1)
        ->and($order->orderItems->first()->qty)->toBe(5)
        ->and((int) $order->total)->toBe(50000);
});

test('checkout menolak gabungan baris duplikat di atas 99', function () {
    $p = makeMakanan(makeTenant());

    checkoutAs(makeUser(), [
        ['product_type' => 'makanan', 'id' => $p->id, 'qty' => 60],
        ['product_type' => 'makanan', 'id' => $p->id, 'qty' => 60],
    ])->assertStatus(422);

    expect(Order::count())->toBe(0);
});

test('checkout tidak membocorkan pesan exception ke klien', function () {
    $p = makeMakanan(makeTenant());
    Log::spy();
    Order::creating(fn () => throw new RuntimeException('SQLSTATE rahasia db'));

    checkoutAs(makeUser(), [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]])
        ->assertStatus(500)
        ->assertDontSeeText('SQLSTATE')
        ->assertJsonFragment(['success' => false]);

    Log::shouldHaveReceived('error')->once();
});

// --- 4. user delete keeps orders --------------------------------------------

test('menghapus user tidak menghapus pesanannya', function () {
    $user = makeUser();
    $p = makeMakanan(makeTenant());
    checkoutAs($user, [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]])->assertOk();

    $user->delete();

    expect(Order::count())->toBe(1)
        ->and(Order::sole()->user_id)->toBeNull();
});

// --- 5. Livewire component authorization ------------------------------------

test('non-admin tidak bisa memuat komponen admin', function (string $component) {
    Livewire::actingAs(makeKasir())->test($component)->assertForbidden();
    Livewire::actingAs(makeUser())->test($component)->assertForbidden();
})->with([AdminUsers::class, AdminTenants::class, AdminOrders::class, AdminDashboard::class]);

test('non-admin memanggil AdminUsers::save gagal walau snapshot dari admin', function () {
    $admin = makeUser('admin');
    $component = Livewire::actingAs($admin)->test(AdminUsers::class)
        ->set('name', 'Penyusup')
        ->set('email', 'x@example.com')
        ->set('phone', '081234567890')
        ->set('password', 'rahasia1')
        ->set('role', 'admin');

    auth()->login(makeUser());
    $component->call('save')->assertForbidden();

    expect(User::where('email', 'x@example.com')->exists())->toBeFalse();
});

test('non-tenant tidak bisa memuat komponen tenant', function (string $component) {
    Livewire::actingAs(makeUser('admin'))->test($component)->assertForbidden();
    Livewire::actingAs(makeUser())->test($component)->assertForbidden();
    Livewire::actingAs(makeUser('tenant'))->test($component)->assertForbidden(); // tanpa toko
})->with(['orders' => TenantOrders::class, 'products' => TenantProducts::class]);

// --- 6. AdminOrders search grouping -----------------------------------------

test('pencarian admin orders tetap menghormati filter status', function () {
    $tenant = makeTenant();
    $budi = makeUser('user', ['name' => 'Budi Santoso']);
    $base = ['tenant_id' => $tenant->id, 'items' => [], 'total' => 1000, 'payment_status' => 'paid', 'order_date' => now()];
    Order::create($base + ['user_id' => $budi->id, 'kode' => 'ORD-PENDING1', 'status' => 'pending']);
    Order::create($base + ['user_id' => $budi->id, 'kode' => 'ORD-SELESAI1', 'status' => 'selesai']);

    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)
        ->set('filterStatus', 'selesai')
        ->set('search', 'ORD-')
        ->assertSee('ORD-SELESAI1')
        ->assertDontSee('ORD-PENDING1');
});

// --- 7. temp upload disk configurable ----------------------------------------

test('disk upload sementara livewire bisa diatur lewat env', function () {
    expect(file_get_contents(config_path('livewire.php')))
        ->toContain("env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK')")
        ->and(config('filesystems.disks.livewire_tmp.driver'))->toBe('local');
});
