<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'tenant_id',
        'kode',
        'payment_group',
        'items',
        'total',
        'status',
        'payment_status',
        'order_date',
        'source',
        'customer_name',
        'customer_phone',
        'created_by',
        'queue_date',
        'queue_number',
    ];

    public const SOURCE_ONLINE = 'online';

    public const SOURCE_WALK_IN = 'walk_in';

    public const STATUS_LABELS = ['pending' => 'Menunggu', 'diproses' => 'Diproses', 'selesai' => 'Selesai', 'dibatalkan' => 'Dibatalkan'];

    public static function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucfirst((string) $status);
    }

    /** The audit row that cancelled this order (reason + who), if any. Expects statusLogs to be loaded. */
    public function cancelLog(): ?OrderStatusLog
    {
        return $this->statusLogs->where('to_status', 'dibatalkan')->sortByDesc('id')->first();
    }

    protected $casts = [
        'items' => 'array',
        'order_date' => 'datetime',
        'queue_date' => 'date:Y-m-d',
        'total' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function statusLogs()
    {
        return $this->hasMany(OrderStatusLog::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class, 'payment_group', 'group_code');
    }

    /** "No. 7" or null for legacy orders. */
    public function getQueueLabelAttribute(): ?string
    {
        return $this->queue_number ? 'No. '.$this->queue_number : null;
    }

    public function isWalkIn(): bool
    {
        return $this->source === self::SOURCE_WALK_IN;
    }

    /** Change status and append an audit row; callers decide which transitions are allowed. */
    public function changeStatus(string $to, ?User $by, ?string $reason = null): void
    {
        DB::transaction(function () use ($to, $by, $reason) {
            $from = $this->status;
            $this->update(['status' => $to]);
            $this->statusLogs()->create([
                'from_status' => $from,
                'to_status' => $to,
                'by_user_id' => $by?->id,
                'reason' => $reason,
            ]);
        });
    }

    /** Name to call the customer by: walk-in name, else the account name (user may be deleted). */
    public function getCustomerLabelAttribute(): string
    {
        return $this->customer_name ?? $this->user?->name ?? 'Pelanggan';
    }

    public function getIsAktifAttribute(): bool
    {
        return in_array($this->status, ['pending', 'diproses']);
    }
}
