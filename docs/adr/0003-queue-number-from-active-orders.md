# Queue numbers come from the tenant's active orders (supersedes the daily sequence)

Customers are called by "No. N". Until now N was a per-tenant sequence that restarted every day at 00:00 Asia/Jakarta, guarded by a unique index on (tenant, day, number).

A new order's number is now the largest Nomor antrian among the tenant's Pesanan aktif plus one, or 1 when the tenant has no Pesanan aktif. Active means Menunggu, Diproses, or Siap diambil that has not passed the auto-complete window (`Order::active()`, a read-time rule, so a lagging scheduler cannot keep numbers reserved). Picked-up, auto-completed and cancelled orders free their number. The number is fixed at creation. Example: A=1, B=2, C=3; A is picked up, D arrives and gets 4; once everything is picked up, E gets 1.

Why: a daily counter reaches 40 or 50 by afternoon while only three people wait, and a customer cannot tell how long the line is from "No. 47". With this rule the number mirrors the line: it stays small and it goes back to 1 whenever the counter is empty. The cost is that numbers repeat during a day, and an order still active after midnight keeps its number (there is no daily reset any more; `queue_date` stays as a record of the creation day only).

Consequences:
- The unique index on (tenant_id, queue_date, queue_number) is dropped. MySQL 8 has no partial unique index ("unique among active orders"), so distinct active numbers rest on one mechanism: checkout and walk-in lock the tenant row (`lockForUpdate`, tenants in ascending id) and read the maximum inside the same transaction. A test pins that order of operations. The one gap: an admin who moves a finished or cancelled order back to an active status can create a duplicate number; the order stays valid, only the call-out is ambiguous.
- Number order no longer says who is first. The queue (ETA "orders ahead", the tenant's list) is ordered by arrival: `created_at`, then `id`.
- Rolling the migration back sets the number of later duplicates of (tenant, day, number) to NULL so the old unique index can return; the oldest order of each group keeps its number.

Alternatives considered: keep the daily reset and only show a shorter label (does not fix the "No. 47" problem); a counter row per tenant that resets when the queue is empty (same locking need, plus a second source of truth that must stay in step with the order statuses).

Amendment (stale pending): "active" for numbering means `Order::queueing()`: `active()` without Tertunda orders (Menunggu, created before today in Asia/Jakarta). They have left the line, so they free their number: with only a Tertunda No. 2 left, the next order gets 1. If that order is then processed it can share a number with a newer order, the same accepted ambiguity as the admin re-activation gap above. A Diproses or Siap diambil order from yesterday is not Tertunda and keeps its number.

Amendment (Round 7, payment): the number of an online order is taken when its payment is confirmed, no longer at checkout (docs/adr/0004). `menunggu_pembayaran` is not active, so unpaid orders neither hold a number nor raise the maximum; the lock (tenant row, ascending ids) and the read of the maximum now happen in the transaction that confirms the payment, with the payment row locked first. An order that fails or expires has never had a number.
