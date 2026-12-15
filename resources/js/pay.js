// Pay page: asks OUR server for the Snap token (the same one while it is valid), opens the Midtrans popup, and moves on.
// Nothing the popup reports marks anything paid: every callback only navigates to a page that reads the state from the database.
const root = document.querySelector('[data-pay]');

if (root) {
    const $ = (s) => root.querySelector(s);
    const button = $('[data-pay-button]');
    const spinner = $('[data-pay-spinner]');
    const label = $('[data-pay-label]');
    const status = $('[data-pay-status]');
    const timer = $('[data-pay-timer]');
    const idleText = label.textContent;
    const go = (url) => { window.location.href = url; };

    const busy = (on, text = '') => {
        button.disabled = on;
        button.toggleAttribute('aria-busy', on);
        spinner.classList.toggle('hidden', !on);
        label.textContent = on ? 'Memproses…' : idleText;
        status.textContent = text;
    };

    async function pay() {
        busy(true, 'Menyiapkan pembayaran…');
        try {
            const res = await fetch(root.dataset.snapUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (res.status === 409) return go(root.dataset.successUrl); // not payable any more: show the real state
            if (!res.ok) throw new Error(res.status);
            const { snap_token: token } = await res.json();
            if (!window.snap) throw new Error('snap.js');
            busy(false, 'Jendela pembayaran terbuka. Jika tertutup, tekan “Bayar sekarang”.');
            window.snap.pay(token, {
                onSuccess: () => go(root.dataset.successUrl),
                onPending: () => go(root.dataset.successUrl),
                onError: () => go(root.dataset.failedUrl),
                onClose: () => { status.textContent = 'Pembayaran belum selesai. Pesananmu menunggu pembayaran.'; button.focus(); },
            });
        } catch {
            busy(false, 'Pembayaran belum bisa dimulai. Periksa koneksi lalu tekan tombol lagi.');
        }
    }

    button.addEventListener('click', pay);

    // countdown to expires_at, whole seconds, no animation; at zero we only look at the state (the server decides)
    if (timer && root.dataset.expires) {
        const end = Date.parse(root.dataset.expires);
        const tick = () => {
            const left = Math.max(0, Math.round((end - Date.now()) / 1000));
            timer.textContent = `${String(Math.floor(left / 60)).padStart(2, '0')}:${String(left % 60).padStart(2, '0')}`;
            if (left === 0) { clearInterval(id); go(root.dataset.successUrl); }
        };
        const id = setInterval(tick, 1000);
        tick();
    }

    if (root.dataset.auto === '1') pay();
}
