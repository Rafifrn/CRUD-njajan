<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'group_code',
        'provider',
        'gateway_order_id',
        'snap_token',
        'gateway_transaction_id',
        'expires_at',
        'gateway_status',
        'attempts',
        'xendit_invoice_id', // legacy rows only
        'status',
        'method',
        'payment_channel',
        'amount',
        'invoice_url',
        'paid_at',
        'cash_received',
        'change_amount',
        'received_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
        'cash_received' => 'decimal:2',
        'change_amount' => 'decimal:2',
    ];

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function methodLabel(): string
    {
        return match ($this->method) {
            'cash' => 'Tunai',
            'qris_static' => 'QRIS',
            null, 'bypass', 'xendit_bypass' => 'Online', // xendit_bypass: rows from before Round 7
            'gopay' => 'GoPay',
            'qris' => 'QRIS',
            'shopeepay' => 'ShopeePay',
            'bank_transfer' => 'Transfer bank',
            'echannel' => 'Mandiri Bill',
            'credit_card' => 'Kartu',
            'cstore' => 'Gerai retail',
            default => strtoupper($this->method),
        };
    }

    public function isMidtrans(): bool
    {
        return $this->provider === 'midtrans';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'paid' => 'Lunas',
            'pending' => 'Menunggu pembayaran',
            'expired' => 'Kedaluwarsa',
            'failed' => 'Gagal',
            'refunded' => 'Dikembalikan',
            default => ucfirst((string) $this->status),
        };
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'payment_group', 'group_code');
    }
}
