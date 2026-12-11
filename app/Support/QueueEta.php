<?php

namespace App\Support;

use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * "Estimasi siap": the seconds until an order that is being prepared (status diproses) is ready; customers see it as a
 * live mm:ss countdown (resources/js/eta-countdown.js), never as "± N menit" text.
 *
 * Rule (see GLOSSARY.md "Estimasi siap" and docs/adr/0002): a tenant prepares one queue, in the order the orders arrived
 * (created_at, then id: queue numbers repeat, see docs/adr/0003).
 * ETA(X) = remaining duration of every unfinished order ahead of X (same tenant, still pending/diproses, walk-ins included)
 *        + X's own remaining duration.
 * Remaining duration: pending = full duration; diproses = duration minus the seconds since processing_at, never below 0 for the
 * order itself. An unfinished order ahead that is already overdue still holds the queue, so it counts as one more minute.
 */
class QueueEta
{
    /** Longest wait we ever promise (seconds); beyond this the number would be a guess. */
    public const CAP = 180 * 60;

    /** An overdue order ahead of you has not left the queue yet: assume one more minute. */
    private const OVERDUE_AHEAD = 60;

    /**
     * Duration of ONE order, in minutes. The single place that decides how its items combine: items of an order are prepared
     * together, so the longest one counts. An item without a snapshot (legacy row, from before the column existed) uses the
     * product's CURRENT prep time ($current, keyed "makanan:12", see currentPrep()), else the configured default. shortcut: to make a kitchen with one cook sum them instead,
     * change this to ->sum() (and its test) – nothing else needs to move.
     */
    public static function duration(Order $order, array $current = []): int
    {
        $default = max(1, (int) config('njajan.default_prep_minutes', 10));
        $longest = $order->orderItems->map(fn ($i) => (int) $i->prep_minutes ?: (int) ($current["{$i->product_type}:{$i->product_id}"] ?? 0) ?: $default)->max();

        return max(1, (int) ($longest ?? $default));
    }

    /**
     * Current prep minutes of the products behind items that have no snapshot: at most one query per product table, however many
     * orders. @return array<string, int> "makanan:12" => minutes
     *
     * @param  Collection<int, Order>  $orders  with orderItems loaded
     */
    private static function currentPrep(Collection $orders): array
    {
        $legacy = $orders->flatMap->orderItems->filter(fn ($i) => ! $i->prep_minutes)->groupBy('product_type');
        $prep = [];
        foreach ([['makanan', Makanan::class], ['minuman', Minuman::class]] as [$type, $model]) {
            $ids = $legacy->get($type, collect())->pluck('product_id')->unique();
            if ($ids->isNotEmpty()) {
                $model::whereKey($ids)->whereNotNull('prep_minutes')->pluck('prep_minutes', 'id')
                    ->each(function ($minutes, $id) use (&$prep, $type) {
                        $prep["$type:$id"] = (int) $minutes;
                    });
            }
        }

        return $prep;
    }

    private static function remaining(Order $order, bool $ahead, array $current): int
    {
        $seconds = self::duration($order, $current) * 60;
        if ($order->status !== Order::STATUS_PROCESSING) {
            return $seconds;
        }
        $since = $order->processing_at ?? $order->updated_at ?? now();
        $left = max($seconds - (int) $since->diffInSeconds(now(), true), 0);

        return $ahead ? max($left, self::OVERDUE_AHEAD) : $left;
    }

    /** True when $other arrived before $order (same tenant): created_at (whole seconds; a legacy row without one sorts first), then id. */
    private static function arrivedBefore(Order $other, Order $order): bool
    {
        $a = $other->created_at?->getTimestamp() ?? 0;
        $b = $order->created_at?->getTimestamp() ?? 0;

        return $a < $b || ($a === $b && $other->id < $order->id);
    }

    /**
     * ETA seconds for every order of $orders whose status is in $statuses (default: only diproses, what customers see),
     * keyed by order id and attached as ->eta_seconds (null for the others).
     * One query for the whole queue of all involved tenants (plus one for their items), however many orders are passed.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, int>
     */
    public static function attach(Collection $orders, array $statuses = [Order::STATUS_PROCESSING]): array
    {
        $orders->each(fn (Order $o) => $o->setAttribute('eta_seconds', null));
        $targets = $orders->whereIn('status', $statuses);
        if ($targets->isEmpty()) {
            return [];
        }

        $queue = Order::with('orderItems:id,order_id,product_type,product_id,prep_minutes')
            ->whereIn('tenant_id', $targets->pluck('tenant_id')->unique())
            ->queueing() // Tertunda orders (pending since before today) hold nobody up
            ->whereIn('status', ['pending', Order::STATUS_PROCESSING])
            ->get(['id', 'tenant_id', 'status', 'created_at', 'processing_at', 'updated_at'])
            ->groupBy('tenant_id');
        $current = self::currentPrep($queue->flatten(1));

        $etas = [];
        foreach ($targets as $order) {
            $tenantQueue = $queue->get($order->tenant_id, collect());
            $ahead = $tenantQueue->filter(fn (Order $o) => $o->id !== $order->id && self::arrivedBefore($o, $order));
            $own = $tenantQueue->firstWhere('id', $order->id) ?? $order;
            $seconds = $ahead->sum(fn (Order $o) => self::remaining($o, true, $current)) + self::remaining($own, false, $current);
            $etas[$order->id] = min($seconds, self::CAP);
            $order->setAttribute('eta_seconds', $etas[$order->id]);
        }

        return $etas;
    }

    /** "12:45", or "Sebentar lagi" at zero; null when there is nothing to show. */
    public static function clock(?int $seconds): ?string
    {
        if ($seconds === null) {
            return null;
        }

        return $seconds <= 0 ? 'Sebentar lagi' : sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** Screen-reader name of the countdown. Whole minutes, rounded up (never promises sooner than the clock); the browser refreshes it once a minute. */
    public static function ariaLabel(?int $seconds): ?string
    {
        return match (true) {
            $seconds === null => null,
            $seconds <= 0 => 'Perkiraan siap sebentar lagi',
            default => 'Perkiraan siap dalam '.(int) ceil($seconds / 60).' menit',
        };
    }

    /** Absolute moment the order is ready, in epoch milliseconds (what the browser counts down to). */
    public static function deadlineMs(?int $seconds): ?int
    {
        return $seconds === null ? null : self::nowMs() + $seconds * 1000;
    }

    /** The server clock, epoch ms: sent with every deadline so the browser can count against it instead of the phone's own clock. */
    public static function nowMs(): int
    {
        return (int) now()->valueOf();
    }
}
