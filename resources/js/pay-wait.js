// Success page while the payment is still pending: look at the database state every 3 s for about a minute, then stop asking.
// The webhook / the scheduler (payments:reconcile) is what changes it; this page only re-reads.
const root = document.querySelector('[data-pay-wait]');

if (root) {
    let tries = 0;
    let busy = false;
    const check = async () => {
        if (document.hidden || busy) return; // a background tab asks again the moment it is shown
        busy = true;
        tries += 1;
        try {
            const res = await fetch(root.dataset.stateUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', credentials: 'same-origin' });
            if (res.ok) {
                const { status } = await res.json();
                if (status !== 'pending') { clearInterval(id); window.location.reload(); return; }
            }
        } catch { /* offline: try again on the next tick */ } finally { busy = false; }
        if (tries >= 20) {
            clearInterval(id);
            root.querySelector('[data-wait-text]').textContent = 'Belum ada konfirmasi pembayaran';
            root.querySelector('[data-wait-sub]').textContent = 'Jika kamu sudah membayar, tunggu sebentar lalu buka Pesanan Saya. Jika belum, tekan “Bayar sekarang”.';
        }
    };
    const id = setInterval(check, 3000);
    document.addEventListener('visibilitychange', check);
}
