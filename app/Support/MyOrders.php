<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Today's not-yet-completed orders of the signed-in customer, loaded once per request (layout boot data, /home strip, /pesanan/status). */
class MyOrders
{
    /** Statuses the browser keeps polling for: a ready order is still waiting to disappear (auto-complete). */
    public const ACTIVE = ['menunggu_pembayaran', 'pending', 'diproses', 'selesai'];

    /** @return Collection<int, Order> newest first, tenant loaded */
    public static function today(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }
        $cache = request()->attributes;
        $key = 'my_orders_today_'.$user->id;
        if (! $cache->has($key)) {
            $cache->set($key, Order::with('tenant:id,name')
                ->where('user_id', $user->id)
                ->whereDate('order_date', today())
                ->notCompleted() // picked-up / expired-ready orders live in Riwayat only
                ->latest('id')
                ->limit(50)
                ->get());
            QueueEta::attach($cache->get($key)); // one query for all of the user's diproses orders (seconds left, shown as a countdown)
        }

        return $cache->get($key);
    }

    /** Progress value (0–100) and screen-reader text per status; resources/js/toaster.js mirrors this table. */
    public const PROGRESS = [
        'menunggu_pembayaran' => [0, 'Menunggu pembayaran'],
        'pending' => [33, 'Menunggu diproses'],
        'diproses' => [66, 'Sedang diproses'],
        'selesai' => [100, 'Siap diambil'],
        'diambil' => [100, 'Selesai'],
        'dibatalkan' => [0, 'Dibatalkan'],
    ];

    /** "Milk Tea (Besar, Boba) ×2 · +1 lainnya" (needs orderItems loaded); the order code when it has no item rows. */
    public static function summary(Order $o): string
    {
        $first = $o->orderItems->first();
        if (! $first) {
            return $o->kode;
        }
        $opts = collect($first->options)->pluck('option')->filter()->implode(', ');
        $text = $first->name.($opts !== '' ? " ({$opts})" : '').' ×'.$first->qty;
        $more = $o->orderItems->count() - 1;

        return $more > 0 ? "{$text} · +{$more} lainnya" : $text;
    }

    /** "Baru saja" / "5 mnt lalu" / "2 jam lalu" / "3 hari lalu". */
    public static function ago(?CarbonInterface $at): string
    {
        $m = $at ? (int) $at->diffInMinutes(now(), true) : 0;

        return match (true) {
            $m < 1 => 'Baru saja',
            $m < 60 => "{$m} mnt lalu",
            $m < 1440 => intdiv($m, 60).' jam lalu',
            default => intdiv($m, 1440).' hari lalu',
        };
    }

    /** The only fields the browser needs: no totals, items or user data. */
    public static function row(Order $o): array
    {
        return [
            'id' => $o->id,
            'kode' => $o->kode,
            'status' => $o->status,
            'queue_number' => $o->queue_number,
            'tenant' => $o->tenant?->name ?? 'Toko',
            'eta_seconds' => $o->eta_seconds ?? null,
            'eta_deadline' => QueueEta::deadlineMs($o->eta_seconds ?? null),
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }
}
