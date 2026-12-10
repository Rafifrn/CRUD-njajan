<?php

namespace App\Support;

use Illuminate\Support\Collection;

/** Builds payloads for the user toaster (resources/js/toaster.js). Flash them with session()->flash('toast', ...). */
class Toast
{
    /** One toast for the whole checkout, even when it was split over several tenants. */
    public static function orderCreated(Collection $orders): array
    {
        $part = fn ($o) => $o->queue_number ? "No. antrian {$o->queue_number} · {$o->tenant->name}" : $o->tenant->name;
        $many = $orders->count() > 1;

        return [[
            'id' => 'created-'.$orders->first()->payment_group,
            'variant' => 'default',
            'title' => $many ? $orders->count().' pesanan dibuat' : 'Pesanan dibuat',
            'description' => $many
                ? $orders->map(fn ($o) => $o->queue_number ? "{$o->tenant->name} No. {$o->queue_number}" : $o->tenant->name)->implode(' · ')
                : $part($orders->first()),
            'action' => ['label' => 'Lihat pesanan', 'href' => route('pesanan', [], false)],
            // statuses the browser has "already seen", so the first poll only toasts real changes
            'seed' => $orders->map(fn ($o) => ['id' => $o->id, 'status' => 'pending'])->all(),
        ]];
    }

    /** Accepts one toast or a list of toasts (what other code may flash) and returns a list. */
    public static function normalize(mixed $flash): array
    {
        if (! is_array($flash) || $flash === []) {
            return [];
        }

        return array_is_list($flash) ? $flash : [$flash];
    }
}
