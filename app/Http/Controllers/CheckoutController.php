<?php

namespace App\Http\Controllers;

use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\MidtransException;
use App\Services\MidtransService;
use App\Services\OptionPricing;
use App\Services\QueueNumber;
use App\Support\SafeLog;
use App\Support\Toast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public const MAX_QTY = 99;

    /**
     * Checkout: pecah cart jadi order per tenant, lalu buat 1 payment grup.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.product_type' => 'required|in:makanan,minuman',
            'items.*.id' => 'required|integer',
            'items.*.qty' => 'required|integer|min:1|max:'.self::MAX_QTY,
            'items.*.options' => 'nullable|array|max:30',
            'items.*.options.*' => 'integer',
        ]);

        // Gateway on but not configured: say so, never fall back to the bypass (that would give away food for free)
        $online = MidtransService::enabled();
        if ($online && ! MidtransService::configured()) {
            Log::error('Midtrans aktif tetapi MIDTRANS_SERVER_KEY / MIDTRANS_CLIENT_KEY belum di-set');

            return response()->json(['success' => false, 'message' => 'Pembayaran online belum dikonfigurasi. Hubungi pengelola.'], 503);
        }

        $user = $request->user();

        // Gabungkan baris duplikat (produk + opsi sama) lalu batasi qty total per baris.
        // Hanya id opsi yang dipercaya dari klien; harga/delta selalu dari DB.
        $items = collect($validated['items'])
            ->map(fn ($i) => [
                'product_type' => $i['product_type'],
                'id' => (int) $i['id'],
                'qty' => (int) $i['qty'],
                'options' => OptionPricing::normalize($i['options'] ?? []),
            ])
            ->groupBy(fn ($i) => $i['product_type'].':'.$i['id'].':'.implode('.', $i['options']))
            ->map(fn ($lines) => [...$lines->first(), 'qty' => (int) $lines->sum('qty')])
            ->values();

        // Validasi harga & stok server-side
        $makananIds = $items->where('product_type', 'makanan')->pluck('id');
        $minumanIds = $items->where('product_type', 'minuman')->pluck('id');

        $makanans = Makanan::with('tenant')->whereIn('id', $makananIds)->get()->keyBy('id');
        $minumans = Minuman::with('tenant')->whereIn('id', $minumanIds)->get()->keyBy('id');

        // Susun item + ambil tenant_id dari produk
        $prepared = [];
        $max = (int) config('njajan.max_order_total');
        $perTenant = [];
        foreach ($items as $item) {
            $product = $item['product_type'] === 'makanan'
                ? ($makanans[$item['id']] ?? null)
                : ($minumans[$item['id']] ?? null);

            if (! $product) {
                return $this->reject('Produk tidak ditemukan.');
            }
            if (! $product->isOrderable()) {
                return $this->reject("Produk {$product->name} tidak tersedia.");
            }
            if ($item['qty'] > self::MAX_QTY) {
                return $this->reject("Jumlah {$product->name} maksimal ".self::MAX_QTY.'.');
            }

            try {
                $picked = OptionPricing::resolve($product, $item['options']);
            } catch (ValidationException $e) {
                return $this->reject($e->validator->errors()->first());
            }

            $unit = (int) round((float) $product->price) + $picked['delta'];
            // reject before the transaction: one tenant's order must fit orders.total (line subtotal and running sum)
            $perTenant[$product->tenant_id] = ($perTenant[$product->tenant_id] ?? 0) + $unit * $item['qty'];
            if ($unit * $item['qty'] > $max || $perTenant[$product->tenant_id] > $max) {
                return $this->reject('Total pesanan untuk '.($product->tenant?->name ?? 'toko').' melebihi batas Rp'.number_format($max, 0, ',', '.').'.');
            }
            $prepared[] = [
                'product_type' => $item['product_type'],
                'product' => $product,
                'qty' => $item['qty'],
                'unit_price' => $unit,
                'options' => $picked['snapshot'] ?: null,
                'subtotal' => $unit * $item['qty'],
            ];
        }

        $groupCode = 'PAY-'.strtoupper(Str::random(10));

        try {
            DB::beginTransaction();

            // Pecah per tenant. Kunci baris tenant berurutan id naik (cegah deadlock antar checkout) —
            // kunci ini juga yang menserialkan nomor antrian per tenant.
            $byTenant = collect($prepared)->groupBy(fn ($i) => $i['product']->tenant_id)->sortKeys();
            $tenants = Tenant::whereIn('id', $byTenant->keys())->orderBy('id')->lockForUpdate()->get();

            // Cek buka/tutup pada baris tenant yang baru dikunci (bukan salinan lama): toko yang tutup
            // di tengah checkout tidak boleh lolos.
            if ($closed = $tenants->first(fn (Tenant $t) => ! $t->isOpenNow())) {
                DB::rollBack();

                return $this->reject("Toko {$closed->name} sedang tutup.");
            }

            $orders = [];
            foreach ($byTenant as $tenantId => $tenantItems) {
                // paid online orders get their number when the payment is confirmed (docs/adr/0004), not here
                $queue = $online ? ['date' => now(QueueNumber::TZ)->toDateString(), 'number' => null] : QueueNumber::next($tenantId);
                $total = $tenantItems->sum('subtotal');

                $order = Order::create([
                    'user_id' => $user->id,
                    'tenant_id' => $tenantId,
                    'kode' => 'ORD-'.strtoupper(Str::random(8)),
                    'payment_group' => $groupCode,
                    'items' => $tenantItems->map(fn ($i) => [
                        'id' => $i['product']->id,
                        'product_type' => $i['product_type'],
                        'name' => $i['product']->name,
                        'price' => $i['unit_price'],
                        'options' => $i['options'],
                        'qty' => $i['qty'],
                        'subtotal' => $i['subtotal'],
                    ])->all(),
                    'total' => $total,
                    'status' => $online ? Order::STATUS_AWAITING_PAYMENT : 'pending',
                    'payment_status' => 'unpaid',
                    'order_date' => now(),
                    'queue_date' => $queue['date'],
                    'queue_number' => $queue['number'],
                ]);

                foreach ($tenantItems as $i) {
                    $order->orderItems()->create([
                        'product_type' => $i['product_type'],
                        'product_id' => $i['product']->id,
                        'name' => $i['product']->name,
                        'price' => $i['unit_price'],
                        'unit_price' => $i['unit_price'],
                        'prep_minutes' => $i['product']->effectivePrepMinutes(),
                        'options' => $i['options'],
                        'qty' => $i['qty'],
                        'subtotal' => $i['subtotal'],
                    ]);
                }

                $orders[] = $order;
            }

            $payment = Payment::create([
                'group_code' => $groupCode,
                'amount' => collect($prepared)->sum('subtotal'),
                'status' => 'pending',
                'provider' => $online ? 'midtrans' : 'bypass',
                ...($online ? ['gateway_order_id' => $groupCode.'-1', 'attempts' => 1, 'expires_at' => now()->addMinutes((int) config('services.midtrans.expiry_minutes', 30))] : []),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            // OWASP: never echo exception text to the client, and never log its message (SQL bindings = PII)
            Log::error('Checkout gagal', SafeLog::context($e, ['user_id' => $user->id, 'payment_group' => $groupCode]));

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat pesanan. Silakan coba lagi.',
            ], 500);
        }

        if ($online) {
            return $this->snapResponse($payment, $orders);
        }

        // BYPASS PAYMENT (MIDTRANS_ENABLED=false: dev / CI / rollback) - auto mark as paid
        $payment->update([
            'method' => 'bypass',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        foreach ($orders as $order) {
            $order->update(['payment_status' => 'paid']);
        }

        // shown by the toaster on the page the browser lands on next (payment.success)
        session()->flash('toast', Toast::orderCreated(collect($orders)));

        return response()->json([
            'success' => true,
            'message' => 'Pesanan berhasil dibuat dan otomatis terbayar.',
            'payment_group' => $groupCode,
            'orders' => collect($orders)->map(fn ($o) => ['id' => $o->id, 'kode' => $o->kode, 'tenant' => $o->tenant->name, 'queue_number' => $o->queue_number, 'total' => $o->total]),
            'redirect_url' => route('payment.success', ['groupCode' => $groupCode]),
        ]);
    }

    /** Online: orders waiting for payment + the Snap token. A Midtrans failure keeps the orders; the pay page offers "Bayar sekarang" again. */
    private function snapResponse(Payment $payment, array $orders)
    {
        $json = ['payment_group' => $payment->group_code, 'client_key_present' => MidtransService::configured(), 'redirect_url' => route('payment.pay', $payment->group_code),
            'orders' => collect($orders)->map(fn ($o) => ['id' => $o->id, 'kode' => $o->kode, 'tenant' => $o->tenant->name, 'queue_number' => null, 'total' => $o->total])];
        try {
            $token = app(MidtransService::class)->tokenFor($payment);
        } catch (MidtransException $e) {
            Log::error('Midtrans: token Snap gagal dibuat', SafeLog::context($e, ['payment_group' => $payment->group_code]));

            return response()->json($json + ['success' => false, 'snap_token' => null, 'message' => 'Pembayaran belum bisa dimulai. Pesananmu tersimpan, coba lagi dari halaman bayar.'], 502);
        }

        return response()->json($json + ['success' => true, 'snap_token' => $token['snap_token'] ?? null, 'message' => 'Pesanan dibuat. Selesaikan pembayaran untuk masuk antrian.']);
    }

    /** Halaman bayar: memuat snap.js (hanya di sini) dan membuka popup. */
    public function pay(string $groupCode)
    {
        $payment = Payment::where('group_code', $groupCode)->with('orders.tenant')->firstOrFail();
        $this->authorizePayment($payment);
        if (! $payment->isMidtrans() || ! MidtransService::enabled() || in_array($payment->status, ['paid', 'refunded'], true)) {
            return redirect()->route('payment.success', $groupCode);
        }

        return view('payment.pay', ['payment' => $payment, 'snapJs' => MidtransService::urls()['js'], 'clientKey' => config('services.midtrans.client_key'),
            'sandbox' => ! config('services.midtrans.is_production')]);
    }

    /** Snap token for the popup: the same one while it lives, a new attempt only after expiry/failure. Never says why it refuses. */
    public function snap(string $groupCode)
    {
        $payment = Payment::where('group_code', $groupCode)->with('orders')->firstOrFail();
        $this->authorizePayment($payment);
        abort_unless(MidtransService::enabled(), 404);

        try {
            $token = app(MidtransService::class)->tokenFor($payment);
        } catch (MidtransException $e) {
            Log::error('Midtrans: token Snap gagal dibuat', SafeLog::context($e, ['payment_group' => $groupCode]));

            return response()->json(['message' => 'Pembayaran belum bisa dimulai. Coba lagi sebentar.'], 502);
        }

        return $token
            ? response()->json($token)->header('Cache-Control', 'no-store')
            : response()->json(['message' => 'Pesanan ini tidak bisa dibayar lagi.'], 409);
    }

    /** Poll target of the success page: state straight from the DB (the browser's own callbacks decide nothing). */
    public function state(string $groupCode)
    {
        $payment = Payment::where('group_code', $groupCode)->with('orders')->firstOrFail();
        $this->authorizePayment($payment);

        return response()->json([
            'status' => $payment->status,
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'orders' => $payment->orders->map(fn ($o) => ['kode' => $o->kode, 'status' => $o->status, 'queue_number' => $o->queue_number])->values(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Halaman hasil bayar. Isinya dari DB (diisi webhook / reconcile); ?transaction_status= di URL tidak dipercaya.
     */
    public function success(string $groupCode)
    {
        $payment = Payment::where('group_code', $groupCode)
            ->with('orders.orderItems', 'orders.tenant')
            ->firstOrFail();
        $this->authorizePayment($payment);

        return view('payment.success', compact('payment'));
    }

    /**
     * Halaman gagal/batal bayar.
     */
    public function failed(string $groupCode)
    {
        $payment = Payment::where('group_code', $groupCode)
            ->with('orders')
            ->firstOrFail();
        $this->authorizePayment($payment);

        return view('payment.failed', compact('payment'));
    }

    private function reject(string $message)
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }

    private function authorizePayment(Payment $payment): void
    {
        $user = request()->user();
        abort_unless(
            $user->role === 'admin' || $payment->orders->contains('user_id', $user->id),
            403,
            'Akses ditolak.'
        );
    }
}
