<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_type',
        'product_id',
        'name',
        'price',
        'qty',
        'subtotal',
        'options',
        'unit_price',
        'prep_minutes',
    ];

    protected $casts = ['options' => 'array'];

    /** "Ukuran: Besar · Topping: Boba, Pudding" from the snapshot; null when nothing was chosen. */
    public function getOptionsLabelAttribute(): ?string
    {
        if (! $this->options) {
            return null;
        }

        return collect($this->options)->groupBy('group')
            ->map(fn ($rows, $group) => $group.': '.$rows->pluck('option')->implode(', '))
            ->implode(' · ');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->product_type === 'makanan'
            ? $this->belongsTo(Makanan::class, 'product_id')
            : $this->belongsTo(Minuman::class, 'product_id');
    }
}
