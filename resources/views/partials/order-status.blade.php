@php
[$label, $cls] = [\App\Models\Order::statusLabel($status), match ($status) {
    'diproses' => 'bg-amber-200 text-coffee-bean', 'selesai' => 'bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200', 'diambil' => 'bg-emerald-700 text-white',
    'dibatalkan' => 'bg-red-100 text-red-800', default => 'bg-sage-mist text-deep-forest',
}];
@endphp
<span class="badge {{ $cls }}">{{ $label }}</span>
