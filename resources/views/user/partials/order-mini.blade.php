{{-- Live order card for /home. Colours + progress follow data-status; resources/js/toaster.js (paint) updates data-status and the Progress on every poll.
     The card is an <article> with one stretched link, so the progressbar is not nested inside an anchor. --}}
@php
    [$value, $valueText] = \App\Support\MyOrders::PROGRESS[$order->status] ?? [0, ''];
    $tenantName = $order->tenant->name ?? 'Toko';
@endphp
<article data-live-order="{{ $order->id }}" data-status="{{ $order->status }}"
    class="group/o relative flex h-full flex-col gap-4 rounded-2xl bg-white p-4 shadow-card ring-1 ring-warm-sand/70 transition duration-200 ease-out hover:-translate-y-0.5 hover:shadow-lift active:scale-[.98] has-[a:focus-visible]:outline-2 has-[a:focus-visible]:outline-offset-2 has-[a:focus-visible]:outline-coffee-bean motion-reduce:hover:translate-y-0 data-[status=selesai]:bg-emerald-50/60 data-[status=selesai]:ring-emerald-300">
    <div class="flex items-start gap-3.5">
        <div class="grid size-16 shrink-0 place-items-center rounded-xl bg-sage-mist text-coffee-bean transition-colors duration-300 group-data-[status=diproses]/o:bg-amber-200 group-data-[status=selesai]/o:bg-emerald-100 group-data-[status=selesai]/o:text-emerald-900">
            @if ($order->queue_number)
                <div class="text-center leading-none">
                    <span class="block text-[11px] font-semibold uppercase tracking-wider opacity-75">No.</span>
                    <span class="mt-1 block text-[28px] font-bold num" data-queue-number>{{ $order->queue_number }}</span>
                </div>
            @else
                <x-icon name="receipt" class="size-7" />
            @endif
        </div>
        <div class="min-w-0 flex-1">
            <div class="flex items-center justify-between gap-2">
                <span class="shrink-0">
                    <span class="badge hidden bg-sage-mist text-deep-forest group-data-[status=pending]/o:inline-flex">Menunggu</span>
                    <span class="badge hidden bg-amber-200 text-coffee-bean group-data-[status=diproses]/o:inline-flex">Diproses</span>
                    <span class="badge hidden gap-1 bg-emerald-100 text-emerald-900 group-data-[status=selesai]/o:inline-flex"><x-icon name="check" class="size-3.5" />Siap diambil</span>
                    <span class="badge hidden bg-red-100 text-red-800 group-data-[status=dibatalkan]/o:inline-flex">Dibatalkan</span>
                </span>
                <time class="truncate text-xs text-warm-gray" data-ago datetime="{{ $order->created_at?->toIso8601String() }}">{{ \App\Support\MyOrders::ago($order->created_at) }}</time>
            </div>
            <h3 class="mt-1.5 truncate font-semibold leading-snug">{{ $tenantName }}</h3>
            <p class="truncate text-sm text-warm-gray">{{ \App\Support\MyOrders::summary($order) }}</p>
        </div>
    </div>

    <div>
        {{-- shadcn/ui Progress (Radix a11y): indicator is full width and slid left by (100 - value)% --}}
        <div class="progress" role="progressbar" aria-label="Progres pesanan {{ $tenantName }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $value }}" aria-valuetext="{{ $valueText }}">
            <div class="progress__bar" style="transform: translateX(-{{ 100 - $value }}%)"></div>
        </div>
        <div class="mt-2 flex justify-between text-xs text-warm-gray" aria-hidden="true">
            <span class="font-semibold text-coffee-bean">Dipesan</span>
            <span class="group-data-[status=diproses]/o:font-semibold group-data-[status=diproses]/o:text-coffee-bean group-data-[status=selesai]/o:font-semibold group-data-[status=selesai]/o:text-coffee-bean">Diproses</span>
            <span class="group-data-[status=selesai]/o:font-semibold group-data-[status=selesai]/o:text-emerald-800">Siap</span>
        </div>
    </div>

    <a href="{{ route('pesanan') }}" class="mt-auto inline-flex min-h-11 items-center gap-1.5 self-start text-sm font-semibold after:absolute after:inset-0 after:rounded-2xl after:content-[''] focus-visible:outline-none">
        Lihat detail <x-icon name="arrow" class="size-4 transition-transform duration-200 group-hover/o:translate-x-0.5" />
        <span class="sr-only">pesanan {{ $tenantName }}</span>
    </a>
</article>
