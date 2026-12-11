// An order card that left the board (it auto-completed and now lives in Riwayat): collapse + fade, then remove.
// Reduced motion: removed at once. Resolves when the element is gone. Used by order-live.js (/pesanan) and toaster.js (/home).
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const EASE = 'cubic-bezier(.16, 1, .3, 1)';

export function leave(el) {
    if (reduced.matches || !el.isConnected) {
        el.remove();
        return Promise.resolve();
    }
    const h = el.offsetHeight;
    const gap = parseFloat(getComputedStyle(el).marginTop);
    el.style.overflow = 'hidden';
    el.inert = true; // a fading card must not take focus or clicks
    return el.animate(
        [{ height: `${h}px`, marginTop: `${gap}px`, opacity: 1 }, { height: '0px', marginTop: '0px', opacity: 0 }],
        { duration: 320, easing: EASE, fill: 'forwards' },
    ).finished.then(() => el.remove(), () => el.remove());
}
