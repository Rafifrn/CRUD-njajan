<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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
        'processing_at',
        'ready_at',
        'completed_at',
    ];

    public const SOURCE_ONLINE = 'online';

    public const SOURCE_WALK_IN = 'walk_in';

    /** Placed online, not yet paid: outside the line (no queue number, no ETA, not in the tenant's list). docs/adr/0004. */
    public const STATUS_AWAITING_PAYMENT = 'menunggu_pembayaran';

    public const STATUS_PROCESSING = 'diproses';

    /** 'selesai' = ready for pickup (shown "Siap diambil"; the value predates auto-complete, so it was not renamed). */
    public const STATUS_READY = 'selesai';

    /** 'diambil' = picked up / auto-completed (shown "Selesai"). Terminal; only Riwayat shows it to customers. */
    public const STATUS_PICKED_UP = 'diambil';

    public const STATUS_LABELS = ['menunggu_pembayaran' => 'Menunggu pembayaran', 'pending' => 'Menunggu', 'diproses' => 'Diproses', 'selesai' => 'Siap diambil', 'diambil' => 'Selesai', 'dibatalkan' => 'Dibatalkan'];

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
        'processing_at' => 'datetime',
        'ready_at' => 'datetime',
        'completed_at' => 'datetime',
        'queue_date' => 'date:Y-m-d',
        'total' => 'decimal:2',
    ];

    /** The one place processing_at / ready_at / completed_at follow status, whichever path changed it (tenant, admin, kasir, command). */
    protected static function booted(): void
    {
        static::saving(function (Order $order) {
            if (! $order->isDirty('status')) {
                return;
            }
            // an explicitly set value (tests, imports) wins over the automatic stamp
            $stamp = fn (string $column, $value) => $order->isDirty($column) || $order->setAttribute($column, $value);

            if ($order->status === self::STATUS_PROCESSING) {
                $stamp('processing_at', now());
            } elseif ($order->status !== self::STATUS_READY && $order->status !== self::STATUS_PICKED_UP) {
                $order->processing_at = null; // back to pending / cancelled: the ETA clock stops
            } // ready / picked up keep processing_at (when cooking started)

            if ($order->status === self::STATUS_READY) {
                $stamp('ready_at', now());
                $stamp('completed_at', null);
            } elseif ($order->status === self::STATUS_PICKED_UP) {
                $stamp('completed_at', now());
            } else { // moved back (or never ready): the countdown no longer applies
                $order->ready_at = null;
                $order->completed_at = null;
            }
        });
    }

    public static function autoCompleteMinutes(): int
    {
        return max(1, (int) config('njajan.auto_complete_minutes', 60));
    }

    private static function readyBefore(): Carbon
    {
        return now()->subMinutes(self::autoCompleteMinutes());
    }

    /** Ready for pickup and not yet past the auto-complete window. A missing ready_at never expires (the command ignores it too). */
    public function scopeReady(Builder $q): void
    {
        $q->where('status', self::STATUS_READY)
            ->where(fn ($w) => $w->whereNull('ready_at')->orWhere('ready_at', '>', self::readyBefore()));
    }

    /** Picked up, or ready for longer than the window (so the UI is right even if the scheduler lags). */
    public function scopeCompleted(Builder $q): void
    {
        $q->where(fn ($w) => $w->where('status', self::STATUS_PICKED_UP)
            ->orWhere(fn ($x) => $x->where('status', self::STATUS_READY)->where('ready_at', '<=', self::readyBefore())));
    }

    /** In progress or waiting for pickup: what a tenant queue and "Pesanan aktif" show. */
    public function scopeActive(Builder $q): void
    {
        $q->where(fn ($w) => $w->whereIn('status', ['pending', 'diproses'])->orWhere(fn ($x) => $x->ready()));
    }

    /** Start of today in Asia/Jakarta, in the app timezone the created_at column is stored in. */
    private static function todayStart(): Carbon
    {
        return now('Asia/Jakarta')->startOfDay()->setTimezone(config('app.timezone'));
    }

    /** "Tertunda": still pending but created before today (Asia/Jakarta); nobody started it, so it is no longer part of the line. */
    public function scopeStale(Builder $q): void
    {
        $q->where('status', 'pending')->where('created_at', '<', self::todayStart());
    }

    /**
     * The line a tenant is actually working: active() minus Tertunda orders. The ONE rule behind both the ETA ("who is ahead")
     * and the queue number (QueueNumber::next); a Tertunda order that gets processed rejoins it.
     */
    public function scopeQueueing(Builder $q): void
    {
        // orWhereNull: SQL's NOT(NULL) would drop a legacy row without created_at, which isStale() treats as not stale
        $q->active()->where(fn ($w) => $w->whereNot(fn ($s) => $s->stale())->orWhereNull('created_at'));
    }

    public function isStale(): bool
    {
        return $this->status === 'pending' && $this->created_at !== null && $this->created_at->lt(self::todayStart());
    }

    /** "Tertunda sejak kemarin" / "Tertunda sejak 8 Des"; null when the order is not Tertunda. */
    public function getStaleLabelAttribute(): ?string
    {
        if (! $this->isStale()) {
            return null;
        }
        $day = $this->created_at->copy()->setTimezone('Asia/Jakarta')->startOfDay();

        return 'Tertunda sejak '.($day->equalTo(now('Asia/Jakarta')->subDay()->startOfDay()) ? 'kemarin' : $day->translatedFormat('j M'));
    }

    /** Everything a customer still sees on Pesanan Saya / Beranda: active, waiting for payment, and cancelled. */
    public function scopeNotCompleted(Builder $q): void
    {
        $q->where(fn ($w) => $w->active()->orWhereIn('status', [self::STATUS_AWAITING_PAYMENT, 'dibatalkan']));
    }

    /** Hides what was cancelled before it was ever paid (expired / failed online checkout): the tenant never owed it anything. */
    public function scopeEverPaid(Builder $q): void
    {
        $q->where(fn ($w) => $w->where('payment_status', '!=', 'unpaid')->orWhere('source', self::SOURCE_WALK_IN));
    }

    /** Leaves the tenant's active queue: completed or cancelled. */
    public function scopeInactive(Builder $q): void
    {
        $q->where(fn ($w) => $w->completed()->orWhere('status', 'dibatalkan'));
    }

    /** Status to show: an expired 'selesai' already reads as picked up before the scheduler has moved it. */
    public function getDisplayStatusAttribute(): string
    {
        return $this->status === self::STATUS_READY && $this->ready_at && $this->ready_at->lte(self::readyBefore())
            ? self::STATUS_PICKED_UP
            : (string) $this->status;
    }

    /** When a ready order completes itself; null for any other status. */
    public function getAutoCompleteAtAttribute(): ?Carbon
    {
        return $this->status === self::STATUS_READY && $this->ready_at
            ? $this->ready_at->copy()->addMinutes(self::autoCompleteMinutes())
            : null;
    }

    /**
     * Move every expired 'selesai' order to 'diambil' (completed_at = ready_at + window) with an audit row.
     * Idempotent: each row is claimed with status='selesai' in the UPDATE, so a tenant tapping "Sudah diambil"
     * or a second runner never double-completes. Returns how many this call completed.
     */
    public static function completeExpired(): int
    {
        $done = 0;
        self::query()->where('status', self::STATUS_READY)->where('ready_at', '<=', self::readyBefore())
            ->chunkById(200, function ($orders) use (&$done) {
                foreach ($orders as $order) {
                    $done += DB::transaction(function () use ($order) {
                        $moved = self::whereKey($order->id)->where('status', self::STATUS_READY)->update([
                            'status' => self::STATUS_PICKED_UP,
                            'completed_at' => $order->ready_at->copy()->addMinutes(self::autoCompleteMinutes()),
                        ]);
                        if ($moved) {
                            $order->statusLogs()->create([
                                'from_status' => self::STATUS_READY,
                                'to_status' => self::STATUS_PICKED_UP,
                                'by_user_id' => null,
                                'reason' => 'Otomatis selesai',
                            ]);
                        }

                        return $moved;
                    });
                }
            });

        return $done;
    }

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

    public function isAwaitingPayment(): bool
    {
        return $this->status === self::STATUS_AWAITING_PAYMENT;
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
