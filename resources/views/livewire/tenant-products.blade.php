{{-- Tenant "Menu Saya". Lifted from design/menu-manage.html; all state lives on the server (TenantProducts). --}}
<div class="space-y-5 pb-24 sm:pb-0"
     x-data="{
        toast: null, del: null, _t: null,
        flash(d) { this.toast = d; clearTimeout(this._t); this._t = setTimeout(() => this.toast = null, 6000) },
        undo() { const u = this.toast.undo; this.toast = null; $wire.toggleAvailable(u.type, u.id) },
     }"
     x-on:toast.window="flash($event.detail)"
     x-on:quick-added.window="$refs.qaName?.focus()">

    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h1 class="page-title">Menu Saya</h1>
            <p class="page-sub"><span class="num">{{ $counts['semua'] }}</span> menu · <span class="num font-semibold {{ $counts['habis'] ? 'text-red-700' : '' }}">{{ $counts['habis'] }} habis</span></p>
        </div>
        @if ($all->isNotEmpty())
            <button type="button" wire:click="create" class="btn btn-dark hidden sm:inline-flex"><x-icon name="plus" /> Tambah Menu</button>
        @endif
    </div>

    @unless ($tenant->is_active)
        <div role="alert" class="flex items-start gap-3 rounded-[14px] border border-red-200 bg-red-50 p-4 text-red-800">
            <x-icon name="alert" class="w-5 h-5 shrink-0 mt-0.5" />
            <p><b>Toko kamu sedang dinonaktifkan admin.</b> Menu tidak tampil ke pelanggan dan belum bisa diubah.</p>
        </div>
    @endunless

    @if ($all->isEmpty())
        {{-- Empty state --}}
        <div class="card p-8 md:p-12 text-center max-w-xl mx-auto">
            <div class="mx-auto w-20 h-20 rounded-full bg-sage-mist grid place-items-center text-mauve-bark"><x-icon name="cup" class="w-9 h-9" /></div>
            <h2 class="text-xl mt-4">Belum ada menu</h2>
            <p class="text-warm-gray mt-2">Tambahkan menu pertamamu supaya pelanggan bisa mulai memesan. Cukup isi nama dan harga — foto bisa menyusul.</p>
            <button type="button" wire:click="create" class="btn btn-dark mt-6"><x-icon name="plus" /> Tambah Menu Pertama</button>
        </div>
    @else
        {{-- Quick add (tablet/desktop) --}}
        <form wire:submit="quickAdd" class="card p-3 hidden md:flex items-start gap-2" aria-label="Tambah cepat">
            <div class="flex-1">
                <label for="qa-name" class="text-xs font-semibold text-warm-gray">Tambah cepat — nama menu</label>
                <input id="qa-name" x-ref="qaName" wire:model="qaName" class="field w-full mt-1 @error('qaName') field-error @enderror" placeholder="Contoh: Es Jeruk" autocomplete="off" @error('qaName') aria-invalid="true" aria-describedby="qa-name-err" @enderror>
                @error('qaName') <p id="qa-name-err" class="err">{{ $message }}</p> @enderror
            </div>
            <div class="w-40">
                <label for="qa-price" class="text-xs font-semibold text-warm-gray">Harga</label>
                <div class="relative mt-1">
                    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-warm-gray">Rp</span>
                    <input id="qa-price" wire:model="qaPrice" inputmode="numeric" class="field w-full pl-10 num @error('qaPrice') field-error @enderror" placeholder="5.000" @error('qaPrice') aria-invalid="true" aria-describedby="qa-price-err" @enderror>
                </div>
                @error('qaPrice') <p id="qa-price-err" class="err">{{ $message }}</p> @enderror
            </div>
            <div class="w-32">
                <label for="qa-cal" class="text-xs font-semibold text-warm-gray">Kalori (kkal)</label>
                <input id="qa-cal" wire:model="qaCalories" inputmode="numeric" class="field w-full mt-1 num @error('qaCalories') field-error @enderror" placeholder="250" @error('qaCalories') aria-invalid="true" aria-describedby="qa-cal-err" @enderror>
                @error('qaCalories') <p id="qa-cal-err" class="err">{{ $message }}</p> @enderror
            </div>
            <div class="w-36">
                <label for="qa-prep" class="text-xs font-semibold text-warm-gray">Siap (menit)</label>
                <input id="qa-prep" wire:model="qaPrepMinutes" inputmode="numeric" class="field w-full mt-1 num @error('qaPrepMinutes') field-error @enderror" placeholder="10" @error('qaPrepMinutes') aria-invalid="true" aria-describedby="qa-prep-err" @enderror>
                @error('qaPrepMinutes') <p id="qa-prep-err" class="err">{{ $message }}</p> @enderror
            </div>
            <div class="w-40">
                <label for="qa-cat" class="text-xs font-semibold text-warm-gray">Kategori</label>
                <select id="qa-cat" wire:model="qaCategory" class="field w-full mt-1">
                    @foreach (\App\Livewire\TenantProducts::CATEGORIES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-primary mt-5" wire:loading.attr="disabled" wire:target="quickAdd">Tambah</button>
        </form>

        {{-- Search + category chips --}}
        <div class="space-y-3">
            <label class="relative block">
                <span class="sr-only">Cari menu</span>
                <x-icon name="search" class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-warm-gray" />
                <input type="search" wire:model.live.debounce.300ms="search" class="field w-full pl-10" placeholder="Cari menu…">
            </label>
            <div class="flex gap-2 overflow-x-auto no-scrollbar pb-1 -mx-4 px-4" role="group" aria-label="Filter kategori">
                @foreach (['semua' => 'Semua'] + \App\Livewire\TenantProducts::CATEGORIES as $key => $label)
                    <button type="button" wire:click="$set('filter', '{{ $key }}')" aria-pressed="{{ $filter === $key ? 'true' : 'false' }}" class="chip {{ $filter === $key ? 'chip-on' : 'chip-off' }}">
                        {{ $label }} <span class="num opacity-70">{{ $counts[$key] ?? 0 }}</span>
                    </button>
                @endforeach
                <button type="button" wire:click="$set('filter', 'habis')" aria-pressed="{{ $filter === 'habis' ? 'true' : 'false' }}" class="chip {{ $filter === 'habis' ? 'bg-red-700 text-white border-red-700' : 'chip-off' }}">
                    Habis <span class="num opacity-70">{{ $counts['habis'] }}</span>
                </button>
            </div>
        </div>

        {{-- List --}}
        @if ($items->isEmpty())
            <div class="card p-8 text-center">
                @if (trim($search) !== '')
                    <p class="font-semibold">Tidak ada menu yang cocok dengan “{{ $search }}”.</p>
                @else
                    <p class="font-semibold">Belum ada menu di filter ini.</p>
                @endif
                <button type="button" class="btn btn-soft btn-sm mt-3" wire:click="clearFilters">Hapus pencarian</button>
            </div>
        @else
            <ul class="grid grid-cols-1 gap-3 md:grid-cols-2 transition-opacity" aria-label="Daftar menu" wire:loading.class="opacity-60" wire:target="search,filter">
                @foreach ($items as $p)
                    <li wire:key="{{ $p['key'] }}" class="card p-3 flex gap-3 items-center min-w-0 {{ $p['available'] ? '' : 'bg-stone-50' }}">
                        <div class="relative shrink-0">
                            @if ($p['img'])
                                <img src="{{ $p['img'] }}" alt="" class="w-16 h-16 sm:w-20 sm:h-20 rounded-xl object-cover {{ $p['available'] ? '' : 'grayscale opacity-60' }}" loading="lazy">
                            @else
                                <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-xl grid place-items-center bg-sage-mist/60 border border-dashed border-warm-sand text-warm-gray" title="Belum ada foto"><x-icon name="image" class="w-7 h-7" /></div>
                            @endif
                            @unless ($p['available'])
                                <span class="absolute -top-1 -left-1 badge bg-red-700 text-white px-2">HABIS</span>
                            @endunless
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="font-semibold leading-tight truncate">{{ $p['name'] }}</p>
                            <p class="text-sm text-warm-gray">{{ \App\Livewire\TenantProducts::CATEGORIES[$p['category']] ?? ucfirst($p['category']) }}</p>
                            <p class="font-bold num mt-0.5">Rp{{ number_format($p['price'], 0, ',', '.') }}</p>
                            <p class="mt-1 flex flex-wrap gap-1.5 text-xs font-semibold text-mauve-bark">
                                @if ($p['groups'])<span class="rounded-full bg-sage-mist px-2 py-0.5" data-chip-groups>{{ $p['groups'] }} grup opsi</span>@endif
                                <span class="rounded-full bg-sage-mist px-2 py-0.5 num" data-chip-prep>{{ $p['prep'] ? $p['prep'].' mnt' : '— mnt' }}</span>
                                <span class="rounded-full bg-sage-mist px-2 py-0.5 num" data-chip-kcal>{{ $p['calories'] === null ? '— kkal' : number_format($p['calories'], 0, ',', '.').' kkal' }}</span>
                            </p>
                        </div>
                        <div class="flex flex-col items-end gap-1.5 shrink-0">
                            {{-- Sold-out switch: saves instantly; text label always visible. A button (not a checkbox):
                                 aria-checked comes from the server on every render, so a morph after "Urungkan" can't
                                 leave a stale client-side `checked` property behind (BUG-1). --}}
                            <button type="button" role="switch" aria-checked="{{ $p['available'] ? 'true' : 'false' }}"
                                    wire:click="toggleAvailable('{{ $p['type'] }}', {{ $p['id'] }})"
                                    {{-- not `disabled`: a disabled button drops keyboard focus mid-request --}}
                                    wire:loading.attr="aria-busy" wire:loading.class="pointer-events-none opacity-60" wire:target="toggleAvailable"
                                    aria-label="Tersedia: {{ $p['name'] }}"
                                    class="group flex items-center gap-2 min-h-11 cursor-pointer select-none rounded-lg focus-visible:outline-2 focus-visible:outline-coffee-bean focus-visible:outline-offset-2">
                                <span class="text-sm font-semibold {{ $p['available'] ? 'text-emerald-800' : 'text-red-700' }}">{{ $p['available'] ? 'Tersedia' : 'Habis' }}</span>
                                <span aria-hidden="true" class="relative w-12 h-7 rounded-full border-2 border-field-line bg-white transition group-aria-checked:bg-emerald-700 group-aria-checked:border-emerald-700 after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:w-5 after:h-5 after:rounded-full after:bg-field-line after:transition-transform group-aria-checked:after:translate-x-5 group-aria-checked:after:bg-white"></span>
                            </button>
                            <div class="flex gap-1">
                                <button type="button" class="btn btn-sm btn-soft min-h-11 px-3" wire:click="edit('{{ $p['type'] }}', {{ $p['id'] }})" aria-label="Ubah {{ $p['name'] }}">Ubah</button>
                                <button type="button" class="grid place-items-center w-11 h-11 rounded-lg text-red-700 hover:bg-red-50"
                                        x-on:click="del = @js(['type' => $p['type'], 'id' => $p['id'], 'name' => $p['name']])" aria-label="Hapus {{ $p['name'] }}">
                                    <x-icon name="trash" />
                                </button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif

        {{-- Phone FAB --}}
        <button type="button" wire:click="create" class="sm:hidden fixed bottom-5 right-4 z-30 btn btn-dark shadow-xl shadow-amber-900/20 rounded-full px-5"><x-icon name="plus" /> Tambah Menu</button>
    @endif

    {{-- Add/Edit: right drawer on desktop, bottom sheet on phone --}}
    @if ($showForm)
        <div class="fixed inset-0 z-[60]" role="dialog" aria-modal="true" aria-labelledby="form-title" x-on:keydown.escape.window="$wire.closeForm()">
            <div class="absolute inset-0 bg-coffee-bean/50" wire:click="closeForm"></div>
            <form wire:submit="save" x-init="$nextTick(() => $el.querySelector('#f-name')?.focus())"
                  x-on:form-invalid.window="setTimeout(() => $el.querySelector('[aria-invalid=true]')?.focus(), 50)"
                  x-on:focus-field.window="setTimeout(() => document.getElementById($event.detail.id)?.focus(), 60)"
                  class="absolute bottom-0 inset-x-0 max-h-[92dvh] rounded-t-2xl sm:rounded-none sm:inset-y-0 sm:left-auto sm:right-0 sm:w-[440px] sm:max-h-none bg-white flex flex-col shadow-xl shadow-amber-900/20">
                <div class="flex items-center justify-between px-5 py-4 border-b border-warm-sand/60">
                    <h2 id="form-title" class="text-xl">{{ $editId ? 'Ubah Menu' : 'Tambah Menu' }}</h2>
                    <button type="button" class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist" wire:click="closeForm" aria-label="Tutup"><x-icon name="x" /></button>
                </div>
                <div class="flex-1 overflow-y-auto overscroll-contain px-5 py-5 space-y-5">
                    <fieldset>
                        <legend class="label">Kategori</legend>
                        <div class="grid grid-cols-3 gap-2">
                            @foreach (\App\Livewire\TenantProducts::CATEGORIES as $key => $label)
                                @php $locked = $editType && (($editType === 'minuman') !== ($key === 'minuman')); @endphp
                                <label class="{{ $locked ? 'cursor-not-allowed' : 'cursor-pointer' }}">
                                    <input type="radio" wire:model="category" value="{{ $key }}" class="peer sr-only" @disabled($locked)>
                                    <span class="flex items-center justify-center min-h-12 rounded-lg border border-field-line text-sm font-semibold transition peer-checked:bg-coffee-bean peer-checked:text-amber-50 peer-checked:border-coffee-bean peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-disabled:opacity-40">{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                        @if ($editType)
                            <p class="text-xs text-warm-gray mt-1.5">{{ $editType === 'minuman' ? 'Minuman tidak bisa diubah ke Makanan/Jajanan.' : 'Makanan/Jajanan tidak bisa diubah ke Minuman.' }}</p>
                        @endif
                        @error('category') <p class="err">{{ $message }}</p> @enderror
                    </fieldset>

                    <div>
                        <label for="f-name" class="label">Nama menu</label>
                        <input id="f-name" wire:model="name" maxlength="100" class="field w-full @error('name') field-error @enderror" placeholder="Contoh: Nasi Goreng" @error('name') aria-invalid="true" aria-describedby="e-name" @enderror>
                        @error('name') <p id="e-name" class="err"><x-icon name="alert" class="w-4 h-4 shrink-0 mt-0.5" />{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="f-price" class="label">Harga</label>
                        <div class="relative">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 font-semibold text-warm-gray">Rp</span>
                            <input id="f-price" wire:model="price" inputmode="numeric" class="field w-full pl-10 num @error('price') field-error @enderror" placeholder="15.000" @error('price') aria-invalid="true" aria-describedby="e-price" @enderror>
                        </div>
                        @error('price') <p id="e-price" class="err"><x-icon name="alert" class="w-4 h-4 shrink-0 mt-0.5" />{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="f-cal" class="label">Kalori <span class="font-normal text-warm-gray">(kkal, wajib)</span></label>
                        <div class="relative">
                            <input id="f-cal" wire:model="calories" inputmode="numeric" class="field w-full pr-14 num @error('calories') field-error @enderror" placeholder="450" @error('calories') aria-invalid="true" aria-describedby="e-cal" @enderror>
                            <span class="absolute right-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-warm-gray">kkal</span>
                        </div>
                        @error('calories') <p id="e-cal" class="err"><x-icon name="alert" class="w-4 h-4 shrink-0 mt-0.5" />{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="f-prep" class="label">Estimasi waktu siap <span class="font-normal text-warm-gray">(menit, wajib)</span></label>
                        <div class="relative">
                            <input id="f-prep" wire:model="prepMinutes" inputmode="numeric" class="field w-full pr-16 num @error('prepMinutes') field-error @enderror" placeholder="10" aria-describedby="h-prep @error('prepMinutes') e-prep @enderror" @error('prepMinutes') aria-invalid="true" @enderror>
                            <span class="absolute right-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-warm-gray">menit</span>
                        </div>
                        <p id="h-prep" class="mt-1.5 text-xs text-warm-gray">Dipakai untuk estimasi antrian pelanggan.</p>
                        @error('prepMinutes') <p id="e-prep" class="err"><x-icon name="alert" class="w-4 h-4 shrink-0 mt-0.5" />{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <span class="label">Foto <span class="font-normal text-warm-gray">(opsional)</span></span>
                        <div class="flex gap-4 items-start">
                            <div class="relative w-28 h-28 shrink-0 rounded-xl overflow-hidden grid place-items-center {{ $preview ? 'bg-sage-mist' : 'border-2 border-dashed border-field-line bg-sage-mist/40' }}">
                                @if ($preview)
                                    <img src="{{ $preview }}" alt="Pratinjau foto" class="absolute inset-0 w-full h-full object-cover">
                                @else
                                    <x-icon name="image" class="w-8 h-8 text-warm-gray" />
                                @endif
                                <span wire:loading.flex wire:target="image" class="absolute inset-0 items-center justify-center bg-white/80 text-xs font-semibold text-warm-gray">Mengunggah…</span>
                            </div>
                            <div class="space-y-2">
                                <label class="btn btn-sm btn-outline min-h-11 cursor-pointer">
                                    <input type="file" wire:model="image" accept="image/jpeg,image/png,image/webp" class="sr-only">
                                    {{ $preview ? 'Ganti foto' : 'Pilih foto' }}
                                </label>
                                @if ($preview)
                                    <button type="button" class="btn btn-sm min-h-11 px-3 text-red-700 hover:bg-red-50" wire:click="removePhoto">Hapus foto</button>
                                @endif
                                <p class="text-xs text-warm-gray">JPG, PNG, atau WEBP · maks. 10 MB.<br>Dipotong kotak otomatis.</p>
                            </div>
                        </div>
                        @error('image')
                            <div role="alert" class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                                <p class="font-semibold">{{ $message }}</p>
                                <p class="mt-0.5">Menu tetap bisa disimpan tanpa foto.</p>
                            </div>
                        @enderror
                    </div>

                    <div>
                        <label for="f-desc" class="label">Deskripsi <span class="font-normal text-warm-gray">(opsional)</span></label>
                        <textarea id="f-desc" wire:model="description" rows="2" maxlength="500" class="field w-full @error('description') field-error @enderror" placeholder="Contoh: Pedas sedang, pakai telur"></textarea>
                        @error('description') <p class="err">{{ $message }}</p> @enderror
                    </div>

                    {{-- Opsi Tambahan builder: one card per group (title, segmented selection, Wajib switch, option rows). Every control keeps an
                         accessible name; ids g-{i}-name / g-{i}-o-{j}-name|delta are what focus-field / form-invalid move focus to. --}}
                    <section aria-labelledby="opt-h" class="space-y-3" data-options-builder>
                        <div>
                            <h3 id="opt-h" class="label mb-0">Opsi Tambahan <span class="font-normal text-warm-gray">(opsional)</span></h3>
                            <p class="text-xs text-warm-gray">Pelanggan memilih saat memesan, mis. Ukuran atau Topping. Harga opsi ditambahkan ke harga menu.</p>
                        </div>
                        @error('groups') <p class="err" role="alert">{{ $message }}</p> @enderror

                        @foreach ($groups as $gi => $g)
                            @php $gName = trim($g['name']) !== '' ? $g['name'] : 'tanpa nama '.($gi + 1); $filled = collect($g['options'])->contains(fn ($o) => trim($o['name']) !== ''); @endphp
                            <fieldset wire:key="grp-{{ $g['k'] }}" class="overflow-hidden rounded-2xl bg-white shadow-card ring-1 ring-warm-sand/80" data-group>
                                <legend class="sr-only">Grup opsi {{ $gi + 1 }}: {{ $gName }}</legend>

                                {{-- header: title is edited in place --}}
                                <div class="flex items-start gap-1 border-b border-warm-sand/60 bg-cream-canvas/60 px-3 pt-2 pb-2.5">
                                    <div class="min-w-0 flex-1">
                                        <label for="g-{{ $gi }}-name" class="sr-only">Nama grup {{ $gi + 1 }}</label>
                                        <input id="g-{{ $gi }}-name" wire:model="groups.{{ $gi }}.name" maxlength="40" autocomplete="off" placeholder="Nama grup, mis. Ukuran"
                                               class="h-11 w-full rounded-lg border border-transparent bg-transparent px-2 text-base font-bold text-forest-shadow placeholder:font-normal placeholder:text-warm-gray/70 hover:border-warm-sand focus:border-mauve-bark focus:bg-white focus:outline-none focus:ring-2 focus:ring-lime-glow/60 @error("groups.$gi.name") !border-red-700 bg-white @enderror"
                                               @error("groups.$gi.name") aria-invalid="true" aria-describedby="e-g-{{ $gi }}-name" @enderror>
                                        @error("groups.$gi.name") <p id="e-g-{{ $gi }}-name" class="err px-2"><x-icon name="alert" class="size-4 shrink-0 mt-0.5" />{{ $message }}</p> @enderror
                                    </div>
                                    <button type="button" wire:click="removeGroup({{ $gi }})" @if ($filled) wire:confirm="Hapus grup {{ $gName }} beserta opsinya?" @endif
                                            class="grid size-11 shrink-0 place-items-center rounded-lg text-red-700 transition hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-red-700" aria-label="Hapus grup {{ $gName }}"><x-icon name="trash" class="size-5" /></button>
                                </div>

                                <div class="space-y-3 p-3">
                                    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                        <fieldset class="min-w-0">
                                            <legend class="sr-only">Cara memilih grup {{ $gName }}</legend>
                                            <div class="grid grid-cols-2 gap-1 rounded-xl bg-sage-mist/70 p-1">
                                                @foreach (['single' => 'Pilih satu', 'multiple' => 'Boleh banyak'] as $val => $lbl)
                                                    <label class="cursor-pointer">
                                                        <input type="radio" name="sel-{{ $g['k'] }}" value="{{ $val }}" wire:model="groups.{{ $gi }}.selection" class="peer sr-only">
                                                        <span class="flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg px-3 text-sm font-semibold text-warm-gray transition peer-checked:bg-white peer-checked:text-coffee-bean peer-checked:shadow-sm peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-coffee-bean">{{ $lbl }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </fieldset>
                                        <label class="flex min-h-11 cursor-pointer items-center justify-between gap-3 whitespace-nowrap">
                                            <span class="text-sm font-semibold">Wajib dipilih</span>
                                            <input type="checkbox" role="switch" wire:model="groups.{{ $gi }}.required" class="peer sr-only">
                                            <span class="relative h-7 w-12 shrink-0 rounded-full border-2 border-field-line bg-white transition peer-checked:border-emerald-700 peer-checked:bg-emerald-700 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-coffee-bean after:absolute after:left-0.5 after:top-0.5 after:size-5 after:rounded-full after:bg-field-line after:transition-transform after:content-[''] peer-checked:after:translate-x-5 peer-checked:after:bg-white"></span>
                                        </label>
                                    </div>

                                    <ul class="space-y-2" aria-label="Opsi grup {{ $gName }}">
                                        @foreach ($g['options'] as $oi => $o)
                                            @php $oName = trim($o['name']) !== '' ? $o['name'] : 'tanpa nama '.($oi + 1); @endphp
                                            <li wire:key="opt-{{ $o['k'] }}" class="flex items-start gap-1.5">
                                                <div class="min-w-0 flex-1">
                                                    <input id="g-{{ $gi }}-o-{{ $oi }}-name" wire:model="groups.{{ $gi }}.options.{{ $oi }}.name" maxlength="40" aria-label="Nama opsi {{ $oi + 1 }} grup {{ $gName }}" placeholder="mis. Besar" autocomplete="off"
                                                           class="field h-11 w-full !py-0 @error("groups.$gi.options.$oi.name") field-error @enderror" @error("groups.$gi.options.$oi.name") aria-invalid="true" aria-describedby="e-g-{{ $gi }}-o-{{ $oi }}-name" @enderror>
                                                    @error("groups.$gi.options.$oi.name") <p id="e-g-{{ $gi }}-o-{{ $oi }}-name" class="err">{{ $message }}</p> @enderror
                                                </div>
                                                <div class="w-[7.25rem] shrink-0">
                                                    <div class="relative">
                                                        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-warm-gray" aria-hidden="true">Rp</span>
                                                        <input id="g-{{ $gi }}-o-{{ $oi }}-delta" wire:model="groups.{{ $gi }}.options.{{ $oi }}.delta" inputmode="numeric" aria-label="Tambahan harga opsi {{ $oName }}, rupiah" placeholder="0"
                                                               class="field h-11 w-full !py-0 pl-9 num @error("groups.$gi.options.$oi.delta") field-error @enderror" @error("groups.$gi.options.$oi.delta") aria-invalid="true" aria-describedby="e-g-{{ $gi }}-o-{{ $oi }}-delta" @enderror>
                                                    </div>
                                                    @error("groups.$gi.options.$oi.delta") <p id="e-g-{{ $gi }}-o-{{ $oi }}-delta" class="err">{{ $message }}</p> @enderror
                                                </div>
                                                <button type="button" wire:click="removeOption({{ $gi }}, {{ $oi }})" class="grid size-11 shrink-0 place-items-center rounded-lg text-warm-gray transition hover:bg-red-50 hover:text-red-700 focus-visible:outline-2 focus-visible:outline-red-700" aria-label="Hapus opsi {{ $oName }}"><x-icon name="trash" class="size-5" /></button>
                                            </li>
                                        @endforeach
                                    </ul>
                                    @error("groups.$gi.options") <p class="err" role="alert">{{ $message }}</p> @enderror

                                    <button type="button" wire:click="addOption({{ $gi }})" class="flex min-h-11 w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-field-line text-sm font-semibold text-mauve-bark transition hover:border-mauve-bark hover:bg-sage-mist/50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-coffee-bean"><x-icon name="plus" class="size-4" /> Tambah opsi</button>
                                </div>
                            </fieldset>
                        @endforeach

                        <div class="space-y-2.5">
                            <button type="button" wire:click="addGroup" class="flex min-h-12 w-full items-center justify-center gap-1.5 rounded-2xl border border-dashed border-coffee-bean/40 text-sm font-bold text-coffee-bean transition hover:bg-sage-mist/50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-coffee-bean" data-add-group><x-icon name="plus" class="size-4" /> Tambah grup opsi</button>
                            @if (count($groups) < 10)
                                <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Mulai cepat">
                                    <span class="text-xs text-warm-gray">Mulai cepat:</span>
                                    @foreach (['Ukuran', 'Topping', 'Level pedas', 'Suhu'] as $quick)
                                        <button type="button" wire:click="addGroup('{{ $quick }}')" class="chip chip-off">{{ $quick }}</button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </section>

                    <label class="flex items-center justify-between gap-3 min-h-11 cursor-pointer">
                        <span><span class="block text-sm font-semibold">Tersedia dijual</span><span class="text-xs text-warm-gray">Matikan jika stok habis hari ini</span></span>
                        <input type="checkbox" role="switch" wire:model="isAvailable" class="peer sr-only">
                        <span class="relative shrink-0 w-12 h-7 rounded-full border-2 border-field-line bg-white transition peer-checked:bg-emerald-700 peer-checked:border-emerald-700 peer-focus-visible:outline-2 peer-focus-visible:outline-coffee-bean peer-focus-visible:outline-offset-2 after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:w-5 after:h-5 after:rounded-full after:bg-field-line after:transition-transform peer-checked:after:translate-x-5 peer-checked:after:bg-white"></span>
                    </label>
                </div>
                <div class="flex gap-2 px-5 py-4 border-t border-warm-sand/60 bg-white">
                    <button type="button" class="btn btn-soft" wire:click="closeForm">Batal</button>
                    <button type="submit" class="btn btn-dark flex-1" wire:loading.attr="disabled" wire:target="save,image">
                        <span wire:loading.remove wire:target="image">{{ $editId ? 'Simpan Perubahan' : 'Simpan Menu' }}</span>
                        <span wire:loading wire:target="image">Menunggu foto…</span>
                    </button>
                </div>
            </form>
        </div>
    @endif

    {{-- Delete confirm --}}
    <div x-show="del" x-cloak class="fixed inset-0 z-[70] grid place-items-end sm:place-items-center p-4" role="alertdialog" aria-modal="true" aria-labelledby="del-t" x-on:keydown.escape.window="del = null">
        <div class="absolute inset-0 bg-coffee-bean/50" x-on:click="del = null"></div>
        <div class="relative card p-6 w-full max-w-sm shadow-xl shadow-amber-900/20">
            <h2 id="del-t" class="text-lg">Hapus “<span x-text="del?.name"></span>”?</h2>
            <p class="text-warm-gray mt-2 text-sm">Menu hilang dari daftar pelanggan. Riwayat pesanan &amp; omzet lama tetap tersimpan.</p>
            <p class="text-sm mt-2">Kalau hanya habis hari ini, pakai tombol <b>Habis</b> saja.</p>
            <div class="flex gap-2 mt-5">
                <button type="button" class="btn btn-soft flex-1" x-on:click="del = null">Batal</button>
                <button type="button" class="btn btn-danger flex-1" x-on:click="$wire.delete(del.type, del.id); del = null">Hapus</button>
            </div>
        </div>
    </div>

    {{-- Toast (undo only for the reversible sold-out toggle) --}}
    <div x-show="toast" x-cloak x-transition class="fixed z-[80] bottom-24 sm:bottom-6 left-1/2 -translate-x-1/2 w-[calc(100%-2rem)] max-w-md rounded-xl bg-coffee-bean text-amber-50 px-4 py-3 flex items-center gap-3 shadow-xl shadow-amber-900/20" role="status" aria-live="polite">
        <span class="flex-1 text-sm" x-text="toast?.message"></span>
        <button type="button" x-show="!!(toast && toast.undo)" class="min-h-11 px-3 rounded-lg font-bold text-lime-glow hover:bg-white/10" x-on:click="undo()">Urungkan</button>
    </div>
</div>
