<?php

namespace App\Support;

use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Tenant;
use Illuminate\Support\Collection;

/** Active tenants for the /home cards: open ones first (silently), then A–Z. Fixed number of queries whatever the tenant count. */
class HomeTenants
{
    private const THUMBS = 3;

    /** @return Collection<int, Tenant> with ->menu_count, ->min_price (int|null) and ->thumbs (up to 3 image paths) */
    public static function load(): Collection
    {
        $available = fn ($q) => $q->where('is_available', true);

        $tenants = Tenant::where('is_active', true)
            ->withCount(['makanans', 'minumen'])
            ->withMin(['makanans as makanans_min' => $available], 'price')
            ->withMin(['minumen as minumen_min' => $available], 'price')
            ->orderBy('name')->get();

        // shortcut: newest 400 photos overall, not a per-tenant window; fine while the catalogue is small
        $photos = collect([Makanan::class, Minuman::class])
            ->flatMap(fn ($model) => $model::query()->whereIn('tenant_id', $tenants->modelKeys())->where('is_available', true)
                ->where('image', '!=', '')->whereNotNull('image')->latest('id')->limit(400)->get(['tenant_id', 'image']))
            ->groupBy('tenant_id');

        foreach ($tenants as $t) {
            $t->menu_count = $t->makanans_count + $t->minumen_count;
            $t->min_price = collect([$t->makanans_min, $t->minumen_min])->filter(fn ($p) => $p !== null)->min();
            $t->thumbs = ($photos[$t->id] ?? collect())->pluck('image')->unique()->take(self::THUMBS)->values();
        }

        // sortBy is stable: A–Z is kept inside each group
        return $tenants->sortBy(fn (Tenant $t) => $t->isOpenNow() ? 0 : 1)->values();
    }
}
