{{-- Admin omzet ranking. Lifted from design/revenue-admin.html. --}}
@php $rp = fn (int $n) => 'Rp'.number_format($n, 0, ',', '.'); @endphp
<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1 class="page-title">Omzet Tenant</h1>
            <p class="page-sub">Ranking omzet semua tenant · pesanan lunas, tidak termasuk batal.</p>
        </div>
        @include('livewire.partials.month-picker')
    </div>

    <section class="grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Ringkasan" wire:loading.class="opacity-60" wire:target="bulan,shiftMonth">
        <div class="card p-5 col-span-2 lg:col-span-1 bg-coffee-bean text-amber-50 border-coffee-bean">
            <p class="text-sm font-semibold text-amber-100/80">Total omzet {{ $report['label'] }}</p>
            <p class="text-3xl font-bold mt-1 num">{{ $rp($report['total']) }}</p>
            <div class="mt-2">@include('livewire.partials.revenue-growth', ['growth' => $report['growth'], 'previous' => $report['previous'], 'onDark' => true])</div>
        </div>
        <div class="card p-5">
            <p class="text-sm font-semibold text-warm-gray">Pesanan lunas</p>
            <p class="text-3xl font-bold mt-1 num">{{ number_format($report['count'], 0, ',', '.') }}</p>
            <p class="text-sm text-warm-gray mt-1"><span class="num">{{ number_format($report['walk_in'], 0, ',', '.') }}</span> dari kasir</p>
        </div>
        <div class="card p-5">
            <p class="text-sm font-semibold text-warm-gray">Tenant berjualan</p>
            <p class="text-3xl font-bold mt-1 num">{{ $report['selling'] }} / {{ count($report['rows']) }}</p>
            <p class="text-sm text-warm-gray mt-1">punya ≥1 pesanan lunas</p>
        </div>
        <div class="card p-5 col-span-2 lg:col-span-1">
            <p class="text-sm font-semibold text-warm-gray">Rata-rata / tenant</p>
            <p class="text-3xl font-bold mt-1 num">{{ $report['selling'] ? $rp((int) round($report['total'] / $report['selling'])) : '—' }}</p>
            <p class="text-sm text-warm-gray mt-1">dari tenant yang berjualan</p>
        </div>
    </section>

    @if ($report['count'] === 0)
        <div class="rounded-[14px] border border-warm-sand/60 bg-sage-mist/40 p-4 text-sm text-warm-gray flex items-start gap-3">
            <x-icon name="inbox" class="w-5 h-5 shrink-0 mt-0.5 text-mauve-bark" />
            <p><b class="text-forest-shadow">Belum ada transaksi di {{ $report['label'] }}.</b> Tidak ada pesanan lunas dari tenant mana pun pada bulan ini.</p>
        </div>
    @endif

    <section class="card overflow-hidden" aria-labelledby="rk-t">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 px-5 py-3 bg-sage-mist/50 border-b border-warm-sand/40">
            <h2 id="rk-t" class="font-bold text-base">Ranking tenant — {{ $report['label'] }}</h2>
            <div class="flex gap-2">
                <label class="relative flex-1 md:w-60">
                    <span class="sr-only">Cari tenant</span>
                    <x-icon name="search" class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-warm-gray" />
                    <input type="search" wire:model.live.debounce.300ms="search" class="field w-full py-2.5 pl-10" placeholder="Cari tenant…">
                </label>
                <a href="{{ $exportUrl }}" class="btn btn-sm btn-dark min-h-11" download><x-icon name="download" class="w-4 h-4" /> Unduh CSV</a>
            </div>
        </div>

        {{-- Desktop table --}}
        <table class="w-full text-sm hidden md:table">
            <caption class="sr-only">Ranking omzet tenant {{ $report['label'] }}, urut dari omzet terbesar</caption>
            <thead><tr class="text-left text-warm-gray border-b border-warm-sand/60">
                <th scope="col" class="px-5 py-3 w-12">#</th>
                <th scope="col" class="px-3 py-3">Tenant</th>
                <th scope="col" class="px-3 py-3 text-right" aria-sort="descending">Omzet</th>
                <th scope="col" class="px-3 py-3 text-right">vs bln lalu</th>
                <th scope="col" class="px-3 py-3 text-right">Pesanan</th>
                <th scope="col" class="px-3 py-3 text-right">Rata-rata</th>
                <th scope="col" class="px-3 py-3 w-48">Porsi omzet</th>
                <th scope="col" class="px-5 py-3"><span class="sr-only">Aksi</span></th>
            </tr></thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr wire:key="rk-{{ $r['id'] ?? 'x' }}" class="border-t border-warm-sand/30 hover:bg-cream-canvas">
                        <td class="px-5 py-3"><span class="w-7 h-7 grid place-items-center rounded-full text-sm font-bold {{ $r['rank'] <= 3 && $r['total'] ? 'bg-lime-glow' : 'bg-sage-mist' }}">{{ $r['rank'] }}</span></td>
                        <td class="px-3 py-3">
                            <p class="font-semibold">{{ $r['name'] }}</p>
                            @unless ($r['active']) <span class="badge bg-stone-100 text-warm-gray mt-0.5 px-2 py-0">Nonaktif</span> @endunless
                        </td>
                        <td class="px-3 py-3 text-right num font-bold">{{ $r['total'] ? $rp($r['total']) : '—' }}</td>
                        <td class="px-3 py-3 text-right num font-semibold {{ ($r['growth'] ?? 0) >= 0 ? 'text-emerald-700' : 'text-red-700' }}">
                            @if ($r['growth'] !== null)
                                <span aria-hidden="true">{{ $r['growth'] >= 0 ? '▲' : '▼' }}</span> {{ str_replace('.', ',', (string) abs($r['growth'])) }}%<span class="sr-only">{{ $r['growth'] >= 0 ? ' naik' : ' turun' }}</span>
                            @else
                                <span class="text-warm-gray font-normal">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-3 text-right num">{{ number_format($r['count'], 0, ',', '.') }}</td>
                        <td class="px-3 py-3 text-right num">{{ $r['count'] ? $rp($r['average']) : '—' }}</td>
                        <td class="px-3 py-3">
                            <div class="flex items-center gap-2">
                                <div class="flex-1 h-2 rounded-full bg-sage-mist overflow-hidden"><div class="h-full bg-mauve-bark" style="width: {{ $r['share'] }}%"></div></div>
                                <span class="text-xs num w-12 text-right">{{ str_replace('.', ',', number_format($r['share'], 1)) }}%</span>
                            </div>
                        </td>
                        <td class="px-5 py-3 text-right">
                            @if ($r['id'])
                                <button type="button" class="btn btn-sm btn-soft min-h-11" wire:click="open({{ $r['id'] }})" aria-label="Detail omzet {{ $r['name'] }}">Detail</button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr class="border-t-2 border-coffee-bean/20 font-bold">
                <td></td><td class="px-3 py-3">Total</td>
                <td class="px-3 py-3 text-right num">{{ $rp($report['total']) }}</td><td></td>
                <td class="px-3 py-3 text-right num">{{ number_format($report['count'], 0, ',', '.') }}</td>
                <td colspan="3"></td>
            </tr></tfoot>
        </table>

        {{-- Phone list --}}
        <ol class="md:hidden divide-y divide-warm-sand/40">
            @foreach ($rows as $r)
                <li wire:key="rkm-{{ $r['id'] ?? 'x' }}">
                    <button type="button" class="w-full text-left px-4 py-3 flex items-center gap-3 min-h-16" @if ($r['id']) wire:click="open({{ $r['id'] }})" @else disabled @endif>
                        <span class="w-7 h-7 shrink-0 grid place-items-center rounded-full text-sm font-bold {{ $r['rank'] <= 3 && $r['total'] ? 'bg-lime-glow' : 'bg-sage-mist' }}">{{ $r['rank'] }}</span>
                        <span class="flex-1 min-w-0">
                            <span class="block font-semibold truncate">{{ $r['name'] }}</span>
                            <span class="block text-xs text-warm-gray">{{ number_format($r['count'], 0, ',', '.') }} pesanan @unless ($r['active']) · Nonaktif @endunless</span>
                        </span>
                        <span class="text-right">
                            <span class="block font-bold num">{{ $r['total'] ? $rp($r['total']) : '—' }}</span>
                            @if ($r['growth'] !== null)
                                <span class="block text-xs font-semibold num {{ $r['growth'] >= 0 ? 'text-emerald-700' : 'text-red-700' }}">{{ $r['growth'] >= 0 ? '▲ naik' : '▼ turun' }} {{ str_replace('.', ',', (string) abs($r['growth'])) }}%</span>
                            @endif
                        </span>
                        <x-icon name="chevron" class="w-4 h-4 -rotate-90 text-warm-gray" />
                    </button>
                </li>
            @endforeach
            <li class="px-4 py-3 flex justify-between font-bold"><span>Total</span><span class="num">{{ $rp($report['total']) }}</span></li>
        </ol>

        @if ($rows->isEmpty())
            <p class="p-8 text-center text-warm-gray">Tenant “{{ $search }}” tidak ditemukan.</p>
        @endif
    </section>

    {{-- Drill-down drawer --}}
    @if ($tenant && $detail)
        <div class="fixed inset-0 z-[60]" role="dialog" aria-modal="true" aria-labelledby="dd-t" x-on:keydown.escape.window="$wire.close()">
            <div class="absolute inset-0 bg-coffee-bean/50" wire:click="close"></div>
            <aside class="absolute inset-y-0 right-0 w-full sm:w-[520px] bg-cream-canvas flex flex-col shadow-xl shadow-amber-900/20">
                <div class="flex items-center justify-between gap-3 px-5 py-4 bg-white border-b border-warm-sand/60">
                    <div>
                        <h2 id="dd-t" class="text-xl">{{ $tenant->name }}</h2>
                        <p class="text-sm text-warm-gray">{{ $detail['label'] }} @unless ($tenant->is_active) · Nonaktif @endunless</p>
                    </div>
                    <button type="button" class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist" wire:click="close" aria-label="Tutup" x-init="$el.focus()"><x-icon name="x" /></button>
                </div>
                <div class="flex-1 overflow-y-auto p-5">
                    @include('livewire.partials.revenue-detail', ['r' => $detail, 'compact' => true])
                </div>
                <div class="p-4 bg-white border-t border-warm-sand/60 flex gap-2">
                    <a href="{{ route('admin.orders') }}" class="btn btn-outline flex-1">Lihat pesanan</a>
                    <a href="{{ route('admin.omzet.export', ['bulan' => $bulan, 'tenant' => $tenant->id]) }}" class="btn btn-dark flex-1" download><x-icon name="download" /> Unduh CSV tenant</a>
                </div>
            </aside>
        </div>
    @endif
</div>
