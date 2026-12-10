<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Collection;

/** Today's orders of the signed-in customer, loaded once per request (layout boot data, /home strip, /pesanan/status). */
class MyOrders
{
    public const ACTIVE = ['pending', 'diproses'];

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
                ->latest('id')
                ->limit(50)
                ->get());
        }

        return $cache->get($key);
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
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }
}
