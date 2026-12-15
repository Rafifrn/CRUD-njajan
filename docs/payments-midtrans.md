# Pembayaran online: Midtrans Snap (sandbox)

Proyek non-komersial: hanya kunci **sandbox**, tidak ada uang asli. Pembayaran online (bukan kasir) memakai Midtrans Snap; kasir tetap Tunai / QRIS statis (dikonfirmasi kasir). Keputusan antrian: `docs/adr/0004-order-enters-queue-after-payment.md`.

## Alur
1. `POST /checkout` membuat pesanan `menunggu_pembayaran` (tanpa nomor antrian) + 1 `payments` (`gateway_order_id` = `{group_code}-1`, kedaluwarsa 30 menit) lalu meminta Snap token ke `https://app.sandbox.midtrans.com/snap/v1/transactions`.
2. Pelanggan diarahkan ke `/payment/{kode}/pay`: halaman ini satu-satunya yang memuat `snap.js` dan membuka popup. "Bayar sekarang" memakai token yang sama selama masih berlaku; percobaan baru (`-2`, `-3`, ... maks 5) hanya setelah kedaluwarsa/gagal.
3. Midtrans mengirim notifikasi ke `POST /midtrans/notification`. Server memeriksa `signature_key` (SHA512(order_id + status_code + gross_amount + Signature Secret Key), `hash_equals`), lalu **tetap bertanya** ke `GET https://api.sandbox.midtrans.com/v2/{order_id}/status` dan memakai jawaban API sebagai kebenaran. `gross_amount` harus sama dengan `payments.amount`.
4. Lunas => pesanan `pending`, nomor antrian diberikan saat itu. Gagal/kedaluwarsa => pesanan `dibatalkan`.
5. `php artisan payments:reconcile` (scheduler, tiap menit) menutup notifikasi yang terlewat atau terlambat. Popup Snap (`onSuccess` dst.) tidak pernah menentukan lunas: halaman hasil membaca status dari DB.

## Variabel `.env`
- `MIDTRANS_ENABLED` (default `false` = bypass lama untuk dev/CI/rollback; `true` tanpa kunci => checkout ditolak 503, tidak jatuh ke bypass)
- `MIDTRANS_IS_PRODUCTION` (default `false`); `true` menolak aplikasi start kecuali `MIDTRANS_ALLOW_PRODUCTION=true` juga di-set
- `MIDTRANS_ALLOW_PRODUCTION` (default `false`)
- `MIDTRANS_SERVER_KEY` (hanya server; memanggil API)
- `MIDTRANS_CLIENT_KEY` (dikirim ke browser untuk `snap.js`)
- `MIDTRANS_SIGNATURE_KEY` (Signature Secret Key, **terpisah dari Server Key** sejak 2026-10-28; hanya server)
- `MIDTRANS_SIGNATURE_KEY_PREVIOUS` (opsional; kunci lama selama rotasi, keduanya diterima)

Rotasi Signature Secret Key: isi `MIDTRANS_SIGNATURE_KEY_PREVIOUS` dengan kunci lama, `MIDTRANS_SIGNATURE_KEY` dengan yang baru, deploy, regenerate di dashboard, lalu kosongkan `_PREVIOUS` beberapa hari kemudian.

## Pengaturan dashboard Midtrans (Sandbox, Settings > Configuration)
- Payment Notification URL: `https://<domain>/midtrans/notification`
- Finish Redirect URL: `https://<domain>/pesanan` (Snap memakai `callbacks.finish` ke `/payment/{kode}/success`; hasilnya tetap dibaca dari DB)
- Unfinish Redirect URL: `https://<domain>/pesanan`
- Error Redirect URL: `https://<domain>/pesanan`
- Settings > Access Keys: Client Key, Server Key (izin Snap + Core API read cukup), Signature Secret Key.

## Uji manual (sandbox)
- Kartu uji dan simulator VA/e-wallet: https://docs.midtrans.com/docs/testing-payment-on-sandbox
- Simulator pembayaran: https://simulator.sandbox.midtrans.com
- Notifikasi tidak bisa menjangkau localhost: pakai tunnel (ngrok dsb.) atau andalkan `payments:reconcile`.

## Operasional
- Scheduler wajib jalan (`docker-compose.yml`: service `scheduler`, `php artisan schedule:work`); tanpa itu notifikasi yang terlewat dan token kedaluwarsa tidak pernah dirapikan.
- Log yang perlu dilihat: `Midtrans: late settlement ditolak` (uang masuk untuk pesanan yang sudah batal: refund manual di dashboard), `Midtrans: order_id/gross_amount tidak cocok`, `Midtrans: signature notifikasi tidak valid`. Kunci, token Snap, signature, dan isi respons Midtrans tidak pernah di-log.
- CSP: aplikasi belum mengirim header CSP (hanya `X-Content-Type-Options` dan `X-Frame-Options` di Caddyfile). Jika CSP ditambahkan, izinkan `https://app.sandbox.midtrans.com` untuk script-src, frame-src, dan connect-src (dan `https://api.sandbox.midtrans.com` tidak diperlukan dari browser).
- Rollback: `MIDTRANS_ENABLED=false` mengembalikan bypass. Pesanan `menunggu_pembayaran` yang sudah ada tetap bisa dilunasi/di-expire oleh webhook dan reconcile hanya selama flag `true`; sebelum mematikannya, tunggu 30 menit atau batalkan lewat admin.
