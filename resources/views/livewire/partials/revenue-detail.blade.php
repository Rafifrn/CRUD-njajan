{{-- Omzet detail for one tenant & month. Expects $r = RevenueReport::summary(); $compact = admin drawer layout. --}}
@php
    $compact ??= false;
    $rp = fn (int $n) => 'Rp'.number_format($n, 0, ',', '.');
    $max = max(1, collect($r['daily'])->max('total'));
    $avg = collect($r['daily'])->reject(fn ($d) => $d['future'] || $d['before_start'])->avg('total') ?? 0;
    $split = $r['split'];
    $pct = fn (int $n) => $r['total'] ? round($n / $r['total'] * 100) : 0;
    $short = \Illuminate\Support\Str::of($r['label'])->before(' ')->substr(0, 3);
@endphp

<div class="space-y-5">
    <section class="grid gap-4 {{ $compact ? '' : 'lg:grid-cols-3' }}">
        <div class="card p-6 bg-coffee-bean text-amber-50 border-coffee-bean">
            <h2 class="text-sm font-semibold text-amber-100/80">Total omzet {{ $r['label'] }}</h2>
            <p class="text-4xl md:text-[44px] font-bold mt-2 num leading-none">{{ $rp($r['total']) }}</p>
            <div class="mt-3">@include('livewire.partials.revenue-growth', ['growth' => $r['growth'], 'previous' => $r['previous'], 'onDark' => true])</div>
        </div>
        <div class="grid grid-cols-2 gap-4 {{ $compact ? '' : 'lg:col-span-2' }}">
            <div class="card p-5">
                <p class="text-sm font-semibold text-warm-gray">Jumlah pesanan</p>
                <p class="text-3xl font-bold mt-1 num">{{ number_format($r['count'], 0, ',', '.') }}</p>
                <p class="text-sm text-warm-gray mt-1"><span class="num">{{ $split['kasir']['count'] }}</span> kasir · <span class="num">{{ $split['online']['count'] }}</span> online</p>
            </div>
            <div class="card p-5 min-w-0">
                <p class="text-sm font-semibold text-warm-gray">Rata-rata / pesanan</p>
                {{-- smaller on phones + wrap as a last resort: 7-digit averages overflow a half-width card at 390px --}}
                <p class="text-xl sm:text-3xl font-bold mt-1 num [overflow-wrap:anywhere]">{{ $rp($r['average']) }}</p>
                <p class="text-sm text-warm-gray mt-1">nilai belanja per pesanan</p>
            </div>
            <div class="card p-5">
                <p class="text-sm font-semibold text-warm-gray">Hari terlaris</p>
                @if ($r['best'])
                    <p class="text-3xl font-bold mt-1 num">{{ $r['best']['weekday'] }}, {{ $r['best']['day'] }}</p>
                    <p class="text-sm text-warm-gray mt-1 num">{{ $rp($r['best']['total']) }}</p>
                @else
                    <p class="text-3xl font-bold mt-1">—</p>
                @endif
            </div>
            <div class="card p-5">
                <p class="text-sm font-semibold text-warm-gray">Online vs Kasir</p>
                <div class="flex h-3 rounded-full overflow-hidden mt-3 bg-sage-mist" aria-hidden="true">
                    <div class="bg-coffee-bean" style="width: {{ $pct($split['online']['total']) }}%"></div>
                    <div class="bg-lime-glow" style="width: {{ $pct($split['cash']['total']) }}%"></div>
                    <div class="bg-mauve-bark/50" style="width: {{ $pct($split['qris']['total']) }}%"></div>
                </div>
                <ul class="text-sm mt-2 space-y-0.5">
                    <li class="flex justify-between gap-2"><span><span class="inline-block w-2.5 h-2.5 rounded-full bg-coffee-bean mr-1.5"></span>Online</span><b class="num">{{ $rp($split['online']['total']) }}</b></li>
                    <li class="flex justify-between gap-2"><span><span class="inline-block w-2.5 h-2.5 rounded-full bg-lime-glow mr-1.5"></span>Tunai (kasir)</span><b class="num">{{ $rp($split['cash']['total']) }}</b></li>
                    <li class="flex justify-between gap-2"><span><span class="inline-block w-2.5 h-2.5 rounded-full bg-mauve-bark/50 mr-1.5"></span>QRIS (kasir)</span><b class="num">{{ $rp($split['qris']['total']) }}</b></li>
                </ul>
                <p class="text-xs text-warm-gray mt-2">Online: @if (\App\Services\MidtransService::enabled())dibayar lewat Midtrans (mode uji, bukan uang asli); sebelum itu belum terverifikasi (mode demo).@else pembayaran online belum terverifikasi (mode demo).@endif</p>
            </div>
        </div>
    </section>

    {{-- Daily bars (pure CSS) with a table alternative --}}
    <section class="card overflow-hidden" x-data="{ table: false }" aria-labelledby="daily-{{ $compact ? 'd' : 't' }}">
        <div class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 bg-sage-mist/50 border-b border-warm-sand/40">
            <h2 id="daily-{{ $compact ? 'd' : 't' }}" class="font-bold text-base">Omzet harian</h2>
            <button type="button" class="btn btn-sm btn-outline min-h-11" x-on:click="table = !table" x-bind:aria-expanded="table" x-text="table ? 'Lihat grafik' : 'Lihat sebagai tabel'">Lihat sebagai tabel</button>
        </div>
        <div x-show="!table" class="p-4 md:p-5">
            <div class="overflow-x-auto -mx-1 px-1">
                <div class="{{ $compact ? 'min-w-[400px]' : 'min-w-[620px]' }}">
                    <div class="relative {{ $compact ? 'h-32' : 'h-56' }} flex items-end gap-1 border-b border-warm-sand" role="img"
                         aria-label="Grafik omzet harian {{ $r['label'] }}. {{ $r['best'] ? 'Tertinggi tanggal '.$r['best']['day'].': '.$rp($r['best']['total']) : 'Belum ada omzet' }}.">
                        @if ($avg > 0)
                            <div class="absolute inset-x-0 border-t border-dashed border-field-line" style="bottom: {{ $avg / $max * 100 }}%">
                                <span class="absolute right-0 -top-5 text-[11px] font-semibold text-warm-gray bg-white px-1">rata-rata {{ $rp((int) round($avg)) }}</span>
                            </div>
                        @endif
                        @foreach ($r['daily'] as $d)
                            <div class="flex-1 h-full flex items-end" title="{{ $d['weekday'] }}, {{ $d['day'] }} {{ $short }}: {{ $rp($d['total']) }} · {{ $d['count'] }} pesanan">
                                @if ($d['future'] || $d['before_start'])
                                    <div class="w-full h-1 rounded-t-[4px] border border-dashed border-warm-sand"></div>
                                @else
                                    <div class="w-full rounded-t-[4px] {{ $r['best'] && $d['day'] === $r['best']['day'] ? 'bg-lime-glow' : 'bg-mauve-bark hover:bg-coffee-bean' }}" style="height: {{ $d['total'] ? max(2, $d['total'] / $max * 100) : 0 }}%"></div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="flex gap-1 mt-1">
                        @foreach ($r['daily'] as $d)
                            <span class="flex-1 text-center text-[10px] num {{ $d['weekday'] === 'Min' ? 'text-red-700 font-bold' : 'text-warm-gray' }}">{{ $d['day'] }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
            <p class="text-xs text-warm-gray mt-3 flex flex-wrap gap-x-4 gap-y-1">
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm bg-mauve-bark mr-1"></span>Omzet per hari</span>
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm bg-lime-glow mr-1"></span>Hari terlaris</span>
                <span><span class="inline-block w-2.5 h-2.5 rounded-sm border border-dashed border-warm-sand mr-1"></span>Belum terjadi / sebelum mulai dihitung</span>
            </p>
        </div>
        <div x-show="table" x-cloak class="max-h-96 overflow-y-auto">
            <table class="w-full text-sm">
                <caption class="sr-only">Omzet harian {{ $r['label'] }}</caption>
                <thead class="sticky top-0 bg-white"><tr class="text-left text-warm-gray border-b border-warm-sand/60">
                    <th scope="col" class="px-5 py-2">Tanggal</th><th scope="col" class="px-5 py-2 text-right">Pesanan</th><th scope="col" class="px-5 py-2 text-right">Omzet</th>
                </tr></thead>
                <tbody>
                    @foreach ($r['daily'] as $d)
                        @continue($d['future'] || $d['before_start'])
                        <tr class="border-t border-warm-sand/30">
                            <td class="px-5 py-2">{{ $d['weekday'] }}, {{ $d['day'] }} {{ $short }}</td>
                            <td class="px-5 py-2 text-right num">{{ $d['count'] }}</td>
                            <td class="px-5 py-2 text-right num font-semibold">{{ $rp($d['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    {{-- Top 5 --}}
    <section class="card overflow-hidden" aria-labelledby="top-{{ $compact ? 'd' : 't' }}">
        <h2 id="top-{{ $compact ? 'd' : 't' }}" class="px-5 py-3 bg-sage-mist/50 border-b border-warm-sand/40 font-bold text-base">Menu terlaris</h2>
        @if ($r['top'])
            <ol class="divide-y divide-warm-sand/40">
                @foreach ($r['top'] as $i => $it)
                    <li class="px-5 py-3 flex items-center gap-3">
                        <span class="w-7 h-7 shrink-0 grid place-items-center rounded-full text-sm font-bold {{ $i === 0 ? 'bg-lime-glow' : 'bg-sage-mist' }}">{{ $i + 1 }}</span>
                        <div class="flex-1 min-w-0">
                            <div class="flex justify-between gap-2"><span class="font-semibold truncate">{{ $it['name'] }}</span><span class="font-bold num">{{ $rp($it['total']) }}</span></div>
                            <div class="flex items-center gap-2 mt-1">
                                <div class="flex-1 h-1.5 rounded-full bg-sage-mist overflow-hidden"><div class="h-full bg-mauve-bark" style="width: {{ $r['top'][0]['total'] ? $it['total'] / $r['top'][0]['total'] * 100 : 0 }}%"></div></div>
                                <span class="text-xs text-warm-gray num w-16 text-right">{{ $it['qty'] }} porsi</span>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="px-5 py-6 text-sm text-warm-gray">Belum ada menu terjual bulan ini.</p>
        @endif
    </section>
</div>
