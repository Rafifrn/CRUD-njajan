{{-- Nomor antrian harian per tenant. Renders nothing for legacy orders. $size: lg (prominent) | sm (inline). --}}
@if ($order->queue_number)
    @if (($size ?? 'lg') === 'lg')
        <span class="inline-flex items-baseline gap-2 rounded-xl bg-coffee-bean text-amber-50 px-3.5 py-1.5" data-queue-number aria-label="Nomor antrian {{ $order->queue_number }}"><span class="text-xs font-semibold uppercase tracking-wider text-amber-100/80" aria-hidden="true">Antrian</span><span class="text-2xl font-extrabold num leading-none" aria-hidden="true">No. {{ $order->queue_number }}</span></span>
    @else
        <span class="font-bold num text-mauve-bark whitespace-nowrap" data-queue-number>No. {{ $order->queue_number }}</span>
    @endif
@endif
