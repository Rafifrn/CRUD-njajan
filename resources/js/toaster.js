// Toaster for customer pages: the shadcn/ui "Sonner" look and behaviour, without React (shadcn deprecated Toast for Sonner).
// Also the single listener for order status: diffs every snapshot against what this tab has already seen
// (sessionStorage) and toasts only real changes, so reloads and page changes never repeat a toast.
// Snapshots come from the server-rendered boot data, from order-live.js (on /pesanan) or from the poll below (elsewhere).
import { leave } from './leave.js';
import { setDeadline } from './eta-countdown.js';

const EASE = 'cubic-bezier(.16, 1, .3, 1)'; // ease-out-expo
const MAX_VISIBLE = 3;
const GAP = 14;
const INTERVAL = 10000;
const STORE = 'njajan.orders';
const WAITING = ['menunggu_pembayaran', 'pending', 'diproses', 'selesai']; // keep polling while any order may still change or auto-complete (mirrors MyOrders::ACTIVE)
const RANK = { menunggu_pembayaran: -1, pending: 0, diproses: 1, selesai: 2, dibatalkan: 3 };
const ICONS = { // lucide paths
    default: '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 17.5v-11"/>',
    info: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    success: '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
    neutral: '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>',
    close: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
};
const PROGRESS = { menunggu_pembayaran: [0, 'Menunggu pembayaran'], pending: [33, 'Menunggu diproses'], diproses: [66, 'Sedang diproses'], selesai: [100, 'Siap diambil'], dibatalkan: [0, 'Dibatalkan'] }; // mirrors MyOrders::PROGRESS (PHP)
const FOR_STATUS = {
    pending: (o) => ({ variant: 'success', title: 'Pembayaran diterima', description: detail(o.tenant, o) }), // only after menunggu_pembayaran (RANK): an online order joined the line
    diproses: (o) => ({ variant: 'info', title: 'Pesanan sedang diproses', description: detail(o.tenant, o) }),
    selesai: (o) => ({ variant: 'success', title: 'Pesanan siap diambil', description: `Ambil di ${detail(o.tenant, o)}`, action: { label: 'Lihat', href: '/pesanan' }, duration: 8000 }),
    dibatalkan: (o) => ({ variant: 'neutral', title: 'Pesanan dibatalkan', description: detail(o.tenant, o) }),
};

const root = document.getElementById('toaster');
const list = root?.querySelector('ol');
const live = document.getElementById('live-status');
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const toasts = []; // newest first
let hovering = false;
let focused = false;

const detail = (tenant, o) => (o.queue_number ? `${tenant} · No. ${o.queue_number}` : tenant);
const svg = (paths, cls = '') => `<svg class="${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;

// the one announcer of the page (#live-status); toasts themselves are not live regions, so nothing is read twice
function announce(text) {
    if (!live) return;
    live.textContent = '';
    setTimeout(() => { live.textContent = text; }, 100); // re-set so identical messages are re-announced
}

const paused = () => hovering || focused || document.hidden;

function run(t) {
    if (t.running || !Number.isFinite(t.left)) return;
    t.running = true;
    t.started = performance.now();
    t.timer = setTimeout(() => dismiss(t), t.left);
}

function pause(t) {
    if (!t.running) return;
    t.running = false;
    clearTimeout(t.timer);
    t.left -= performance.now() - t.started;
}

function sync() {
    root.toggleAttribute('data-expanded', hovering || focused);
    toasts.forEach((t) => (paused() ? pause(t) : run(t)));
}

function layout() {
    let offset = 0;
    root.style.setProperty('--front-h', `${toasts[0]?.h ?? 0}px`);
    toasts.forEach((t, i) => {
        t.el.style.setProperty('--index', i);
        t.el.style.setProperty('--offset', `${offset}px`);
        t.el.dataset.front = i === 0;
        t.el.dataset.hidden = i >= MAX_VISIBLE;
        offset += t.h + GAP;
    });
}

function dismiss(t) {
    const i = toasts.indexOf(t);
    if (i < 0) return;
    toasts.splice(i, 1);
    clearTimeout(t.timer);
    t.el.inert = true;
    if (!toasts.length) { hovering = false; focused = false; root.removeAttribute('data-expanded'); }
    layout();
    const out = reduced.matches ? [{ opacity: 1 }, { opacity: 0 }] : [{ opacity: 1, translate: '0 0' }, { opacity: 0, translate: '0 8px' }];
    t.el.animate(out, { duration: 200, easing: EASE, fill: 'forwards' }).finished.then(() => t.el.remove(), () => t.el.remove());
}

function build(o) {
    const el = document.createElement('li');
    el.className = 'toast';
    el.dataset.variant = o.variant;
    el.innerHTML = `<span class="toast__icon">${svg(ICONS[o.variant])}</span><div class="toast__body"><p class="toast__title"></p><p class="toast__desc"></p></div><button type="button" class="toast__close" aria-label="Tutup notifikasi">${svg(ICONS.close)}</button>`;
    el.querySelector('.toast__title').textContent = o.title;
    const desc = el.querySelector('.toast__desc');
    if (o.description) desc.textContent = o.description; else desc.remove();
    // same-site paths only: a toast can never link off-site
    if (o.action?.label && /^\/(?!\/)/.test(o.action.href ?? '')) {
        const a = Object.assign(document.createElement('a'), { className: 'toast__action', href: o.action.href, textContent: o.action.label });
        el.querySelector('.toast__body').append(a);
    }
    return el;
}

function swipeable(t) {
    let x0 = null;
    t.el.addEventListener('pointerdown', (e) => {
        if (e.pointerType !== 'touch' || e.target.closest('a, button')) return;
        x0 = e.clientX;
        t.el.setPointerCapture(e.pointerId);
        t.el.dataset.swiping = '';
    });
    t.el.addEventListener('pointermove', (e) => { if (x0 !== null) t.el.style.setProperty('--swipe', `${e.clientX - x0}px`); });
    const end = (e) => {
        if (x0 === null) return;
        const dx = e.clientX - x0;
        x0 = null;
        delete t.el.dataset.swiping;
        if (Math.abs(dx) > 60) dismiss(t); else t.el.style.removeProperty('--swipe');
    };
    t.el.addEventListener('pointerup', end);
    t.el.addEventListener('pointercancel', end);
}

function toast(opts) {
    if (!root || !opts?.title) return null;
    const id = opts.id ?? `${opts.title}|${opts.description ?? ''}`;
    const existing = toasts.find((t) => t.id === id);
    if (existing) { // same id: keep the one on screen, give it a fresh timer
        pause(existing);
        existing.left = existing.duration;
        if (!paused()) run(existing);
        return id;
    }
    const variant = ICONS[opts.variant] && opts.variant !== 'close' ? opts.variant : 'default';
    const duration = opts.duration ?? 5000;
    const t = { id, duration, left: duration, running: false, el: build({ ...opts, variant }) };
    t.el.querySelector('.toast__close').addEventListener('click', () => dismiss(t));
    swipeable(t);

    t.el.style.setProperty('--index', 0);
    list.prepend(t.el);
    t.h = t.el.offsetHeight; // natural height, before it is clamped behind a newer toast
    t.el.style.setProperty('--h', `${t.h}px`);
    toasts.unshift(t);
    layout();
    t.el.animate(reduced.matches ? [{ opacity: 0 }, { opacity: 1 }] : [{ opacity: 0, translate: '0 16px' }, { opacity: 1, translate: '0 0' }], { duration: reduced.matches ? 200 : 400, easing: EASE });
    if (!paused()) run(t);
    announce([opts.title, opts.description].filter(Boolean).join('. ') + '.');
    return id;
}

// ---- order status: one diff for every source of snapshots ----
const read = () => { try { return JSON.parse(sessionStorage.getItem(STORE)) ?? {}; } catch { return {}; } };
const write = (v) => { try { sessionStorage.setItem(STORE, JSON.stringify(v)); } catch { /* storage blocked: worst case a toast repeats */ } };

// /home order cards: status colours come from data-status; the shadcn Progress slides to its new value (CSS transition,
// instant under reduced motion) and a ready order gets one soft pulse.
function paint(el, status, o) {
    const was = el.dataset.status;
    el.dataset.status = status;
    const bar = el.querySelector('[role="progressbar"]');
    const [value, text] = PROGRESS[status] ?? [0, ''];
    if (bar) {
        bar.setAttribute('aria-valuenow', value);
        bar.setAttribute('aria-valuetext', text);
        bar.firstElementChild.style.transform = `translateX(-${100 - value}%)`;
    }
    const eta = el.querySelector('[data-eta]'); // the countdown: the server sends the deadline (QueueEta), the browser only counts down; shown while diproses
    if (eta) setDeadline(eta, status === 'diproses' ? (o?.eta_deadline ?? null) : null, o?.now);
    if (was !== status && status === 'diproses') { // the strip is a carousel: the card that now has a countdown moves to the front, in view
        const li = el.closest('li');
        const ul = li?.parentElement;
        if (ul && ul.firstElementChild !== li) { ul.prepend(li); ul.scrollTo({ left: 0 }); }
    }
    if (was !== status && status === 'selesai' && !reduced.matches) {
        el.animate([{ boxShadow: '0 0 0 0 rgb(4 120 87 / .35)' }, { boxShadow: '0 0 0 14px rgb(4 120 87 / 0)' }], { duration: 700, easing: 'ease-out' });
    }
}

const ago = (iso) => {
    const m = Math.max(0, Math.floor((Date.now() - Date.parse(iso)) / 60000));
    return m < 1 ? 'Baru saja' : m < 60 ? `${m} mnt lalu` : m < 1440 ? `${Math.floor(m / 60)} jam lalu` : `${Math.floor(m / 1440)} hari lalu`;
};

// An order that is no longer in the poll has completed (it lives in Riwayat now): its /home card collapses away, no toast.
function retire(orders) {
    const ids = new Set(orders.map((o) => String(o.id)));
    for (const el of document.querySelectorAll('[data-live-order]:not([data-leaving])')) {
        if (ids.has(el.dataset.liveOrder)) continue;
        el.dataset.leaving = '';
        leave(el.closest('li') ?? el).then(() => {
            const box = document.querySelector('[data-active-orders]');
            if (!box || box.querySelector('[data-live-order]')) return;
            box.querySelector('ul')?.remove();
            const tpl = box.querySelector('template[data-active-empty-tpl]');
            tpl?.replaceWith(tpl.content.cloneNode(true));
        });
    }
}

function seen(orders, now) {
    retire(orders);
    const before = read();
    const after = {};
    for (const o of orders) {
        after[o.id] = o.status;
        document.querySelectorAll(`[data-live-order="${Number(o.id)}"]`).forEach((el) => paint(el, o.status, { ...o, now }));
        const prev = before[o.id];
        const make = FOR_STATUS[o.status];
        // unknown id = first sight: seed silently; only forward moves are news
        if (prev !== undefined && make && RANK[o.status] > RANK[prev]) {
            toast({ id: `order-${o.id}-${o.status}`, ...make(o) });
            // Chrome only allows vibrate after the user has interacted with the page; otherwise it is a silent no-op
            if (o.status === 'selesai' && navigator.userActivation?.hasBeenActive) navigator.vibrate?.(50);
        }
    }
    write(after);
}

const INTERVAL_MAX = 120000;

function poll(url) {
    let timer;
    let busy = false;
    let stopped = false;
    let fails = 0;
    const schedule = () => {
        clearTimeout(timer);
        if (!stopped && !document.hidden) timer = setTimeout(tick, Math.min(INTERVAL * 2 ** fails, INTERVAL_MAX));
    };
    async function tick() {
        if (busy || stopped) return;
        busy = true;
        try {
            const res = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', credentials: 'same-origin', redirect: 'manual' });
            // 401 = auth middleware answering an XHR, 419 = session expired, redirect = sent to /login: stop quietly
            if (res.status === 401 || res.status === 419 || res.type === 'opaqueredirect' || res.redirected) { stopped = true; return; }
            if (!res.ok) throw new Error(res.status);
            const { orders, now } = await res.json();
            fails = 0;
            seen(orders, now);
            if (!orders.some((o) => WAITING.includes(o.status))) stopped = true; // nothing left to wait for
        } catch { fails++; } finally { busy = false; schedule(); } // 5xx / offline: back off, keep the view
    }
    document.addEventListener('visibilitychange', () => (document.hidden ? clearTimeout(timer) : tick()));
    schedule();
}

if (root) {
    root.addEventListener('pointerenter', (e) => { if (e.pointerType === 'mouse') { hovering = true; sync(); } });
    root.addEventListener('pointerleave', () => { hovering = false; sync(); });
    root.addEventListener('focusin', () => { focused = true; sync(); });
    root.addEventListener('focusout', (e) => { if (!root.contains(e.relatedTarget)) { focused = false; sync(); } });
    root.addEventListener('keydown', (e) => {
        const mine = e.key === 'Escape' && toasts.find((t) => t.el.contains(document.activeElement));
        if (mine) dismiss(mine);
    });
    document.addEventListener('keydown', (e) => { if (e.altKey && e.code === 'KeyT') root.focus(); }); // Sonner's hotkey
    document.addEventListener('visibilitychange', sync);
    window.addEventListener('njajan:orders', (e) => seen(e.detail));
    window.njajanToast = toast;
    setInterval(() => document.querySelectorAll('time[data-ago]').forEach((t) => { t.textContent = ago(t.dateTime); }), 30000);

    const boot = JSON.parse(document.getElementById('toast-boot')?.textContent ?? '{}');
    const store = read();
    for (const t of boot.flash ?? []) {
        for (const s of t.seed ?? []) store[s.id] = s.status;
        toast(t);
    }
    write(store);
    if (boot.orders) seen(boot.orders, boot.now);
    // on /pesanan order-live.js already polls that page and emits njajan:orders: one poll source
    if (boot.poll && !document.querySelector('main[data-live]')) poll(boot.poll);
}
