<?php

namespace App\Http\Controllers;

use App\Services\MidtransService;
use App\Support\SafeLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /midtrans/notification (no auth, no CSRF, throttled). Midtrans retries anything that is not 2xx.
 * 400 = not a notification, 403 = bad signature, 503 = could not decide (retry me), 200 = handled or deliberately ignored.
 * https://docs.midtrans.com/docs/https-notification-webhooks, https://docs.midtrans.com/docs/access-keys
 */
class MidtransNotificationController extends Controller
{
    public function __invoke(Request $request, MidtransService $midtrans)
    {
        abort_unless(MidtransService::enabled(), 404);

        $keys = array_values(array_filter((array) config('services.midtrans.signature_keys')));
        if ($keys === []) {
            Log::error('Midtrans: MIDTRANS_SIGNATURE_KEY belum di-set, notifikasi ditolak');

            return response()->json(['message' => 'Not configured'], 503);
        }

        $payload = $request->json()->all() ?: $request->all();
        foreach (['order_id', 'status_code', 'gross_amount'] as $field) {
            if (! is_scalar($payload[$field] ?? null) || $payload[$field] === '') {
                return response()->json(['message' => 'Invalid notification'], 400);
            }
        }
        [$orderId, $code, $gross] = [(string) $payload['order_id'], (string) $payload['status_code'], (string) $payload['gross_amount']];

        // SHA512(order_id + status_code + gross_amount + SignatureSecretKey); the current and the previous secret are both accepted
        $given = is_string($payload['signature_key'] ?? null) ? strtolower($payload['signature_key']) : '';
        $valid = false;
        foreach ($keys as $key) {
            $valid = hash_equals(hash('sha512', $orderId.$code.$gross.$key), $given) || $valid; // no early exit: same work for every key
        }
        if (! $valid) {
            Log::warning('Midtrans: signature notifikasi tidak valid', ['order_id' => preg_match('/^[\w.~-]{1,50}$/', $orderId) ? $orderId : '(invalid)']);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        try {
            $midtrans->applyNotification($payload);
        } catch (\Throwable $e) {
            Log::error('Midtrans: notifikasi belum bisa diproses, minta kirim ulang', SafeLog::context($e));

            return response()->json(['message' => 'Try again'], 503);
        }

        return response()->json(['received' => true]);
    }
}
