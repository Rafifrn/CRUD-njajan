# Estimate "Estimasi siap" from the tenant's queue, with the longest item as an order's duration

Customers want to know how long until their order is ready; tenants enter one `prep_minutes` per product.

We compute the ETA of an order in `diproses` as the remaining duration of every unfinished order ahead of it in the same tenant's queue (walk-ins included; "ahead" means arrived earlier, see the amendment below) plus its own remaining duration. An order's duration is the longest `prep_minutes` among its items, snapshotted on `order_items` so menu edits don't move a running estimate. The estimate is capped at 180 minutes and recomputed on the server at every poll, so the browser never does the arithmetic.

Why the longest item and not the sum: the items of one order are prepared together. The alternative (one cook, items in sequence) is a one-line change in `QueueEta::duration()` and its test, so the rule can change without touching callers.

Amendment (round 6): the estimate is now kept in seconds and customers see it as a live minutes:seconds countdown instead of written minutes. "Ahead" is decided by arrival (`created_at`, then `id`) and no longer by today's queue number, because numbers repeat (docs/adr/0003). An overdue order ahead still counts one more minute; an overdue order of your own shows "Sebentar lagi".

Amendment (stale pending): an order that is still `pending` but was created before today (Asia/Jakarta) is Tertunda and is not "ahead" of anyone: it is excluded through `Order::queueing()`, the same predicate the queue number uses. Production showed why: a paid order from the day before that nobody processed added its full duration (10 min, the default for a legacy row) in front of an order with a 3-minute prep. If the tenant later moves it to `diproses` it rejoins the queue; its place is still decided by `created_at`, so it counts ahead of today's orders. An item without a `prep_minutes` snapshot (rows from before the column) now uses the product's current prep time (one query per product table per estimate), and only then the configured default.

Amendment (Round 7, payment): an online order that has not been paid is `menunggu_pembayaran` and is not in the queue at all (it is not in `queueing()`), so it never counts as "ahead" and never gets an estimate. An order joins the queue, and its arrival time (`created_at`) is stamped, when the payment is confirmed (docs/adr/0004).
