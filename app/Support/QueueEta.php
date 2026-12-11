<?php

namespace App\Support;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * "Estimasi siap": minutes until an order that is being prepared (status diproses) is ready.
 *
 * Rule (see GLOSSARY.md "Estimasi siap" and docs/adr/0003): a tenant prepares one queue, in queue-number order.
 * ETA(X) = remaining duration of every unfinished order ahead of X (same tenant, today, lower queue number, walk-ins included)
 *        + X's own remaining duration.
 * Remaining duration: pending = full duration; diproses = duration minus whole minutes since processing_at, never below 1.
 */
class QueueEta
{
    /** Longest wait we ever promise; beyond this the number would be a guess. */
    public const CAP = 180;

    /**
     * Duration of ONE order. The single place that decides how its items combine: items of an order are prepared
     * together, so the longest one counts. shortcut: to make a kitchen with one cook sum them instead,
     * change this to ->sum() (and its test) – nothing else needs to move.
     */
    public static function duration(Order $order): int
    {
        $default = max(1, (int) config('njajan.default_prep_minutes', 10));
        $longest = $order->orderItems->map(fn ($i) => (int) $i->prep_minutes ?: $default)->max();

        return max(1, (int) ($longest ?? $default));
    }

    private static function remaining(Order $order): int
    {
        $duration = self::duration($order);
        if ($order->status !== Order::STATUS_PROCESSING) {
            return $duration;
        }
        $since = $order->processing_at ?? $order->updated_at ?? now();

        return max($duration - (int) floor($since->diffInMinutes(now(), true)), 1);
    }

    /**
     * ETA minutes for every order of $orders whose status is in $statuses (default: only diproses, what customers see),
     * keyed by order id and attached as ->eta_minutes (null for the others).
     * One query for the whole queue of all involved tenants (plus one for their items), however many orders are passed.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, int>
     */
    public static function attach(Collection $orders, array $statuses = [Order::STATUS_PROCESSING]): array
    {
        $orders->each(fn (Order $o) => $o->setAttribute('eta_minutes', null));
        $targets = $orders->whereIn('status', $statuses);
        if ($targets->isEmpty()) {
            return [];
        }

        $queue = Order::with('orderItems:id,order_id,prep_minutes')
            ->whereIn('tenant_id', $targets->pluck('tenant_id')->unique())
            ->whereIn('status', ['pending', Order::STATUS_PROCESSING])
            ->where(fn ($q) => $q->whereDate('queue_date', today())->orWhereIn('id', $targets->pluck('id')))
            ->get(['id', 'tenant_id', 'status', 'queue_number', 'queue_date', 'processing_at', 'updated_at'])
            ->groupBy('tenant_id');

        $etas = [];
        foreach ($targets as $order) {
            $ahead = $order->queue_number === null ? collect()
                : $queue->get($order->tenant_id, collect())->filter(fn (Order $o) => $o->id !== $order->id && $o->queue_number !== null && $o->queue_number < $order->queue_number
                    && $o->queue_date?->toDateString() === $order->queue_date?->toDateString()); // numbers restart every day
            $own = $queue->get($order->tenant_id, collect())->firstWhere('id', $order->id) ?? $order;
            $minutes = $ahead->sum(fn (Order $o) => self::remaining($o)) + self::remaining($own);
            $etas[$order->id] = min($minutes, self::CAP);
            $order->setAttribute('eta_minutes', $etas[$order->id]);
        }

        return $etas;
    }

    /** "Estimasi siap ± 15 menit" / "Sebentar lagi"; null when there is nothing to show. */
    public static function label(?int $minutes): ?string
    {
        if ($minutes === null) {
            return null;
        }

        return $minutes <= 1 ? 'Sebentar lagi' : "Estimasi siap ± {$minutes} menit";
    }

    /** Compact form for the tenant queue: "± 15 mnt". */
    public static function short(?int $minutes): ?string
    {
        return $minutes === null ? null : ($minutes <= 1 ? '< 1 mnt' : "± {$minutes} mnt");
    }
}
