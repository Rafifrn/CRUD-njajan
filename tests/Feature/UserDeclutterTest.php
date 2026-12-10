<?php

use App\Models\Order;
use App\Models\Tenant;

/** Round 3c: declutter /home + /pesanan (one status indicator, no "Lunas"), closed shops on /home and /order. */
function dcOrder($user, Tenant $tenant, string $status = 'pending', string $payment = 'paid'): Order
{
    $order = Order::create([
        'user_id' => $user->id, 'tenant_id' => $tenant->id, 'kode' => 'ORD-'.strtoupper(fake()->unique()->bothify('????##')),
        'total' => 15000, 'status' => $status, 'payment_status' => $payment, 'order_date' => now(), 'queue_number' => fake()->unique()->numberBetween(1, 900),
        'queue_date' => today(), 'items' => [], 'payment_group' => 'PG-'.fake()->unique()->numerify('######'),
    ]);
    $order->orderItems()->create(['name' => 'Nasi Goreng', 'qty' => 1, 'product_type' => 'makanan', 'product_id' => 1, 'price' => 15000, 'subtotal' => 15000]);

    return $order;
}

/** Closed by opening hours: the window starts 3h from now (WIB) and ends 6h from now. */
function dcClosedByHours(string $name = 'Bakso Jam Tutup'): Tenant
{
    $h = (int) now('Asia/Jakarta')->format('G');

    return Tenant::create(['name' => $name, 'slug' => str($name)->slug(), 'is_active' => true,
        'opens_at' => sprintf('%02d:00', ($h + 3) % 24), 'closes_at' => sprintf('%02d:00', ($h + 6) % 24)]);
}

function dcTempClosed(string $name = 'Dapur Tutup Sementara'): Tenant
{
    return Tenant::create(['name' => $name, 'slug' => str($name)->slug(), 'is_active' => true, 'is_temporarily_closed' => true]);
}

function dcSection(string $html, string $labelledby): string
{
    preg_match('#<section[^>]*aria-labelledby="'.$labelledby.'".*?</section>#s', $html, $m);

    return $m[0] ?? '';
}

// ---------- /home ----------

test('home: empty state of "Pesanan aktif" has no second "Pesan sekarang" CTA, hero keeps exactly one', function () {
    $html = $this->actingAs(makeUser())->get('/home')->assertOk()->assertSee('data-active-empty', false)->getContent();

    expect(dcSection($html, 'aktif-h'))->not->toContain('Pesan sekarang')->not->toContain(route('order'));
    expect(substr_count($html, 'Pesan sekarang'))->toBe(1);
});

test('home: no repeated counts (hero chip, "N toko di Njajan") and "Lihat semua" only when more orders than cards', function () {
    $user = makeUser();
    $tenant = makeTenant();
    dcOrder($user, $tenant);
    makeMakanan($tenant);

    $html = $this->actingAs($user)->get('/home')->assertOk()->getContent();
    expect($html)->not->toContain('data-active-chip')->not->toContain('pesanan aktif</span>')->not->toContain('toko di Njajan')
        ->and(dcSection($html, 'aktif-h'))->not->toContain('Lihat semua');

    foreach (range(1, 3) as $i) {
        dcOrder($user, $tenant);
    }
    expect(dcSection($this->actingAs($user)->get('/home')->getContent(), 'aktif-h'))->toContain('Lihat semua');
});

test('home order card: no status badge text, one status via progress labels; aria stays correct', function (string $status, int $value, string $text) {
    $user = makeUser();
    dcOrder($user, makeTenant(), $status);

    $card = dcSection($this->actingAs($user)->get('/home')->assertOk()->getContent(), 'aktif-h');

    expect($card)->not->toContain('Menunggu</span>')->not->toContain('Siap diambil</span>')
        ->not->toContain('class="badge')
        ->toContain('aria-valuenow="'.$value.'"')->toContain('aria-valuetext="'.$text.'"')
        ->toContain('Dipesan')->toContain('Diproses')->toContain('Siap');
})->with([['pending', 33, 'Menunggu diproses'], ['diproses', 66, 'Sedang diproses'], ['selesai', 100, 'Siap diambil']]);

test('home order card: a cancelled order shows one "Dibatalkan" text in place of the progress (live repaint case)', function () {
    $html = view('user.partials.order-mini', ['order' => tap(dcOrder(makeUser(), makeTenant(), 'dibatalkan'))->load('orderItems', 'tenant')])->render();

    expect(substr_count($html, 'Dibatalkan'))->toBe(1);
    expect($html)->toContain('data-status="dibatalkan"');
});

test('home: closed tenant card is greyed, labelled "Sudah tutup" / "Tutup sementara", keeps hours and link; open card has no label', function () {
    $open = Tenant::create(['name' => 'Warung Buka', 'slug' => 'warung-buka', 'is_active' => true]);
    $byHours = dcClosedByHours();
    $temp = dcTempClosed();

    $html = tenantCards($this->actingAs(makeUser())->get('/home')->assertOk()->getContent());

    $card = fn (string $slug) => collect($html)->first(fn ($c) => str_contains($c, "tenant={$slug}"));

    expect($card('warung-buka'))->not->toContain('data-closed')->not->toContain('Sudah tutup')->not->toContain('Tutup sementara')->not->toContain('grayscale');
    expect($card('bakso-jam-tutup'))->toContain('data-closed')->toContain('Sudah tutup')->toContain('grayscale')
        ->toContain($byHours->hhmm($byHours->opens_at).' – '.$byHours->hhmm($byHours->closes_at))->toContain('order?tenant=bakso-jam-tutup');
    expect($card('dapur-tutup-sementara'))->toContain('data-closed')->toContain('Tutup sementara')->not->toContain('Sudah tutup')->toContain('grayscale');
});

function tenantCards(string $html): array
{
    preg_match_all('#<li class="rise".*?</li>#s', dcSection($html, 'toko-h'), $m);

    return $m[0];
}

// ---------- /pesanan ----------

test('pesanan: no "Lunas" badge for paid orders, "Belum bayar" only for the unpaid case', function () {
    $user = makeUser();
    dcOrder($user, makeTenant(), 'diproses');
    $this->actingAs($user)->get('/pesanan')->assertOk()->assertDontSee('Lunas')->assertDontSee('Belum bayar');

    Order::query()->update(['payment_status' => 'pending']);
    $this->actingAs($user)->get('/pesanan')->assertOk()->assertSee('Belum bayar')->assertDontSee('Lunas');
});

test('pesanan: status shown once — stepper only for active orders, badge only for cancelled', function (string $status) {
    $user = makeUser();
    dcOrder($user, makeTenant(), $status);
    $html = $this->actingAs($user)->get('/pesanan')->assertOk()->getContent();

    expect($html)->not->toContain('data-status-badge')->toContain('aria-label="Progres pesanan"')->toContain('data-steps');
})->with(['pending', 'diproses', 'selesai']);

test('pesanan: cancelled order keeps one "Dibatalkan" badge and no stepper', function () {
    $user = makeUser();
    dcOrder($user, makeTenant(), 'dibatalkan');
    $html = $this->actingAs($user)->get('/pesanan')->assertOk()->getContent();

    expect($html)->toContain('data-status-badge')->not->toContain('data-steps');
    expect(substr_count($html, 'Dibatalkan'))->toBe(1);
});

// ---------- /order ----------

test('order: default view omits products of closed shops, open shops unaffected', function () {
    $open = makeTenant();
    makeMakanan($open, ['name' => 'Nasi Buka']);
    $closed = dcTempClosed();
    makeMakanan($closed, ['name' => 'Kue Tutup']);
    $byHours = dcClosedByHours();
    makeMinuman($byHours, ['name' => 'Es Jam Tutup', 'calories' => 1]);

    $this->actingAs(makeUser())->get('/order')->assertOk()
        ->assertSee('Nasi Buka')->assertDontSee('Kue Tutup')->assertDontSee('Es Jam Tutup');
});

test('order: dropdown lists open shops first, closed ones after, suffixed " — tutup"', function () {
    $open = makeTenant();
    $closed = dcTempClosed();

    $html = $this->actingAs(makeUser())->get('/order')->assertOk()->getContent();

    expect($html)->toContain('value="'.$closed->slug.'"')->toContain($closed->name.' — tutup');
    expect(strpos($html, 'value="'.$open->slug.'"'))->toBeLessThan(strpos($html, 'value="'.$closed->slug.'"'));
    expect($html)->not->toContain($open->name.' — tutup');
});

test('order: ?tenant=closed renders only that shop read-only with a banner and disabled add buttons', function () {
    $open = makeTenant();
    makeMakanan($open, ['name' => 'Nasi Buka']);
    $byHours = dcClosedByHours();
    makeMakanan($byHours, ['name' => 'Bakso Tutup Jam', 'image' => 'https://example.test/a.jpg']);

    $html = $this->actingAs(makeUser())->get('/order?tenant='.$byHours->slug)->assertOk()
        ->assertSee('Bakso Tutup Jam')->assertDontSee('Nasi Buka')
        ->assertSee('Toko '.$byHours->name.' sudah tutup')->assertSee('Buka lagi '.$byHours->hhmm($byHours->opens_at))->getContent();

    expect($html)->toMatch('/<button[^>]*add-btn[^>]*disabled/')->toContain('role="status"')->toContain('grayscale');
});

test('order: ?tenant=temporarily-closed banner says "tutup sementara"', function () {
    $t = dcTempClosed();
    makeMakanan($t, ['name' => 'Kue Sementara']);

    $this->actingAs(makeUser())->get('/order?tenant='.$t->slug)->assertOk()
        ->assertSee('Kue Sementara')->assertSee('Toko '.$t->name.' tutup sementara');
});

test('order: ?tenant=open shop shows no closed banner and unknown slug falls back to the default view', function () {
    $open = makeTenant();
    makeMakanan($open, ['name' => 'Nasi Buka']);

    $this->actingAs(makeUser())->get('/order?tenant='.$open->slug)->assertOk()->assertSee('Nasi Buka')->assertDontSee('sudah tutup')->assertDontSee('tutup sementara');
    $this->actingAs(makeUser())->get('/order?tenant=tidak-ada')->assertOk()->assertSee('Nasi Buka');
});

test('order: when every shop is closed, "Semua toko sedang tutup" lists their next opening', function () {
    $byHours = dcClosedByHours();
    $temp = dcTempClosed();
    makeMakanan($byHours, ['name' => 'Bakso Tutup Jam']);

    $this->actingAs(makeUser())->get('/order')->assertOk()
        ->assertSee('Semua toko sedang tutup')->assertDontSee('Bakso Tutup Jam')
        ->assertSee($byHours->name)->assertSee('Buka '.$byHours->hhmm($byHours->opens_at))->assertSee($temp->name)->assertSee('Tutup sementara');
});

test('order: with at least one open shop the all-closed message is absent', function () {
    makeMakanan(makeTenant(), ['name' => 'Nasi Buka']);
    dcTempClosed();

    $this->actingAs(makeUser())->get('/order')->assertOk()->assertDontSee('Semua toko sedang tutup');
});
