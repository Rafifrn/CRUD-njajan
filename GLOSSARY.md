# Glossary

**Siap diambil** — an order whose food is ready and waits for the customer at the shop. Stored as status `selesai`.

**Selesai** — an order that has been picked up (by the customer's collection, the tenant's "Sudah diambil", or the automatic 60-minute window). Stored as status `diambil`. Customers see it only in Riwayat.

**Pesanan aktif** — an order that is Menunggu, Diproses or Siap diambil (not yet Selesai, not cancelled).

**Riwayat** — the customer's list of every order they ever placed, whatever its status.

**Estimasi siap** — the time a customer should expect to wait until an order in Diproses is Siap diambil: the tenant's queue ahead plus the order's own remaining prep time (see docs/adr/0002). Customers see it as a live minutes:seconds countdown, only while Diproses; it never shows as written text.

**Nomor antrian** — the number a customer is called by ("No. 7"). Given once, when the order is placed: one more than the largest Nomor antrian among the tenant's Pesanan aktif, or 1 when the tenant has none (see docs/adr/0003). It never changes afterwards, and a number can come back once the order that held it is no longer Pesanan aktif or has become Tertunda.

**Antrian** — the order in which a tenant prepares its Pesanan aktif that are not Tertunda: by arrival, not by Nomor antrian (numbers repeat).

**Tertunda** — an order still Menunggu that was placed before today (Asia/Jakarta calendar day): nobody started it, so it has left the Antrian. It adds nothing to anyone's Estimasi siap and does not hold its Nomor antrian, but the tenant still sees it, marked "Tertunda sejak kemarin" (or "Tertunda sejak 8 Des"), and can process or cancel it. Once it is Diproses it is back in the Antrian.
