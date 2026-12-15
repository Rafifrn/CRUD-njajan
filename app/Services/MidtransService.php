<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Midtrans Snap over Laravel's Http client (no SDK; see docs/adr/0004 and docs/payments-midtrans.md).
 *
 * The one place that knows how a payment moves: createSnapToken -> (customer pays) -> webhook / reconcile -> applyStatus.
 * Rules that must not be weakened:
 *  - the notification only says "go and look": the answer of GET /v2/{order_id}/status is the truth;
 *  - gross_amount must equal payments.amount, whoever says otherwise;
 *  - everything that changes state runs under a lock on the payment row; `paid` never goes backwards (except to `refunded`);
 *  - an order takes its queue number only here, when the payment is confirmed (docs/adr/0003 locking, docs/adr/0004).
 * Never log a key, a Snap token, a signature or a response body: only ids and status words.
 */
class MidtransService
{
    public const MAX_ATTEMPTS = 5;

    public const REASON_EXPIRED = 'Pembayaran kedaluwarsa';

    public const REASON_FAILED = 'Pembayaran gagal atau dibatalkan';

    public const REASON_PAID = 'Pembayaran diterima';

    public const REASON_RETRY = 'Percobaan bayar ulang';

    public static function enabled(): bool
    {
        return (bool) config('services.midtrans.enabled');
    }

    /** Keys needed to create a payment; missing ones fail closed, never fall back to the bypass. */
    public static function configured(): bool
    {
        return filled(config('services.midtrans.server_key')) && filled(config('services.midtrans.client_key'));
    }

    /** @return array{snap: string, api: string, js: string} */
    public static function urls(): array
    {
        return config('services.midtrans.urls.'.(config('services.midtrans.is_production') ? 'production' : 'sandbox'));
    }

    private function http(): PendingRequest
    {
        if (! self::configured()) {
            throw new MidtransException('Kunci Midtrans belum di-set.');
        }

        // Basic auth: Server Key as username, empty password
        return Http::withBasicAuth((string) config('services.midtrans.server_key'), '')->acceptJson()->asJson()->timeout(10);
    }

    /**
     * Create the Snap transaction of the payment's CURRENT attempt and store the token. Throws MidtransException on any failure.
     *
     * @return array<string, mixed> Midtrans' answer ({token, redirect_url})
     */
    public function createSnapToken(Payment $payment): array
    {
        $orders = $payment->orders()->with(['orderItems', 'tenant', 'user'])->get();
        $items = [];
        foreach ($orders as $order) {
            foreach ($order->orderItems as $item) {
                $items[] = [
                    'id' => mb_substr($item->product_type.'-'.$item->product_id, 0, 50),
                    'price' => (int) round((float) ($item->unit_price ?? $item->price)),
                    'quantity' => (int) $item->qty,
                    'name' => mb_substr($item->name.($order->tenant ? ' ('.$order->tenant->name.')' : ''), 0, 50), // Midtrans: max 50
                ];
            }
        }
        $gross = (int) round((float) $payment->amount);
        // Midtrans rejects a request whose items do not add up to gross_amount: refuse here instead
        if ($items === [] || array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $items)) !== $gross) {
            throw new MidtransException('item_details tidak sama dengan gross_amount.');
        }
        $user = $orders->first()?->user;

        try {
            $res = $this->http()->post(self::urls()['snap'], [
                'transaction_details' => ['order_id' => $payment->gateway_order_id, 'gross_amount' => $gross],
                'item_details' => $items,
                'customer_details' => ['first_name' => mb_substr($user?->name ?? 'Pelanggan', 0, 100), 'email' => $user?->email ?? 'pelanggan@example.com'],
                'expiry' => ['unit' => 'minutes', 'duration' => (int) config('services.midtrans.expiry_minutes', 30)],
                'callbacks' => ['finish' => route('payment.success', $payment->group_code)],
            ]);
        } catch (ConnectionException) {
            throw new MidtransException('Midtrans tidak terjangkau.');
        }
        if ($res->failed() || ! is_string($res->json('token')) || $res->json('token') === '') {
            throw new MidtransException('Midtrans menolak pembuatan transaksi (HTTP '.$res->status().').');
        }

        $payment->update(['snap_token' => $res->json('token')]);

        return $res->json();
    }

    /**
     * GET /v2/{order_id}/status. A transaction Midtrans has never seen answers 404 (as HTTP or in the body): returned as
     * ['status_code' => '404']. Anything else unusable (timeout, 5xx, bad key) throws, so callers can retry later.
     *
     * @return array<string, mixed>
     */
    public function fetchStatus(string $orderId): array
    {
        try {
            $res = $this->http()->get(self::urls()['api'].'/v2/'.rawurlencode($orderId).'/status');
        } catch (ConnectionException) {
            throw new MidtransException('Midtrans tidak terjangkau.');
        }
        if ($res->status() === 404) {
            return ['status_code' => '404'];
        }
        $body = $res->json();
        if ($res->failed() || ! is_array($body)) {
            throw new MidtransException('Status Midtrans tidak bisa dibaca (HTTP '.$res->status().').');
        }

        return $body;
    }

    /** Words of Midtrans -> words of ours: paid | pending | failed | expired | refunded. https://docs.midtrans.com/docs/https-notification-webhooks */
    public static function map(array $status): string
    {
        $t = (string) ($status['transaction_status'] ?? '');
        $fraud = (string) ($status['fraud_status'] ?? 'accept');
        $ok = (string) ($status['status_code'] ?? '') === '200';

        return match (true) {
            $t === 'settlement' && $ok => 'paid',
            $t === 'capture' && $ok => match ($fraud) {
                'accept' => 'paid', 'challenge' => 'pending', default => 'failed'
            }, // challenge: the merchant (nobody here) must review it
            in_array($t, ['deny', 'cancel', 'failure'], true) => 'failed',
            $t === 'expire' => 'expired',
            in_array($t, ['refund', 'partial_refund', 'chargeback'], true) => 'refunded',
            default => 'pending',
        };
    }

    /**
     * A notification that already passed the signature check. Looks the payment up, asks Midtrans for the real status and
     * applies THAT. Unknown order => no-op. Throws MidtransException (or a DB error) when it cannot decide: the caller answers 5xx
     * so Midtrans retries.
     */
    public function applyNotification(array $payload): void
    {
        $orderId = (string) ($payload['order_id'] ?? '');
        $payment = Payment::where('gateway_order_id', $orderId)->first();
        if (! $payment) {
            $old = Payment::where('group_code', preg_replace('/-\d+$/', '', $orderId))->first();
            $old
                ? Log::warning('Midtrans: notifikasi untuk percobaan lama, diabaikan (cek manual bila uang masuk)', ['payment_group' => $old->group_code, 'order_id' => mb_substr($orderId, 0, 50)])
                : Log::info('Midtrans: notifikasi untuk order_id tidak dikenal', ['order_id' => mb_substr($orderId, 0, 50)]);

            return;
        }

        $status = $this->fetchStatus($orderId); // the API response is the source of truth, the notification is only a nudge
        $this->apply($payment, $status, $payload['gross_amount'] ?? null);
    }

    /** Ask Midtrans about one pending payment (scheduler, or before a retry) and apply the answer. */
    public function reconcile(Payment $payment): void
    {
        $status = $this->fetchStatus($payment->gateway_order_id);
        if (($status['status_code'] ?? null) === '404') {
            // Midtrans never saw a charge and our clock ran out: the Snap token has expired too
            if ($payment->expires_at?->isPast()) {
                $this->transition($payment->id, 'expired', ['transaction_status' => 'expire']);
            }

            return;
        }
        $this->apply($payment, $status, null);
    }

    private function apply(Payment $payment, array $status, mixed $notifiedGross): void
    {
        $same = fn ($gross) => is_numeric($gross) && abs((float) $gross - (float) $payment->amount) < 0.005;
        if (($status['order_id'] ?? null) !== $payment->gateway_order_id
            || ! $same($status['gross_amount'] ?? null)
            || ($notifiedGross !== null && ! $same($notifiedGross))) {
            Log::warning('Midtrans: order_id/gross_amount tidak cocok dengan payment, tidak diubah', ['payment_group' => $payment->group_code]);

            return;
        }
        if ((string) ($status['transaction_status'] ?? '') === 'capture' && ($status['fraud_status'] ?? '') === 'challenge') {
            Log::info('Midtrans: capture menunggu review fraud, tetap pending', ['payment_group' => $payment->group_code]);
        }

        $this->transition($payment->id, self::map($status), $status);
    }

    /** The only writer of payments.status after creation. Idempotent; runs under a lock on the payment row. */
    private function transition(int $paymentId, string $to, array $status): void
    {
        DB::transaction(function () use ($paymentId, $to, $status) {
            $p = Payment::lockForUpdate()->findOrFail($paymentId);
            $raw = (string) ($status['transaction_status'] ?? '');

            if ($to === 'paid' && in_array($p->status, ['paid', 'refunded'], true)) {
                return; // duplicate
            }
            if ($to === 'paid' && $p->status !== 'pending') {
                // expired/failed already cancelled the orders and freed their place: nobody can be put back in the line behind others now
                $p->update(['gateway_status' => $raw]);
                Log::warning('Midtrans: late settlement ditolak, uang masuk untuk pesanan yang sudah batal (refund manual)', ['payment_group' => $p->group_code, 'payment_status' => $p->status]);

                return;
            }

            match ($to) {
                'paid' => $this->markPaid($p, $status),
                'failed', 'expired' => $p->status === 'pending' ? $this->close($p, $to, $status) : null,
                'refunded' => $p->status === 'paid' ? $this->refund($p, $raw) : null,
                default => $p->status === 'pending' && $p->gateway_status !== $raw ? $p->update(['gateway_status' => $raw]) : null,
            };
        });
    }

    private function markPaid(Payment $p, array $status): void
    {
        $orders = $p->orders()->where('status', Order::STATUS_AWAITING_PAYMENT)->orderBy('id')->get();
        // same lock as checkout / walk-in (docs/adr/0003): tenants in ascending id, then the number is read inside this transaction
        Tenant::whereIn('id', $orders->pluck('tenant_id')->unique())->orderBy('id')->lockForUpdate()->get();
        $now = now();
        if ($orders->isEmpty()) {
            Log::warning('Midtrans: lunas tetapi tidak ada pesanan yang menunggu (dibatalkan admin?), cek refund manual', ['payment_group' => $p->group_code]);
        }

        foreach ($orders as $order) {
            $queue = QueueNumber::next($order->tenant_id);
            // the order joins the line NOW: created_at / order_date are what ETA, "Tertunda" and the tenant list order by
            $order->fill(['payment_status' => 'paid', 'queue_number' => $queue['number'], 'queue_date' => $queue['date'], 'order_date' => $now]);
            $order->created_at = $now;
            $order->changeStatus('pending', null, self::REASON_PAID);
        }

        $p->update([
            'status' => 'paid',
            'paid_at' => $now,
            'method' => $status['payment_type'] ?? $p->method,
            'payment_channel' => $status['bank'] ?? $status['issuer'] ?? $status['acquirer'] ?? $status['store'] ?? null,
            'gateway_status' => $status['transaction_status'] ?? null,
            'gateway_transaction_id' => $status['transaction_id'] ?? $p->gateway_transaction_id,
        ]);
    }

    private function close(Payment $p, string $to, array $status): void
    {
        $reason = $to === 'expired' ? self::REASON_EXPIRED : self::REASON_FAILED;
        foreach ($p->orders()->where('status', Order::STATUS_AWAITING_PAYMENT)->get() as $order) {
            $order->changeStatus('dibatalkan', null, $reason); // never had a queue number: nothing to free
        }
        $p->update(['status' => $to, 'gateway_status' => $status['transaction_status'] ?? null,
            'gateway_transaction_id' => $status['transaction_id'] ?? $p->gateway_transaction_id]);
    }

    private function refund(Payment $p, string $raw): void
    {
        Log::warning('Midtrans: refund/chargeback tercatat, antrian tidak diubah', ['payment_group' => $p->group_code, 'transaction_status' => $raw]);
        $p->update(['status' => 'refunded', 'gateway_status' => $raw]);
    }

    /**
     * The Snap token the customer should pay with, or null when this payment cannot be paid (paid already, orders cancelled by
     * an admin, too many attempts). Idempotent: while the token lives the SAME token comes back (no second Midtrans transaction);
     * a new attempt ("-2") starts only after the previous one expired or failed. If Midtrans fails, nothing is changed.
     *
     * @return array{snap_token: string, expires_at: string}|null
     */
    public function tokenFor(Payment $payment): ?array
    {
        return DB::transaction(function () use ($payment) {
            $p = Payment::lockForUpdate()->findOrFail($payment->id);
            if (! $p->isMidtrans()) {
                return null;
            }
            if ($p->status === 'pending' && $p->expires_at?->isPast()) {
                $this->reconcile($p); // Midtrans may know better than our clock
                $p->refresh();
            }

            if ($p->status === 'pending') {
                $p->snap_token ?: $this->createSnapToken($p);
            } elseif (in_array($p->status, ['failed', 'expired'], true) && $p->attempts < self::MAX_ATTEMPTS && ($revive = $this->revivable($p))->isNotEmpty()) {
                $p->update(['attempts' => $p->attempts + 1, 'gateway_order_id' => $p->group_code.'-'.($p->attempts + 1), 'snap_token' => null,
                    'status' => 'pending', 'gateway_status' => null, 'expires_at' => now()->addMinutes((int) config('services.midtrans.expiry_minutes', 30))]);
                foreach ($revive as $order) {
                    $order->changeStatus(Order::STATUS_AWAITING_PAYMENT, null, self::REASON_RETRY);
                }
                $this->createSnapToken($p); // throws => the whole attempt is rolled back
            } else {
                return null;
            }

            return ['snap_token' => $p->snap_token, 'expires_at' => $p->expires_at->toIso8601String()];
        });
    }

    /** Orders this payment cancelled itself (expired/failed). One an admin cancelled stays cancelled. */
    private function revivable(Payment $p)
    {
        return $p->orders()->with('statusLogs')->where('status', 'dibatalkan')->get()
            ->filter(fn (Order $o) => $o->cancelLog()?->by_user_id === null && in_array($o->cancelLog()?->reason, [self::REASON_EXPIRED, self::REASON_FAILED], true))
            ->values();
    }
}
