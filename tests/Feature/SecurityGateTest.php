<?php

/*
 * Security gate PoC / regression probes for feature/kasir-menu-omset.
 * Each test encodes an attack attempt; a PASS means the attack is blocked.
 */

use App\Livewire\AdminOrders;
use App\Livewire\AdminRevenue;
use App\Livewire\TenantKasir;
use App\Livewire\TenantProducts;
use App\Livewire\TenantRevenue;
use App\Models\Makanan;
use App\Models\Order;
use App\Models\Payment;
use App\Services\WalkInOrderService;
use App\Support\Csv;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function secKasir(): array
{
    $tenant = makeTenant();
    $kasir = makeKasir($tenant);
    $nasi = makeMakanan($tenant, ['name' => 'Nasi Goreng', 'price' => 15000]);

    return [$tenant, $kasir, $nasi];
}

function secWalkIn($kasir, $product, string $name = 'Pak Budi'): Order
{
    return app(WalkInOrderService::class)->create(
        $kasir, [['type' => 'makanan', 'id' => $product->id, 'qty' => 1]], $name, null, 'cash', 50000, (string) Str::uuid());
}

// --- Livewire property tampering (#[Locked]) ------------------------------------

test('kasir: locked idempotencyKey / lastOrderId cannot be set from the client', function (string $prop, $value) {
    [, $kasir] = secKasir();
    Livewire::actingAs($kasir)->test(TenantKasir::class)->set($prop, $value);
})->with([
    'idempotencyKey' => ['idempotencyKey', 'attacker-chosen'],
    'lastOrderId' => ['lastOrderId', 1],
])->throws(CannotUpdateLockedPropertyException::class);

test('menu: locked editId / editType / existingImage cannot be set from the client', function (string $prop, $value) {
    [, $kasir] = secKasir();
    Livewire::actingAs($kasir)->test(TenantProducts::class)->set($prop, $value);
})->with([
    'editId' => ['editId', 1],
    'editType' => ['editType', 'minuman'],
    'existingImage' => ['existingImage', '../../.env'],
])->throws(CannotUpdateLockedPropertyException::class);

test('kasir: tampered payment method / cash / qty / foreign product are rejected, no order created', function (array $set) {
    [, $kasir, $nasi] = secKasir();
    $foreign = makeMakanan(makeTenant(), ['price' => 1]);
    $set = array_map(fn ($v) => $v === '@foreign' ? [['type' => 'makanan', 'id' => $foreign->id, 'qty' => 1]] : $v, $set);

    $c = Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]])
        ->set('method', 'cash')->set('cashReceived', 15000);
    foreach ($set as $k => $v) {
        $c->set($k, $v);
    }
    $c->call('pay')->assertHasErrors();

    expect(Order::count())->toBe(0)->and(Payment::count())->toBe(0);
})->with([
    'method xendit_bypass' => [['method' => 'xendit_bypass']],
    'method transfer' => [['method' => 'transfer']],
    'cash below total' => [['cashReceived' => 1]],
    'cash negative' => [['cashReceived' => -100000]],
    'qty negative' => [['cart' => [['type' => 'makanan', 'id' => 1, 'qty' => -5]]]],
    'qty zero' => [['cart' => [['type' => 'makanan', 'id' => 1, 'qty' => 0]]]],
    'type App\\Models\\User' => [['cart' => [['type' => 'App\\Models\\User', 'id' => 1, 'qty' => 1]]]],
    'product of another tenant' => [['cart' => '@foreign']],
    'qris unconfirmed' => [['method' => 'qris_static', 'qrisConfirmed' => false]],
]);

test('kasir: client-sent price fields are ignored (total comes from DB)', function () {
    [, $kasir, $nasi] = secKasir();
    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 2, 'price' => 1, 'subtotal' => 2]])
        ->set('method', 'cash')->set('cashReceived', 30000)
        ->call('pay')->assertHasNoErrors();

    expect((int) Order::first()->total)->toBe(30000)
        ->and((int) Payment::first()->change_amount)->toBe(0);
});

test('kasir: same idempotency key from two different kasir accounts never collides or leaks', function () {
    [$tenant, $kasirA, $nasi] = secKasir();
    $kasirB = makeKasir(makeTenant());
    $nasiB = makeMakanan($kasirB->tenant, ['price' => 7000]);
    $svc = app(WalkInOrderService::class);

    $a = $svc->create($kasirA, [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]], 'A', null, 'cash', 15000, 'same-key');
    $b = $svc->create($kasirB, [['type' => 'makanan', 'id' => $nasiB->id, 'qty' => 1]], 'B', null, 'cash', 7000, 'same-key');

    expect($a->id)->not->toBe($b->id)->and($b->tenant_id)->toBe($kasirB->tenant_id);
});

// --- IDOR: receipts --------------------------------------------------------------

test('struk walk-in: other tenant 404, customer/admin 403, guest redirect, online order of own tenant 404', function () {
    [$tenant, $kasir, $nasi] = secKasir();
    $order = secWalkIn($kasir, $nasi);

    $this->actingAs(makeKasir())->get(route('tenant.kasir.struk', $order->kode))->assertNotFound();
    $this->actingAs(makeUser())->get(route('tenant.kasir.struk', $order->kode))->assertForbidden();
    $this->actingAs(makeUser('admin'))->get(route('tenant.kasir.struk', $order->kode))->assertForbidden();
    auth()->logout();
    $this->get(route('tenant.kasir.struk', $order->kode))->assertRedirect();

    $online = Order::create(['tenant_id' => $tenant->id, 'user_id' => makeUser()->id, 'kode' => 'ORD-ONLINE01',
        'payment_group' => 'GRP-X', 'items' => [], 'total' => 1, 'status' => 'pending', 'payment_status' => 'paid', 'order_date' => now()]);
    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $online->kode))->assertNotFound();
});

test('struk pelanggan (/struk/{group}) tidak bisa membuka grup walk-in (user_id NULL)', function () {
    [, $kasir, $nasi] = secKasir();
    $order = secWalkIn($kasir, $nasi);

    $this->actingAs(makeUser())->get(route('struk', $order->payment_group))->assertForbidden();
});

// --- admin-only actions ----------------------------------------------------------

test('tenant replaying an admin AdminOrders snapshot cannot cancel', function () {
    [, $kasir, $nasi] = secKasir();
    $order = secWalkIn($kasir, $nasi);

    $admin = makeUser('admin');
    foreach ([['cancel', $order->id, 'alasan panjang'], ['updateStatus', $order->id, 'selesai']] as $call) {
        $c = Livewire::actingAs($admin)->test(AdminOrders::class);
        auth()->login($kasir);
        $c->call(...$call)->assertForbidden();
    }

    expect($order->fresh()->status)->toBe('pending');
});

test('tenant/customer cannot load AdminRevenue or the admin CSV; tenant CSV ignores ?tenant=', function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-10-01']);
    [$mine, $kasir, $nasi] = secKasir();
    [$other, $kasirB, $nasiB] = secKasir();
    secWalkIn($kasirB, $nasiB, 'RahasiaTokoLain');

    Livewire::actingAs($kasir)->test(AdminRevenue::class)->assertForbidden();
    Livewire::actingAs(makeUser())->test(AdminRevenue::class)->assertForbidden();
    $this->actingAs($kasir)->get(route('admin.omzet.export'))->assertForbidden();
    $this->actingAs(makeUser())->get(route('tenant.omzet.export'))->assertForbidden();

    $csv = $this->actingAs($kasir)->get(route('tenant.omzet.export', ['tenant' => $other->id]))->assertOk()->streamedContent();
    expect($csv)->not->toContain('RahasiaTokoLain');

    // TenantRevenue has no tenant property at all to tamper with
    expect(property_exists(TenantRevenue::class, 'tenantId'))->toBeFalse();
});

// --- CSV injection ---------------------------------------------------------------

test('CSV cells starting with formula triggers are neutralised (OWASP list)', function (string $payload) {
    expect(Csv::cell($payload))->toBe("'".$payload);
})->with(['=HYPERLINK("http://x","c")', '+1+1', '-2+3', '@SUM(A1)', "\t=1", "\r=1"]);

test('CSV export neutralises a malicious walk-in customer name and menu name end-to-end', function () {
    $this->travelTo(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-10-01']);
    [, $kasir] = secKasir();
    $evil = makeMakanan($kasir->tenant, ['name' => '=cmd|"/c calc"!A1', 'price' => 1000]);
    secWalkIn($kasir, $evil, '=HYPERLINK("http://evil","x")');

    $csv = $this->actingAs($kasir)->get(route('tenant.omzet.export'))->assertOk()->streamedContent();

    expect($csv)->toContain(";\"'=HYPERLINK(\"\"http://evil\"\",\"\"x\"\")\";")
        ->and($csv)->not->toMatch('/;=HYPERLINK/');
});

// --- XSS ---------------------------------------------------------------------------

test('customer / menu names with HTML are escaped in receipt, tenant queue and admin orders', function () {
    [, $kasir] = secKasir();
    $p = makeMakanan($kasir->tenant, ['name' => '<img src=x onerror=alert(1)>', 'price' => 1000]);
    $order = secWalkIn($kasir, $p, '<script>alert(2)</script>');

    $this->actingAs($kasir)->get(route('tenant.kasir.struk', $order->kode))
        ->assertDontSee('<script>alert(2)</script>', false)->assertDontSee('<img src=x', false);
    $this->actingAs($kasir)->get('/tenant/orders')
        ->assertDontSee('<script>alert(2)</script>', false);
    Livewire::actingAs(makeUser('admin'))->test(AdminOrders::class)
        ->assertDontSeeHtml('<script>alert(2)</script>')->assertSee('<script>alert(2)</script>');
    Livewire::actingAs($kasir)->test(TenantKasir::class)->assertDontSeeHtml('<img src=x onerror');
});

// --- File upload -----------------------------------------------------------------

test('upload: SVG, PHP/HTML disguised as .jpg, and polyglot JPEG+PHP are rejected or re-encoded', function () {
    Storage::fake('public');
    [, $kasir] = secKasir();

    $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
    $php = UploadedFile::fake()->createWithContent('shell.php.jpg', '<?php system($_GET["c"]); ?>');
    $html = UploadedFile::fake()->createWithContent('a.png', '<html><script>alert(1)</script></html>');
    // NB: under runningUnitTests() Livewire reports the MIME from the fake file's extension, so the
    // `image|mimes` rule only catches .svg here; in production the MIME is sniffed from content (finfo).
    // Either way SquareImage::store() (GD decode) is the hard gate: nothing non-image is ever stored.
    foreach (['svg' => $svg, 'php' => $php, 'html' => $html] as $k => $file) {
        Livewire::actingAs($kasir)->test(TenantProducts::class)->call('create')
            ->set('name', "Bad {$k}")->set('price', '1000')->set('calories', '300')->set('prepMinutes', '10')->set('category', 'makanan')->set('image', $file)
            ->call('save');
        // svg: rejected on selection (image dropped, item saved without photo); php/html: save fails on GD decode
        expect(Makanan::where('name', "Bad {$k}")->whereNotNull('image')->exists())->toBeFalse();
    }
    expect(Storage::disk('public')->allFiles())->toBe([]);

    // valid JPEG with a PHP payload appended: accepted but re-encoded by GD, payload stripped, random .jpg name
    $img = imagecreatetruecolor(20, 20);
    ob_start();
    imagejpeg($img);
    $jpeg = ob_get_clean().'<?php echo "PWN"; ?>';
    $poly = UploadedFile::fake()->createWithContent('poly.jpg', $jpeg);
    Livewire::actingAs($kasir)->test(TenantProducts::class)->call('create')
        ->set('name', 'Poly')->set('price', '1000')->set('calories', '300')->set('prepMinutes', '10')->set('category', 'makanan')->set('image', $poly)
        ->call('save')->assertHasNoErrors();

    $path = Makanan::where('name', 'Poly')->value('image');
    expect($path)->toMatch('#^produk/[0-9a-f]{20}\.jpg$#')
        ->and(Storage::disk('public')->get($path))->not->toContain('<?php');
});

test('menu delete only removes the stored file of that tenant product (path from DB, not client)', function () {
    Storage::fake('public');
    [, $kasir] = secKasir();
    Storage::disk('public')->put('victim.txt', 'keep');
    $other = makeMakanan(makeTenant(), ['image' => 'victim.txt']);

    expect(fn () => Livewire::actingAs($kasir)->test(TenantProducts::class)->call('delete', 'makanan', $other->id))
        ->toThrow(ModelNotFoundException::class);
    Storage::disk('public')->assertExists('victim.txt');
});

// --- mass assignment / month param ------------------------------------------------

test('month param: arbitrary strings and out-of-range months fall back, no SQL error', function (string $bulan) {
    $this->travelTo(Carbon::parse('2026-12-10 12:00', 'Asia/Jakarta'));
    config(['njajan.revenue_start' => '2026-10-01']);
    [, $kasir] = secKasir();

    Livewire::actingAs($kasir)->test(TenantRevenue::class)->set('bulan', $bulan)->assertSet('bulan', '2026-12');
    $this->actingAs($kasir)->get(route('tenant.omzet.export', ['bulan' => $bulan]))->assertNotFound();
})->with(["2026-12' OR 1=1 --", '2020-01', '2027-01', '../../etc', '2026-13']);

test('tenant cannot reassign product to another tenant via extra Livewire props', function () {
    [, $kasir, $nasi] = secKasir();
    $c = Livewire::actingAs($kasir)->test(TenantProducts::class)->call('edit', 'makanan', $nasi->id);
    expect(fn () => $c->set('tenant_id', 999))->toThrow(Exception::class);
    expect($nasi->fresh()->tenant_id)->toBe($kasir->tenant_id);
});

// --- LOW-1: PII in logs (CWE-532) — regression: only class / SQLSTATE / ids are logged ------

/** Captures every log record (message + context, exceptions flattened) as one string. */
function secCaptureLogs(): ArrayObject
{
    $logged = new ArrayObject;
    Log::listen(function ($e) use ($logged) {
        $logged[] = $e->message.' '.json_encode(array_map(fn ($v) => $v instanceof Throwable ? get_class($v).' '.$v->getMessage() : $v, $e->context));
    });

    return $logged;
}

/** Simulate what MySQL raises (lock wait timeout / deadlock) on the orders insert; the SQL carries PII bindings. */
function secFailOrderInsert(): void
{
    Order::creating(function (Order $o) {
        throw new QueryException('mysql',
            'insert into `orders` (`customer_name`, `customer_phone`) values (?, ?)',
            [$o->customer_name ?? 'Budi Online', $o->customer_phone], new PDOException('SQLSTATE[HY000]: Lock wait timeout exceeded'));
    });
}

test('LOW-1: a DB failure during kasir pay does not log the customer phone or name', function () {
    [, $kasir, $nasi] = secKasir();
    $logged = secCaptureLogs();
    secFailOrderInsert();

    Livewire::actingAs($kasir)->test(TenantKasir::class)
        ->set('cart', [['type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]])
        ->set('customerName', 'Siti Aminah')->set('customerPhone', '081234567890')
        ->set('method', 'cash')->set('cashReceived', 20000)
        ->call('pay')->assertHasErrors('pay');

    $text = implode("\n", $logged->getArrayCopy());
    expect($text)->toContain('Kasir walk-in gagal')
        ->toContain('QueryException')
        ->toContain('HY000')
        ->toContain('"tenant_id":'.$kasir->tenant_id)
        ->not->toContain('081234567890')
        ->not->toContain('Siti Aminah')
        ->not->toContain('insert into');
});

test('LOW-1: a DB failure during online checkout does not log SQL bindings', function () {
    [, , $nasi] = secKasir();
    $user = makeUser('user', ['name' => 'Budi Online']);
    $logged = secCaptureLogs();
    secFailOrderInsert();

    $res = $this->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]]]);
    $res->assertStatus(500);

    $text = implode("\n", $logged->getArrayCopy());
    expect($res->getContent())->not->toContain('SQLSTATE')
        ->and($text)->toContain('Checkout gagal')
        ->toContain('QueryException')
        ->toContain('HY000')
        ->not->toContain('Budi Online')
        ->not->toContain('insert into');
});
