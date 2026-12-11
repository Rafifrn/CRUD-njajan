{{-- Customer-facing status badge: 'selesai' reads "Siap diambil", 'diambil' reads "Selesai". --}}
@php
[$label, $cls] = match ($status) {
    'diproses' => ['Diproses', 'bg-amber-200 text-coffee-bean'],
    'selesai' => ['Siap diambil', 'bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200'],
    'diambil' => ['Selesai', 'bg-emerald-700 text-white'],
    'dibatalkan' => ['Dibatalkan', 'bg-red-100 text-red-800'],
    default => [\App\Models\Order::statusLabel($status), 'bg-sage-mist text-deep-forest'],
};
@endphp
<span class="badge gap-1.5 {{ $cls }}" data-status-badge>
    @if ($status === 'selesai')
        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" data-check><path d="M4 12l5 5L20 6" pathLength="1" /></svg>
    @endif
    {{ $label }}
</span>
