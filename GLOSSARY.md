# Glossary

**Siap diambil** — an order whose food is ready and waits for the customer at the shop. Stored as status `selesai`.

**Selesai** — an order that has been picked up (by the customer's collection, the tenant's "Sudah diambil", or the automatic 60-minute window). Stored as status `diambil`. Customers see it only in Riwayat.

**Pesanan aktif** — an order that is Menunggu, Diproses or Siap diambil (not yet Selesai, not cancelled).

**Riwayat** — the customer's list of every order they ever placed, whatever its status.

**Estimasi siap** — the minutes a customer should expect to wait until an order in Diproses is Siap diambil: the tenant's queue ahead plus the order's own remaining prep time (see docs/adr/0002). Shown only while Diproses.
