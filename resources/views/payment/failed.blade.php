@extends('layouts.auth')
@section('title', 'Pembayaran Gagal')
@section('content')
@php
    $reason = match ($payment->status) {
        'expired' => 'Waktu pembayaran habis (30 menit), jadi pesanan dibatalkan.',
        'failed' => 'Pembayaran ditolak atau dibatalkan, jadi pesanan dibatalkan.',
        'paid', 'refunded' => 'Pembayaran ini sudah berhasil.',
        default => 'Pembayaran belum selesai. Pesananmu masih menunggu pembayaran.',
    };
    $retry = in_array($payment->status, ['pending', 'expired', 'failed'], true) && $payment->isMidtrans() && \App\Services\MidtransService::enabled();
@endphp
<div class="text-center">
    <span class="inline-flex w-14 h-14 rounded-full items-center justify-center bg-red-100 text-red-800 mb-4"><x-icon name="x" class="w-7 h-7" /></span>
    <p class="text-warm-gray text-sm">Kode pembayaran</p>
    <p class="font-bold mb-4">{{ $payment->group_code }}</p>
    <p class="text-warm-gray mb-6" role="status">{{ $reason }}</p>
    <div class="flex gap-3 justify-center flex-wrap">
        @if ($retry)<a href="{{ route('payment.pay', $payment->group_code) }}" class="btn btn-primary">Coba bayar lagi</a>@endif
        <a href="{{ route('pesanan') }}" class="btn btn-soft">Ke Halaman Pesanan</a>
    </div>
</div>
@endsection
