<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Shared by Makanan & Minuman: a product can be ordered only when it is available
 * and belongs to an existing, active tenant (tenant_id NULL is never orderable).
 */
trait Orderable
{
    public function scopeOrderable(Builder $query): Builder
    {
        return $query->where('is_available', true)
            ->whereHas('tenant', fn (Builder $t) => $t->where('is_active', true));
    }

    public function isOrderable(): bool
    {
        return $this->is_available && $this->tenant?->is_active === true;
    }
}
