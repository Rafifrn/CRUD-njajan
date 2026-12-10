@extends('layouts.user')
@section('title', 'Beranda — Njajan')
@section('content')
@php
    $hour = (int) now('Asia/Jakarta')->format('G'); // WIB, whatever the server timezone is
    $greeting = match (true) { $hour >= 4 && $hour < 11 => 'pagi', $hour >= 11 && $hour < 15 => 'siang', $hour >= 15 && $hour < 18 => 'sore', default => 'malam' };
    $inProgress = $activeOrders->whereIn('status', \App\Support\MyOrders::ACTIVE)->count();
    $shown = $activeOrders->take(3);
    // tenant/menu photos are stored paths, or full URLs for seeded demo data
    $photo = fn (?string $p) => $p ? (Str::startsWith($p, ['http://', 'https://']) ? $p : asset('storage/'.$p)) : null;
@endphp
<div>
    {{-- hero band: dark coffee surface, amber accents; ≤ 180px on a phone --}}
    <header class="relative overflow-hidden rounded-3xl bg-coffee-bean px-5 py-5 text-amber-50 md:px-10 md:py-9">
        <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(60%_90%_at_100%_0%,rgb(242_179_61/.26),transparent_70%)]" aria-hidden="true"></div>
        <svg class="pointer-events-none absolute -right-14 -top-20 size-72 text-amber-200/15 md:-right-6 md:-top-24 md:size-[26rem]" viewBox="0 0 200 200" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
            <circle cx="100" cy="100" r="96"/><circle cx="100" cy="100" r="72"/><circle cx="100" cy="100" r="48"/><circle cx="100" cy="100" r="24"/>
        </svg>
        {{-- phones: date + live chip on one row, greeting, full-width CTA. ≥ md: greeting left, chip + CTA right --}}
        <div class="relative grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-3 md:grid-cols-[1fr_auto_auto] md:items-end md:gap-x-4 md:gap-y-1">
            <p class="col-start-1 row-start-1 text-sm text-amber-100/80 md:col-span-3">{{ now('Asia/Jakarta')->locale('id')->translatedFormat('l, j F Y') }}</p>
            <span data-active-chip @if ($inProgress === 0) hidden @endif class="col-start-2 row-start-1 inline-flex min-h-8 items-center gap-2 whitespace-nowrap rounded-full bg-white/10 px-3 text-xs text-amber-50 ring-1 ring-white/20 md:col-start-2 md:row-start-3 md:min-h-9 md:px-3.5 md:text-sm">
                <span class="size-2 rounded-full bg-lime-glow" aria-hidden="true"></span><span><b class="font-semibold num" data-active-count>{{ $inProgress }}</b> pesanan aktif</span>
            </span>
            <h1 class="col-span-2 row-start-2 text-[28px] font-bold leading-[1.1] tracking-tight text-amber-50 md:col-span-1 md:col-start-1 md:row-start-2 md:text-4xl lg:text-5xl">Selamat {{ $greeting }}, <span class="text-lime-glow">{{ Str::before(Auth::user()->name, ' ') }}</span></h1>
            <p class="hidden text-amber-100/80 md:col-start-1 md:row-start-3 md:mt-1 md:block">Mau makan apa hari ini?</p>
            <a href="{{ route('order') }}" class="btn btn-primary col-span-2 row-start-3 min-h-11 px-5 transition-transform active:scale-[.98] md:col-span-1 md:col-start-3 md:row-start-3 md:min-h-12 md:px-6">Pesan sekarang <x-icon name="arrow" class="size-4" /></a>
        </div>
    </header>

    <section class="mt-8" data-active-orders aria-labelledby="aktif-h">
        <div class="flex items-center justify-between gap-4">
            <h2 id="aktif-h" class="text-xl font-bold tracking-tight">Pesanan aktif</h2>
            @if ($shown->isNotEmpty())<a href="{{ route('pesanan') }}" class="inline-flex min-h-11 items-center text-sm font-semibold underline-offset-4 hover:underline">Lihat semua</a>@endif
        </div>
        @if ($shown->isNotEmpty())
            {{-- phones: swipeable snap carousel when there is more than one order; ≥ md: grid. Bottom padding keeps the lift shadow unclipped --}}
            <ul class="-mx-4 flex snap-x snap-mandatory scroll-px-4 gap-3 overflow-x-auto px-4 pb-8 pt-2 -mb-4 no-scrollbar md:mx-0 md:grid md:grid-cols-2 md:overflow-visible md:px-0 lg:grid-cols-3">
                @foreach ($shown as $order)
                    <li class="rise snap-start {{ $shown->count() > 1 ? 'w-[86%] shrink-0 md:w-auto' : 'w-full md:col-span-2' }}" style="--i: {{ $loop->index }}">@include('user.partials.order-mini', ['order' => $order])</li>
                @endforeach
            </ul>
        @else
            <div data-active-empty class="mt-3 flex flex-col items-center gap-5 rounded-2xl border border-dashed border-field-line/50 bg-white/70 px-6 py-7 text-center sm:flex-row sm:text-left">
                {{-- cup + steam + receipt, drawn with the same stroke as the icon set --}}
                <svg class="size-24 shrink-0" viewBox="0 0 96 96" fill="none" aria-hidden="true">
                    <circle cx="48" cy="52" r="40" fill="#f3e8d8"/>
                    <path d="M30 44h30v16a12 12 0 0 1-12 12h-6a12 12 0 0 1-12-12V44Z" fill="#fff" stroke="#281a15" stroke-width="2.5" stroke-linejoin="round"/>
                    <path d="M60 49h3.5a6.5 6.5 0 0 1 0 13H59" stroke="#281a15" stroke-width="2.5" stroke-linecap="round"/>
                    <path d="M38 38c-2-3 2-5 0-9M46 38c-2-3 2-5 0-9M54 38c-2-3 2-5 0-9" stroke="#f2b33d" stroke-width="2.5" stroke-linecap="round"/>
                    <path d="M66 22h16v26l-3-1.6-3 1.6-3-1.6-3 1.6V22Z" fill="#f2b33d" stroke="#281a15" stroke-width="2.5" stroke-linejoin="round"/>
                    <path d="M70 29h8M70 34h5" stroke="#281a15" stroke-width="2" stroke-linecap="round"/>
                </svg>
                <div class="min-w-0 flex-1">
                    <h3 class="text-lg font-bold">Belum ada pesanan aktif</h3>
                    <p class="mt-1 text-warm-gray">Pesan makanan atau minuman, nomor antrian dan progresnya muncul di sini.</p>
                </div>
                <a href="{{ route('order') }}" class="btn btn-dark shrink-0 transition-transform active:scale-[.98]">Pesan sekarang <x-icon name="arrow" class="size-4" /></a>
            </div>
        @endif
    </section>

    {{-- tenants: raised sheet on a tinted band (full-bleed sheet on phones, rounded panel from md) --}}
    <section class="-mx-4 mt-6 -mb-8 rounded-t-[2rem] bg-sage-mist/70 px-4 pb-10 pt-8 md:mx-0 md:mb-0 md:mt-8 md:rounded-3xl md:p-8" aria-labelledby="toko-h">
        <h2 id="toko-h" class="text-2xl font-bold tracking-tight md:text-[28px]">Jelajahi toko</h2>
        @if ($tenants->isNotEmpty())<p class="mt-1 text-warm-gray">{{ $tenants->count() }} toko di Njajan</p>@endif
        <ul class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            @forelse ($tenants as $tenant)
                @php $logo = $photo($tenant->logo); @endphp
                <li class="rise" style="--i: {{ $loop->index }}">
                    <a href="{{ route('order') }}?tenant={{ $tenant->slug }}" class="group flex h-full flex-col overflow-hidden rounded-2xl bg-white shadow-card ring-1 ring-warm-sand/60 transition duration-300 ease-out hover:-translate-y-1 hover:shadow-lift focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-coffee-bean active:scale-[.98] motion-reduce:hover:translate-y-0">
                        {{-- cover: tenant photo over a generated cover (palette mesh + monogram), which also shows while/if the photo fails --}}
                        <div data-cover class="cover cover-{{ $tenant->id % 5 }} relative aspect-[16/10] overflow-hidden">
                            <svg class="absolute -right-8 -top-10 size-40 opacity-25" viewBox="0 0 200 200" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="100" cy="100" r="96"/><circle cx="100" cy="100" r="68"/><circle cx="100" cy="100" r="40"/></svg>
                            <span data-monogram class="absolute -bottom-6 left-4 select-none text-[8.5rem] font-bold leading-none opacity-[.22]" aria-hidden="true">{{ Str::upper(Str::substr($tenant->name, 0, 1)) }}</span>
                            @if ($logo)<img src="{{ $logo }}" alt="" loading="lazy" onerror="this.remove()" class="absolute inset-0 size-full object-cover transition duration-500 ease-out group-hover:scale-[1.03] motion-reduce:group-hover:scale-100">@endif
                            <span class="absolute left-3 top-3 rounded-full bg-white px-2.5 py-1 text-xs font-semibold text-coffee-bean shadow-card num">{{ $tenant->menu_count > 0 ? $tenant->menu_count.' menu' : 'Menu segera hadir' }}</span>
                            @if ($tenant->thumbs->isNotEmpty())
                                <span class="absolute bottom-3 right-3 flex -space-x-2.5" aria-hidden="true">
                                    @foreach ($tenant->thumbs as $thumb)
                                        <span class="size-11 overflow-hidden rounded-full bg-sage-mist ring-2 ring-white"><img src="{{ $photo($thumb) }}" alt="" loading="lazy" onerror="this.parentElement.remove()" class="size-full object-cover"></span>
                                    @endforeach
                                </span>
                            @endif
                        </div>
                        <div class="flex flex-1 flex-col p-4">
                            <h3 class="text-lg font-bold leading-snug tracking-tight">{{ $tenant->name }}</h3>
                            @if ($tenant->description)<p class="mt-1 line-clamp-2 text-sm text-warm-gray">{{ $tenant->description }}</p>@endif
                            @if ($tenant->min_price !== null)<p class="mt-2 text-sm font-semibold num">mulai Rp{{ number_format($tenant->min_price, 0, ',', '.') }}</p>@endif
                            <div class="mt-auto flex items-center justify-between gap-3 pt-4">
                                @if ($tenant->hasHours())
                                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-sm font-medium text-coffee-bean num"><x-icon name="clock" class="size-4 text-warm-gray" />{{ $tenant->hhmm($tenant->opens_at) }} – {{ $tenant->hhmm($tenant->closes_at) }}</span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 text-sm text-warm-gray"><x-icon name="clock" class="size-4" />Jam belum diatur</span>
                                @endif
                                <span class="grid size-9 shrink-0 place-items-center rounded-full bg-sage-mist text-coffee-bean transition-colors duration-200 group-hover:bg-lime-glow" aria-hidden="true"><x-icon name="arrow" class="size-4 transition-transform duration-200 group-hover:translate-x-0.5" /></span>
                            </div>
                        </div>
                        <span class="sr-only">Lihat menu {{ $tenant->name }}</span>
                    </a>
                </li>
            @empty
                <li class="col-span-full rounded-2xl border border-dashed border-field-line/50 bg-white/70 px-6 py-14 text-center">
                    <x-icon name="store" class="mx-auto size-8 text-warm-gray" />
                    <p class="mt-3 font-semibold">Belum ada toko</p>
                    <p class="mt-1 text-sm text-warm-gray">Toko yang buka akan muncul di sini.</p>
                </li>
            @endforelse
        </ul>
    </section>
</div>
@endsection
