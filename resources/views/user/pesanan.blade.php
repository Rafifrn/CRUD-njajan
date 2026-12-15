@extends('layouts.user')
@section('title', 'Pesanan Saya — Njajan')
@section('live', 'data-live')
@section('content')
<h1 class="page-title">Pesanan Saya</h1>
<p class="page-sub mb-6">Pesanan yang sedang berjalan hari ini · {{ now()->translatedFormat('d F Y') }}</p>
@if (session('success'))<div class="mb-6 p-4 rounded-xl bg-sage-mist text-deep-forest" role="status">{{ session('success') }}</div>@endif

<div class="space-y-5">
@forelse ($orders as $order)
    <article class="card order-card overflow-hidden" data-order-id="{{ $order->id }}" data-status="{{ $order->status }}" data-kode="{{ $order->kode }}" data-queue="{{ $order->queue_number }}" data-tenant="{{ $order->tenant->name ?? 'Toko' }}">
        <header class="order-card__head px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-warm-sand/60">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-2">@include('partials.queue-number', ['order' => $order, 'size' => 'lg'])<span class="font-bold text-lg">{{ $order->kode }}</span><span class="text-warm-gray">•</span><span>{{ $order->tenant->name ?? 'Tanpa tenant' }}</span></div>
            {{-- status is shown once, by the stepper below; a badge only where there is no stepper (cancelled) or payment is unusual --}}
            @if ($order->payment_status !== 'paid' || $order->status === 'dibatalkan')
                <div class="flex gap-2 flex-wrap">
                    @if ($order->payment_status !== 'paid')<span class="badge bg-amber-200 text-coffee-bean">Belum bayar</span>@endif
                    @if ($order->status === 'dibatalkan')@include('user.partials.status-badge', ['status' => $order->status])@endif
                </div>
            @endif
        </header>
        <div class="px-6 py-5">
            @if ($order->isAwaitingPayment())
                <div class="mb-4 rounded-xl bg-amber-100 p-4 ring-1 ring-amber-300" data-awaiting-payment>
                    <p class="font-bold text-coffee-bean">Menunggu pembayaran</p>
                    <p class="text-sm text-coffee-bean/80 mb-3">Belum masuk antrian dan belum ada nomor antrian.@if ($order->payment?->expires_at) Bayar sebelum {{ $order->payment->expires_at->timezone('Asia/Jakarta')->format('H:i') }} WIB.@endif</p>
                    <a href="{{ route('payment.pay', $order->payment_group) }}" class="btn btn-primary min-h-12 w-full sm:w-auto font-bold">Bayar sekarang</a>
                </div>
            @endif
            @include('user.partials.order-steps', ['status' => $order->status])
            @if ($order->eta_seconds !== null)<x-eta-countdown :seconds="$order->eta_seconds" class="mb-4 text-xl" />@endif
            <ul class="divide-y divide-warm-sand/50 text-sm">
                @foreach ($order->orderItems as $item)
                    <li class="flex justify-between py-2.5"><span class="font-medium">{{ $item->qty }}× {{ $item->name }}@if ($item->options_label)<span class="block text-xs text-warm-gray font-normal" data-item-options>{{ $item->options_label }}</span>@endif</span><span class="font-bold">Rp{{ number_format($item->subtotal, 0, ',', '.') }}</span></li>
                @endforeach
            </ul>
            <div class="flex justify-between font-bold text-lg mt-3 pt-3 border-t border-warm-sand"><span>Total</span><span>Rp{{ number_format($order->total, 0, ',', '.') }}</span></div>
            @if ($order->payment_status === 'paid' && in_array($order->status, ['selesai', 'diambil'], true))
                <a href="{{ route('struk', $order->payment_group) }}" class="btn btn-soft btn-sm mt-4"><x-icon name="receipt" class="w-4 h-4" /> Lihat struk digital</a>
            @endif
        </div>
    </article>
@empty
    <div class="text-center py-20">
        <x-icon name="receipt" class="w-14 h-14 mx-auto text-warm-gray mb-3" />
        <p class="text-lg text-warm-gray">Belum ada pesanan aktif hari ini.</p>
        <p class="mt-1 mb-6 text-warm-gray">Pesanan yang sudah selesai ada di <a href="{{ route('history') }}" class="font-semibold underline underline-offset-4 hover:text-coffee-bean">Riwayat</a>.</p>
        <a href="{{ route('order') }}" class="btn btn-primary">Mulai Pesan</a>
    </div>
@endforelse
</div>
@endsection
