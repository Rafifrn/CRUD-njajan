# Keep `selesai` as the stored value for "Siap diambil"

Before auto-complete, `orders.status = 'selesai'` was what customers saw as "Siap diambil" and tenants/admins saw as "Selesai". Auto-complete needs a new terminal state, so a second word is needed.

We add `diambil` (shown "Selesai") and leave `selesai` meaning "Siap diambil", instead of renaming the stored values.

Why: `'selesai'` is referenced across Livewire components, views, JS, tests, status logs and production rows (`order_status_logs` keeps history in the old words). A rename needs a data migration plus a lock-step deploy of every consumer; a wrong guess silently flips what existing paid orders mean. The cost of the chosen route is that the stored word and the label disagree, so every label goes through `Order::statusLabel()` and the glossary records the mapping.
