<?php

namespace App\Services;

use App\Models\Order;

/**
 * Per-tenant daily queue number ("No. 1, 2, 3…"), resetting at 00:00 Asia/Jakarta.
 * Callers MUST hold the tenant row lock (Tenant::lockForUpdate) inside the order-creating transaction;
 * the unique index (tenant_id, queue_date, queue_number) is the backstop, not the mechanism.
 */
class QueueNumber
{
    public const TZ = 'Asia/Jakarta';

    /** @return array{date:string, number:int} */
    public static function next(int $tenantId): array
    {
        $date = now(self::TZ)->toDateString();

        // locking read: under MySQL REPEATABLE READ a plain MAX could use a stale snapshot
        $max = Order::where('tenant_id', $tenantId)->where('queue_date', $date)->lockForUpdate()->max('queue_number');

        return ['date' => $date, 'number' => (int) $max + 1];
    }
}
