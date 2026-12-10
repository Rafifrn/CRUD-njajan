@php
    $rp = fn ($n) => number_format((float) $n, 0, ',', '.');
    $payment = $order->payment;
    $isCash = $payment?->method === 'cash';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head')
    <title>Struk {{ $order->kode }} — Njajan</title>
    <style>
        /* 58mm thermal: ~48mm printable (384 dots @203dpi, ~32 chars/line). Plain CSS so print output never depends on Tailwind. */
        .receipt { width: 48mm; font-family: 'Courier New', ui-monospace, Menlo, monospace; font-size: 11px; line-height: 1.35; color: #000; }
        .receipt * { color: #000 !important; }
        .receipt .c { text-align: center; }
        .receipt .b { font-weight: 700; }
        .receipt .big { font-size: 15px; font-weight: 700; }
        .receipt .row { display: flex; justify-content: space-between; gap: 4px; }
        .receipt .row > :last-child { text-align: right; white-space: nowrap; }
        .receipt hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        .receipt .tag { display: inline-block; border: 1.5px solid #000; padding: 0 6px; font-weight: 700; letter-spacing: 1px; margin: 3px 0; }
        .receipt .item-name { word-break: break-word; }
        .receipt .muted { font-size: 10px; }
        @media print {
            @page { size: 58mm auto; margin: 0; }
            html, body { width: 58mm; margin: 0; padding: 0; background: #fff !important; }
            .no-print { display: none !important; }
            .paper { box-shadow: none !important; border: 0 !important; padding: 2mm 5mm 6mm !important; margin: 0 !important; width: 58mm !important; border-radius: 0 !important; }
            .receipt { break-inside: avoid; }
        }
    </style>
</head>
<body class="min-h-screen bg-cream-canvas">
<div class="no-print sticky top-0 z-10 bg-cream-canvas/95 backdrop-blur border-b border-warm-sand/60">
    <div class="max-w-md mx-auto px-4 py-3 flex flex-wrap items-center gap-2">
        <a href="{{ route('tenant.kasir') }}" class="btn btn-sm btn-soft min-h-11" aria-label="Kembali ke kasir">‹ Kasir</a>
        <h1 class="sr-only sm:not-sr-only text-lg font-bold">Struk</h1><span class="mr-auto"></span>
        <button type="button" class="btn btn-sm btn-dark min-h-11" onclick="window.print()">Cetak</button>
    </div>
</div>
<main class="px-4 py-6 flex flex-col items-center gap-4">
    <p class="no-print text-sm text-warm-gray text-center max-w-sm">Pratinjau ukuran asli kertas thermal 58&nbsp;mm. Di dialog cetak pilih printer thermal, ukuran kertas <b>58mm</b>, margin <b>Tidak ada</b>.</p>
    <div class="paper bg-white shadow-lg shadow-amber-900/10 border border-warm-sand/60 rounded-sm" style="width:58mm;padding:4mm 5mm 8mm">
        <div class="receipt">
            <div class="c big">{{ Str::upper($order->tenant->name ?? 'NJAJAN') }}</div>
            <div class="c muted">dipesan lewat kasir NJAJAN</div>
            <div class="c"><span class="tag">WALK-IN</span></div>
            @if ($order->queue_number)
                <div class="c muted">NOMOR ANTRIAN</div>
                <div class="c" style="font-size:30px;font-weight:700;line-height:1.1">No. {{ $order->queue_number }}</div>
            @endif
            <hr>
            <div class="row"><span>No</span><span class="b">{{ $order->kode }}</span></div>
            <div class="row"><span>Tgl</span><span>{{ $order->order_date->format('d/m/Y H:i') }} WIB</span></div>
            <div class="row"><span>Kasir</span><span>{{ Str::limit($order->creator->name ?? '-', 16) }}</span></div>
            <div class="row"><span>Plgn</span><span>{{ Str::limit($order->customer_label, 18) }}</span></div>
            <hr>
            @foreach ($order->orderItems as $item)
                <div class="item-name">{{ $item->name }}</div>
                @if ($item->options_label)<div class="muted" style="padding-left:2mm">{{ $item->options_label }}</div>@endif
                <div class="row"><span>&nbsp;{{ $item->qty }} x {{ $rp($item->price) }}</span><span>{{ $rp($item->subtotal) }}</span></div>
            @endforeach
            <hr>
            <div class="row big"><span>TOTAL</span><span>Rp{{ $rp($order->total) }}</span></div>
            @if ($isCash)
                <div class="row"><span>Tunai</span><span>Rp{{ $rp($payment->cash_received) }}</span></div>
                <div class="row b"><span>Kembali</span><span>Rp{{ $rp($payment->change_amount) }}</span></div>
            @else
                <div class="row"><span>Bayar</span><span>QRIS</span></div>
            @endif
            <hr>
            <div class="c b">{{ $order->status === 'dibatalkan' ? 'DIBATALKAN' : 'LUNAS · '.($isCash ? 'TUNAI' : 'QRIS') }}</div>
            <div class="c muted" style="margin-top:3px">{{ $order->orderItems->sum('qty') }} item · Simpan struk ini<br>untuk ambil pesanan.</div>
            <div class="c" style="margin-top:6px">Terima kasih, selamat menikmati!</div>
        </div>
    </div>
</main>
</body>
</html>
