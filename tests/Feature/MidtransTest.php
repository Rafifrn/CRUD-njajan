<?php

/*
 * Round 7: Midtrans Snap replaces the payment bypass (docs/adr/0004, docs/payments-midtrans.md).
 * Both Midtrans HTTP calls (Snap create, GET status) are ALWAYS faked with Http::fake; keys below are dummies.
 */

use App\Livewire\AdminOrders;
use App\Livewire\TenantOrders;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\MidtransService;
use App\Services\QueueNumber;
use App\Services\RevenueReport;
use App\Services\WalkInOrderService;
use App\Support\QueueEta;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

const MT_SERVER = 'SB-Mid-server-FAKE-0000';
const MT_SIG = 'FAKE-SIGNATURE-SECRET-0000';
const MT_SIG_OLD = 'FAKE-SIGNATURE-SECRET-OLD';
const MT_CLIENT = 'SB-Mid-client-FAKE-0000';
const MT_SNAP = 'https://app.sandbox.midtrans.com/snap/v1/transactions';
const MT_API = 'https://api.sandbox.midtrans.com/v2/*/status';

beforeEach(function () {
    config(['services.midtrans.enabled' => true, 'services.midtrans.is_production' => false,
        'services.midtrans.server_key' => MT_SERVER, 'services.midtrans.client_key' => MT_CLIENT,
        'services.midtrans.signature_keys' => [MT_SIG, MT_SIG_OLD]]);
    $this->travelTo(now()->setTime(10, 0));
});

/** Http::fake appends stubs and the FIRST matching one wins: start from a clean client (and a clean request record) every time. */
function mtHttp(): void
{
    Http::swap(new Factory);
}

function mtFake(?array $status = null, string $token = 'SNAP-TOKEN-1'): void
{
    mtHttp();
    $fakes = [MT_SNAP => Http::response(['token' => $token, 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/'.$token], 201)];
    if ($status !== null) {
        $fakes[MT_API] = Http::response($status);
    }
    Http::fake($fakes);
}

/** @return array{0: Payment, 1: Order, 2: User, 3: Tenant} one online checkout with the gateway on */
function mtPlace(?Tenant $tenant = null, int $qty = 1): array
{
    mtFake();
    $tenant ??= makeTenant();
    $p = makeMakanan($tenant, ['price' => 15000]);
    $user = makeUser();
    test()->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $p->id, 'qty' => $qty]]])->assertOk();

    return [Payment::latest('id')->first(), Order::latest('id')->first(), $user, $tenant];
}

function mtBody(Payment $p, array $o = []): array
{
    return $o + ['order_id' => $p->gateway_order_id, 'status_code' => '200', 'gross_amount' => number_format((float) $p->amount, 2, '.', ''),
        'transaction_status' => 'settlement', 'fraud_status' => 'accept', 'transaction_id' => 'tx-0001', 'payment_type' => 'gopay', 'transaction_time' => '2026-12-15 10:01:00'];
}

function mtSign(array $b, string $secret = MT_SIG): array
{
    return $b + ['signature_key' => hash('sha512', $b['order_id'].$b['status_code'].$b['gross_amount'].$secret)];
}

/** Webhook with a valid signature. $api = what GET status answers (defaults to the same as the notification). */
function mtNotify(Payment $p, array $o = [], ?array $api = null, string $secret = MT_SIG)
{
    $body = mtBody($p, $o);
    mtFake($api ?? $body);

    return test()->postJson('/midtrans/notification', mtSign($body, $secret));
}

function mtStatusCalls(): int
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), '/status'))->count();
}

// ---- token creation ---------------------------------------------------------------------------------

test('checkout (flag on): pesanan menunggu_pembayaran tanpa nomor antrian, token Snap dikembalikan, tanpa rahasia', function () {
    mtFake();
    $tenant = makeTenant();
    $nasi = makeMakanan($tenant, ['price' => 15000]);
    $res = $this->actingAs(makeUser())->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 2]]])
        ->assertOk()->assertJson(['success' => true, 'snap_token' => 'SNAP-TOKEN-1', 'client_key_present' => true]);

    $order = Order::sole();
    $payment = Payment::sole();
    expect($order->status)->toBe('menunggu_pembayaran')->and($order->payment_status)->toBe('unpaid')->and($order->queue_number)->toBeNull()
        ->and($payment->status)->toBe('pending')->and($payment->provider)->toBe('midtrans')->and($payment->attempts)->toBe(1)
        ->and($payment->gateway_order_id)->toBe($payment->group_code.'-1')->and($payment->snap_token)->toBe('SNAP-TOKEN-1')
        ->and($payment->expires_at->between(now()->addMinutes(29), now()->addMinutes(31)))->toBeTrue()
        ->and($res->json('redirect_url'))->toContain('/payment/'.$payment->group_code.'/pay');
    foreach ([MT_SERVER, MT_SIG, MT_SIG_OLD] as $secret) {
        expect($res->getContent())->not->toContain($secret);
    }
});

test('payload Snap: item_details berjumlah persis gross_amount, expiry 30 menit, order_id aman, callbacks.finish, Basic auth Server Key', function () {
    mtFake();
    $a = makeTenant();
    $b = makeTenant();
    $x = makeMakanan($a, ['price' => 12500, 'name' => str_repeat('Nasi Goreng Spesial ', 5)]);
    $y = makeMinuman($b, ['price' => 4000]);
    $this->actingAs(makeUser())->postJson('/checkout', ['items' => [
        ['product_type' => 'makanan', 'id' => $x->id, 'qty' => 3], ['product_type' => 'minuman', 'id' => $y->id, 'qty' => 2],
    ]])->assertOk();

    $payment = Payment::sole();
    $sent = Http::recorded(fn (Request $r) => $r->url() === MT_SNAP)->sole()[0];
    $d = $sent->data();
    expect($d['transaction_details'])->toBe(['order_id' => $payment->gateway_order_id, 'gross_amount' => 45500])
        ->and(collect($d['item_details'])->sum(fn ($i) => $i['price'] * $i['quantity']))->toBe(45500)
        ->and(collect($d['item_details'])->every(fn ($i) => is_int($i['price']) && mb_strlen($i['name']) <= 50 && strlen($i['id']) <= 50))->toBeTrue()
        ->and($d['expiry'])->toBe(['unit' => 'minutes', 'duration' => 30])
        ->and($d['callbacks']['finish'])->toBe(route('payment.success', $payment->group_code))
        ->and($d['transaction_details']['order_id'])->toMatch('/^[A-Za-z0-9._~-]{1,50}$/')
        ->and($sent->header('Authorization')[0])->toBe('Basic '.base64_encode(MT_SERVER.':'));
});

test('item_details yang tidak berjumlah gross_amount ditolak sebelum memanggil Midtrans (fail closed)', function () {
    [$payment] = mtPlace();
    $payment->orders->first()->orderItems()->update(['unit_price' => 1]); // corrupt snapshot
    mtHttp();
    Http::fake();
    $payment->update(['snap_token' => null]);

    expect(fn () => app(MidtransService::class)->createSnapToken($payment->fresh()))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

test('flag on tanpa kunci: gagal tertutup, tidak ada pesanan, tidak ada panggilan, tidak jatuh ke bypass', function () {
    config(['services.midtrans.server_key' => null]);
    mtHttp();
    Http::fake();
    $p = makeMakanan(makeTenant());

    $this->actingAs(makeUser())->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]]])
        ->assertStatus(503)->assertJson(['success' => false]);

    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

test('Midtrans down saat membuat token: pesanan tersimpan menunggu pembayaran, 502 tanpa detail', function () {
    mtHttp();
    Http::fake([MT_SNAP => Http::response(['error_messages' => ['internal SECRET-DETAIL']], 500)]);
    $p = makeMakanan(makeTenant());

    $res = $this->actingAs(makeUser())->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]]])
        ->assertStatus(502)->assertJson(['success' => false]);

    expect($res->getContent())->not->toContain('SECRET-DETAIL')
        ->and(Order::sole()->status)->toBe('menunggu_pembayaran')->and(Payment::sole()->snap_token)->toBeNull();
});

// ---- flag off keeps today's bypass ----------------------------------------------------------------------

test('flag off: perilaku lama (bypass): lunas, antrian langsung, tanpa panggilan Midtrans, webhook 404', function () {
    config(['services.midtrans.enabled' => false]);
    mtHttp();
    Http::fake();
    $tenant = makeTenant();
    $p = makeMakanan($tenant);

    $this->actingAs(makeUser())->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $p->id, 'qty' => 1]]])
        ->assertOk()->assertJson(['success' => true, 'message' => 'Pesanan berhasil dibuat dan otomatis terbayar.']);

    $order = Order::sole();
    expect($order->status)->toBe('pending')->and($order->payment_status)->toBe('paid')->and($order->queue_number)->toBe(1)
        ->and($order->payment->provider)->toBe('bypass')->and($order->payment->method)->toBe('bypass')->and($order->payment->methodLabel())->toBe('Online');
    Http::assertNothingSent();
    $this->postJson('/midtrans/notification', ['order_id' => 'x'])->assertNotFound();
});

test('kasir/walk-in tetap manual walau gateway aktif: langsung masuk antrian, provider manual, tanpa panggilan Midtrans', function () {
    mtHttp();
    Http::fake();
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['price' => 15000]);

    $order = app(WalkInOrderService::class)->create($kasir, [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]], null, null, 'cash', 20000, 'walkin-1');

    expect($order->status)->toBe('pending')->and($order->queue_number)->toBe(1)->and($order->payment->provider)->toBe('manual')->and($order->payment->methodLabel())->toBe('Tunai');
    Http::assertNothingSent();
});

// ---- webhook: authenticity ---------------------------------------------------------------------------------

test('webhook: signature salah atau hilang => 403 tanpa perubahan dan tanpa panggilan API', function (?string $sig) {
    [$payment] = mtPlace();
    $body = mtBody($payment);
    mtFake($body);
    $sig === null || $body['signature_key'] = $sig;

    $this->postJson('/midtrans/notification', $body)->assertForbidden();

    expect($payment->fresh()->status)->toBe('pending')->and(Order::sole()->status)->toBe('menunggu_pembayaran');
    expect(mtStatusCalls())->toBe(0);
})->with(['salah' => [str_repeat('0', 128)], 'hilang' => [null], 'kosong' => ['']]);

test('webhook: signature dari Server Key (bukan Signature Secret Key) ditolak; kunci sebelumnya (rotasi) diterima', function () {
    [$payment] = mtPlace();
    mtNotify($payment, [], null, MT_SERVER)->assertForbidden();
    expect($payment->fresh()->status)->toBe('pending');

    mtNotify($payment, [], null, MT_SIG_OLD)->assertOk();
    expect($payment->fresh()->status)->toBe('paid');
});

test('webhook tanpa Signature Secret Key terkonfigurasi: gagal tertutup (503), tanpa perubahan', function () {
    [$payment] = mtPlace();
    config(['services.midtrans.signature_keys' => []]);

    mtNotify($payment)->assertStatus(503);
    expect($payment->fresh()->status)->toBe('pending');
});

test('webhook: bentuk JSON salah => 400', function () {
    $this->postJson('/midtrans/notification', ['hello' => 'x'])->assertStatus(400);
    $this->postJson('/midtrans/notification', ['order_id' => ['a'], 'status_code' => '200', 'gross_amount' => '1.00', 'signature_key' => 'x'])->assertStatus(400);
});

test('webhook tidak butuh CSRF/login (middleware penuh aktif)', function () {
    [$payment] = mtPlace();
    $this->withMiddleware();
    mtNotify($payment)->assertOk();
    expect($payment->fresh()->status)->toBe('paid');
});

// ---- webhook: state machine -------------------------------------------------------------------------------

test('pending -> settlement: lunas, nomor antrian diberikan SAAT dibayar, struk/omzet ikut', function () {
    $tenant = makeTenant();
    [$payment, $order] = mtPlace($tenant);
    mtNotify($payment, ['transaction_status' => 'pending', 'status_code' => '201'])->assertOk();
    expect($order->fresh()->status)->toBe('menunggu_pembayaran')->and($order->fresh()->queue_number)->toBeNull()->and($payment->fresh()->gateway_status)->toBe('pending');

    mtNotify($payment)->assertOk();
    $payment->refresh();
    $order->refresh();
    expect($payment->status)->toBe('paid')->and($payment->paid_at)->not->toBeNull()->and($payment->gateway_transaction_id)->toBe('tx-0001')
        ->and($payment->method)->toBe('gopay')->and($payment->methodLabel())->toBe('GoPay')
        ->and($order->status)->toBe('pending')->and($order->payment_status)->toBe('paid')->and($order->queue_number)->toBe(1)
        ->and($order->statusLogs()->orderBy('id')->pluck('to_status')->all())->toBe(['pending']);
});

test('settlement ganda idempoten: tidak ada nomor/log/penulisan kedua', function () {
    [$payment, $order] = mtPlace();
    mtNotify($payment)->assertOk();
    $paidAt = $payment->fresh()->paid_at;
    $this->travel(5)->minutes();
    Log::spy();

    mtNotify($payment)->assertOk();
    mtNotify($payment, ['transaction_status' => 'settlement'])->assertOk();

    Log::shouldNotHaveReceived('warning'); // a duplicate is not a "late settlement"

    expect($order->fresh()->queue_number)->toBe(1)->and($order->statusLogs()->count())->toBe(1)->and($payment->fresh()->paid_at->equalTo($paidAt))->toBeTrue();
});

test('API menang: notifikasi bilang settlement tapi GET status bilang pending => tidak berubah', function () {
    [$payment] = mtPlace();

    mtNotify($payment, [], mtBody($payment, ['transaction_status' => 'pending', 'status_code' => '201']))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')->and(Order::sole()->status)->toBe('menunggu_pembayaran')->and(mtStatusCalls())->toBe(1);
});

test('API menang: notifikasi palsu-bertanda-tangan "expire" tapi API settlement => lunas', function () {
    [$payment] = mtPlace();
    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'], mtBody($payment))->assertOk();
    expect($payment->fresh()->status)->toBe('paid');
});

test('gross_amount tidak sama dengan payments.amount (notifikasi ATAU API) => log + 200, tanpa perubahan', function () {
    [$payment] = mtPlace();

    mtNotify($payment, ['gross_amount' => '1000.00'])->assertOk();
    mtNotify($payment, [], mtBody($payment, ['gross_amount' => '1000.00']))->assertOk();
    mtNotify($payment, [], mtBody($payment, ['order_id' => 'LAIN-1']))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')->and(Order::sole()->status)->toBe('menunggu_pembayaran');
});

test('capture + challenge tetap pending (dan dicatat); capture + accept => lunas', function () {
    [$payment] = mtPlace();
    mtNotify($payment, ['transaction_status' => 'capture', 'fraud_status' => 'challenge', 'payment_type' => 'credit_card'])->assertOk();
    expect($payment->fresh()->status)->toBe('pending')->and($payment->fresh()->gateway_status)->toBe('capture')->and(Order::sole()->status)->toBe('menunggu_pembayaran');

    mtNotify($payment, ['transaction_status' => 'capture', 'fraud_status' => 'accept', 'payment_type' => 'credit_card'])->assertOk();
    expect($payment->fresh()->status)->toBe('paid')->and(Order::sole()->queue_number)->toBe(1);
});

test('deny/cancel/failure => failed + pesanan dibatalkan tanpa memakai nomor', function (string $s, string $code) {
    $tenant = makeTenant();
    [$payment] = mtPlace($tenant);

    mtNotify($payment, ['transaction_status' => $s, 'status_code' => $code])->assertOk();

    $order = Order::sole();
    expect($payment->fresh()->status)->toBe('failed')->and($order->status)->toBe('dibatalkan')->and($order->queue_number)->toBeNull()
        ->and(QueueNumber::next($tenant->id)['number'])->toBe(1);
})->with([['deny', '202'], ['cancel', '202'], ['failure', '202']]);

test('expire: pesanan dibatalkan, antrian tidak terpakai (pesanan berikutnya dapat No. 1)', function () {
    $tenant = makeTenant();
    [$payment] = mtPlace($tenant);
    [$other] = mtPlace($tenant);

    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();

    expect($payment->fresh()->status)->toBe('expired')->and(Order::where('payment_group', $payment->group_code)->sole()->status)->toBe('dibatalkan');
    mtNotify($other)->assertOk();
    expect(Order::where('payment_group', $other->group_code)->sole()->queue_number)->toBe(1);
});

test('settlement terlambat setelah expire: ditolak + dicatat (perlu refund manual), pesanan tetap batal', function () {
    [$payment] = mtPlace();
    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();
    Log::spy();

    mtNotify($payment)->assertOk();

    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'late settlement'))->once();
    expect($payment->fresh()->status)->toBe('expired')->and(Order::sole()->status)->toBe('dibatalkan')->and(Order::sole()->queue_number)->toBeNull()
        ->and($payment->fresh()->gateway_status)->toBe('settlement');
});

test('refund/chargeback: payment => refunded, antrian tidak berubah', function (string $s) {
    [$payment, $order] = mtPlace();
    mtNotify($payment)->assertOk();

    mtNotify($payment, ['transaction_status' => $s])->assertOk();

    expect($payment->fresh()->status)->toBe('refunded')->and($order->fresh()->status)->toBe('pending')->and($order->fresh()->queue_number)->toBe(1);
})->with(['refund', 'partial_refund', 'chargeback']);

test('status final lunas tidak mundur: expire/pending sesudah settlement diabaikan', function () {
    [$payment, $order] = mtPlace();
    mtNotify($payment)->assertOk();

    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();
    mtNotify($payment, ['transaction_status' => 'pending', 'status_code' => '201'])->assertOk();

    expect($payment->fresh()->status)->toBe('paid')->and($order->fresh()->status)->toBe('pending');
});

test('order_id tidak dikenal => 200 (hindari badai retry), tanpa panggilan API', function () {
    mtFake();
    $body = mtSign(['order_id' => 'PAY-NOPE000000-1', 'status_code' => '200', 'gross_amount' => '15000.00', 'transaction_status' => 'settlement']);

    $this->postJson('/midtrans/notification', $body)->assertOk();

    expect(mtStatusCalls())->toBe(0);
});

test('galat sementara (API 500 / timeout) => 5xx supaya Midtrans mencoba lagi, tanpa perubahan', function (Closure $fake) {
    [$payment] = mtPlace();
    mtHttp();
    Http::fake([MT_API => $fake]);

    $this->postJson('/midtrans/notification', mtSign(mtBody($payment)))->assertStatus(503);

    expect($payment->fresh()->status)->toBe('pending');
})->with([
    '500' => [fn () => Http::response('boom', 500)],
    'timeout' => [fn () => throw new ConnectionException('timed out')],
]);

test('GET status 404 (transaksi belum ada di Midtrans) => tidak berubah', function () {
    [$payment] = mtPlace();
    mtNotify($payment, [], ['status_code' => '404', 'status_message' => "Transaction doesn't exist."])->assertOk();
    expect($payment->fresh()->status)->toBe('pending');
});

// ---- lifecycle: unpaid order is not in the line --------------------------------------------------------------

test('pesanan belum dibayar: tidak di antrian tenant, tidak makan nomor, tidak ada ETA, tidak memajukan ETA orang lain', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    [$unpaid, $unpaidOrder] = mtPlace($tenant);

    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertDontSee($unpaidOrder->kode);
    expect(QueueNumber::next($tenant->id)['number'])->toBe(1)->and(Order::queueing()->count())->toBe(0)->and(Order::active()->count())->toBe(0);

    [$paid, $paidOrder] = mtPlace($tenant);
    mtNotify($paid)->assertOk();
    $paidOrder->refresh()->changeStatus('diproses', $kasir);
    $orders = collect([$paidOrder->fresh(), $unpaidOrder->fresh()]);
    QueueEta::attach($orders, ['pending', 'diproses']);

    expect($paidOrder->queue_number)->toBe(1)->and($orders[0]->eta_seconds)->toBe(600)->and($orders[1]->eta_seconds)->toBeNull();
    Livewire::actingAs($kasir)->test(TenantOrders::class)->assertSee($paidOrder->kode)->assertDontSee($unpaidOrder->kode);
});

test('pesanan dibatalkan karena belum bayar tidak muncul di tab nonaktif tenant', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    [$payment, $order] = mtPlace($tenant);
    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();

    Livewire::actingAs($kasir)->test(TenantOrders::class)->set('tab', 'nonaktif')->assertDontSee($order->kode);
});

test('pelanggan melihat pesanan menunggu pembayaran di /pesanan dan /pesanan/status, tanpa nomor antrian', function () {
    [$payment, $order, $user] = mtPlace();

    $this->actingAs($user)->get('/pesanan')->assertOk()->assertSee('Menunggu pembayaran')->assertSee('Bayar sekarang')
        ->assertSee(route('payment.pay', $payment->group_code), false);
    $row = $this->actingAs($user)->getJson('/pesanan/status')->assertOk()->json('orders.0');
    expect($row['status'])->toBe('menunggu_pembayaran')->and($row['queue_number'])->toBeNull()->and($row['eta_seconds'])->toBeNull();
});

test('nomor antrian konkuren: dua pembayaran tenant sama, nomor unik; penguncian tenant sebelum MAX di dalam transaksi', function () {
    $tenant = makeTenant();
    [$a, $oa] = mtPlace($tenant);
    [$b, $ob] = mtPlace($tenant);
    $log = [];
    DB::listen(function ($q) use (&$log) {
        $sql = str_replace(['"', '`'], '', strtolower($q->sql));
        str_contains($sql, 'from tenants') && str_contains($sql, 'select') && $log[] = ['tenant', DB::transactionLevel()];
        str_contains($sql, 'max(queue_number)') && $log[] = ['max', DB::transactionLevel()];
    });

    mtNotify($b)->assertOk();
    mtNotify($a)->assertOk();

    $kinds = array_column($log, 0);
    expect([$ob->fresh()->queue_number, $oa->fresh()->queue_number])->toBe([1, 2])
        ->and(array_search('tenant', $kinds))->toBeLessThan(array_search('max', $kinds))
        ->and(collect($log)->every(fn ($e) => $e[1] >= 1))->toBeTrue();
});

test('antrian menurut waktu BAYAR: yang bayar lebih dulu ada di depan walau dipesan belakangan', function () {
    $tenant = makeTenant();
    [$first] = mtPlace($tenant);
    $this->travel(10)->minutes();
    [$second, $os] = mtPlace($tenant);
    mtNotify($second)->assertOk();
    $this->travel(5)->minutes();
    mtNotify($first)->assertOk();

    $arrival = Order::where('tenant_id', $tenant->id)->orderBy('created_at')->orderBy('id')->pluck('payment_group')->all();
    expect($arrival)->toBe([$second->group_code, $first->group_code]);
});

test('omzet hanya menghitung pesanan online yang sudah dibayar', function () {
    $tenant = makeTenant();
    [$payment, $order] = mtPlace($tenant);
    $month = now()->format('Y-m');
    config(['njajan.revenue_start' => '2020-01-01']);
    expect(RevenueReport::summary($tenant->id, $month)['total'])->toBe(0);

    mtNotify($payment)->assertOk();
    expect(RevenueReport::summary($tenant->id, $month)['total'])->toBe(15000);
});

test('omzet: catatan Online menyebut Midtrans mode uji saat gateway aktif, "mode demo" saat mati; CSV per payment', function () {
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    [$payment] = mtPlace($tenant);
    mtNotify($payment)->assertOk();

    $this->actingAs($kasir)->get('/tenant/omzet')->assertOk()->assertSee('dibayar lewat Midtrans (mode uji, bukan uang asli)');
    $csv = $this->actingAs($kasir)->get('/tenant/omzet/export?bulan='.now()->format('Y-m'))->streamedContent();
    expect($csv)->toContain('Online (Midtrans, mode uji)');

    config(['services.midtrans.enabled' => false]);
    $this->actingAs($kasir)->get('/tenant/omzet')->assertSee('pembayaran online belum terverifikasi (mode demo)')->assertDontSee('dibayar lewat Midtrans');
});

test('admin tidak bisa memajukan pesanan yang belum dibayar, hanya membatalkan (dengan alasan)', function () {
    [, $order] = mtPlace();
    $admin = makeUser('admin');

    Livewire::actingAs($admin)->test(AdminOrders::class)->call('updateStatus', $order->id, 'diproses')->call('updateStatus', $order->id, 'pending');
    $this->actingAs($admin)->patch(route('admin.orders.updateStatus', $order), ['status' => 'diproses']);
    expect($order->fresh()->status)->toBe('menunggu_pembayaran');

    Livewire::actingAs($admin)->test(AdminOrders::class)->call('cancel', $order->id, 'Pelanggan minta batal');
    expect($order->fresh()->status)->toBe('dibatalkan');
});

// ---- retry / new attempt -------------------------------------------------------------------------------------

test('Bayar lagi memakai ulang token yang masih berlaku (tanpa transaksi baru); -2 hanya setelah kedaluwarsa', function () {
    [$payment, $order, $user] = mtPlace();
    mtHttp();
    Http::fake();

    $r1 = $this->actingAs($user)->postJson(route('payment.snap', $payment->group_code))->assertOk()->json();
    $r2 = $this->actingAs($user)->postJson(route('payment.snap', $payment->group_code))->assertOk()->json();
    expect($r1['snap_token'])->toBe('SNAP-TOKEN-1')->and($r2['snap_token'])->toBe('SNAP-TOKEN-1')->and($payment->fresh()->gateway_order_id)->toBe($payment->group_code.'-1');
    Http::assertNothingSent();

    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();
    expect($order->fresh()->status)->toBe('dibatalkan');
    mtFake(null, 'SNAP-TOKEN-2');

    $this->actingAs($user)->postJson(route('payment.snap', $payment->group_code))->assertOk()->assertJson(['snap_token' => 'SNAP-TOKEN-2']);

    $payment->refresh();
    expect($payment->gateway_order_id)->toBe($payment->group_code.'-2')->and($payment->attempts)->toBe(2)->and($payment->status)->toBe('pending')
        ->and($payment->expires_at->isFuture())->toBeTrue()->and($order->fresh()->status)->toBe('menunggu_pembayaran')->and($order->fresh()->queue_number)->toBeNull();
    $sent = Http::recorded(fn (Request $r) => $r->url() === MT_SNAP)->sole()[0]->data();
    expect($sent['transaction_details']['order_id'])->toBe($payment->group_code.'-2');
});

test('token kedaluwarsa menurut jam tetapi belum ada kabar: dicek ke Midtrans dulu, bukan langsung -2', function () {
    [$payment, , $user] = mtPlace();
    $this->travel(31)->minutes();
    mtFake(['status_code' => '404'], 'SNAP-TOKEN-2'); // Midtrans never saw a charge: expired locally

    $this->actingAs($user)->postJson(route('payment.snap', $payment->group_code))->assertOk()->assertJson(['snap_token' => 'SNAP-TOKEN-2']);

    expect($payment->fresh()->gateway_order_id)->toBe($payment->group_code.'-2')->and(mtStatusCalls())->toBe(1);
});

test('payment yang sudah lunas, pesanan batal oleh admin, atau milik orang lain tidak bisa dibayar lagi', function () {
    [$paid, , $user] = mtPlace();
    mtNotify($paid)->assertOk();
    $this->actingAs($user)->postJson(route('payment.snap', $paid->group_code))->assertStatus(409);

    [$p2, $o2, $u2] = mtPlace();
    mtNotify($p2, ['transaction_status' => 'expire', 'status_code' => '407']);
    $o2->fresh()->changeStatus('dibatalkan', makeUser('admin'), 'Dibatalkan admin');
    $o2->statusLogs()->where('by_user_id', null)->delete();
    $this->actingAs($u2)->postJson(route('payment.snap', $p2->group_code))->assertStatus(409);

    $this->actingAs(makeUser())->postJson(route('payment.snap', $p2->group_code))->assertForbidden();
});

test('Midtrans mati saat Bayar lagi: 502 generik', function () {
    [$payment, , $user] = mtPlace();
    $payment->update(['snap_token' => null]);
    mtHttp();
    Http::fake([MT_SNAP => Http::response('x', 500)]);

    $this->actingAs($user)->postJson(route('payment.snap', $payment->group_code))->assertStatus(502)->assertJsonMissing(['snap_token']);
});

// ---- pages ---------------------------------------------------------------------------------------------------

test('halaman bayar: sandbox menampilkan "Mode uji — tidak ada uang asli", snap.js dari host sandbox dengan client key; tanpa Server Key', function () {
    [$payment, , $user] = mtPlace();

    $html = $this->actingAs($user)->get(route('payment.pay', $payment->group_code))->assertOk()
        ->assertSee('Mode uji — tidak ada uang asli')->assertSee('Bayar sekarang')
        ->assertSee('https://app.sandbox.midtrans.com/snap/snap.js', false)->assertSee('data-client-key="'.MT_CLIENT.'"', false)->getContent();

    expect($html)->not->toContain(MT_SERVER)->not->toContain(MT_SIG)->not->toContain('SNAP-TOKEN-1');
});

test('snap.js hanya dimuat di halaman bayar, tidak di /order atau /pesanan', function () {
    [, , $user] = mtPlace();
    foreach (['/order', '/pesanan', '/home'] as $url) {
        $this->actingAs($user)->get($url)->assertDontSee('snap.js', false);
    }
});

test('halaman sukses menampilkan status dari DB, bukan dari query string', function () {
    [$payment, , $user] = mtPlace();

    $this->actingAs($user)->get(route('payment.success', $payment->group_code).'?transaction_status=settlement&status_code=200&order_id=x')
        ->assertOk()->assertSee('Memeriksa pembayaran')->assertDontSee('Pembayaran berhasil');

    mtNotify($payment)->assertOk();
    $this->actingAs($user)->get(route('payment.success', $payment->group_code))->assertOk()->assertSee('Pembayaran berhasil')->assertSee('No. 1');
});

test('endpoint status pembayaran: milik sendiri saja, tanpa rahasia', function () {
    [$payment, , $user] = mtPlace();

    $r = $this->actingAs($user)->getJson(route('payment.state', $payment->group_code))->assertOk()
        ->assertJson(['status' => 'pending', 'expires_at' => $payment->expires_at->toIso8601String()]);
    expect($r->getContent())->not->toContain('SNAP-TOKEN-1');
    $this->actingAs(makeUser())->getJson(route('payment.state', $payment->group_code))->assertForbidden();
    mtNotify($payment)->assertOk();
    $this->actingAs($user)->getJson(route('payment.state', $payment->group_code))->assertJson(['status' => 'paid']);
});

test('halaman gagal: alasan menurut status + tombol Coba bayar lagi', function () {
    [$payment, , $user] = mtPlace();
    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();

    $this->actingAs($user)->get(route('payment.failed', $payment->group_code))->assertOk()
        ->assertSee('Waktu pembayaran habis')->assertSee('Coba bayar lagi')->assertSee(route('payment.pay', $payment->group_code), false);
});

// ---- production guard ------------------------------------------------------------------------------------------

test('MIDTRANS_IS_PRODUCTION=true menolak boot tanpa MIDTRANS_ALLOW_PRODUCTION=true', function () {
    config(['services.midtrans.is_production' => true, 'services.midtrans.allow_production' => false]);
    $boot = fn () => (new AppServiceProvider(app()))->boot();
    expect($boot)->toThrow(RuntimeException::class, 'MIDTRANS_ALLOW_PRODUCTION');

    config(['services.midtrans.allow_production' => true]);
    expect($boot)->not->toThrow(RuntimeException::class);
    config(['services.midtrans.is_production' => false, 'services.midtrans.allow_production' => false]);
    expect($boot)->not->toThrow(RuntimeException::class);
});

// ---- reconcile -------------------------------------------------------------------------------------------------

test('payments:reconcile: pending lewat expires_at / >5 menit diperiksa; settlement diterapkan; 404 + lewat waktu => expired; yang masih muda dilewati', function () {
    $tenant = makeTenant();
    [$settled, $so] = mtPlace($tenant);
    [$gone, $go] = mtPlace($tenant);
    $this->travel(31)->minutes();
    [$fresh, $fo] = mtPlace($tenant);
    mtHttp();
    Http::fake([
        '*/v2/'.$settled->gateway_order_id.'/status' => Http::response(mtBody($settled)),
        '*/v2/'.$gone->gateway_order_id.'/status' => Http::response(['status_code' => '404', 'status_message' => "Transaction doesn't exist."]),
        '*/v2/'.$fresh->gateway_order_id.'/status' => Http::response(mtBody($fresh)),
    ]);

    $this->artisan('payments:reconcile')->assertExitCode(0);

    expect($settled->fresh()->status)->toBe('paid')->and($so->fresh()->queue_number)->toBe(1)
        ->and($gone->fresh()->status)->toBe('expired')->and($go->fresh()->status)->toBe('dibatalkan')
        ->and($fresh->fresh()->status)->toBe('pending')->and($fo->fresh()->status)->toBe('menunggu_pembayaran');
    expect(mtStatusCalls())->toBe(2);
});

test('payments:reconcile: pending > 5 menit tanpa notifikasi dicek, galat Midtrans satu payment tidak menghentikan yang lain', function () {
    [$a] = mtPlace();
    [$b] = mtPlace();
    $this->travel(6)->minutes();
    mtHttp();
    Http::fake([
        '*/v2/'.$a->gateway_order_id.'/status' => Http::response('boom', 500),
        '*/v2/'.$b->gateway_order_id.'/status' => Http::response(mtBody($b)),
    ]);

    $this->artisan('payments:reconcile')->assertExitCode(0);

    expect($a->fresh()->status)->toBe('pending')->and($b->fresh()->status)->toBe('paid');
});

test('payments:reconcile terdaftar di scheduler tiap menit tanpa tumpang tindih; flag off => tidak melakukan apa-apa', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'payments:reconcile'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue();

    config(['services.midtrans.enabled' => false]);
    mtHttp();
    Http::fake();
    $this->artisan('payments:reconcile')->assertExitCode(0);
    Http::assertNothingSent();
});

// ---- secrets ---------------------------------------------------------------------------------------------------

test('rahasia (Server Key, Signature Secret, signature_key, snap token) tidak pernah masuk log', function () {
    $path = storage_path('framework/testing/mt-'.uniqid().'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $path, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');

    [$payment] = mtPlace();
    mtNotify($payment, [], null, MT_SERVER);                                                        // bad signature
    mtNotify($payment, ['gross_amount' => '1.00']);                                                 // amount mismatch
    $this->postJson('/midtrans/notification', mtSign(['order_id' => 'PAY-NOPE-1', 'status_code' => '200', 'gross_amount' => '1.00'])); // unknown
    mtNotify($payment, ['transaction_status' => 'expire', 'status_code' => '407']);
    mtNotify($payment);                                                                             // late settlement
    mtHttp();
    Http::fake([MT_API => Http::response('SECRET-BODY', 500)]);
    $this->postJson('/midtrans/notification', mtSign(mtBody($payment)));                            // transient failure

    $log = file_exists($path) ? file_get_contents($path) : '';
    expect($log)->not->toBe('');
    foreach ([MT_SERVER, MT_SIG, MT_SIG_OLD, 'SNAP-TOKEN-1', 'SECRET-BODY', hash('sha512', 'x'), mtSign(mtBody($payment))['signature_key']] as $secret) {
        expect($log)->not->toContain($secret);
    }
    @unlink($path);
});

// ---- schema / cleanup ------------------------------------------------------------------------------------------

// MySQL: DDL commits implicitly, which would leave this test's rows behind for the next tests (CI runs the migration on MySQL itself)
test('migrasi Midtrans bisa di-rollback dan dijalankan lagi (sqlite), data lama diberi provider', function () {
    foreach (['provider', 'gateway_order_id', 'snap_token', 'gateway_transaction_id', 'expires_at', 'gateway_status', 'attempts'] as $c) {
        expect(Schema::hasColumn('payments', $c))->toBeTrue();
    }

    Artisan::call('migrate:rollback', ['--step' => 1]);
    expect(Schema::hasColumn('payments', 'provider'))->toBeFalse()->and(Schema::hasColumn('payments', 'gateway_order_id'))->toBeFalse()
        ->and(Schema::hasColumn('payments', 'xendit_invoice_id'))->toBeTrue();
    foreach ([['OLD-1', 'xendit_bypass', null], ['OLD-2', 'cash', null], ['OLD-3', null, 'inv-1']] as [$code, $method, $invoice]) {
        DB::table('payments')->insert(['group_code' => $code, 'status' => 'paid', 'method' => $method, 'xendit_invoice_id' => $invoice, 'amount' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    Artisan::call('migrate');
    expect(DB::table('payments')->orderBy('id')->pluck('provider', 'group_code')->all())->toBe(['OLD-1' => 'bypass', 'OLD-2' => 'manual', 'OLD-3' => 'xendit']);
})->skip(fn () => DB::getDriverName() !== 'sqlite', 'DDL commits the test transaction on MySQL');

test('lunas tanpa pesanan yang menunggu (dibatalkan admin lebih dulu): dicatat untuk refund manual, tidak error', function () {
    [$payment, $order] = mtPlace();
    $order->changeStatus('dibatalkan', makeUser('admin'), 'Dibatalkan admin');
    Log::spy();

    mtNotify($payment)->assertOk();

    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'tidak ada pesanan yang menunggu'))->once();
    expect($order->fresh()->status)->toBe('dibatalkan')->and($order->fresh()->queue_number)->toBeNull();
});

test('Xendit sudah hilang: tanpa paket, kelas, rute, atau konfigurasi', function () {
    expect(class_exists('Xendit\Xendit'))->toBeFalse()->and(class_exists('App\Services\XenditService'))->toBeFalse()
        ->and(Route::has('xendit.webhook'))->toBeFalse()->and(config('services.xendit'))->toBeNull()
        ->and(file_get_contents(base_path('composer.json')))->not->toContain('xendit');
});

test('label legacy: xendit_bypass tetap "Online"; status payment berbahasa Indonesia', function () {
    expect((new Payment(['method' => 'xendit_bypass']))->methodLabel())->toBe('Online')->and((new Payment(['method' => 'bank_transfer']))->methodLabel())->toBe('Transfer bank')
        ->and((new Payment(['status' => 'pending']))->statusLabel())->toBe('Menunggu pembayaran')->and(Order::statusLabel('menunggu_pembayaran'))->toBe('Menunggu pembayaran');
});
