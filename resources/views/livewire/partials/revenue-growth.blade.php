{{-- Growth vs previous period. Expects $growth (?float) and $previous (?array{total,label}); $onDark for the hero card. --}}
@php $onDark ??= false; @endphp
@if ($previous === null)
    <p class="text-sm {{ $onDark ? 'text-amber-100/80' : 'text-warm-gray' }}">Belum ada data bulan lalu untuk dibandingkan.</p>
@elseif ($growth === null)
    <p class="text-sm {{ $onDark ? 'text-amber-100/80' : 'text-warm-gray' }}">Bulan lalu belum ada omzet ({{ $previous['label'] }}).</p>
@else
    <p class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-bold {{ $growth >= 0 ? 'bg-emerald-100 text-emerald-900' : 'bg-red-100 text-red-900' }}">
        <span aria-hidden="true">{{ $growth >= 0 ? '▲' : '▼' }}</span>{{ $growth >= 0 ? 'naik' : 'turun' }} {{ str_replace('.', ',', (string) abs($growth)) }}%
    </p>
    <p class="text-sm mt-2 {{ $onDark ? 'text-amber-100/80' : 'text-warm-gray' }}">dibanding {{ $previous['label'] }} (<span class="num">Rp{{ number_format($previous['total'], 0, ',', '.') }}</span>)</p>
@endif
