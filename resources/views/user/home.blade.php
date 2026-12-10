@extends('layouts.user')
@section('title', 'Beranda — Njajan')
@section('content')
@php
    $hour = (int) now('Asia/Jakarta')->format('G'); // WIB, whatever the server timezone is
    $greeting = match (true) { $hour >= 4 && $hour < 11 => 'pagi', $hour >= 11 && $hour < 15 => 'siang', $hour >= 15 && $hour < 18 => 'sore', default => 'malam' };
    $openCount = $tenants->filter->isOpenNow()->count();
@endphp
<div>
    <header class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-sm text-warm-gray">{{ now('Asia/Jakarta')->locale('id')->translatedFormat('l, j F Y') }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight md:text-[32px] md:leading-10">Selamat {{ $greeting }}, {{ Str::before(Auth::user()->name, ' ') }}</h1>
            <p class="mt-1 text-warm-gray">Mau makan apa hari ini?</p>
        </div>
        <a href="{{ route('order') }}" class="btn btn-primary w-full sm:w-auto">Pesan sekarang <x-icon name="arrow" class="size-4" /></a>
    </header>

    @if ($activeOrders->isNotEmpty())
        <section class="mt-8" data-active-orders aria-labelledby="aktif-h">
            <div class="flex items-center justify-between gap-4">
                <h2 id="aktif-h" class="text-base font-semibold">Pesanan aktif</h2>
                <a href="{{ route('pesanan') }}" class="inline-flex min-h-11 items-center text-sm font-medium underline-offset-4 hover:underline">Lihat semua</a>
            </div>
            <ul class="mt-1 grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                @foreach ($activeOrders->take(3) as $order)
                    <li>@include('user.partials.order-mini', ['order' => $order])</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="mt-10" aria-labelledby="toko-h">
        <h2 id="toko-h" class="text-base font-semibold">Toko</h2>
        @if ($tenants->isNotEmpty())<p class="text-sm text-warm-gray">{{ $tenants->count() }} toko · {{ $openCount }} buka sekarang</p>@endif
        <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @forelse ($tenants as $tenant)
                @php $closed = ! $tenant->isOpenNow(); @endphp
                <li>
                    <a href="{{ route('order') }}?tenant={{ $tenant->slug }}" class="group flex h-full flex-col gap-4 rounded-xl border border-warm-sand bg-white p-4 transition duration-200 hover:-translate-y-0.5 hover:border-field-line">
                        <div class="flex items-start gap-3">
                            <span class="grid size-12 shrink-0 place-items-center overflow-hidden rounded-lg bg-sage-mist text-lg font-semibold text-coffee-bean {{ $closed ? 'opacity-60' : '' }}">
                                @if ($tenant->logo)<img src="{{ asset('storage/'.$tenant->logo) }}" alt="" loading="lazy" class="size-full object-cover">@else<span aria-hidden="true">{{ Str::upper(Str::substr($tenant->name, 0, 1)) }}</span>@endif
                            </span>
                            <div class="min-w-0 flex-1">
                                <h3 class="truncate font-semibold">{{ $tenant->name }}</h3>
                                <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                                    @if ($closed)
                                        @include('partials.tenant-status', ['tenant' => $tenant])
                                    @else
                                        <span class="badge gap-1.5 bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200"><span class="size-1.5 rounded-full bg-emerald-700" aria-hidden="true"></span>Buka</span>
                                    @endif
                                    @if ($tenant->hasHours())<span class="inline-flex items-center gap-1 text-xs text-warm-gray num"><x-icon name="clock" class="size-3.5" />{{ $tenant->hhmm($tenant->opens_at) }}–{{ $tenant->hhmm($tenant->closes_at) }}</span>@endif
                                </p>
                            </div>
                        </div>
                        @if ($tenant->description)<p class="line-clamp-2 text-sm text-warm-gray">{{ $tenant->description }}</p>@endif
                        <div class="mt-auto flex items-center justify-between gap-3 border-t border-warm-sand/60 pt-3 text-sm">
                            <span class="text-warm-gray num">{{ $tenant->makanans_count }} makanan · {{ $tenant->minumen_count }} minuman</span>
                            <span class="inline-flex shrink-0 items-center gap-1 font-medium">Lihat menu <x-icon name="arrow" class="size-4 transition-transform duration-200 group-hover:translate-x-0.5" /></span>
                        </div>
                    </a>
                </li>
            @empty
                <li class="col-span-full rounded-xl border border-dashed border-warm-sand px-6 py-14 text-center">
                    <x-icon name="store" class="mx-auto size-8 text-warm-gray" />
                    <p class="mt-3 font-semibold">Belum ada toko</p>
                    <p class="mt-1 text-sm text-warm-gray">Toko yang buka akan muncul di sini.</p>
                </li>
            @endforelse
        </ul>
    </section>
</div>
@endsection
