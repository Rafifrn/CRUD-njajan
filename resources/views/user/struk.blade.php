<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head')
    <title>Struk {{ $payment->group_code }}</title>
    <style>@media print { body * { visibility: hidden; } #struk, #struk * { visibility: visible; } #struk { position: absolute; left: 0; top: 0; width: 100%; box-shadow: none; } .no-print { display: none !important; } }</style>
</head>
<body class="py-8 px-4">
<div class="max-w-sm mx-auto">
    <div class="no-print mb-4 flex gap-3 justify-center">
        <button onclick="window.print()" class="btn btn-dark">Cetak / Simpan PDF</button>
        <a href="{{ Auth::user()->isAdmin() ? route('admin.orders') : route('history') }}" class="btn btn-soft">Tutup</a>
    </div>
    <div id="struk" class="card p-6 text-sm">
        <div class="text-center border-b border-dashed border-warm-gray pb-4 mb-4">
            <p class="text-2xl font-bold">NJAJAN</p>
            <p class="text-xs text-warm-gray">Aplikasi Pemesanan UMKM Nusantara</p>
        </div>
        @php
            $rp = fn ($n) => 'Rp'.number_format((float) $n, 0, ',', '.');
            $allCancelled = $payment->orders->isNotEmpty() && $payment->orders->every(fn ($o) => $o->status === 'dibatalkan');
            $isAdmin = Auth::user()->isAdmin();
        @endphp
        @if ($allCancelled)
            <p class="mb-4 rounded-lg border-2 border-red-700 text-red-800 text-center font-bold text-lg py-2" role="note">DIBATALKAN</p>
        @endif
        <dl class="text-xs space-y-1 mb-4">
            @foreach (array_filter([
                'No. Struk' => $payment->group_code,
                'Tanggal' => optional($payment->paid_at ?? $payment->created_at)->translatedFormat('d/m/Y H:i'),
                'Pelanggan' => $payment->orders->first()?->customer_label ?? '-',
                'Metode' => $payment->methodLabel(),
                'Kasir' => $payment->receiver?->name,
            ], fn ($v) => $v !== null) as $k => $v)
                <div class="flex justify-between"><dt class="text-warm-gray">{{ $k }}</dt><dd class="font-semibold">{{ $v }}</dd></div>
            @endforeach
        </dl>
        @foreach ($payment->orders as $order)
            <section class="border-t border-dashed border-warm-gray pt-3 mt-3">
                <p class="font-bold">{{ $order->tenant->name ?? 'Tanpa tenant' }}</p>
                @if ($order->queue_number)<p class="my-1">@include('partials.queue-number', ['order' => $order, 'size' => 'lg'])</p>@endif
                <p class="text-xs mb-2 {{ $order->status === 'dibatalkan' ? 'text-red-800 font-bold' : 'text-warm-gray' }}">{{ $order->kode }} · {{ \App\Models\Order::statusLabel($order->status) }}</p>
                @if ($isAdmin && $order->status === 'dibatalkan' && ($log = $order->cancelLog()))
                    <p class="text-xs text-red-800 mb-2">Dibatalkan oleh {{ $log->byUser->name ?? 'pengguna terhapus' }}: {{ $log->reason }}</p>
                @endif
                @foreach ($order->orderItems as $item)
                    <div class="flex justify-between"><span>{{ $item->qty }}× {{ $item->name }}@if ($item->options_label)<span class="block text-xs text-warm-gray font-normal" data-item-options>{{ $item->options_label }}</span>@endif</span><span>Rp{{ number_format($item->subtotal, 0, ',', '.') }}</span></div>
                @endforeach
                <div class="flex justify-between font-bold pt-1 mt-1 border-t border-warm-sand"><span>Subtotal</span><span>Rp{{ number_format($order->total, 0, ',', '.') }}</span></div>
            </section>
        @endforeach
        <div class="border-t border-dashed border-warm-gray mt-4 pt-3 flex justify-between text-lg font-bold {{ $allCancelled ? 'line-through text-warm-gray' : '' }}"><span>TOTAL</span><span>Rp{{ number_format($payment->amount, 0, ',', '.') }}</span></div>
        @if ($payment->method === 'cash' && $payment->cash_received !== null)
            <div class="text-xs mt-1 space-y-0.5">
                <div class="flex justify-between"><span>Uang diterima</span><span>{{ $rp($payment->cash_received) }}</span></div>
                <div class="flex justify-between"><span>Kembalian</span><span>{{ $rp($payment->change_amount) }}</span></div>
            </div>
        @endif
        <div class="text-center text-xs text-warm-gray border-t border-dashed border-warm-gray mt-4 pt-4">
            <p class="font-bold mb-1 {{ $allCancelled ? 'text-red-800' : 'text-forest-shadow' }}">Status: {{ $allCancelled ? 'Dibatalkan' : $payment->statusLabel() }}</p>
            <p>Terima kasih sudah memesan di Njajan!</p>
        </div>
    </div>
</div>
</body>
</html>
