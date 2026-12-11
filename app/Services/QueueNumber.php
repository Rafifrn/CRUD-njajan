<?php

namespace App\Services;

use App\Models\Order;

/**
 * Queue number of a new order ("No. 1, 2, 3…"), see GLOSSARY.md "Nomor antrian" and docs/adr/0003.
 *
 * Rule: the tenant's largest queue number among ACTIVE orders (Order::active(): pending, diproses, and siap diambil
 * that has not passed the auto-complete window) + 1; no active order → 1. The number is fixed when the order is
 * created. There is no daily reset: an order that is still active keeps its number across midnight.
 * queue_date only records the (Asia/Jakarta) day of creation as history; it takes no part in numbering.
 *
 * Callers MUST hold the tenant row lock (Tenant::lockForUpdate) inside the order-creating transaction.
 * MySQL has no partial unique index ("unique among active orders"), so that lock is the ONLY mechanism that
 * stops two simultaneous orders of one tenant from reading the same maximum. Checkout locks tenants by ascending id,
 * walk-in locks its own tenant: no deadlock between them.
 */
class QueueNumber
{
    public const TZ = 'Asia/Jakarta';

    /** @return array{date:string, number:int} */
    public static function next(int $tenantId): array
    {
        // locking read: under MySQL REPEATABLE READ a plain MAX could use a stale snapshot
        $max = Order::where('tenant_id', $tenantId)->queueing()->lockForUpdate()->max('queue_number');

        return ['date' => now(self::TZ)->toDateString(), 'number' => (int) $max + 1];
    }
}
