<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderStatusLog extends Model
{
    public const UPDATED_AT = null; // append-only audit trail

    protected $fillable = ['order_id', 'from_status', 'to_status', 'by_user_id', 'reason'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function byUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }
}
