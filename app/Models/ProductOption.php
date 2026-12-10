<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductOption extends Model
{
    public const MAX_DELTA = 1_000_000;

    protected $fillable = ['group_id', 'name', 'price_delta', 'sort'];

    protected $casts = ['price_delta' => 'integer'];
}
