// Live order status for customer pages (layouts/user, pages with @section('live')).
// Polls the page itself, swaps only the order cards whose server HTML changed (keeps scroll/focus),
// and animates the two moments customers wait for: Diproses and Siap diambil.
// It is this page's poll source: after every poll it emits `njajan:orders`, and toaster.js turns changes into toasts
// and the one screen-reader announcement (so nothing is announced twice).
import { animate } from 'motion/mini';
import { leave } from './leave.js';
import { setDeadline } from './eta-countdown.js';

const main = document.querySelector('main[data-live]');
const INTERVAL = 8000;
const EASE = [0.16, 1, 0.3, 1]; // ease-out-expo: confident arrival, no bounce
const STEP = { pending: 0, diproses: 1, selesai: 2 };
const ANIMATED = ['diproses', 'selesai'];
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const serverHtml = new WeakMap(); // card -> HTML as rendered by the server (animations add inline styles)

// The countdown ticks inside the card, so its text and deadline differ on every poll: compare cards without them,
// and hand the fresh deadline to the countdown that is already counting (it keeps its own if the two agree within 5 s).
const COUNTDOWN = '[data-eta-deadline]';
function plain(card) {
    const copy = card.cloneNode(true);
    copy.querySelectorAll(COUNTDOWN).forEach((el) => {
        ['data-eta-deadline', 'data-eta-now', 'aria-label'].forEach((a) => el.removeAttribute(a));
        const text = el.querySelector('[data-eta-text]');
        if (text) text.textContent = '';
    });
    return copy.outerHTML;
}
function resync(current, next) {
    const fresh = next.querySelector(COUNTDOWN);
    const mine = current.querySelector(COUNTDOWN);
    if (fresh && mine) setDeadline(mine, fresh.dataset.etaDeadline, fresh.dataset.etaNow);
}

const cardsIn = (root) => new Map([...root.querySelectorAll('[data-order-id]')].map((el) => [el.dataset.orderId, el]));

function emit() {
    const orders = [...cardsIn(main).values()].map((el) => ({ id: Number(el.dataset.orderId), status: el.dataset.status, kode: el.dataset.kode, queue_number: el.dataset.queue || null, tenant: el.dataset.tenant }));
    window.dispatchEvent(new CustomEvent('njajan:orders', { detail: orders }));
}

function play(card, from, to) {
    const label = card.querySelector('.order-step[data-state="current"] .order-step__label'); // the stepper is the one status indicator
    const head = card.querySelector('.order-card__head') ?? card;
    if (reduced.matches) {
        // no movement or scale: state is already swapped, only the colour eases in
        animate(head, { backgroundColor: [to === 'selesai' ? '#a7f3d0' : '#fde68a', getComputedStyle(head).backgroundColor] }, { duration: 0.4 });
        return;
    }
    if (label) animate(label, { opacity: [0, 1], transform: ['translateY(6px)', 'none'] }, { duration: 0.28, ease: EASE });

    const fill = card.querySelector('[data-steps-fill]');
    if (fill) animate(fill, { transform: [`scaleX(${(STEP[from] ?? 0) / 2})`, `scaleX(${STEP[to] / 2})`] }, { duration: 0.45, ease: EASE });

    const dot = card.querySelector('[data-step-dot]');
    if (dot) {
        animate(dot, { transform: ['scale(0.4)', 'scale(1)'] }, { duration: 0.45, ease: [0.34, 1.56, 0.64, 1], delay: 0.3 });
        if (to === 'diproses') dot.classList.add('is-pulsing');
    }

    if (to === 'selesai') {
        card.querySelectorAll('[data-check] path').forEach((path, i) =>
            animate(path, { strokeDashoffset: [1, 0] }, { duration: 0.4, ease: EASE, delay: 0.4 + i * 0.05 }));
        animate(card, { transform: ['scale(0.985)', 'none'] }, { duration: 0.45, ease: [0.34, 1.56, 0.64, 1] });
        animate(card, { boxShadow: ['0 0 0 0 rgb(4 120 87 / .35)', '0 0 0 14px rgb(4 120 87 / 0)'] }, { duration: 0.6, ease: 'ease-out' });
    }
}

function refocus(oldCard, newCard) {
    const href = oldCard.contains(document.activeElement) && document.activeElement.getAttribute('href');
    if (href) newCard.querySelector(`[href="${CSS.escape(href)}"]`)?.focus();
}

// A card missing from the server's page = the order completed (or was removed): collapse it, no toast, then sync the rest.
// The page itself is the single source: /pesanan/status is only polled where there is no live <main> (e.g. /home).
function update(nextMain) {
    const after = cardsIn(nextMain);
    const gone = [...cardsIn(main)].filter(([id]) => !after.has(id)).map(([, el]) => el);
    const added = [...after.keys()].some((id) => !cardsIn(main).has(id));
    if (gone.length && !added) {
        Promise.all(gone.map(leave)).then(() => apply(nextMain));
        return;
    }
    apply(nextMain);
}

function apply(nextMain) {
    const before = cardsIn(main);
    const after = cardsIn(nextMain);
    const changes = [];
    for (const [id, next] of after) {
        const from = before.get(id)?.dataset.status;
        const to = next.dataset.status;
        if (from && from !== to && ANIMATED.includes(to)) changes.push({ id, from, to });
    }

    const sameCards = before.size > 0 && before.size === after.size && [...before.keys()].join() === [...after.keys()].join();
    if (sameCards) {
        for (const [id, next] of after) {
            const html = plain(next);
            const current = before.get(id);
            if (serverHtml.get(current) === html) { resync(current, next); continue; }
            const fresh = document.importNode(next, true);
            current.replaceWith(fresh);
            serverHtml.set(fresh, html);
            refocus(current, fresh);
        }
    } else if (main.innerHTML !== nextMain.innerHTML) {
        // order added/removed (or day rolled over): fall back to a full swap
        main.innerHTML = nextMain.innerHTML;
        snapshot();
    }

    const live = cardsIn(main);
    for (const c of changes) play(live.get(c.id), c.from, c.to);
    emit();
}

function snapshot() {
    for (const card of cardsIn(main).values()) serverHtml.set(card, plain(card));
}

function expire() {
    stopped = true;
    if (main.querySelector('[data-session-expired]')) return;
    const note = document.createElement('p');
    note.dataset.sessionExpired = '';
    note.setAttribute('role', 'alert');
    note.className = 'mb-6 p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm font-medium';
    const link = Object.assign(document.createElement('a'), { href: main.dataset.loginUrl, textContent: 'masuk lagi', className: 'font-bold underline' });
    note.append('Sesi berakhir — ', link, ' untuk melihat status pesanan terbaru.');
    main.prepend(note);
}

let timer = null;
let busy = false;
let stopped = false;

function schedule() {
    clearTimeout(timer);
    if (!stopped && !document.hidden) timer = setTimeout(tick, INTERVAL);
}

async function tick() {
    if (busy || stopped) return;
    busy = true;
    try {
        const res = await fetch(location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
        // 401 = auth middleware answering an XHR, 419 = CSRF/session expired, redirected = sent to /login
        if (res.status === 401 || res.status === 419 || res.redirected) return expire();
        if (res.ok) {
            const next = new DOMParser().parseFromString(await res.text(), 'text/html').querySelector('main');
            if (next) update(next);
        }
        // other errors (5xx, offline): keep the current view and try again next tick
    } catch { /* offline */ } finally {
        busy = false;
        schedule();
    }
}

if (main) {
    snapshot();
    emit();
    document.addEventListener('visibilitychange', () => (document.hidden ? clearTimeout(timer) : tick()));
    schedule();
}
