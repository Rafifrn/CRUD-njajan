// Live "mm:ss until ready" for every [data-eta-deadline] on the page (order cards on /home and /pesanan, tenant queue).
// The server decides WHEN (deadline, epoch ms, computed by QueueEta); the browser only counts down to it.
//  - one shared 1 s interval for all countdowns, stopped while the tab is hidden (nothing to see, saves battery)
//  - deadlines are converted to the phone's own clock once, using the server clock sent with them (data-eta-now), so a wrong
//    phone clock cannot skew the countdown
//  - a re-render with a deadline within 5 s of the one already counting keeps the old one (no jitter on every poll);
//    a bigger difference is the server saying the queue changed, so it wins
//  - at zero: "Sebentar lagi" (never negative); text ticks every second, the aria-label (role=timer, aria-live=off) at most
//    once a minute, so screen readers are not talked at (WCAG 2.2.2 / 4.1.3 spirit: no constant announcement)
const SELECTOR = '[data-eta-deadline]:not([hidden])';
const TOLERANCE = 5000;
let timer = null;

/** Deadline on the phone's clock (ms). Stable while the server HTML for this element is unchanged or agrees within 5 s. */
function localDeadline(el) {
    const src = `${el.dataset.etaDeadline}|${el.dataset.etaNow}`;
    if (el._src === src) return el._local;
    const serverNow = Number(el.dataset.etaNow) || Date.now();
    const next = Number(el.dataset.etaDeadline) - serverNow + Date.now();
    if (el._local === undefined || Math.abs(next - el._local) > TOLERANCE) el._local = next;
    el._src = src;
    return el._local;
}

export const format = (seconds) => (seconds <= 0 ? 'Sebentar lagi' : `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`);
export const label = (seconds) => (seconds <= 0 ? 'Perkiraan siap sebentar lagi' : `Perkiraan siap dalam ${Math.ceil(seconds / 60)} menit`);

function paint(el) {
    const seconds = Math.max(0, Math.ceil((localDeadline(el) - Date.now()) / 1000));
    const text = el.querySelector('[data-eta-text]');
    const shown = format(seconds);
    if (text && text.textContent !== shown) text.textContent = shown;
    const minutes = seconds <= 0 ? 0 : Math.ceil(seconds / 60);
    if (el._minutes !== minutes) { // once a minute, not once a second
        el._minutes = minutes;
        el.setAttribute('aria-label', label(seconds));
    }
}

export function tick() {
    document.querySelectorAll(SELECTOR).forEach(paint);
}

/** Start (idempotent). Also call after the DOM gained a countdown. */
export function start() {
    if (timer || document.hidden) return;
    tick();
    timer = setInterval(tick, 1000);
}

function stop() {
    clearInterval(timer);
    timer = null;
}

/** Point an element at a (new) server deadline, e.g. from a poll; hidden when there is none. */
export function setDeadline(el, deadline, serverNow) {
    if (deadline == null) {
        el.hidden = true;
        el.removeAttribute('data-eta-deadline');
        el.removeAttribute('data-eta-now');
        return;
    }
    el.dataset.etaDeadline = deadline;
    el.dataset.etaNow = serverNow ?? Date.now();
    el.hidden = false;
    paint(el);
    start();
}

document.addEventListener('visibilitychange', () => (document.hidden ? stop() : start()));
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
