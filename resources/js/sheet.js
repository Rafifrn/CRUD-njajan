// Swipeable bottom sheets for the customer menu (options sheet + cart sheet), Vaul behaviour without React.
// shadcn's Drawer is Vaul (React only); gestures here come from @use-gesture/vanilla (MIT), the spring curve from Motion (already a dependency).
// The native <dialog> keeps doing what it is good at: modal semantics, inert page, focus trap, Esc. This file only adds touch:
//  - drag the grip, the header or the footer to move the sheet 1:1; above its open position it resists (rubber band)
//  - the scrolling body scrolls normally; only a pull DOWN while it is scrolled to the very top drags the sheet
//  - release: closes when dragged past 30 % of its height or flicked down faster than 0.4 px/ms, otherwise springs back
//  - the backdrop fades with the drag (--sheet-drag, inherited by ::backdrop)
//  - the sticky cart bar opens its sheet on tap (native click) or swipe-up
// Dragging is an extra: "x", tap on the backdrop, Esc and the bar's click stay (WCAG 2.2 · 2.5.7 Dragging Movements needs a single-pointer alternative).
// Phones only (< 640 px, where the sheet is anchored to the bottom); from sm up the dialog is a centred modal and not draggable.
import { DragGesture } from '@use-gesture/vanilla';
import { generateLinearEasing, spring } from 'motion';

const DISMISS_RATIO = 0.3; // fraction of the sheet's height
const DISMISS_VELOCITY = 0.4; // px per ms, downward
const SLOP = 3; // px before we decide who owns a touch: the sheet or the scrolling body
const phone = matchMedia('(max-width: 639px)');
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const at = (y) => `translate3d(0, ${y}px, 0)`;

// Motion's spring generator sampled into a CSS linear() easing and played with the native Web Animations API: the browser runs the
// spring off the main thread. Without linear() support (pre-2023 browsers) the easing is ignored and the move is a plain tween.
const gen = spring({ keyframes: [0, 1], stiffness: 520, damping: 40, mass: 1 });
const SPRING_MS = gen.calculatedDuration ?? 500;
const SPRING = { duration: SPRING_MS, easing: generateLinearEasing((p) => gen.next(p * SPRING_MS).value, SPRING_MS) };
const DISMISS = { duration: 220, easing: 'cubic-bezier(.32, .72, 0, 1)' };

/** The click that follows a drag (mouse only: browsers already drop it after a touch drag) is cancelled once. */
function swallowNextClick() {
    const stop = (e) => { e.preventDefault(); e.stopPropagation(); };
    document.addEventListener('click', stop, { capture: true, once: true });
    setTimeout(() => document.removeEventListener('click', stop, { capture: true }), 100);
}

/** Turn one `dialog.sheet` into a draggable sheet. */
export function attachSheet(dialog) {
    let touch = null; // the finger that is down: { y0, scroller, owned: undefined | true | false }
    let y = 0; // current offset while dragging
    let motion = null; // running settle/dismiss animation

    const paint = (value, height) => {
        y = value;
        dialog.style.transform = at(value);
        dialog.style.setProperty('--sheet-drag', Math.min(1, Math.max(0, value / height)).toFixed(3));
    };
    const reset = () => {
        motion?.cancel();
        motion = null;
        dialog.style.removeProperty('transform');
        dialog.style.removeProperty('--sheet-drag');
        dialog.style.removeProperty('will-change');
        delete dialog.dataset.settling;
    };
    const run = (from, to, height, options, done) => {
        dialog.dataset.settling = ''; // lets the backdrop fade (CSS) instead of jumping
        dialog.style.setProperty('--sheet-drag', to > 0 ? 1 : 0);
        if (reduced.matches) { // no springs, no slide: the end state at once
            paint(to, height);
            return done();
        }
        motion = dialog.animate({ transform: [at(from), at(to)] }, { ...options, fill: 'both' });
        // fill: 'both' keeps the end state until reset() cancels the animation (on close, or right here for the spring back):
        // forgetting it would leave a dismissed sheet parked off-screen the next time it opens
        motion.finished.then(() => { paint(to, height); done(); }, () => {});
    };

    // Who owns this touch? Decided on the first few pixels, in the capture phase and BEFORE the browser starts to scroll,
    // because only an unstarted scroll can still be cancelled (touchmove is non-passive on purpose).
    dialog.addEventListener('pointerdown', (e) => {
        touch = null;
        if (!phone.matches || !dialog.open || e.target === dialog) return; // target === dialog = the backdrop: a tap there closes
        const scroller = e.target.closest('.sheet__body');
        touch = { y0: e.clientY, scroller, owned: e.pointerType === 'mouse' ? !scroller : undefined };
    }, { capture: true });
    dialog.addEventListener('touchmove', (e) => {
        if (!touch || e.touches.length !== 1) return;
        const dy = e.touches[0].clientY - touch.y0;
        if (touch.owned === undefined && Math.abs(dy) >= SLOP) {
            touch.owned = !touch.scroller || (dy > 0 && touch.scroller.scrollTop <= 0);
        }
        if (touch.owned && e.cancelable) e.preventDefault(); // the page and the body must not scroll under a sheet drag
    }, { capture: true, passive: false });

    new DragGesture(dialog, ({ first, last, cancel, offset: [, oy], velocity: [, vy], direction: [, dirY] }) => {
        const height = dialog.offsetHeight;
        if (first) {
            if (!touch?.owned) return cancel(); // not ours: let the body scroll
            motion?.cancel();
            motion = null;
            y = 0;
            dialog.style.willChange = 'transform';
            delete dialog.dataset.settling;
        }
        if (!touch?.owned) return;
        if (!last) return paint(oy, height);

        swallowNextClick(); // a mouse drag that ends on a button must not press it
        const dismiss = y > height * DISMISS_RATIO || (dirY > 0 && vy > DISMISS_VELOCITY && y > 0);
        if (dismiss) {
            run(y, height, height, DISMISS, () => dialog.close());
        } else {
            run(y, 0, height, SPRING, reset); // back to rest, like Vaul
        }
    }, {
        axis: 'y',
        // no filterTaps: with it the library swallows EVERY click that did not start as a touch, which breaks the mouse on hybrid devices
        threshold: SLOP + 1,
        pointer: { touch: true },
        from: () => [0, 0],
        bounds: { top: 0 }, // above the open position the sheet resists: rubber band
        rubberband: 0.12,
    });

    dialog.addEventListener('close', reset);
}

/** Swipe up on `bar` (or tap it, which stays a normal click) to open `dialog`: the page listens for `sheet:open` and opens it. */
function attachOpener(bar, dialog) {
    new DragGesture(bar, ({ last, movement: [, my], velocity: [, vy], direction: [, dirY] }) => {
        const lift = Math.min(0, my) * 0.35; // the bar follows a little, so the swipe feels connected
        if (!last) return void (bar.style.transform = at(lift));
        bar.style.transform = '';
        if (my < -40 || (dirY < 0 && vy > DISMISS_VELOCITY && my < -8)) dialog.dispatchEvent(new CustomEvent('sheet:open'));
    }, { axis: 'y', threshold: SLOP + 1, pointer: { touch: true } });
}

document.querySelectorAll('dialog.sheet').forEach(attachSheet);
document.querySelectorAll('[data-swipe-opens]').forEach((bar) => {
    const dialog = document.getElementById(bar.dataset.swipeOpens);
    if (dialog) attachOpener(bar, dialog);
});
