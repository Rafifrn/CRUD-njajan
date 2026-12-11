{{-- Live "mm:ss" until an order is ready (status diproses). resources/js/eta-countdown.js ticks it once a second from
     data-eta-deadline (epoch ms; data-eta-now = the server clock it was computed against, so the phone's clock does not matter).
     role=timer is not a live region: assistive tech reads the aria-label, which the script changes at most once a minute. --}}
@props(['seconds'])
<p {{ $attributes->class(['inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-3 py-1 text-coffee-bean']) }} data-eta
   @if ($seconds !== null)
       data-eta-deadline="{{ \App\Support\QueueEta::deadlineMs($seconds) }}" data-eta-now="{{ \App\Support\QueueEta::nowMs() }}"
       aria-label="{{ \App\Support\QueueEta::ariaLabel($seconds) }}"
   @endif
   role="timer" aria-live="off" @hidden($seconds === null)>
    <x-icon name="timer" class="size-[1.1em] shrink-0" /><span class="num font-bold" data-eta-text>{{ \App\Support\QueueEta::clock($seconds) }}</span>
</p>
