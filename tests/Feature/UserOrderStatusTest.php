<?php

use App\Models\Order;

function orderFor($user, string $status): Order
{
    $nasi = makeMakanan(makeTenant(), ['name' => 'Nasi Goreng', 'price' => 15000]);
    test()->actingAs($user)->postJson('/checkout', ['items' => [['product_type' => 'makanan', 'id' => $nasi->id, 'qty' => 1]]])->assertOk();
    $order = Order::where('user_id', $user->id)->latest('id')->first();
    $order->update(['status' => $status]);

    return $order;
}

test('pesanan: kartu membawa data-order-id/status, stepper & region aria-live', function () {
    $user = makeUser();
    $order = orderFor($user, 'diproses');

    $this->actingAs($user)->get('/pesanan')->assertOk()
        ->assertSee('data-order-id="'.$order->id.'"', false)
        ->assertSee('data-status="diproses"', false)
        ->assertSee('data-kode="'.$order->kode.'"', false)
        ->assertSee('aria-label="Progres pesanan"', false)
        ->assertSeeInOrder(['Dipesan', 'Diproses', 'Siap diambil'])
        ->assertSee('aria-current="step"', false)
        ->assertSee('id="live-status"', false)
        ->assertSee('aria-live="polite"', false);
});

test('pesanan: status selesai tampil "Siap diambil" di semua tampilan; diambil tampil "Selesai"', function () {
    $user = makeUser();
    orderFor($user, 'selesai');

    $this->actingAs($user)->get('/pesanan')->assertOk()
        ->assertSee('data-status="selesai"', false)
        ->assertSee('data-check', false)
        ->assertSeeInOrder(['data-steps', 'Siap diambil'])
        ->assertDontSee('data-status-badge', false);
    // the shared partial (tenant/admin) now agrees with the customer wording
    expect(view('partials.order-status', ['status' => 'selesai'])->render())->toContain('Siap diambil')
        ->and(view('partials.order-status', ['status' => 'diambil'])->render())->toContain('Selesai')->not->toContain('Siap diambil');
});

test('pesanan dibatalkan tidak menampilkan stepper', function () {
    $user = makeUser();
    orderFor($user, 'dibatalkan');

    $this->actingAs($user)->get('/pesanan')->assertOk()
        ->assertSee('data-status="dibatalkan"', false)
        ->assertDontSee('aria-label="Progres pesanan"', false);
});

test('poll tanpa sesi ditolak: 401 untuk XHR, redirect ke login untuk browser (JS berhenti & minta masuk lagi)', function () {
    $this->get('/pesanan', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'])->assertUnauthorized();
    $this->get('/pesanan')->assertRedirect(route('login'));
});

test('riwayat: baris membawa data-order-id/status untuk update live', function () {
    $user = makeUser();
    $order = orderFor($user, 'pending');

    $this->actingAs($user)->get('/history')->assertOk()
        ->assertSee('data-order-id="'.$order->id.'"', false)
        ->assertSee('data-status-badge', false);
});

test('halaman tenant tidak memuat region live/animasi status user', function () {
    $this->actingAs(makeKasir())->get('/tenant/orders')->assertOk()
        ->assertDontSee('id="live-status"', false)->assertDontSee('data-steps', false);
});
