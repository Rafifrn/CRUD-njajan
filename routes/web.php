<?php

use App\Http\Controllers\Admin\MakananController;
use App\Http\Controllers\Admin\MinumanController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\KasirReceiptController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MidtransNotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RevenueExportController;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Tenant;
use App\Support\HomeTenants;
use App\Support\MyOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Halaman publik
|--------------------------------------------------------------------------
*/

Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
Auth::routes(['login' => false]);

/*
|--------------------------------------------------------------------------
| Webhook Midtrans (tanpa CSRF, lihat bootstrap/app.php; keabsahan = signature_key + GET status)
|--------------------------------------------------------------------------
*/

Route::post('/midtrans/notification', MidtransNotificationController::class)->middleware('throttle:120,1')->name('midtrans.notification');

/*
|--------------------------------------------------------------------------
| Halaman user (pelanggan) — perlu login
|--------------------------------------------------------------------------
*/

Route::middleware(['auth'])->group(function () {
    // HOME: daftar tenant UMKM
    Route::get('/home', function () {
        $tenants = HomeTenants::load();

        // the strip is a horizontal carousel: the order with a countdown (diproses) leads, then waiting, then ready; newest first within each
        $activeOrders = MyOrders::today(Auth::user())->where('status', '!=', 'dibatalkan')
            ->sortBy([fn ($a, $b) => array_search($a->status, ['menunggu_pembayaran', 'diproses', 'pending', 'selesai']) <=> array_search($b->status, ['menunggu_pembayaran', 'diproses', 'pending', 'selesai']), fn ($a, $b) => $b->id <=> $a->id])->values();
        $activeOrders->take(3)->load('orderItems:id,order_id,name,qty,options'); // one query for the 3 cards shown

        return view('user.home', compact('tenants', 'activeOrders'));
    })->name('home');

    // ORDER: etalase semua makanan & minuman + filter
    Route::get('/order', function (Request $request) {
        $tenants = Tenant::where('is_active', true)->orderBy('name')->get();
        [$open, $closed] = $tenants->partition(fn (Tenant $t) => $t->isOpenNow());

        // ?tenant= is only ever compared against known slugs in memory (never reaches SQL or the page unvalidated)
        $slug = $request->query('tenant');
        $selected = is_string($slug) ? $tenants->firstWhere('slug', $slug) : null;
        // closed shops' products are hidden unless that shop is asked for explicitly (then read-only)
        $readOnly = $selected && ! $selected->isOpenNow();
        $ids = $readOnly ? [$selected->id] : $open->modelKeys();

        // options are NOT embedded (one tenant could bloat this shared page): only a has_options flag, groups load on tap
        $makanans = Makanan::with('tenant')->withExists('optionGroups as has_options')->orderable()->whereIn('tenant_id', $ids)->get();
        $minumans = Minuman::with('tenant')->withExists('optionGroups as has_options')->orderable()->whereIn('tenant_id', $ids)->get();

        return view('user.order', compact('makanans', 'minumans', 'open', 'closed', 'selected', 'readOnly'));
    })->name('order');

    // PESANAN: status order user yang login
    Route::get('/pesanan', [OrderController::class, 'myOrders'])->name('pesanan');

    // Status ringkas pesanan hari ini (poll toaster, hanya saat ada pesanan aktif)
    Route::get('/pesanan/status', [OrderController::class, 'status'])->middleware('throttle:60,1')->name('pesanan.status');

    // HISTORY: histori semua order user
    Route::get('/history', [OrderController::class, 'history'])->name('history');

    // Struk digital
    Route::get('/struk/{groupCode}', [PaymentController::class, 'struk'])->name('struk');

    // Checkout multi-tenant (AJAX)
    Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('throttle:checkout')->name('checkout');

    // Detail item (dipakai menu order)
    Route::get('/item/{kategori}/{id}', [MenuController::class, 'getItemData']);

    // Opsi satu produk (dimuat saat pelanggan membuka sheet opsi di /order)
    Route::get('/item/{kategori}/{id}/options', [MenuController::class, 'getItemOptions'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Redirect setelah login berdasarkan role (fallback)
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    if (Auth::check()) {
        return match (Auth::user()->role) {
            'admin' => redirect('/admin/dashboard'),
            'tenant' => redirect('/tenant/orders'),
            default => redirect('/home'),
        };
    }

    return redirect('/login');
});

Route::get('/landing', function () {
    return redirect('/home');
})->name('landing');

/*
|--------------------------------------------------------------------------
| Halaman tenant (kasir) — Livewire, perlu role tenant
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'tenant'])->prefix('tenant')->group(function () {
    Route::view('/', 'tenant.orders')->name('tenant.orders');
    Route::view('/orders', 'tenant.orders')->name('tenant.orders.page');
    Route::view('/products', 'tenant.products')->name('tenant.products');
    Route::view('/kasir', 'tenant.kasir')->name('tenant.kasir');
    Route::get('/kasir/struk/{order:kode}', KasirReceiptController::class)->name('tenant.kasir.struk');
    Route::view('/toko', 'tenant.toko')->name('tenant.toko');
    Route::view('/omzet', 'tenant.omzet')->name('tenant.omzet');
    Route::get('/omzet/export', [RevenueExportController::class, 'tenant'])->middleware('throttle:10,1')->name('tenant.omzet.export');
});

/*
|--------------------------------------------------------------------------
| Halaman admin — Livewire, perlu role admin
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    Route::view('/dashboard', 'admin.dashboard')->name('admin.dashboard');
    Route::view('/tenants', 'admin.tenants')->name('admin.tenants');
    Route::view('/orders', 'admin.orders')->name('admin.orders');
    Route::view('/users', 'admin.users')->name('admin.users');
    Route::view('/omzet', 'admin.omzet')->name('admin.omzet');
    Route::get('/omzet/export', [RevenueExportController::class, 'admin'])->middleware('throttle:10,1')->name('admin.omzet.export');

    // CRUD makanan & minuman (legacy blade, tetap berfungsi)
    Route::get('/makanan', [MakananController::class, 'index'])->name('admin.makanan.index');
    Route::get('/makanan/create', [MakananController::class, 'create'])->name('admin.makanan.create');
    Route::post('/makanan', [MakananController::class, 'store'])->name('admin.makanan.store');
    Route::get('/makanan/{id}/edit', [MakananController::class, 'edit'])->name('admin.makanan.edit');
    Route::put('/makanan/{id}', [MakananController::class, 'update'])->name('admin.makanan.update');
    Route::delete('/makanan/{id}', [MakananController::class, 'destroy'])->name('admin.makanan.destroy');

    Route::get('/minuman', [MinumanController::class, 'index'])->name('admin.minuman.index');
    Route::get('/minuman/create', [MinumanController::class, 'create'])->name('admin.minuman.create');
    Route::post('/minuman', [MinumanController::class, 'store'])->name('admin.minuman.store');
    Route::get('/minuman/{id}/edit', [MinumanController::class, 'edit'])->name('admin.minuman.edit');
    Route::put('/minuman/{id}', [MinumanController::class, 'update'])->name('admin.minuman.update');
    Route::delete('/minuman/{id}', [MinumanController::class, 'destroy'])->name('admin.minuman.destroy');

    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('admin.orders.show');
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])->name('admin.orders.updateStatus');
});

/*
|--------------------------------------------------------------------------
| Pembayaran (halaman bayar Snap, hasil dari DB, bukan dari query string)
|--------------------------------------------------------------------------
*/

Route::get('/payment/{groupCode}/pay', [CheckoutController::class, 'pay'])->middleware('auth')->name('payment.pay');
Route::post('/payment/{groupCode}/snap', [CheckoutController::class, 'snap'])->middleware(['auth', 'throttle:payment-token'])->name('payment.snap');
Route::get('/payment/{groupCode}/state', [CheckoutController::class, 'state'])->middleware(['auth', 'throttle:60,1'])->name('payment.state');

Route::get('/payment/{groupCode}/success', [CheckoutController::class, 'success'])
    ->middleware('auth')
    ->name('payment.success');
Route::get('/payment/{groupCode}/failed', [CheckoutController::class, 'failed'])
    ->middleware('auth')
    ->name('payment.failed');
