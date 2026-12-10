@extends('layouts.user')
@section('title', 'Menu — Njajan')

@section('content')
@php
    $items = collect($makanans)->map(fn ($m) => ['type' => 'makanan', 'cat' => strtolower($m->category ?? 'makanan'), 'm' => $m])
        ->concat(collect($minumans)->map(fn ($m) => ['type' => 'minuman', 'cat' => 'minuman', 'm' => $m]));
    // options are loaded per product on tap (GET /item/{type}/{id}/options); here only the has_options flag
    $hasOpts = fn ($p) => (bool) $p->has_options;
    $allClosed = $open->isEmpty() && $closed->isNotEmpty() && ! $readOnly;
    $kcal = fn ($p) => $p->calories === null ? '— kkal' : number_format($p->calories, 0, ',', '.').' kkal';
@endphp

<h1 class="page-title mb-6">Menu</h1>

<div class="mb-6 flex flex-col md:flex-row md:items-center gap-3 md:gap-6 border-b border-warm-sand">
    <div class="flex gap-6 overflow-x-auto -mb-px [scrollbar-width:none]" role="group" aria-label="Kategori">
        @foreach (['semua' => 'Semua', 'makanan' => 'Makanan', 'jajanan' => 'Jajanan', 'minuman' => 'Minuman'] as $key => $label)
            <button type="button" data-cat="{{ $key }}" class="cat-btn shrink-0 py-3 text-sm font-semibold text-warm-gray border-b-2 border-transparent transition-colors hover:text-coffee-bean aria-pressed:text-coffee-bean aria-pressed:border-coffee-bean">{{ $label }}</button>
        @endforeach
    </div>
    <div class="md:ml-auto pb-3 md:pb-0">
        <label for="filter-tenant" class="sr-only">Tenant</label>
        <select id="filter-tenant" class="field w-full md:w-auto md:min-w-48 rounded-full py-2 pl-4 text-sm font-semibold">
            <option value="semua">Semua tenant</option>
            @foreach ($open as $tenant)
                <option value="{{ $tenant->slug }}" @selected($selected?->is($tenant))>{{ $tenant->name }}</option>
            @endforeach
            @if ($closed->isNotEmpty())
                <optgroup label="Sedang tutup">
                    @foreach ($closed as $tenant)
                        <option value="{{ $tenant->slug }}" data-closed @selected($selected?->is($tenant))>{{ $tenant->name }} — tutup</option>
                    @endforeach
                </optgroup>
            @endif
        </select>
    </div>
</div>

@if ($readOnly)
    <p role="status" class="mb-6 flex items-start gap-2.5 rounded-2xl bg-white px-4 py-3 text-sm font-semibold text-coffee-bean shadow-card ring-1 ring-warm-sand/70">
        <x-icon name="clock" class="mt-0.5 size-4 shrink-0" />
        <span>Toko {{ $selected->name }} {{ $selected->is_temporarily_closed ? 'tutup sementara' : 'sudah tutup · Buka lagi '.$selected->hhmm($selected->opens_at) }}. Menu hanya bisa dilihat.</span>
    </p>
@endif

<div class="grid lg:grid-cols-[1fr_22rem] gap-6 items-start pb-24 lg:pb-0">
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-5" id="items">
        @foreach ($items as $row)
            @php $p = $row['m'];  $img = $p->image ? (str_starts_with($p->image, 'http') ? $p->image : asset('storage/'.$p->image)) : null; @endphp
            <article class="item-card card overflow-hidden flex flex-col cursor-pointer hover:shadow-lg transition-shadow duration-200"
                     data-category="{{ $row['cat'] }}" data-tenant="{{ $p->tenant->slug ?? '' }}"
                     data-name="{{ $p->name }}" data-desc="{{ $p->description }}" data-tenant-name="{{ $p->tenant->name ?? 'Tenant' }}" data-price="{{ (int) $p->price }}" data-img="{{ $img }}" data-kcal="{{ $kcal($p) }}" data-type="{{ $row['type'] }}" data-id="{{ $p->id }}" @if ($readOnly) data-closed="1" @endif>
                <div class="h-44 bg-sage-mist overflow-hidden relative">
                    {{-- closed shop (read-only view): only the photo is greyed; the banner above carries the message at full contrast (WCAG 1.4.3) --}}
                    @if ($img)
                        <img src="{{ $img }}" alt="{{ $p->name }}" loading="lazy" class="w-full h-full object-cover {{ $readOnly ? 'opacity-60 grayscale' : '' }}">
                    @else
                        <div class="w-full h-full flex items-center justify-center text-warm-gray"><x-icon name="image" class="w-10 h-10" /></div>
                    @endif
                </div>
                <div class="p-4 flex flex-col flex-1">
                    <h2 class="font-sans font-bold text-lg leading-snug" style="font-family:var(--font-sans);letter-spacing:0"><button type="button" class="text-left">{{ $p->name }}</button></h2>
                    <p class="text-xs font-semibold text-mauve-bark mb-1">{{ $p->tenant->name ?? 'Tenant' }}</p>
                    <p class="text-sm text-warm-gray line-clamp-2 mb-1">{{ $p->description }}</p>
                    <p class="text-xs font-semibold text-mauve-bark mb-3 num">{{ $kcal($p) }}@if ($hasOpts($p)) · <span class="font-normal">Ada pilihan opsi</span>@endif</p>
                    <div class="mt-auto flex items-center justify-between gap-2">
                        <span class="font-bold text-lg">Rp{{ number_format($p->price, 0, ',', '.') }}</span>
                        <button type="button" class="add-btn btn btn-dark btn-sm disabled:opacity-50 disabled:cursor-not-allowed" @disabled($readOnly) @if ($readOnly) data-closed="1" @endif
                                data-type="{{ $row['type'] }}" data-id="{{ $p->id }}" data-name="{{ $p->name }}"
                                data-price="{{ (int) $p->price }}" data-tenant="{{ $p->tenant->name ?? '' }}" @if ($hasOpts($p)) data-options="1" @endif
                                aria-label="{{ $readOnly ? $p->name.' — toko tutup, tidak bisa dipesan' : ($hasOpts($p) ? 'Pilih opsi '.$p->name : 'Tambah '.$p->name.' ke keranjang') }}">{{ $readOnly ? 'Tutup' : ($hasOpts($p) ? 'Pilih' : 'Tambah') }}</button>
                        <span class="opt-count hidden text-sm font-bold" data-oc="{{ $row['type'] }}-{{ $p->id }}" aria-live="polite"></span>
                        <div class="qty hidden items-center gap-2" data-key="{{ $row['type'] }}-{{ $p->id }}">
                            <button type="button" class="dec w-9 h-9 rounded-full bg-sage-mist font-bold" aria-label="Kurangi">−</button>
                            <span class="qty-n font-bold min-w-6 text-center" aria-live="polite">0</span>
                            <button type="button" class="inc w-9 h-9 rounded-full bg-coffee-bean text-amber-50 font-bold" aria-label="Tambah">+</button>
                        </div>
                    </div>
                </div>
            </article>
        @endforeach
        @if ($allClosed)
            <div class="col-span-full rounded-2xl bg-white p-6 shadow-card ring-1 ring-warm-sand/70">
                <h2 class="text-lg font-bold">Semua toko sedang tutup</h2>
                <ul class="mt-3 divide-y divide-warm-sand/60">
                    @foreach ($closed as $t)
                        <li><a href="{{ route('order') }}?tenant={{ $t->slug }}" class="flex min-h-11 items-center justify-between gap-3 py-2 font-semibold hover:underline"><span>{{ $t->name }}</span><span class="text-sm font-normal text-warm-gray num">{{ $t->nextOpeningLabel() }}</span></a></li>
                    @endforeach
                </ul>
            </div>
        @endif
        <p id="empty" class="hidden col-span-full text-center py-16 text-warm-gray">Tidak ada menu untuk filter ini.</p>
    </div>

    <aside id="cart" class="card overflow-hidden max-lg:hidden max-lg:fixed max-lg:bottom-0 max-lg:inset-x-0 max-lg:z-40 max-lg:rounded-b-none max-lg:border-b-0 max-lg:shadow-[0_-4px_12px_rgba(0,0,0,.15)] max-lg:pb-[env(safe-area-inset-bottom)] lg:sticky lg:top-24" aria-label="Keranjang">
        <button type="button" id="cart-toggle" aria-expanded="false" aria-controls="cart-body" class="table-head w-full text-left px-5 py-4 flex items-center gap-2 lg:cursor-default">
            <x-icon name="cart" class="w-5 h-5 text-lime-glow" />
            <h2 class="font-sans font-bold text-lg" style="font-family:var(--font-sans);letter-spacing:0">Keranjang</h2>
            <span id="cart-count" class="badge bg-lime-glow text-coffee-bean">0</span>
            <span id="cart-sum" class="ml-auto font-bold lg:hidden">Rp0</span>
            <x-icon name="chevron" class="w-4 h-4 lg:hidden" />
        </button>
        <div id="cart-body" class="hidden lg:block p-5 max-lg:max-h-[60vh] overflow-y-auto">
            <p id="cart-empty" class="text-center text-warm-gray py-6 text-sm">Keranjang masih kosong.</p>
            <div id="cart-items" class="space-y-3"></div>
            <div id="cart-foot" class="hidden">
                <p id="cart-note" class="text-sm font-semibold text-red-800 mt-3" role="status"></p>
                <div class="flex justify-between items-center border-t border-warm-sand mt-4 pt-4">
                    <span class="font-bold">Total</span><span id="cart-total" class="text-2xl font-bold">Rp0</span>
                </div>
                <button id="checkout-btn" type="button" class="btn btn-primary w-full mt-4">Checkout</button>
                <p id="cart-error" class="text-sm text-red-700 mt-2 hidden" role="alert"></p>
            </div>
        </div>
    </aside>
</div>

<dialog id="menu-modal" aria-labelledby="mm-name" class="m-auto w-[calc(100%-2rem)] max-w-md rounded-[20px] bg-white p-0 text-forest-shadow shadow-2xl backdrop:bg-black/50 backdrop:backdrop-blur-sm">
    <div class="relative">
        <button type="button" id="mm-close" aria-label="Tutup" class="absolute top-3 right-3 z-10 grid place-items-center w-10 h-10 rounded-full bg-white/90 shadow hover:bg-white transition"><x-icon name="x" class="w-5 h-5" /></button>
        <div id="mm-imgbox" class="aspect-square bg-sage-mist"><img id="mm-img" src="" alt="" class="w-full h-full object-contain"></div>
        <div class="p-6">
            <p id="mm-tenant" class="text-xs font-semibold text-mauve-bark mb-1"></p>
            <h2 id="mm-name" class="font-sans font-bold text-2xl leading-snug" style="font-family:var(--font-sans);letter-spacing:0"></h2>
            <p id="mm-kcal" class="text-sm font-semibold text-mauve-bark mt-1 num"></p>
            <p id="mm-desc" class="text-warm-gray mt-2 whitespace-pre-line"></p>
            <div class="mt-5 flex items-center justify-between gap-3">
                <p id="mm-price" class="font-bold text-2xl"></p>
                <button type="button" id="mm-add" class="btn btn-dark">Tambah ke Keranjang</button>
                <div id="mm-qty" class="hidden items-center gap-3">
                    <button type="button" id="mm-dec" class="w-11 h-11 rounded-full bg-sage-mist font-bold text-lg" aria-label="Kurangi">−</button>
                    <span id="mm-n" class="font-bold min-w-6 text-center text-lg" aria-live="polite">0</span>
                    <button type="button" id="mm-inc" class="w-11 h-11 rounded-full bg-coffee-bean text-amber-50 font-bold text-lg" aria-label="Tambah">+</button>
                </div>
            </div>
        </div>
    </div>
</dialog>

{{-- Options sheet: bottom sheet on phones, centred modal from sm up. Native modal <dialog>: focus is trapped, Esc closes, focus returns to the trigger. --}}
<dialog id="opt-sheet" aria-labelledby="os-name" class="sheet-in m-auto max-sm:mb-0 w-[calc(100%-2rem)] max-sm:w-full max-w-md max-sm:max-w-none rounded-[20px] max-sm:rounded-b-none bg-white p-0 text-forest-shadow shadow-2xl backdrop:bg-black/50 max-h-[92dvh] max-sm:max-h-[92dvh] overflow-hidden open:flex open:flex-col">
    <div class="relative shrink-0 flex gap-4 p-4 pr-16 border-b border-warm-sand/60">
        <img id="os-img" src="" alt="" class="hidden w-20 h-20 rounded-xl object-cover shrink-0">
        <div class="min-w-0">
            <p id="os-tenant" class="text-xs font-semibold text-mauve-bark"></p>
            <h2 id="os-name" class="font-sans font-bold text-xl leading-snug" style="font-family:var(--font-sans);letter-spacing:0"></h2>
            <p id="os-kcal" class="text-sm font-semibold text-mauve-bark num"></p>
            <p id="os-desc" class="text-sm text-warm-gray line-clamp-2"></p>
        </div>
        <button type="button" id="os-close" aria-label="Tutup" class="absolute top-3 right-3 grid place-items-center w-11 h-11 rounded-full hover:bg-sage-mist"><x-icon name="x" class="w-5 h-5" /></button>
    </div>
    <div id="os-groups" class="flex-1 min-h-0 overflow-y-auto p-4 space-y-5"></div>
    <div class="shrink-0 border-t border-warm-sand/60 p-4 space-y-3 bg-white pb-[max(1rem,env(safe-area-inset-bottom))]">
        <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3" role="group" aria-label="Jumlah">
                <button type="button" id="os-dec" class="w-11 h-11 rounded-full bg-sage-mist font-bold text-lg" aria-label="Kurangi jumlah">−</button>
                <span id="os-n" class="font-bold min-w-6 text-center text-lg num">1</span>
                <button type="button" id="os-inc" class="w-11 h-11 rounded-full bg-coffee-bean text-amber-50 font-bold text-lg" aria-label="Tambah jumlah">+</button>
            </div>
            <p class="text-right"><span class="block text-xs text-warm-gray">Total</span><span id="os-total" class="font-bold text-xl num" aria-live="polite"></span></p>
        </div>
        <button type="button" id="os-add" class="btn btn-primary w-full min-h-12 font-bold"></button>
    </div>
</dialog>
@endsection

@section('scripts')
<script>
// cart survives navigating to other pages (sessionStorage = per browser tab)
let cart = {};
try { cart = JSON.parse(sessionStorage.getItem('njajan-cart')) || {}; } catch (e) {}
const optionData = {}; // "type-id" => groups, filled lazily from GET /item/{type}/{id}/options (display only; checkout re-prices from the DB)
const optionReq = {};
function loadGroups(type, id) {
    const k = `${type}-${id}`;
    if (optionData[k]) return Promise.resolve(optionData[k]);
    return optionReq[k] ??= fetch(`/item/${type}/${id}/options`, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then((r) => { if (r.status === 404) return []; if (!r.ok) throw new Error('options ' + r.status); return r.json().then((j) => j.groups); })
        .then((g) => (optionData[k] = g), (e) => { delete optionReq[k]; throw e; });
}
const lineKey = (type, id, ids) => `${type}-${id}` + (ids && ids.length ? '-' + ids.join('.') : '');
let activeCat = 'semua', activeTenant = {{ \Illuminate\Support\Js::from($selected?->slug ?? 'semua') }};
const readOnly = {{ \Illuminate\Support\Js::from($readOnly) }}, allClosed = {{ \Illuminate\Support\Js::from($allClosed) }};
const closedNames = {{ \Illuminate\Support\Js::from($closed->pluck('name')) }}; // cart lines of these shops stay (blocked) instead of being dropped
const rp = (n) => 'Rp' + n.toLocaleString('id-ID');
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = (s) => s.replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

function optionLabel(picked) {
    const by = new Map();
    picked.forEach(([g, o]) => by.set(g.name, [...(by.get(g.name) || []), o.name]));
    return [...by].map(([g, os]) => `${g}: ${os.join(', ')}`).join(' · ');
}

// ---- options sheet ----
const sheet = $('#opt-sheet');
let sh = null, shTrigger = null;
const shPicked = () => sh.groups.flatMap((g) => sh.sel[g.id].map((id) => [g, g.options.find((o) => o.id === id)]));
const shMissing = () => sh.groups.find((g) => g.required && !sh.sel[g.id].length);
function openSheet(card) {
    const btn = $('.add-btn', card), d = card.dataset;
    const cur = sh = { d, groups: [], sel: {}, qty: 1, closed: d.closed === '1', base: +d.price, loading: true };
    shTrigger = btn;
    $('#os-name').textContent = d.name; $('#os-tenant').textContent = d.tenantName;
    $('#os-kcal').textContent = d.kcal; $('#os-desc').textContent = d.desc || '';
    $('#os-img').classList.toggle('hidden', !d.img); $('#os-img').src = d.img || '';
    const note = (t) => { $('#os-groups').innerHTML = `<p class="py-6 text-center text-sm text-warm-gray" role="status">${t}</p>`; };
    note('Memuat pilihan…'); $('#os-groups').setAttribute('aria-busy', 'true');
    syncSheet(); sheet.showModal();
    loadGroups(d.type, d.id).then((groups) => {
        if (sh !== cur) return; // sheet was closed / reopened meanwhile
        cur.groups = groups; cur.loading = false; $('#os-groups').removeAttribute('aria-busy');
        if (!groups.length) { note('Menu ini sudah tidak tersedia. Muat ulang halaman.'); return syncSheet(); }
        groups.forEach((g) => { cur.sel[g.id] = []; });
        renderGroups(); syncSheet();
    }, () => {
        if (sh !== cur) return;
        cur.loading = false; $('#os-groups').removeAttribute('aria-busy');
        note('Gagal memuat pilihan. Tutup lalu coba lagi.'); syncSheet();
    });
}
function renderGroups() {
    $('#os-groups').innerHTML = sh.groups.map((g) => {
        const single = g.selection === 'single', nm = `og-${g.id}`, row = (type, val, label, delta, on) => `
          <label class="flex items-center gap-3 min-h-11 rounded-lg border border-field-line px-3 py-2 cursor-pointer has-[:checked]:border-coffee-bean has-[:checked]:bg-amber-50 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-coffee-bean">
            <input type="${type}" name="${nm}" value="${val}" ${on ? 'checked' : ''} class="w-5 h-5 accent-coffee-bean shrink-0">
            <span class="flex-1">${esc(label)}</span><span class="text-sm font-semibold num text-warm-gray">${delta === null ? '' : delta ? '+' + rp(delta) : 'Gratis'}</span>
          </label>`;
        return `<fieldset class="space-y-1.5"><legend class="mb-1.5 w-full"><span class="font-bold">${esc(g.name)}</span>
          <span class="ml-2 text-xs font-semibold ${g.required ? 'text-red-800' : 'text-warm-gray'}">${g.required ? 'Wajib' : 'Opsional'} · ${single ? 'Pilih satu' : 'Boleh banyak'}</span></legend>
          ${single && !g.required ? row('radio', '', 'Tanpa ' + g.name.toLowerCase(), null, true) : ''}
          ${g.options.map((o) => row(single ? 'radio' : 'checkbox', o.id, o.name, o.delta, false)).join('')}</fieldset>`;
    }).join('');
}
function syncSheet() {
    const unit = sh.base + shPicked().reduce((a, [, o]) => a + o.delta, 0), miss = shMissing(), btn = $('#os-add');
    $('#os-n').textContent = sh.qty; $('#os-total').textContent = rp(unit * sh.qty);
    const blocked = sh.loading || !sh.groups.length;
    btn.disabled = sh.closed || blocked || !!miss;
    btn.textContent = sh.closed ? 'Toko tutup' : sh.loading ? 'Memuat…' : blocked ? 'Tidak tersedia' : miss ? `Pilih ${miss.name} dulu` : `Tambah ke keranjang — ${rp(unit * sh.qty)}`;
}
$('#os-groups').addEventListener('change', (e) => {
    if (!sh) return;
    const g = sh.groups.find((x) => `og-${x.id}` === e.target.name);
    if (!g) return;
    sh.sel[g.id] = g.selection === 'single' ? (e.target.value ? [+e.target.value] : []) : $$(`input[name="og-${g.id}"]:checked`, $('#os-groups')).map((i) => +i.value);
    syncSheet();
});
$('#os-inc').addEventListener('click', () => { sh.qty = Math.min(99, sh.qty + 1); syncSheet(); });
$('#os-dec').addEventListener('click', () => { sh.qty = Math.max(1, sh.qty - 1); syncSheet(); });
$('#os-add').addEventListener('click', () => {
    if (sh.closed || shMissing()) return;
    const picked = shPicked(), ids = picked.map(([, o]) => o.id).sort((a, b) => a - b), key = lineKey(sh.d.type, sh.d.id, ids);
    const info = { type: sh.d.type, id: +sh.d.id, name: sh.d.name, price: sh.base + picked.reduce((a, [, o]) => a + o.delta, 0), tenant: sh.d.tenantName, ids, label: optionLabel(picked) };
    if (cart[key]) cart[key].qty = Math.min(99, cart[key].qty + sh.qty); else cart[key] = { ...info, qty: sh.qty };
    sheet.close(); render();
});
$('#os-close').addEventListener('click', () => sheet.close());
sheet.addEventListener('click', (e) => { if (e.target === sheet) sheet.close(); });
sheet.addEventListener('close', () => { sh = null; shTrigger?.focus(); });

function applyFilters() {
    let shown = 0;
    $$('.item-card').forEach((c) => {
        const ok = (activeCat === 'semua' || c.dataset.category === activeCat) && (activeTenant === 'semua' || c.dataset.tenant === activeTenant);
        c.classList.toggle('hidden', !ok); shown += ok;
    });
    $('#empty').classList.toggle('hidden', shown > 0 || allClosed);
    $$('.cat-btn').forEach((b) => {
        const on = b.dataset.cat === activeCat;
        b.setAttribute('aria-pressed', on);
    });
}
$$('.cat-btn').forEach((b) => b.addEventListener('click', () => { activeCat = b.dataset.cat; applyFilters(); }));
// closed shops' products are only rendered on request: going to/from them is a page load, other filters stay client-side
$('#filter-tenant').addEventListener('change', (e) => {
    const opt = e.target.selectedOptions[0];
    if (readOnly || opt.hasAttribute('data-closed')) {
        const to = new URL(location.href);
        if (e.target.value === 'semua') to.searchParams.delete('tenant'); else to.searchParams.set('tenant', e.target.value);
        return void (location.href = to);
    }
    activeTenant = e.target.value; applyFilters();
});

const modal = $('#menu-modal');
let modalCard = null;
function syncModal() {
    if (!modalCard) return;
    const a = $('.add-btn', modalCard).dataset, it = cart[`${a.type}-${a.id}`];
    const closed = modalCard.dataset.closed === '1';
    $('#mm-add').disabled = closed; $('#mm-add').textContent = closed ? 'Toko tutup' : 'Tambah ke Keranjang';
    $('#mm-add').classList.toggle('opacity-50', closed);
    $('#mm-add').classList.toggle('hidden', !!it);
    $('#mm-qty').classList.toggle('hidden', !it); $('#mm-qty').classList.toggle('flex', !!it);
    if (it) $('#mm-n').textContent = it.qty;
}
const modalKey = () => { const a = $('.add-btn', modalCard).dataset; return `${a.type}-${a.id}`; };
$('#mm-add').addEventListener('click', () => $('.add-btn', modalCard).click());
$('#mm-inc').addEventListener('click', () => change(modalKey(), 1));
$('#mm-dec').addEventListener('click', () => change(modalKey(), -1));
modal.addEventListener('close', () => { modalCard = null; });
$$('.item-card').forEach((c) => c.addEventListener('click', (e) => {
    if (e.target.closest('.add-btn, .qty')) return;
    const d = c.dataset;
    if ($('.add-btn', c).dataset.options) return openSheet(c);
    $('#mm-kcal').textContent = d.kcal;
    $('#mm-name').textContent = d.name;
    $('#mm-tenant').textContent = d.tenantName;
    $('#mm-desc').textContent = d.desc || 'Belum ada deskripsi.';
    $('#mm-price').textContent = rp(+d.price);
    $('#mm-img').src = d.img; $('#mm-img').alt = d.name;
    $('#mm-imgbox').classList.toggle('hidden', !d.img);
    modalCard = c; syncModal();
    modal.showModal();
}));
$('#mm-close').addEventListener('click', () => modal.close());
modal.addEventListener('click', (e) => { if (e.target === modal) modal.close(); }); // click on backdrop

function change(key, delta, info) {
    if (!cart[key]) { if (delta < 0) return; cart[key] = { ...info, qty: 0 }; }
    cart[key].qty += delta;
    if (cart[key].qty <= 0) delete cart[key];
    render();
}
$$('.add-btn').forEach((b) => b.addEventListener('click', () => {
    const d = b.dataset;
    if (d.options) return openSheet(b.closest('.item-card'));
    change(`${d.type}-${d.id}`, 1, { type: d.type, id: +d.id, name: d.name, price: +d.price, tenant: d.tenant });
}));
$$('.qty').forEach((q) => {
    q.querySelector('.inc').addEventListener('click', () => change(q.dataset.key, 1));
    q.querySelector('.dec').addEventListener('click', () => change(q.dataset.key, -1));
});

function render() {
    let total = 0, count = 0; const byTenant = {};
    const list = $('#cart-items'); list.innerHTML = '';
    Object.entries(cart).forEach(([key, it]) => {
        total += it.price * it.qty; count += it.qty; byTenant[it.tenant] = 1;
        list.insertAdjacentHTML('beforeend', `
          <div class="flex items-start justify-between gap-3 text-sm">
            <div><p class="font-bold">${esc(it.name)}</p>${it.label ? `<p class="text-xs text-warm-gray" data-line-options>${esc(it.label)}</p>` : ''}<p class="text-xs text-warm-gray">${esc(it.tenant)} · ${rp(it.price)} × ${it.qty}</p></div>
            <div class="flex items-center gap-1.5 shrink-0">
              <button type="button" data-k="${key}" data-d="-1" class="w-8 h-8 rounded-full bg-sage-mist font-bold" aria-label="Kurangi ${esc(it.name)}">−</button>
              <button type="button" data-k="${key}" data-d="1" class="w-8 h-8 rounded-full bg-coffee-bean text-amber-50 font-bold" aria-label="Tambah ${esc(it.name)}">+</button>
            </div>
          </div>`);
    });
    $$('#cart-items button').forEach((b) => b.addEventListener('click', () => change(b.dataset.k, +b.dataset.d)));
    $$('.opt-count').forEach((el) => {
        const n = Object.values(cart).filter((i) => i.ids && `${i.type}-${i.id}` === el.dataset.oc).reduce((a, i) => a + i.qty, 0);
        el.textContent = n ? `${n} di keranjang` : ''; el.classList.toggle('hidden', !n);
    });
    $$('.qty').forEach((q) => {
        if (!q.dataset.key || q.closest('.item-card').querySelector('.add-btn').dataset.options) return;
        const it = cart[q.dataset.key], add = $(`.add-btn[data-type="${q.dataset.key.split('-')[0]}"][data-id="${q.dataset.key.split('-')[1]}"]`);
        q.classList.toggle('hidden', !it); q.classList.toggle('flex', !!it); add.classList.toggle('hidden', !!it);
        if (it) $('.qty-n', q).textContent = it.qty;
    });
    const n = Object.keys(byTenant).length;
    $('#cart-count').textContent = count;
    $('#cart-total').textContent = $('#cart-sum').textContent = rp(total);
    $('#cart').classList.toggle('max-lg:hidden', count === 0);
    // toko yang tutup setelah item masuk keranjang: jelaskan dan blokir checkout (server juga menolak)
    const closedShops = [...new Set(Object.values(cart).filter((i) => i.closed).map((i) => i.tenant))];
    $('#cart-note').textContent = closedShops.length ? `Toko ${closedShops.join(', ')} sedang tutup. Hapus item toko itu dari keranjang untuk checkout.` : '';
    $('#checkout-btn').disabled = closedShops.length > 0 || Object.values(cart).some((i) => i.pending);
    $('#cart-empty').classList.toggle('hidden', count > 0);
    $('#cart-foot').classList.toggle('hidden', count === 0);
    try { sessionStorage.setItem('njajan-cart', JSON.stringify(cart)); } catch (e) {}
    syncModal();
}

$('#cart-toggle').addEventListener('click', (e) => {
    const open = $('#cart-body').classList.toggle('hidden') === false;
    e.currentTarget.setAttribute('aria-expanded', open);
});

$('#checkout-btn').addEventListener('click', async () => {
    const btn = $('#checkout-btn'), err = $('#cart-error');
    err.classList.add('hidden'); btn.disabled = true; btn.textContent = 'Memproses…';
    try {
        const res = await fetch(@json(route('checkout')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                       'X-CSRF-TOKEN': $('meta[name="csrf-token"]').content, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ items: Object.values(cart).map((i) => ({ product_type: i.type, id: i.id, qty: i.qty, ...(i.ids ? { options: i.ids } : {}) })) }),
        });
        const r = await res.json();
        if (!r.success) throw new Error(r.message || 'Terjadi kesalahan');
        try { sessionStorage.removeItem('njajan-cart'); } catch (e) {}
        window.location.href = r.redirect_url || @json(route('pesanan'));
    } catch (e) {
        err.textContent = 'Gagal: ' + e.message; err.classList.remove('hidden');
        btn.disabled = false; btn.textContent = 'Checkout';
    }
});

// drop saved items that are no longer on sale, refresh name/price from the live menu
Object.keys(cart).forEach((key) => {
    const it = cart[key], b = $(`.add-btn[data-type="${it.type}"][data-id="${it.id}"]`);
    if (!b) {
        // not rendered: either gone, or its shop is closed (kept, checkout blocked), or we are on a closed shop's read-only page (keep everything)
        it.closed = closedNames.includes(it.tenant);
        if (!it.closed && !readOnly) delete cart[key];
        return;
    }
    Object.assign(it, { name: b.dataset.name, price: +b.dataset.price, tenant: b.dataset.tenant, closed: b.dataset.closed === '1' });
    if (it.ids) it.pending = true; // re-validated against the live options below; checkout stays disabled until then
});
applyFilters(); render();

// re-validate saved option picks against the live menu (tenant may have edited options meanwhile); one small request per product
Promise.all([...new Set(Object.values(cart).filter((i) => i.pending).map((i) => `${i.type}-${i.id}`))].map((k) => {
    const [type, id] = k.split('-');
    return loadGroups(type, id).catch(() => null);
})).then(() => {
    Object.keys(cart).forEach((key) => {
        const it = cart[key];
        if (!it.pending) return;
        delete it.pending;
        const groups = optionData[`${it.type}-${it.id}`];
        if (!groups) return; // request failed: keep the line, the server re-validates and re-prices at checkout
        const all = groups.flatMap((g) => g.options.map((o) => [g, o]));
        const picked = it.ids.map((i) => all.find(([, o]) => o.id === i));
        const ok = picked.every(Boolean) && groups.every((g) => !g.required || picked.some(([pg]) => pg === g)) && groups.every((g) => g.selection !== 'single' || picked.filter(([pg]) => pg === g).length <= 1);
        if (!ok) return void delete cart[key];
        it.price += picked.reduce((a, [, o]) => a + o.delta, 0);
        it.label = optionLabel(picked);
    });
    render();
});
</script>
@endsection
