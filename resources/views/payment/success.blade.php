@extends('layouts.auth')
@section('title', $payment->status === 'paid' ? 'Pembayaran Berhasil' : ($payment->status === 'pending' ? 'Memeriksa Pembayaran' : 'Pembayaran Belum Berhasil'))
@section('content')
@php $paid = in_array($payment->status, ['paid', 'refunded'], true); @endphp
<div class="text-center" @if ($payment->status === 'pending') data-pay-wait data-state-url="{{ route('payment.state', $payment->group_code) }}" @endif>
@if ($paid)
    <span class="inline-flex w-14 h-14 rounded-full items-center justify-center bg-lime-glow text-coffee-bean mb-4"><x-icon name="check" class="w-7 h-7" /></span>
    <p class="sr-only" role="status">Pembayaran berhasil</p>
    <p class="text-warm-gray text-sm">Kode pembayaran</p>
    <p class="font-bold mb-4">{{ $payment->group_code }}</p>
    <p class="text-3xl font-bold mb-5">Rp{{ number_format($payment->amount, 0, ',', '.') }}</p>
    <div class="text-left bg-sage-mist/60 rounded-xl p-4 mb-6 space-y-2 text-sm">
        @foreach ($payment->orders as $order)
            <div class="flex justify-between gap-3"><span>{{ $order->tenant->name ?? '-' }} <span class="text-warm-gray">({{ $order->kode }})</span>@if ($order->queue_number)<span class="block text-lg">@include('partials.queue-number', ['order' => $order, 'size' => 'lg'])</span>@endif</span><span class="font-bold whitespace-nowrap">Rp{{ number_format($order->total, 0, ',', '.') }}</span></div>
        @endforeach
        <p class="text-xs text-warm-gray pt-2 border-t border-warm-sand">Pesanan sudah diteruskan ke tiap tenant. Pantau statusnya di halaman Pesanan.</p>
    </div>
    <div class="flex gap-3 justify-center flex-wrap">
        <a href="{{ route('struk', $payment->group_code) }}" class="btn btn-primary">Lihat Struk</a>
        <a href="{{ route('pesanan') }}" class="btn btn-soft">Pesanan Saya</a>
    </div>
@elseif ($payment->status === 'pending')
    {{-- Snap's popup said "done" (or the customer came back): only the database knows. Poll it every 3 s for about a minute (resources/js/pay-wait.js). --}}
    <span class="inline-flex w-14 h-14 rounded-full items-center justify-center bg-amber-100 text-coffee-bean mb-4"><svg class="size-7 motion-safe:animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" stroke-linecap="round"/></svg></span>
    <p class="text-lg font-semibold mb-1" role="status" aria-live="polite" data-wait-text>Memeriksa pembayaran…</p>
    <p class="text-sm text-warm-gray mb-6" data-wait-sub>Biasanya hanya beberapa detik. Halaman ini diperbarui otomatis.</p>
    <div class="flex gap-3 justify-center flex-wrap">
        <a href="{{ route('payment.pay', $payment->group_code) }}" class="btn btn-primary">Bayar sekarang</a>
        <a href="{{ route('pesanan') }}" class="btn btn-soft">Pesanan Saya</a>
    </div>
    @vite('resources/js/pay-wait.js')
@else
    <span class="inline-flex w-14 h-14 rounded-full items-center justify-center bg-red-100 text-red-800 mb-4"><x-icon name="x" class="w-7 h-7" /></span>
    <p class="mb-6 text-warm-gray">Pembayaran {{ $payment->group_code }} {{ $payment->status === 'expired' ? 'kedaluwarsa' : 'tidak berhasil' }}.</p>
    <a href="{{ route('payment.failed', $payment->group_code) }}" class="btn btn-primary">Lihat detail</a>
@endif
</div>
@endsection
