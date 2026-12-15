@extends('layouts.auth')
@section('title', 'Bayar Pesanan')
@section('content')
@php $payable = $payment->status === 'pending'; $total = (int) $payment->amount; @endphp
<div class="text-center" data-pay
     data-snap-url="{{ route('payment.snap', $payment->group_code) }}" data-success-url="{{ route('payment.success', $payment->group_code) }}"
     data-failed-url="{{ route('payment.failed', $payment->group_code) }}" data-state-url="{{ route('payment.state', $payment->group_code) }}"
     data-expires="{{ $payment->expires_at?->toIso8601String() }}" data-auto="{{ $payable ? '1' : '0' }}">
    @if ($sandbox)
        <p role="note" class="mb-4 inline-flex min-h-8 items-center gap-2 rounded-full bg-amber-100 px-3 text-sm font-semibold text-amber-900 ring-1 ring-amber-400"><x-icon name="alert" class="size-4 shrink-0" />Mode uji — tidak ada uang asli</p>
    @endif
    <p class="text-warm-gray text-sm">Kode pembayaran</p>
    <p class="font-bold mb-3">{{ $payment->group_code }}</p>
    <p class="text-3xl font-bold mb-4">Rp{{ number_format($total, 0, ',', '.') }}</p>

    <ul class="text-left bg-sage-mist/60 rounded-xl p-4 mb-5 space-y-1.5 text-sm" aria-label="Pesanan yang dibayar">
        @foreach ($payment->orders as $order)
            <li class="flex justify-between gap-3"><span>{{ $order->tenant->name ?? '-' }} <span class="text-warm-gray">({{ $order->kode }})</span></span><span class="font-bold whitespace-nowrap">Rp{{ number_format($order->total, 0, ',', '.') }}</span></li>
        @endforeach
        <li class="pt-2 text-xs text-warm-gray border-t border-warm-sand">Nomor antrian diberikan setelah pembayaran dikonfirmasi.</li>
    </ul>

    <p class="text-lg font-semibold mb-1" data-pay-title>{{ $payable ? 'Menunggu pembayaran' : ($payment->status === 'expired' ? 'Waktu pembayaran habis' : 'Pembayaran belum berhasil') }}</p>
    @if ($payable && $payment->expires_at)
        <p class="text-sm text-warm-gray mb-4">Selesaikan dalam <span class="num font-bold text-coffee-bean" role="timer" data-pay-timer aria-label="Sisa waktu pembayaran">--:--</span></p>
    @else
        <p class="text-sm text-warm-gray mb-4">Kamu bisa membuat percobaan pembayaran baru.</p>
    @endif

    <p class="min-h-6 mb-3 text-sm text-warm-gray" role="status" aria-live="polite" data-pay-status></p>
    <button type="button" class="btn btn-primary w-full min-h-12 font-bold" data-pay-button>
        <svg class="hidden size-5 motion-safe:animate-spin" data-pay-spinner viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" stroke-linecap="round"/></svg>
        <span data-pay-label>{{ $payable ? 'Bayar sekarang' : 'Coba bayar lagi' }}</span>
    </button>
    <a href="{{ route('pesanan') }}" class="btn btn-soft w-full mt-3">Ke Pesanan Saya</a>
</div>
<script src="{{ $snapJs }}" data-client-key="{{ $clientKey }}"></script>
@vite('resources/js/pay.js')
@endsection
