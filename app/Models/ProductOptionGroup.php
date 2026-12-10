<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductOptionGroup extends Model
{
    public const MAX_GROUPS = 10;

    public const MAX_OPTIONS = 20;

    protected $fillable = ['product_type', 'product_id', 'name', 'selection', 'is_required', 'sort'];

    protected $casts = ['is_required' => 'boolean'];

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class, 'group_id')->orderBy('sort')->orderBy('id');
    }
}
