# Estimate "Estimasi siap" from the tenant's queue, with the longest item as an order's duration

Customers want to know how long until their order is ready; tenants enter one `prep_minutes` per product.

We compute the ETA of an order in `diproses` as the remaining duration of every unfinished order ahead of it in the same tenant's queue (walk-ins included; "ahead" means arrived earlier, see the amendment below) plus its own remaining duration. An order's duration is the longest `prep_minutes` among its items, snapshotted on `order_items` so menu edits don't move a running estimate. The estimate is capped at 180 minutes and recomputed on the server at every poll, so the browser never does the arithmetic.

Why the longest item and not the sum: the items of one order are prepared together. The alternative (one cook, items in sequence) is a one-line change in `QueueEta::duration()` and its test, so the rule can change without touching callers.

Amendment (round 6): the estimate is now kept in seconds and customers see it as a live minutes:seconds countdown instead of written minutes. "Ahead" is decided by arrival (`created_at`, then `id`) and no longer by today's queue number, because numbers repeat (docs/adr/0003). An overdue order ahead still counts one more minute; an overdue order of your own shows "Sebentar lagi".
