{{-- Tenant omzet. Lifted from design/revenue-tenant.html; numbers come from App\Services\RevenueReport. --}}
<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1 class="page-title">Omzet — {{ $tenant->name }}</h1>
            <p class="page-sub">Dari pesanan yang <b>sudah dibayar</b> dan tidak dibatalkan.</p>
        </div>
        @include('livewire.partials.month-picker')
    </div>

    @if ($r['current'] && $r['count'])
        <p class="text-sm text-warm-gray -mt-2">Bulan berjalan · data sampai <b>{{ now()->translatedFormat('j F Y, H:i') }} WIB</b>.</p>
    @endif

    <div wire:loading.delay wire:target="bulan,shiftMonth" class="space-y-5" aria-busy="true">
        <span class="sr-only">Memuat omzet</span>
        <div class="card p-6 space-y-3"><div class="skeleton h-4 w-40"></div><div class="skeleton h-10 w-64"></div><div class="skeleton h-4 w-52"></div></div>
        <div class="card p-6"><div class="skeleton h-48 w-full"></div></div>
    </div>

    <div wire:loading.remove.delay wire:target="bulan,shiftMonth" class="space-y-5">
        @if ($r['count'] === 0)
            <div class="card p-8 md:p-12 text-center">
                <div class="mx-auto w-20 h-20 rounded-full bg-sage-mist grid place-items-center text-mauve-bark"><x-icon name="inbox" class="w-9 h-9" /></div>
                <h2 class="text-xl mt-4">Belum ada omzet di {{ $r['label'] }}</h2>
                <p class="text-warm-gray mt-2 max-w-md mx-auto">Tidak ada pesanan lunas pada bulan ini. Omzet muncul otomatis setelah ada pesanan yang dibayar — termasuk pesanan walk-in dari kasir.</p>
                <div class="flex flex-wrap gap-2 justify-center mt-6">
                    @if (array_key_last($months) !== $bulan)
                        <button type="button" class="btn btn-soft" wire:click="shiftMonth(-1)">Lihat bulan sebelumnya</button>
                    @endif
                    <a href="{{ route('tenant.kasir') }}" class="btn btn-dark">Buka Kasir</a>
                </div>
            </div>
        @else
            @include('livewire.partials.revenue-detail', ['r' => $r])

            <section class="card p-5 space-y-4" aria-labelledby="ex-t">
                <h2 id="ex-t" class="font-bold text-base">Laporan</h2>
                <p class="text-sm text-warm-gray">Unduh rincian semua pesanan lunas {{ $r['label'] }} (tanggal, kode, pelanggan, item, metode bayar, total) untuk pembukuan. Nomor HP pelanggan tidak ikut diunduh.</p>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ $exportUrl }}" class="btn btn-dark" download><x-icon name="download" /> Unduh Excel (CSV)</a>
                    <button type="button" class="btn btn-outline" onclick="window.print()">Cetak ringkasan</button>
                </div>
                <div class="rounded-lg bg-sage-mist/60 p-3 text-xs text-warm-gray">
                    Pesanan <b>belum bayar</b> dan <b>dibatalkan</b> tidak dihitung. Tanggal mengikuti waktu pesanan (WIB).
                    Omzet <b>Online</b>: @if (\App\Services\MidtransService::enabled())dibayar lewat Midtrans (mode uji, bukan uang asli); pesanan sebelum Midtrans aktif belum terverifikasi (mode demo).@else pembayaran online belum terverifikasi (mode demo).@endif
                </div>
            </section>
        @endif
    </div>
</div>
