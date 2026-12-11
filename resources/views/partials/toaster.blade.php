{{-- Toaster host (shadcn/Sonner look, resources/js/toaster.js) + the ONE aria-live announcer of the page.
     $withOrders: also embed today's orders so the browser can toast status changes and poll while any is active. --}}
@php
    $boot = ['flash' => \App\Support\Toast::normalize(session('toast'))];
    if ($withOrders ?? false) {
        $mine = \App\Support\MyOrders::today(auth()->user());
        $boot['orders'] = $mine->map(fn ($o) => \App\Support\MyOrders::row($o))->values();
        $boot['now'] = \App\Support\QueueEta::nowMs();
        if ($mine->whereIn('status', \App\Support\MyOrders::ACTIVE)->isNotEmpty()) {
            $boot['poll'] = route('pesanan.status', [], false);
        }
    }
@endphp
<section id="toaster" class="toaster" role="region" aria-label="Notifikasi" tabindex="-1"><ol></ol></section>
{{-- one polite region outside <main> so live updates never replace it (WCAG 4.1.3) --}}
<div id="live-status" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
{{-- HEX flags: "<", "&" and quotes become \uXXXX, so a shop name like </script> can never close the tag (OWASP XSS) --}}
<script type="application/json" id="toast-boot">{!! json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
@vite('resources/js/toaster.js')
