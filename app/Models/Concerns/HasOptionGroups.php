<?php

namespace App\Models\Concerns;

use App\Models\ProductOptionGroup;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Option groups for a product row in makanans/minumen (type = 'makanan'|'minuman'). */
trait HasOptionGroups
{
    abstract public static function optionType(): string;

    public function optionGroups(): HasMany
    {
        return $this->hasMany(ProductOptionGroup::class, 'product_id')
            ->where('product_type', static::optionType())
            ->orderBy('sort')->orderBy('id');
    }
}
