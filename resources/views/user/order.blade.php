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

<div class="grid lg:grid-cols-[1fr_22rem] gap-6 items-start pb-28 lg:pb-0">
    {{-- 2 columns from 360px (NN/g: phone product grids work best with 2 up), 3 on tablets, 3 beside the cart on desktop --}}
    <div class="grid grid-cols-2 max-[359px]:grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4" id="items">
        @foreach ($items as $row)
            @php $p = $row['m'];  $img = $p->image ? (str_starts_with($p->image, 'http') ? $p->image : asset('storage/'.$p->image)) : null; @endphp
            <article class="item-card group/c flex min-w-0 cursor-pointer flex-col overflow-hidden rounded-2xl bg-white shadow-card ring-1 ring-warm-sand/70 transition duration-200 ease-out hover:-translate-y-0.5 hover:shadow-lift motion-reduce:transition-none motion-reduce:hover:translate-y-0"
                     data-category="{{ $row['cat'] }}" data-tenant="{{ $p->tenant->slug ?? '' }}"
                     data-name="{{ $p->name }}" data-desc="{{ $p->description }}" data-tenant-name="{{ $p->tenant->name ?? 'Tenant' }}" data-price="{{ (int) $p->price }}" data-img="{{ $img }}" data-kcal="{{ $kcal($p) }}" data-type="{{ $row['type'] }}" data-id="{{ $p->id }}" @if ($readOnly) data-closed="1" @endif>
                <div class="relative aspect-square overflow-hidden bg-sage-mist">
                    {{-- closed shop (read-only view): only the photo is greyed; the banner above carries the message at full contrast (WCAG 1.4.3) --}}
                    @if ($img)
                        <img src="{{ $img }}" alt="{{ $p->name }}" loading="lazy" class="size-full object-cover {{ $readOnly ? 'opacity-60 grayscale' : '' }}">
                    @else
                        <div class="flex size-full items-center justify-center text-warm-gray"><x-icon name="image" class="size-9" /></div>
                    @endif
                    @if ($hasOpts($p))
                        <span class="absolute left-2 top-2 inline-flex items-center gap-1 rounded-full bg-white/95 px-2 py-0.5 text-[11px] font-semibold text-coffee-bean shadow-sm" data-has-options>Pilihan</span>
                    @endif
                </div>
                <div class="flex flex-1 flex-col p-3">
                    <h2 class="min-h-[2.5rem] font-sans text-[15px] font-bold leading-tight" style="font-family:var(--font-sans);letter-spacing:0"><button type="button" class="line-clamp-2 w-full text-left">{{ $p->name }}</button></h2>
                    @if (filled(trim((string) $p->description)))
                        {{-- 1 line on the 2-column phone grid, 2 from md; #6f5d52 on white is 6.2:1 (AA) --}}
                        <p class="mt-1 line-clamp-1 text-xs leading-snug text-warm-gray md:line-clamp-2" data-card-desc>{{ $p->description }}</p>
                    @endif
                    <p class="mt-1 truncate text-xs text-warm-gray">{{ $p->tenant->name ?? 'Tenant' }}</p>
                    <div class="mt-auto flex items-baseline justify-between gap-2 pt-2"> {{-- mt-auto: prices and buttons line up across a row whatever the text above --}}
                        <span class="num font-bold">Rp{{ number_format($p->price, 0, ',', '.') }}</span>
                        <span class="opt-count hidden text-[11px] font-semibold text-mauve-bark" data-oc="{{ $row['type'] }}-{{ $p->id }}" aria-live="polite"></span>
                    </div>
                    <div class="mt-2.5">
                        <button type="button" class="add-btn flex min-h-11 w-full items-center justify-center gap-1.5 rounded-xl bg-coffee-bean text-sm font-semibold text-amber-50 transition active:scale-[.97] enabled:hover:bg-mauve-bark disabled:cursor-not-allowed disabled:opacity-50" @disabled($readOnly) @if ($readOnly) data-closed="1" @endif
                                data-type="{{ $row['type'] }}" data-id="{{ $p->id }}" data-name="{{ $p->name }}"
                                data-price="{{ (int) $p->price }}" data-tenant="{{ $p->tenant->name ?? '' }}" @if ($hasOpts($p)) data-options="1" @endif
                                aria-label="{{ $readOnly ? $p->name.' — toko tutup, tidak bisa dipesan' : ($hasOpts($p) ? 'Pilih opsi '.$p->name : 'Tambah '.$p->name.' ke keranjang') }}">
                            @unless ($readOnly)<x-icon name="plus" class="size-4" />@endunless{{ $readOnly ? 'Tutup' : ($hasOpts($p) ? 'Pilih' : 'Tambah') }}
                        </button>
                        <div class="qty hidden w-full items-center justify-between" data-key="{{ $row['type'] }}-{{ $p->id }}">
                            <button type="button" class="dec grid size-11 place-items-center rounded-full bg-sage-mist text-lg font-bold" aria-label="Kurangi {{ $p->name }}">−</button>
                            <span class="qty-n num min-w-6 text-center font-bold" aria-live="polite">0</span>
                            <button type="button" class="inc grid size-11 place-items-center rounded-full bg-coffee-bean text-lg font-bold text-amber-50" aria-label="Tambah {{ $p->name }}">+</button>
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

    {{-- Desktop cart: a sticky card beside the grid. Phones get the bar + sheet below instead. --}}
    <aside id="cart" class="card hidden max-h-[calc(100dvh-8rem)] flex-col overflow-hidden lg:sticky lg:top-24 lg:flex" aria-label="Keranjang">
        <div class="table-head flex items-center gap-2 px-5 py-4">
            <x-icon name="cart" class="size-5 text-lime-glow" />
            <h2 class="font-sans text-lg font-bold" style="font-family:var(--font-sans);letter-spacing:0">Keranjang</h2>
            <span data-cart-count class="badge bg-lime-glow text-coffee-bean">0</span>
        </div>
        @include('user.partials.cart-panel')
    </aside>
</div>

{{-- Phone cart bar (appears with the first item) --}}
{{-- tap opens the cart; swiping up on the bar does too (resources/js/sheet.js, touch-none = the bar owns its vertical touches) --}}
<div id="cart-bar" data-swipe-opens="cart-sheet" class="fixed inset-x-0 bottom-0 z-40 hidden touch-none p-3 pb-[max(.75rem,env(safe-area-inset-bottom))] lg:hidden">
    <button type="button" id="cart-open" class="flex min-h-14 w-full items-center gap-3 rounded-2xl bg-coffee-bean px-4 text-amber-50 shadow-lift active:scale-[.99]" aria-haspopup="dialog">
        <span class="relative grid size-9 place-items-center rounded-full bg-amber-50/10"><x-icon name="cart" class="size-5 text-lime-glow" /><span data-cart-count class="num absolute -right-1 -top-1 grid min-w-5 place-items-center rounded-full bg-lime-glow px-1 text-[11px] font-bold leading-5 text-coffee-bean">0</span></span>
        <span class="text-sm font-semibold">Lihat keranjang</span>
        <span data-cart-total class="num ml-auto text-lg font-bold">Rp0</span>
    </button>
</div>

{{-- Cart sheet (phones) --}}
<dialog id="cart-sheet" class="sheet" aria-labelledby="cs-title">
    <div class="sheet__grip" aria-hidden="true"></div>
    <div class="flex shrink-0 items-center gap-2 px-4 pb-2 pt-3">
        <h2 id="cs-title" class="font-sans text-xl font-bold" style="font-family:var(--font-sans);letter-spacing:0">Keranjang</h2>
        <span data-cart-count class="badge bg-sage-mist text-coffee-bean">0</span>
        <button type="button" id="cs-close" aria-label="Tutup keranjang" class="ml-auto grid size-11 place-items-center rounded-full hover:bg-sage-mist"><x-icon name="x" class="size-5" /></button>
    </div>
    @include('user.partials.cart-panel')
</dialog>

<dialog id="menu-modal" aria-labelledby="mm-name" class="m-auto w-[calc(100%-2rem)] max-w-md max-h-[90dvh] overflow-y-auto overscroll-contain rounded-[20px] bg-white p-0 text-forest-shadow shadow-2xl backdrop:bg-black/50">
    <div class="relative">
        <button type="button" id="mm-close" aria-label="Tutup" class="absolute top-3 right-3 z-10 grid place-items-center w-11 h-11 rounded-full bg-white/90 shadow hover:bg-white transition"><x-icon name="x" class="w-5 h-5" /></button>
        <div id="mm-imgbox" class="aspect-square bg-sage-mist"><img id="mm-img" src="" alt="" class="w-full h-full object-contain"></div>
        <div class="p-6">
            <p id="mm-tenant" class="text-xs font-semibold text-mauve-bark mb-1"></p>
            <h2 id="mm-name" class="font-sans font-bold text-2xl leading-snug" style="font-family:var(--font-sans);letter-spacing:0"></h2>
            <p id="mm-kcal" class="text-sm font-semibold text-mauve-bark mt-1 num"></p>
            <p id="mm-desc" class="text-warm-gray mt-2 whitespace-pre-line"></p>
            <div class="mt-5 flex items-center justify-between gap-3">
                <p id="mm-price" class="font-bold text-2xl num"></p>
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

{{-- Options sheet: bottom sheet on phones, centred modal from sm up. header / scrolling body / sticky footer (see .sheet in app.css). --}}
<dialog id="opt-sheet" class="sheet" aria-labelledby="os-name">
    <div class="sheet__grip" aria-hidden="true"></div>
    <div class="flex shrink-0 items-start gap-3 px-4 pb-3 pt-3">
        <img id="os-img" src="" alt="" class="hidden size-14 shrink-0 rounded-xl object-cover">
        <div class="min-w-0 flex-1 pt-0.5">
            <p id="os-tenant" class="truncate text-xs font-semibold text-mauve-bark"></p>
            <h2 id="os-name" class="line-clamp-2 font-sans text-lg font-bold leading-tight" style="font-family:var(--font-sans);letter-spacing:0"></h2>
            <p class="mt-0.5 text-sm"><span id="os-price" class="num font-bold"></span><span id="os-kcal" class="num text-warm-gray"></span></p>
        </div>
        <button type="button" id="os-close" aria-label="Tutup" class="grid size-11 shrink-0 place-items-center rounded-full hover:bg-sage-mist"><x-icon name="x" class="size-5" /></button>
    </div>
    <div id="os-groups" class="sheet__body border-t border-warm-sand/60 px-4 py-4"></div>
    <div class="sheet__foot">
        <div class="flex items-center gap-3">
            <div class="flex shrink-0 items-center rounded-full bg-sage-mist p-1" role="group" aria-label="Jumlah">
                <button type="button" id="os-dec" class="grid size-11 place-items-center rounded-full text-lg font-bold hover:bg-white/70" aria-label="Kurangi jumlah">−</button>
                <span id="os-n" class="num min-w-7 text-center text-lg font-bold" aria-live="polite">1</span>
                <button type="button" id="os-inc" class="grid size-11 place-items-center rounded-full bg-coffee-bean text-lg font-bold text-amber-50" aria-label="Tambah jumlah">+</button>
            </div>
            <button type="button" id="os-add" class="btn btn-primary min-h-12 min-w-0 flex-1 px-3 font-bold"></button>
        </div>
    </div>
</dialog>
@endsection

@section('scripts')
@vite('resources/js/sheet.js')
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

// ---- scroll lock (iOS-safe) + dialog helpers ----
// <dialog>.showModal() already makes the rest of the page inert, traps focus and closes on Esc, but the PAGE BEHIND still scrolls
// (touch/wheel chaining, iOS rubber-banding). So the page is pinned with position:fixed at the current offset and restored on close.
let lockDepth = 0, lockY = 0;
function lockScroll() {
    if (lockDepth++) return;
    lockY = window.scrollY;
    const gutter = window.innerWidth - document.documentElement.clientWidth; // keep the layout from jumping when the scrollbar disappears
    document.documentElement.classList.add('is-locked');
    document.body.classList.add('is-locked');
    document.body.style.top = `-${lockY}px`;
    if (gutter > 0) document.body.style.paddingRight = `${gutter}px`;
}
function unlockScroll() {
    if (!lockDepth || --lockDepth) return;
    document.documentElement.classList.remove('is-locked');
    document.body.classList.remove('is-locked');
    document.body.style.top = document.body.style.paddingRight = '';
    window.scrollTo(0, lockY);
}
const lockedDialogs = new WeakSet();
function openDialog(dlg) {
    if (dlg.open) return;
    dlg.showModal();
    lockScroll(); lockedDialogs.add(dlg);
}
document.addEventListener('close', (e) => { // 'close' does not bubble: capture it for every dialog on the page
    if (lockedDialogs.delete(e.target)) unlockScroll();
}, true);
const fmtTween = new WeakMap();
// the amount in the add button counts to its new value (150 ms); instant under reduced motion
function tweenText(el, to, fmt) {
    cancelAnimationFrame(fmtTween.get(el));
    const from = +el.dataset.v || 0, t0 = performance.now();
    el.dataset.v = to;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches || from === to) return void (el.textContent = fmt(to));
    const step = (t) => {
        const k = Math.min(1, (t - t0) / 150);
        el.textContent = fmt(Math.round(from + (to - from) * (1 - (1 - k) ** 3)));
        if (k < 1) fmtTween.set(el, requestAnimationFrame(step));
    };
    fmtTween.set(el, requestAnimationFrame(step));
}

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
    $('#os-price').textContent = rp(+d.price); $('#os-kcal').textContent = d.kcal && !d.kcal.startsWith('—') ? ` · ${d.kcal}` : '';
    $('#os-img').classList.toggle('hidden', !d.img); $('#os-img').src = d.img || '';
    const note = (t) => { $('#os-groups').innerHTML = `<p class="py-6 text-center text-sm text-warm-gray" role="status">${t}</p>`; };
    note('Memuat pilihan…'); $('#os-groups').setAttribute('aria-busy', 'true');
    syncSheet(); openDialog(sheet); $('#os-groups').scrollTop = 0;
    loadGroups(d.type, d.id).then((groups) => {
        if (sh !== cur) return; // sheet was closed / reopened meanwhile
        cur.groups = groups; cur.loading = false; $('#os-groups').removeAttribute('aria-busy');
        if (!groups.length) { note('Menu ini sudah tidak tersedia. Muat ulang halaman.'); return syncSheet(); }
        groups.forEach((g) => { cur.sel[g.id] = []; });
        renderGroups(); syncSheet(); $('#os-groups').scrollTop = 0;
    }, () => {
        if (sh !== cur) return;
        cur.loading = false; $('#os-groups').removeAttribute('aria-busy');
        note('Gagal memuat pilihan. Tutup lalu coba lagi.'); syncSheet();
    });
}
function renderGroups() {
    const CHECK = '<svg viewBox="0 0 24 24" class="size-3.5" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
    // one selectable row: the real <input> stays (sr-only) so keyboard + screen readers get native radio/checkbox semantics (APG radio group)
    const row = (type, name, val, label, delta, on) => `
      <label class="group/r relative flex min-h-12 cursor-pointer items-center gap-3 rounded-xl px-3.5 py-2 ring-1 ring-warm-sand transition active:scale-[.99] has-[:checked]:bg-amber-50 has-[:checked]:ring-2 has-[:checked]:ring-coffee-bean has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-coffee-bean">
        <input type="${type}" name="${name}" value="${val}" ${on ? 'checked' : ''} class="peer sr-only">
        <span class="grid size-6 shrink-0 place-items-center rounded-full border-2 border-field-line text-transparent transition peer-checked:border-coffee-bean peer-checked:bg-coffee-bean peer-checked:text-amber-50">${CHECK}</span>
        <span class="min-w-0 flex-1 text-[15px] font-medium leading-snug">${esc(label)}</span>
        ${delta ? `<span class="num shrink-0 text-sm font-semibold text-warm-gray">+${rp(delta)}</span>` : ''}
      </label>`;
    const desc = sh.d.desc ? `<p class="mb-5 text-sm leading-relaxed text-warm-gray">${esc(sh.d.desc)}</p>` : '';
    $('#os-groups').innerHTML = desc + `<div class="space-y-6">` + sh.groups.map((g) => {
        const single = g.selection === 'single', nm = `og-${g.id}`;
        const meta = `${g.required ? 'Wajib' : 'Opsional'}${single ? '' : ' · pilih banyak'}`;
        return `<fieldset class="min-w-0" data-group="${g.id}">
          <legend class="mb-2.5 flex w-full items-center justify-between gap-3"><span class="text-base font-bold">${esc(g.name)}</span>
            <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold ${g.required ? 'bg-coffee-bean text-amber-50' : 'bg-sage-mist text-mauve-bark'}">${meta}</span></legend>
          <div class="space-y-2">
          ${single && !g.required ? row('radio', nm, '', 'Tanpa ' + g.name.toLowerCase(), 0, true) : ''}
          ${g.options.map((o) => row(single ? 'radio' : 'checkbox', nm, o.id, o.name, o.delta, false)).join('')}
          </div></fieldset>`;
    }).join('') + `</div>`;
}
function syncSheet() {
    const unit = sh.base + shPicked().reduce((a, [, o]) => a + o.delta, 0), miss = shMissing(), btn = $('#os-add');
    $('#os-n').textContent = sh.qty;
    const blocked = sh.loading || !sh.groups.length;
    btn.disabled = sh.closed || blocked || !!miss;
    if (sh.closed || blocked || miss) { // the disabled button says what is missing
        btn.textContent = sh.closed ? 'Toko tutup' : sh.loading ? 'Memuat…' : !sh.groups.length ? 'Tidak tersedia' : `Pilih ${miss.name} dulu`;
        return;
    }
    if (!btn.querySelector('[data-amount]')) btn.innerHTML = 'Tambah · <span class="num" data-amount></span>';
    tweenText(btn.querySelector('[data-amount]'), unit * sh.qty, rp);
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
    openDialog(modal);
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
    let html = '';
    Object.entries(cart).forEach(([key, it]) => {
        total += it.price * it.qty; count += it.qty; byTenant[it.tenant] = 1;
        html += `
          <div class="flex items-start gap-3 py-3.5">
            <div class="min-w-0 flex-1">
              <p class="font-semibold leading-snug">${esc(it.name)}</p>
              ${it.label ? `<p class="mt-0.5 text-xs leading-snug text-warm-gray" data-line-options>${esc(it.label)}</p>` : ''}
              <p class="mt-0.5 text-xs text-warm-gray">${esc(it.tenant)} · <span class="num">${rp(it.price)}</span></p>
              <p class="num mt-1 text-sm font-bold">${rp(it.price * it.qty)}</p>
            </div>
            <div class="flex shrink-0 items-center rounded-full bg-sage-mist p-0.5">
              <button type="button" data-k="${key}" data-d="-1" class="grid size-10 place-items-center rounded-full text-lg font-bold hover:bg-white/70" aria-label="Kurangi ${esc(it.name)}">−</button>
              <span class="num min-w-6 text-center text-sm font-bold" aria-label="Jumlah">${it.qty}</span>
              <button type="button" data-k="${key}" data-d="1" class="grid size-10 place-items-center rounded-full bg-coffee-bean text-lg font-bold text-amber-50" aria-label="Tambah ${esc(it.name)}">+</button>
            </div>
          </div>`;
    });
    $$('[data-cart-items]').forEach((list) => {
        list.innerHTML = html;
        $$('button[data-k]', list).forEach((b) => b.addEventListener('click', () => change(b.dataset.k, +b.dataset.d)));
    });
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
    $$('[data-cart-count]').forEach((el) => { el.textContent = count; });
    $$('[data-cart-total]').forEach((el) => { el.textContent = rp(total); });
    $('#cart-bar').classList.toggle('hidden', count === 0);
    if (count === 0 && cartSheet.open) cartSheet.close(); // last item removed inside the sheet
    // toko yang tutup setelah item masuk keranjang: jelaskan dan blokir checkout (server juga menolak)
    const closedShops = [...new Set(Object.values(cart).filter((i) => i.closed).map((i) => i.tenant))];
    const blocked = closedShops.length > 0 || Object.values(cart).some((i) => i.pending);
    $$('[data-cart-note]').forEach((el) => { el.textContent = closedShops.length ? `Toko ${closedShops.join(', ')} sedang tutup. Hapus item toko itu dari keranjang untuk checkout.` : ''; });
    $$('[data-checkout]').forEach((b) => { b.disabled = blocked || checkingOut; });
    $$('[data-cart-empty]').forEach((el) => el.classList.toggle('hidden', count > 0));
    $$('[data-cart-foot]').forEach((el) => el.classList.toggle('hidden', count === 0));
    try { sessionStorage.setItem('njajan-cart', JSON.stringify(cart)); } catch (e) {}
    syncModal();
}

// phone cart sheet: the bar opens it; the desktop aside needs no toggle
const cartSheet = $('#cart-sheet');
$('#cart-open').addEventListener('click', () => openDialog(cartSheet));
cartSheet.addEventListener('sheet:open', () => openDialog(cartSheet)); // swipe-up on the bar (sheet.js)
$('#cs-close').addEventListener('click', () => cartSheet.close());
cartSheet.addEventListener('click', (e) => { if (e.target === cartSheet) cartSheet.close(); });
matchMedia('(min-width: 1024px)').addEventListener('change', (e) => { if (e.matches && cartSheet.open) cartSheet.close(); });

let checkingOut = false;
$$('[data-checkout]').forEach((btn) => btn.addEventListener('click', async () => {
    const errs = $$('[data-cart-error]');
    errs.forEach((e) => e.classList.add('hidden')); checkingOut = true; render();
    $$('[data-checkout]').forEach((b) => { b.textContent = 'Memproses…'; });
    try {
        const res = await fetch(@json(route('checkout')), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
                       'X-CSRF-TOKEN': $('meta[name="csrf-token"]').content, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ items: Object.values(cart).map((i) => ({ product_type: i.type, id: i.id, qty: i.qty, ...(i.ids ? { options: i.ids } : {}) })) }),
        });
        const r = await res.json();
        if (!r.success && !r.redirect_url) throw new Error(r.message || 'Terjadi kesalahan');
        // online: success or 502 both land on the pay page (the orders exist; it opens Snap or offers "Bayar sekarang")
        try { sessionStorage.removeItem('njajan-cart'); } catch (e) {}
        window.location.href = r.redirect_url || @json(route('pesanan'));
    } catch (e) {
        errs.forEach((el) => { el.textContent = 'Gagal: ' + e.message; el.classList.remove('hidden'); });
        checkingOut = false; render();
        $$('[data-checkout]').forEach((b) => { b.textContent = 'Checkout'; });
    }
}));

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
