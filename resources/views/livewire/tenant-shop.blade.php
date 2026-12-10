<div class="space-y-6 max-w-2xl">
    <div class="flex flex-wrap items-center gap-3">
        <h1 class="page-title mr-auto">Pengaturan Toko</h1>
        @if ($tenant->isOpenNow())
            <span class="badge bg-lime-glow text-coffee-bean text-sm" data-shop-status="open">Buka</span>
        @else
            <span class="badge bg-red-100 text-red-800 text-sm" data-shop-status="closed">Tutup{{ $tenant->is_temporarily_closed ? ' sementara' : ' · '.$tenant->nextOpeningLabel() }}</span>
        @endif
    </div>

    <div class="card p-6 space-y-4">
        <div class="flex items-start gap-4">
            <div class="flex-1">
                <h2 class="font-bold text-lg" id="tutup-label">Tutup sementara</h2>
                <p class="text-sm text-warm-gray" id="tutup-desc">Pelanggan tidak bisa memesan dan kasir walk-in terkunci sampai toko dibuka lagi. Pesanan yang sudah masuk tetap bisa diselesaikan.</p>
            </div>
            <button type="button" role="switch" aria-checked="{{ $tenant->is_temporarily_closed ? 'true' : 'false' }}" aria-labelledby="tutup-label" aria-describedby="tutup-desc"
                    wire:click="toggleClosed" wire:loading.attr="disabled" wire:target="toggleClosed"
                    class="relative shrink-0 min-w-14 min-h-11 grid place-items-center">
                <span class="block w-14 h-8 rounded-full transition-colors motion-reduce:transition-none {{ $tenant->is_temporarily_closed ? 'bg-red-700' : 'bg-warm-gray/50' }}"></span>
                <span class="absolute top-1/2 -translate-y-1/2 left-1 w-6 h-6 rounded-full bg-white shadow transition-transform motion-reduce:transition-none {{ $tenant->is_temporarily_closed ? 'translate-x-6' : '' }}"></span>
            </button>
        </div>
        <p class="text-sm font-semibold" role="status" aria-live="polite">{{ $notice }}</p>
    </div>

    <form wire:submit="saveHours" class="card p-6 space-y-4" novalidate>
        <div>
            <h2 class="font-bold text-lg">Jam buka</h2>
            <p class="text-sm text-warm-gray">Sama setiap hari, waktu WIB. Boleh melewati tengah malam (mis. 18:00–02:00).</p>
            @unless ($tenant->hasHours())
                <p class="mt-2 rounded-lg bg-amber-100 text-coffee-bean text-sm px-3 py-2" role="note">Jam buka belum diatur — toko dianggap selalu buka. Atur jam agar pelanggan tahu kapan toko buka.</p>
            @endunless
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label for="shop-opens" class="label">Jam buka</label>
                <input id="shop-opens" type="time" wire:model="opensAt" class="field w-full min-h-11 @error('opensAt') field-error @enderror" @error('opensAt') aria-invalid="true" aria-describedby="shop-opens-err" @enderror>
                @error('opensAt')<p id="shop-opens-err" class="err">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="shop-closes" class="label">Jam tutup</label>
                <input id="shop-closes" type="time" wire:model="closesAt" class="field w-full min-h-11 @error('closesAt') field-error @enderror" @error('closesAt') aria-invalid="true" aria-describedby="shop-closes-err" @enderror>
                @error('closesAt')<p id="shop-closes-err" class="err">{{ $message }}</p>@enderror
            </div>
        </div>
        <button type="submit" class="btn btn-primary min-h-11" wire:loading.attr="disabled" wire:target="saveHours">Simpan jam</button>
    </form>
</div>
