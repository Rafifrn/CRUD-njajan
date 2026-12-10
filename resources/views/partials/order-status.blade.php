@php
[$label, $cls] = [\App\Models\Order::statusLabel($status), match ($status) {
    'diproses' => 'bg-amber-200 text-coffee-bean', 'selesai' => 'bg-lime-glow text-coffee-bean',
    'dibatalkan' => 'bg-red-100 text-red-800', default => 'bg-sage-mist text-deep-forest',
}];
@endphp
<span class="badge {{ $cls }}">{{ $label }}</span>
