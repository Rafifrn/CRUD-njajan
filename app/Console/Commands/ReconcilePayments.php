<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\MidtransService;
use App\Support\SafeLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for a missed or delayed notification: asks Midtrans about every pending payment that is past its expires_at or has
 * not been looked at for 5 minutes, and applies the answer (paid, failed, expired). Needs the Laravel scheduler (routes/console.php).
 * https://docs.midtrans.com/docs/https-notification-webhooks ("Delayed or Missed Notification")
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Cek ke Midtrans pembayaran yang masih pending (terlambat / tanpa notifikasi) dan terapkan statusnya';

    public function handle(MidtransService $midtrans): int
    {
        if (! MidtransService::enabled()) {
            return self::SUCCESS;
        }

        $done = 0;
        Payment::where('provider', 'midtrans')->where('status', 'pending')->whereNotNull('gateway_order_id')
            ->where(fn ($q) => $q->where('expires_at', '<=', now())->orWhere('updated_at', '<=', now()->subMinutes(5)))
            ->chunkById(100, function ($payments) use ($midtrans, &$done) {
                foreach ($payments as $payment) {
                    try {
                        $midtrans->reconcile($payment);
                        $payment->touch(); // looked at: the next check is 5 minutes away (or at once when expired and still open)
                        $done++;
                    } catch (\Throwable $e) { // one payment's trouble must not stop the others; the next minute retries
                        Log::warning('Midtrans: reconcile gagal untuk satu payment', SafeLog::context($e, ['payment_group' => $payment->group_code]));
                    }
                }
            });

        $this->info("Diperiksa: {$done}");

        return self::SUCCESS;
    }
}
