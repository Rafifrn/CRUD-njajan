{{-- Kasir walk-in POS. Lifted from design/walkin-pos.html. Cart/kembalian in Alpine are display-only;
     the server recomputes prices, total and change in WalkInOrderService. --}}
<div>
@if (! $this->tenant->isOpenNow())
    <div class="max-w-xl mx-auto card p-8 text-center space-y-4" role="alert" data-kasir-closed>
        <div class="mx-auto w-16 h-16 rounded-full bg-red-100 text-red-800 grid place-items-center"><x-icon name="store" class="w-8 h-8" /></div>
        <h1 class="page-title">Toko sedang tutup</h1>
        <p class="text-warm-gray">Kasir walk-in hanya bisa dipakai saat toko buka{{ $this->tenant->is_temporarily_closed ? '. Toko kamu sedang ditutup sementara.' : ($this->tenant->hasHours() ? '. Jam buka toko kamu '.$this->tenant->hhmm($this->tenant->opens_at).'–'.$this->tenant->hhmm($this->tenant->closes_at).' WIB.' : '.') }}</p>
        <div class="grid gap-2">
            <a href="{{ route('tenant.toko') }}" class="btn btn-primary min-h-11">Buka Pengaturan Toko</a>
            <a href="{{ route('tenant.orders.page') }}" class="btn btn-outline min-h-11">Lihat antrian</a>
        </div>
    </div>
@else
<div x-data="{
        items: @js($this->products),
        q: '', cat: 'Semua', cart: [], cust: '', phone: '', showPhone: false,
        method: 'cash', cash: 0, qrisOk: false, sheet: false, confirm: false, toast: '',
        get shown() { return this.items.filter(p => (this.cat === 'Semua' || p.cat === this.cat) && p.name.toLowerCase().includes(this.q.toLowerCase())) },
        get cats() { return ['Semua', ...['Makanan', 'Jajanan', 'Minuman'].filter(c => this.items.some(p => p.cat === c))] },
        qty(p) { return this.cart.filter(l => l.pk === p.key).reduce((a, l) => a + l.qty, 0) },
        tap(p) { if (!p.available) return; p.groups.length ? this.openOpts(p) : this.add(p) },
        add(p) {
            if (!p.available) return;
            const l = this.cart.find(l => l.key === p.key);
            if (l) { if (l.qty < 99) l.qty++ } else this.cart.push({ key: p.key, pk: p.key, type: p.type, id: p.id, name: p.name, price: p.price, qty: 1, ids: [], label: '' });
            this.pop(this.$refs.count); this.pop(this.$refs.countBar);
        },
        // ---- options sheet (display-only prices; the server re-prices from the DB) ----
        opt: null,
        openOpts(p) { const sel = {}; p.groups.forEach(g => sel[g.id] = []); this.opt = { p, sel, qty: 1 } },
        closeOpts() { this.opt = null },
        pick(g, id) {
            const s = this.opt.sel;
            if (g.selection === 'single') s[g.id] = id ? [id] : [];
            else s[g.id] = s[g.id].includes(id) ? s[g.id].filter(x => x !== id) : [...s[g.id], id];
        },
        get optPicked() { return this.opt ? this.opt.p.groups.flatMap(g => this.opt.sel[g.id].map(id => [g, g.options.find(o => o.id === id)])) : [] },
        get optMissing() { return this.opt?.p.groups.find(g => g.required && !this.opt.sel[g.id].length) },
        get optUnit() { return this.opt ? this.opt.p.price + this.optPicked.reduce((a, [, o]) => a + o.delta, 0) : 0 },
        get optLabel() { const by = new Map(); this.optPicked.forEach(([g, o]) => by.set(g.name, [...(by.get(g.name) || []), o.name])); return [...by].map(([g, os]) => g + ': ' + os.join(', ')).join(' · ') },
        addOpt() {
            if (this.optMissing) return;
            const p = this.opt.p, ids = this.optPicked.map(([, o]) => o.id).sort((a, b) => a - b), key = p.key + '|' + ids.join('.');
            const l = this.cart.find(l => l.key === key);
            if (l) l.qty = Math.min(99, l.qty + this.opt.qty);
            else this.cart.push({ key, pk: p.key, type: p.type, id: p.id, name: p.name, price: this.optUnit, qty: this.opt.qty, ids, label: this.optLabel });
            this.closeOpts(); this.pop(this.$refs.count); this.pop(this.$refs.countBar);
        },
        inc(l) { if (l.qty < 99) l.qty++ },
        dec(l) { if (l.qty > 1) l.qty--; else { this.cart = this.cart.filter(x => x !== l); this.flash(l.name + ' dihapus dari pesanan.') } },
        clearCart() { if (confirm('Kosongkan semua item?')) this.cart = [] },
        get total() { return this.cart.reduce((a, l) => a + l.price * l.qty, 0) },
        get count() { return this.cart.reduce((a, l) => a + l.qty, 0) },
        get quick() { const t = this.total, out = new Set(); for (const d of [10000, 20000, 50000, 100000]) { const v = Math.ceil(t / d) * d; if (v > t) out.add(v) } return [...out].sort((a, b) => a - b).slice(0, 3) },
        get canPay() { return !!this.cart.length && (this.method === 'cash' ? this.cash >= this.total : this.qrisOk) },
        get payLabel() {
            if (!this.cart.length) return 'Pilih menu dulu';
            if (this.method === 'cash' && this.cash < this.total) return this.cash ? 'Uang kurang' : 'Isi uang diterima';
            if (this.method === 'qris_static' && !this.qrisOk) return 'Centang konfirmasi QRIS';
            return 'Bayar ' + this.rp(this.total);
        },
        setCash(v) { this.cash = Math.min(parseInt(String(v).replace(/\D/g, '')) || 0, 100000000) },
        submit() {
            this.$wire.cart = this.cart.map(l => ({ type: l.type, id: l.id, qty: l.qty, options: l.ids || [] }));
            this.$wire.customerName = this.cust;
            this.$wire.customerPhone = this.phone;
            this.$wire.method = this.method;
            this.$wire.cashReceived = this.method === 'cash' ? this.cash : null;
            this.$wire.qrisConfirmed = this.qrisOk;
            this.confirm = false;
            this.$wire.pay();
        },
        reset() { this.cart = []; this.cust = ''; this.phone = ''; this.showPhone = false; this.cash = 0; this.qrisOk = false; this.method = 'cash'; this.sheet = false },
        pop(el) { if (!el) return; el.classList.remove('kasir-pop'); void el.offsetWidth; el.classList.add('kasir-pop') },
        flash(t) { this.toast = t; clearTimeout(this._t); this._t = setTimeout(() => this.toast = '', 4000) },
        rp(n) { return 'Rp' + Math.round(n).toLocaleString('id-ID') },
     }"
     x-on:kasir-reset.window="reset()">

    <div class="flex flex-wrap items-center gap-2 mb-4">
        <h1 class="page-title mr-auto">Kasir · Pesanan Walk-in</h1>
        <a href="{{ route('tenant.orders.page') }}" class="btn btn-sm btn-outline min-h-11">Lihat antrian</a>
    </div>

    <div class="lg:grid lg:grid-cols-[1fr_380px] gap-6 items-start">
        {{-- Item picker --}}
        <section aria-label="Pilih menu" class="pb-28 lg:pb-0">
            <div class="space-y-2 mb-3">
                <label class="relative block"><span class="sr-only">Cari menu</span>
                    <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-5 h-5 text-warm-gray" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input type="search" x-model="q" class="field w-full pl-10 py-2.5" placeholder="Cari menu…">
                </label>
                <div class="flex gap-2 overflow-x-auto no-scrollbar pb-1" role="group" aria-label="Kategori">
                    <template x-for="c in cats" :key="c">
                        <button type="button" class="chip" :class="cat === c ? 'chip-on' : 'chip-off'" :aria-pressed="cat === c" @click="cat = c" x-text="c"></button>
                    </template>
                </div>
            </div>

            <ul class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3">
                <template x-for="p in shown" :key="p.key">
                    <li>
                        <button type="button"
                                class="relative w-full h-full min-h-[132px] text-left card p-3 flex flex-col gap-1 transition active:scale-[.97] disabled:active:scale-100 disabled:cursor-not-allowed"
                                :class="qty(p) ? 'ring-2 ring-coffee-bean border-coffee-bean bg-amber-50/60' : 'hover:border-mauve-bark'"
                                :disabled="!p.available" @click="tap(p)"
                                :aria-label="p.name + ', ' + rp(p.price) + (p.available ? (qty(p) ? ', ' + qty(p) + ' di keranjang. Ketuk untuk tambah satu' : (p.groups.length ? '. Ketuk untuk pilih opsi' : '. Ketuk untuk tambah')) : ', habis') + (p.calories === null ? '' : ', ' + p.calories + ' kkal')">
                            <template x-if="p.img"><img :src="p.img" alt="" loading="lazy" class="w-14 h-14 rounded-lg object-cover" :class="!p.available && 'grayscale opacity-40'"></template>
                            <template x-if="!p.img"><span class="w-14 h-14 rounded-lg bg-sage-mist grid place-items-center text-xl font-bold text-mauve-bark" aria-hidden="true" x-text="p.name.charAt(0)"></span></template>
                            <span class="font-semibold leading-snug mt-1" :class="!p.available && 'text-warm-gray'" x-text="p.name"></span>
                            <span class="mt-auto font-bold num" :class="!p.available && 'text-warm-gray line-through'" x-text="rp(p.price)"></span>
                            <span class="text-xs text-warm-gray num" x-text="(p.calories === null ? '— kkal' : p.calories + ' kkal') + (p.groups.length ? ' · opsi' : '')"></span>
                            <span x-show="qty(p)" class="absolute top-2 right-2 min-w-8 h-8 px-2 grid place-items-center rounded-full bg-coffee-bean text-amber-50 font-bold num" x-text="qty(p)"></span>
                            <span x-show="!p.available" class="absolute top-2 right-2 badge bg-gray-100 text-warm-gray">Habis</span>
                        </button>
                    </li>
                </template>
            </ul>
            <p x-show="!items.length" class="card p-8 text-center text-warm-gray">Belum ada menu. Tambahkan dulu di halaman <a href="{{ route('tenant.products') }}" class="font-bold underline">Produk</a>.</p>
            <p x-show="items.length && !shown.length" x-cloak class="card p-8 text-center text-warm-gray mt-2">Menu “<span x-text="q"></span>” tidak ada.</p>
        </section>

        {{-- Cart / payment: sticky column on lg+, full-screen sheet on phone --}}
        <aside class="lg:sticky lg:top-28 lg:flex card flex-col overflow-hidden lg:max-h-[calc(100vh-8rem)]"
               :class="sheet ? 'fixed inset-0 z-[55] flex rounded-none' : 'hidden'"
               aria-label="Keranjang & pembayaran" @keydown.escape="sheet = false">
            <div class="flex items-center gap-2 px-4 py-3 border-b border-warm-sand/60">
                <button type="button" class="lg:hidden grid place-items-center w-11 h-11 -ml-2 rounded-lg hover:bg-sage-mist" @click="sheet = false" aria-label="Kembali ke menu">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <h2 class="text-lg font-bold mr-auto">Pesanan <span x-ref="count" class="inline-block text-warm-gray font-semibold num" x-text="'(' + count + ' item)'"></span></h2>
                <button type="button" x-show="cart.length" class="btn btn-sm min-h-11 text-red-700 hover:bg-red-50 px-3" @click="clearCart()">Kosongkan</button>
            </div>

            <div class="flex-1 min-h-0 overflow-y-auto">
                <div x-show="!cart.length" class="p-8 text-center text-warm-gray">
                    <div class="mx-auto w-16 h-16 rounded-full bg-sage-mist grid place-items-center"><x-icon name="receipt" class="w-8 h-8 text-mauve-bark" /></div>
                    <p class="font-semibold text-forest-shadow mt-3">Belum ada item</p>
                    <p class="text-sm mt-1">Ketuk menu untuk menambahkan.</p>
                </div>

                <ul x-show="cart.length" x-cloak class="divide-y divide-warm-sand/40" aria-live="polite">
                    <template x-for="l in cart" :key="l.key">
                        <li class="px-4 py-2.5 flex items-center gap-3">
                            <div class="flex-1 min-w-0"><p class="font-semibold truncate" x-text="l.name"></p><p x-show="l.label" class="text-xs text-warm-gray" x-text="l.label" data-line-options></p><p class="text-sm text-warm-gray num" x-text="rp(l.price) + ' × ' + l.qty + ' = ' + rp(l.price * l.qty)"></p></div>
                            <div class="flex items-center rounded-xl border border-field-line" role="group" :aria-label="'Jumlah ' + l.name">
                                <button type="button" class="grid place-items-center w-11 h-11 rounded-l-xl hover:bg-sage-mist" :class="l.qty === 1 && 'text-red-700'" @click="dec(l)" :aria-label="l.qty === 1 ? 'Hapus ' + l.name : 'Kurangi ' + l.name">
                                    <svg x-show="l.qty > 1" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg>
                                    <svg x-show="l.qty === 1" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/></svg>
                                </button>
                                <span class="w-8 text-center font-bold num" x-text="l.qty"></span>
                                <button type="button" class="grid place-items-center w-11 h-11 rounded-r-xl hover:bg-sage-mist disabled:opacity-40" :disabled="l.qty >= 99" @click="inc(l)" :aria-label="'Tambah ' + l.name">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                                </button>
                            </div>
                        </li>
                    </template>
                </ul>

                <div x-show="cart.length" x-cloak class="px-4 py-4 space-y-4 border-t border-warm-sand/60 bg-cream-canvas/60">
                    <div>
                        <label for="kasir-cust" class="label">Nama pelanggan <span class="font-normal text-warm-gray">(opsional)</span></label>
                        <input id="kasir-cust" x-model="cust" maxlength="50" class="field w-full @error('customerName') field-error @enderror" placeholder="Untuk dipanggil saat pesanan siap" autocomplete="off">
                        <p class="text-xs text-warm-gray mt-1">Kosongkan untuk label otomatis “Walk-in #N”.</p>
                        @error('customerName')<p class="err">{{ $message }}</p>@enderror
                        <button type="button" x-show="!showPhone" class="text-sm font-semibold text-mauve-bark underline underline-offset-2 min-h-11" @click="showPhone = true">+ Tambah no. HP</button>
                        <div x-show="showPhone" class="mt-2">
                            <label for="kasir-hp" class="label">No. HP <span class="font-normal text-warm-gray">(opsional)</span></label>
                            <input id="kasir-hp" x-model="phone" type="tel" inputmode="tel" maxlength="16" class="field w-full @error('customerPhone') field-error @enderror" placeholder="08xx-xxxx-xxxx" @error('customerPhone') aria-invalid="true" aria-describedby="kasir-hp-err" @enderror>
                            <p class="text-xs text-warm-gray mt-1">Hanya untuk menghubungi pelanggan. Tidak membuat akun.</p>
                            @error('customerPhone')<p id="kasir-hp-err" class="err">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <fieldset>
                        <legend class="label">Metode bayar</legend>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (['cash' => 'Tunai', 'qris_static' => 'QRIS'] as $value => $label)
                                <label>
                                    <input type="radio" name="kasir-method" value="{{ $value }}" x-model="method" class="peer sr-only">
                                    <span class="flex items-center justify-center gap-2 min-h-14 rounded-xl border-2 border-field-line bg-white font-bold peer-checked:border-coffee-bean peer-checked:bg-coffee-bean peer-checked:text-amber-50 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2">{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    <div x-show="method === 'cash'">
                        <label for="kasir-cash" class="label">Uang diterima</label>
                        <div class="relative @error('cashReceived') kasir-shake @enderror">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 font-bold text-warm-gray">Rp</span>
                            <input id="kasir-cash" inputmode="numeric" autocomplete="off"
                                   :value="cash ? cash.toLocaleString('id-ID') : ''"
                                   @input="setCash($event.target.value); $event.target.value = cash ? cash.toLocaleString('id-ID') : ''"
                                   class="field w-full pl-11 text-2xl font-bold num @error('cashReceived') field-error @enderror" :class="cash && cash < total && 'field-error'"
                                   placeholder="0" aria-describedby="kasir-cash-msg">
                        </div>
                        <div class="grid grid-cols-4 gap-2 mt-2" role="group" aria-label="Nominal cepat">
                            <button type="button" class="chip chip-off justify-center px-1" @click="cash = total">Uang pas</button>
                            <template x-for="d in quick" :key="d"><button type="button" class="chip chip-off justify-center px-1 num" @click="cash = d" :aria-label="rp(d)" x-text="d.toLocaleString('id-ID')"></button></template>
                        </div>
                        <div id="kasir-cash-msg" class="mt-3" aria-live="polite">
                            <p x-show="cash && cash < total" class="err text-base kasir-shake">Uang kurang <b class="num" x-text="rp(total - cash)"></b></p>
                            <div x-show="cash >= total && total > 0" class="flex items-center justify-between rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3"><span class="font-semibold text-emerald-900">Kembalian</span><span class="text-2xl font-bold text-emerald-900 num" x-text="rp(cash - total)"></span></div>
                            @error('cashReceived')<p class="err text-base">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div x-show="method === 'qris_static'" x-cloak class="rounded-xl border border-warm-sand bg-white p-4 space-y-3">
                        <p class="text-sm">Minta pelanggan scan <b>QRIS toko</b> dan bayar <b class="num" x-text="rp(total)"></b>.</p>
                        <label class="flex items-start gap-3 min-h-11 cursor-pointer"><input type="checkbox" x-model="qrisOk" class="mt-1 w-6 h-6 accent-coffee-bean shrink-0"><span class="font-semibold">Saya sudah cek: dana <span class="num" x-text="rp(total)"></span> sudah masuk</span></label>
                        @error('qrisConfirmed')<p class="err">{{ $message }}</p>@enderror
                    </div>

                    @php $cartErrors = collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'cart'))->flatten()->unique(); @endphp
                    @if ($cartErrors->isNotEmpty() || $errors->has('pay') || $errors->has('method'))
                        <div role="alert" class="rounded-xl bg-red-50 border border-red-200 p-3 text-sm text-red-900 kasir-shake">
                            <p class="font-bold">Pesanan belum tersimpan.</p>
                            @foreach ($cartErrors->merge($errors->get('pay'))->merge($errors->get('method')) as $msg)<p>{{ $msg }}</p>@endforeach
                        </div>
                    @endif
                </div>
            </div>

            <div class="border-t border-warm-sand/60 px-4 py-3 bg-white space-y-2">
                <div class="flex items-baseline justify-between"><span class="font-semibold">Total</span><span class="text-3xl font-bold num" x-text="rp(total)"></span></div>
                <p x-show="method === 'cash' && cash >= total && cart.length" class="flex justify-between text-sm font-semibold text-emerald-900"><span>Kembalian <span class="font-normal text-warm-gray num" x-text="'(tunai ' + rp(cash) + ')'"></span></span><span class="num" x-text="rp(cash - total)"></span></p>
                <button type="button" class="btn btn-primary w-full min-h-14 text-lg font-bold" :disabled="!canPay" @click="confirm = true" x-text="payLabel" wire:loading.attr="disabled" wire:target="pay"></button>
            </div>
        </aside>
    </div>

    {{-- Phone bottom bar --}}
    <div x-show="!sheet" class="lg:hidden fixed bottom-0 inset-x-0 z-30 p-3 bg-white border-t border-warm-sand/60 shadow-[0_-4px_16px_rgba(40,26,21,.08)]">
        <button type="button" class="btn btn-dark w-full min-h-14 justify-between rounded-xl" :disabled="!cart.length" @click="sheet = true">
            <span class="flex items-center gap-2"><span x-ref="countBar" class="min-w-7 h-7 px-1.5 grid place-items-center rounded-full bg-lime-glow text-coffee-bean font-bold num" x-text="count"></span>item</span>
            <span class="font-bold num text-lg" x-text="rp(total)"></span>
            <span class="font-bold">Bayar ›</span>
        </button>
    </div>

    {{-- Options sheet --}}
    <div x-show="opt" x-cloak class="fixed inset-0 z-[62] grid place-items-end sm:place-items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="kopt-t" @keydown.escape.window="closeOpts()">
        <div class="absolute inset-0 bg-coffee-bean/60" @click="closeOpts()"></div>
        <div class="sheet-in relative bg-white w-full sm:max-w-md max-h-[92dvh] flex flex-col rounded-t-2xl sm:rounded-2xl overflow-hidden" x-trap.noscroll="!!opt">
            <div class="shrink-0 flex items-start gap-3 p-4 pr-3 border-b border-warm-sand/60">
                <div class="flex-1 min-w-0">
                    <h2 id="kopt-t" class="text-xl leading-snug" x-text="opt?.p.name"></h2>
                    <p class="text-sm font-semibold text-mauve-bark num" x-text="opt && (opt.p.calories === null ? '— kkal' : opt.p.calories + ' kkal') + ' · ' + rp(opt.p.price)"></p>
                </div>
                <button type="button" class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist" @click="closeOpts()" aria-label="Tutup"><x-icon name="x" /></button>
            </div>
            <div class="flex-1 min-h-0 overflow-y-auto p-4 space-y-5">
                <template x-for="g in (opt ? opt.p.groups : [])" :key="g.id">
                    <fieldset class="space-y-1.5">
                        <legend class="mb-1.5 w-full"><span class="font-bold" x-text="g.name"></span> <span class="ml-2 text-xs font-semibold" :class="g.required ? 'text-red-800' : 'text-warm-gray'" x-text="(g.required ? 'Wajib' : 'Opsional') + ' · ' + (g.selection === 'single' ? 'Pilih satu' : 'Boleh banyak')"></span></legend>
                        <template x-if="g.selection === 'single' && !g.required">
                            <label class="flex items-center gap-3 min-h-11 rounded-lg border border-field-line px-3 py-2 cursor-pointer has-[:checked]:border-coffee-bean has-[:checked]:bg-amber-50 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-coffee-bean">
                                <input type="radio" :name="'kog' + g.id" class="w-5 h-5 accent-coffee-bean shrink-0" :checked="!opt.sel[g.id].length" @change="pick(g, 0)">
                                <span class="flex-1" x-text="'Tanpa ' + g.name.toLowerCase()"></span>
                            </label>
                        </template>
                        <template x-for="o in g.options" :key="o.id">
                            <label class="flex items-center gap-3 min-h-11 rounded-lg border border-field-line px-3 py-2 cursor-pointer has-[:checked]:border-coffee-bean has-[:checked]:bg-amber-50 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-coffee-bean">
                                <input :type="g.selection === 'single' ? 'radio' : 'checkbox'" :name="'kog' + g.id" class="w-5 h-5 accent-coffee-bean shrink-0" :checked="opt.sel[g.id].includes(o.id)" @change="pick(g, o.id)">
                                <span class="flex-1" x-text="o.name"></span>
                                <span class="text-sm font-semibold num text-warm-gray" x-text="o.delta ? '+' + rp(o.delta) : 'Gratis'"></span>
                            </label>
                        </template>
                    </fieldset>
                </template>
            </div>
            <div class="shrink-0 border-t border-warm-sand/60 p-4 space-y-3 pb-[max(1rem,env(safe-area-inset-bottom))]">
                <div class="flex items-center justify-between gap-3">
                    <div class="flex items-center gap-3" role="group" aria-label="Jumlah">
                        <button type="button" class="w-11 h-11 rounded-full bg-sage-mist font-bold text-lg" aria-label="Kurangi jumlah" @click="opt.qty = Math.max(1, opt.qty - 1)">−</button>
                        <span class="font-bold min-w-6 text-center text-lg num" x-text="opt?.qty"></span>
                        <button type="button" class="w-11 h-11 rounded-full bg-coffee-bean text-amber-50 font-bold text-lg" aria-label="Tambah jumlah" @click="opt.qty = Math.min(99, opt.qty + 1)">+</button>
                    </div>
                    <p class="text-right"><span class="block text-xs text-warm-gray">Total</span><span class="font-bold text-xl num" aria-live="polite" x-text="rp(optUnit * (opt?.qty || 0))"></span></p>
                </div>
                <button type="button" class="btn btn-primary w-full min-h-14 font-bold" :disabled="!!optMissing" @click="addOpt()" x-text="!opt ? '' : optMissing ? 'Pilih ' + optMissing.name + ' dulu' : 'Tambah ke pesanan — ' + rp(optUnit * opt.qty)"></button>
            </div>
        </div>
    </div>

    {{-- Confirm --}}
    <div x-show="confirm" x-cloak class="fixed inset-0 z-[60] grid place-items-end sm:place-items-center sm:p-4" role="alertdialog" aria-modal="true" aria-labelledby="kasir-cf-t" @keydown.escape.window="confirm = false">
        <div class="absolute inset-0 bg-coffee-bean/60" @click="confirm = false"></div>
        <div class="relative bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-6" x-trap.noscroll="confirm">
            <h2 id="kasir-cf-t" class="text-xl">Konfirmasi pembayaran</h2>
            <dl class="mt-4 space-y-2 text-base">
                <div class="flex justify-between"><dt class="text-warm-gray">Pelanggan</dt><dd class="font-semibold" x-text="cust || 'Walk-in (otomatis)'"></dd></div>
                <div class="flex justify-between"><dt class="text-warm-gray">Item</dt><dd class="font-semibold num" x-text="count + ' item'"></dd></div>
                <div class="flex justify-between"><dt class="text-warm-gray">Metode</dt><dd class="font-semibold" x-text="method === 'cash' ? 'Tunai' : 'QRIS'"></dd></div>
                <div class="flex justify-between text-xl pt-2 border-t border-warm-sand/60"><dt class="font-bold">Total</dt><dd class="font-bold num" x-text="rp(total)"></dd></div>
                <template x-if="method === 'cash'">
                    <div class="space-y-2">
                        <div class="flex justify-between"><dt class="text-warm-gray">Uang diterima</dt><dd class="font-semibold num" x-text="rp(cash)"></dd></div>
                        <div class="flex justify-between rounded-xl bg-emerald-50 px-3 py-2 text-xl"><dt class="font-bold text-emerald-900">Kembalian</dt><dd class="font-bold text-emerald-900 num" x-text="rp(cash - total)"></dd></div>
                    </div>
                </template>
            </dl>
            <div class="grid grid-cols-2 gap-2 mt-6">
                <button type="button" class="btn btn-soft min-h-14" @click="confirm = false">Periksa lagi</button>
                <button type="button" class="btn btn-dark min-h-14 font-bold" @click="submit()" wire:loading.attr="disabled" wire:target="pay">Ya, sudah dibayar</button>
            </div>
        </div>
    </div>

    {{-- Saving overlay (double-submit guard is server-side; this is feedback only) --}}
    <div wire:loading.flex wire:target="pay" class="fixed inset-0 z-[65] items-center justify-center bg-cream-canvas/70" role="status">
        <p class="card px-6 py-4 font-semibold">Menyimpan pesanan…</p>
    </div>

    {{-- Success --}}
    @if ($order = $this->lastOrder)
        <div class="fixed inset-0 z-[70] bg-cream-canvas overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="kasir-ok-t">
            <div class="max-w-md mx-auto px-4 py-8 text-center">
                <div class="mx-auto w-20 h-20 rounded-full bg-emerald-700 text-white grid place-items-center kasir-pop" aria-hidden="true"><svg class="w-10 h-10" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></svg></div>
                <h2 id="kasir-ok-t" class="text-2xl mt-4">Pembayaran diterima</h2>
                @if ($order->queue_number)
                    <div class="mt-4 rounded-2xl bg-coffee-bean text-amber-50 py-4" data-queue-number role="status">
                        <p class="text-sm font-semibold uppercase tracking-wider text-amber-100/80">Nomor antrian</p>
                        <p class="text-7xl font-extrabold num leading-tight">No. {{ $order->queue_number }}</p>
                    </div>
                @endif
                <p class="text-warm-gray mt-1"><b class="text-forest-shadow">{{ $order->kode }}</b> · {{ $order->customer_label }} · masuk antrian sebagai <span class="badge bg-mauve-bark text-amber-50">Walk-in</span></p>
                @if ($order->payment?->method === 'cash')
                    <div class="card mt-6 p-5 bg-emerald-50 border-emerald-200">
                        <p class="text-sm font-bold uppercase tracking-wider text-emerald-900">Kembalian</p>
                        <p class="text-5xl font-bold text-emerald-900 num mt-1">Rp{{ number_format($order->payment->change_amount, 0, ',', '.') }}</p>
                        <p class="text-sm text-emerald-900 mt-1">Uang diterima <span class="num">Rp{{ number_format($order->payment->cash_received, 0, ',', '.') }}</span> · Total <span class="num">Rp{{ number_format($order->total, 0, ',', '.') }}</span></p>
                    </div>
                @else
                    <div class="card mt-6 p-5"><p class="text-sm text-warm-gray">Dibayar via QRIS</p><p class="text-4xl font-bold num">Rp{{ number_format($order->total, 0, ',', '.') }}</p></div>
                @endif
                <div class="grid gap-2 mt-6">
                    <button type="button" class="btn btn-dark min-h-14 text-lg font-bold" wire:click="newOrder" autofocus>Pesanan Baru</button>
                    <a href="{{ route('tenant.kasir.struk', $order->kode) }}" target="_blank" rel="noopener" class="btn btn-outline min-h-14"><x-icon name="receipt" /> Cetak Struk</a>
                </div>
                <p class="mt-6 text-sm text-warm-gray">Salah input? Pembatalan hanya bisa dilakukan admin (wajib isi alasan).</p>
            </div>
        </div>
    @endif

    <div x-show="toast" x-cloak x-transition class="fixed z-[80] bottom-24 lg:bottom-6 left-1/2 -translate-x-1/2 w-[calc(100%-2rem)] max-w-md rounded-xl bg-coffee-bean text-amber-50 px-4 py-3 shadow-xl text-sm" role="status" aria-live="polite" x-text="toast"></div>
</div>
@endif
</div>
