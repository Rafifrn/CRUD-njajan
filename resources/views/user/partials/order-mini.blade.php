{{-- Compact live order card for /home. Colours follow data-status, so resources/js/toaster.js only has to set that attribute. --}}
@php $queue = $order->queue_number; @endphp
<a href="{{ route('pesanan') }}" data-live-order="{{ $order->id }}" data-status="{{ $order->status }}" class="group/o flex h-full flex-col gap-3 rounded-xl border border-warm-sand bg-white p-4 transition-colors hover:border-field-line">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            @if ($queue)
                <p class="text-xs font-semibold uppercase tracking-wider text-warm-gray">Antrian</p>
                <p class="text-2xl font-bold leading-tight num" data-queue-number>No. {{ $queue }}</p>
            @else
                <p class="text-lg font-bold leading-tight">{{ $order->kode }}</p>
            @endif
        </div>
        <span class="shrink-0">
            <span class="badge hidden bg-sage-mist text-deep-forest group-data-[status=pending]/o:inline-flex">Menunggu</span>
            <span class="badge hidden bg-amber-200 text-coffee-bean group-data-[status=diproses]/o:inline-flex">Diproses</span>
            <span class="badge hidden gap-1.5 bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200 group-data-[status=selesai]/o:inline-flex"><x-icon name="check" class="size-3.5" />Siap diambil</span>
            <span class="badge hidden bg-red-100 text-red-800 group-data-[status=dibatalkan]/o:inline-flex">Dibatalkan</span>
        </span>
    </div>
    <p class="truncate text-sm"><span class="font-medium">{{ $order->tenant->name ?? 'Toko' }}</span>@if ($queue)<span class="text-warm-gray"> · {{ $order->kode }}</span>@endif</p>
    <div class="mt-auto" aria-hidden="true">
        <div class="grid grid-cols-3 gap-1.5">
            <span class="h-1 rounded-full bg-coffee-bean transition-colors duration-300 group-data-[status=selesai]/o:bg-emerald-700 group-data-[status=dibatalkan]/o:bg-warm-sand"></span>
            <span class="h-1 rounded-full bg-warm-sand transition-colors duration-300 group-data-[status=diproses]/o:bg-coffee-bean group-data-[status=selesai]/o:bg-emerald-700"></span>
            <span class="h-1 rounded-full bg-warm-sand transition-colors duration-300 group-data-[status=selesai]/o:bg-emerald-700"></span>
        </div>
        <div class="mt-1.5 grid grid-cols-3 gap-1.5 text-xs text-warm-gray"><span>Dipesan</span><span>Diproses</span><span>Siap diambil</span></div>
    </div>
</a>
