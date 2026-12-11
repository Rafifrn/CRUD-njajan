<?php

namespace App\Models;

use App\Models\Concerns\HasOptionGroups;
use App\Models\Concerns\Orderable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Minuman extends Model
{
    use HasOptionGroups, Orderable, SoftDeletes;

    protected $table = 'minumen';

    protected $fillable = ['name', 'slug', 'description', 'image', 'price', 'region', 'tenant_id', 'is_available', 'calories', 'prep_minutes'];

    public static function optionType(): string
    {
        return 'minuman';
    }

    protected $casts = [
        'calories' => 'integer',
        'prep_minutes' => 'integer',
        'is_available' => 'boolean',
        'price' => 'decimal:2',
    ];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
