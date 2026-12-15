<?php

namespace App\Services;

use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cashier places a paid order for a walk-in customer (Tunai / QRIS statis confirmed by the cashier).
 * Tenant scope comes from the authenticated cashier; prices and totals come from the DB only.
 */
class WalkInOrderService
{
    public const MAX_QTY = 99;

    public const MAX_CASH = 100_000_000;

    public const METHODS = ['cash', 'qris_static'];

    // shortcut: anonymous orders are recognised by this label; a cashier typing "Walk-in #…" as a name
    // also bumps the counter. Add an is_anonymous column if that ever matters.
    public const ANON_PREFIX = 'Walk-in #';

    /**
     * @param  array<int, array{type:string,id:int,qty:int}>  $cart
     */
    public function create(User $kasir, array $cart, ?string $customerName, ?string $customerPhone, string $method, ?int $cashReceived, string $idempotencyKey): Order
    {
        $tenant = $kasir->tenant;
        if ($kasir->role !== 'tenant' || ! $tenant || ! $tenant->is_active) {
            throw new AuthorizationException('Kasir tidak terhubung ke toko aktif.');
        }
        if (! in_array($method, self::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Metode bayar tidak valid.']);
        }

        // Scoped to the cashier so one tenant can never collide with (or read) another tenant's key.
        $groupCode = 'KSR-'.strtoupper(substr(hash('sha256', $kasir->id.'|'.$idempotencyKey), 0, 24));

        try {
            return DB::transaction(function () use ($kasir, $tenant, $cart, $customerName, $customerPhone, $method, $cashReceived, $groupCode) {
                // Serialises kasir orders per tenant (Walk-in #N numbering + idempotency re-check). No-op on sqlite.
                $locked = Tenant::whereKey($tenant->id)->lockForUpdate()->first();

                if ($existing = $this->existing($groupCode, $tenant->id)) {
                    return $existing;
                }
                // after the idempotency check so a retry of an already-saved order still succeeds; fresh row, not the session copy
                if (! $locked?->isOpenNow()) {
                    throw ValidationException::withMessages(['pay' => 'Toko sedang tutup. Buka toko di Pengaturan Toko untuk menerima pesanan walk-in.']);
                }

                $lines = $this->priceLines($tenant->id, $cart);
                $total = array_sum(array_column($lines, 'subtotal'));

                if ($method === 'cash' && ($cashReceived === null || $cashReceived < $total)) {
                    throw ValidationException::withMessages(['cashReceived' => 'Uang diterima kurang dari total (Rp'.number_format($total, 0, ',', '.').').']);
                }
                if ($method === 'cash' && $cashReceived > self::MAX_CASH) {
                    throw ValidationException::withMessages(['cashReceived' => 'Uang diterima tidak wajar.']);
                }

                $queue = QueueNumber::next($tenant->id);
                $now = now();
                $name = trim((string) $customerName);
                if ($name === '') {
                    // daily sequence of anonymous walk-ins per tenant (named orders don't use a number);
                    // order_date is stored in app time (Asia/Jakarta = WIB)
                    $n = Order::where('tenant_id', $tenant->id)
                        ->where('source', Order::SOURCE_WALK_IN)
                        ->where('customer_name', 'like', self::ANON_PREFIX.'%')
                        ->where('order_date', '>=', $now->copy()->startOfDay())
                        ->where('order_date', '<', $now->copy()->addDay()->startOfDay())
                        ->count() + 1;
                    $name = self::ANON_PREFIX.$n;
                }

                Payment::create([
                    'group_code' => $groupCode,
                    'status' => 'paid',
                    'provider' => 'manual', // kasir: cash / static QRIS confirmed by the cashier, never the gateway (DECISIONS round 1 #3)
                    'method' => $method,
                    'amount' => $total,
                    'cash_received' => $method === 'cash' ? $cashReceived : null,
                    'change_amount' => $method === 'cash' ? $cashReceived - $total : null,
                    'received_by' => $kasir->id,
                    'paid_at' => $now,
                ]);

                $order = Order::create([
                    'user_id' => null,
                    'tenant_id' => $tenant->id,
                    'source' => Order::SOURCE_WALK_IN,
                    'customer_name' => $name,
                    'customer_phone' => $customerPhone ?: null,
                    'created_by' => $kasir->id,
                    'kode' => 'ORD-'.strtoupper(Str::random(8)),
                    'payment_group' => $groupCode,
                    'items' => array_map(fn ($l) => [
                        'id' => $l['product']->id,
                        'product_type' => $l['type'],
                        'name' => $l['product']->name,
                        'price' => $l['price'],
                        'options' => $l['options'],
                        'qty' => $l['qty'],
                        'subtotal' => $l['subtotal'],
                    ], $lines),
                    'total' => $total,
                    'status' => 'pending',
                    'payment_status' => 'paid',
                    'order_date' => $now,
                    'queue_date' => $queue['date'],
                    'queue_number' => $queue['number'],
                ]);

                foreach ($lines as $l) {
                    $order->orderItems()->create([
                        'product_type' => $l['type'],
                        'product_id' => $l['product']->id,
                        'name' => $l['product']->name,
                        'price' => $l['price'],
                        'unit_price' => $l['price'],
                        'prep_minutes' => $l['product']->effectivePrepMinutes(),
                        'options' => $l['options'],
                        'qty' => $l['qty'],
                        'subtotal' => $l['subtotal'],
                    ]);
                }

                $order->statusLogs()->create(['from_status' => null, 'to_status' => 'pending', 'by_user_id' => $kasir->id]);

                return $order;
            });
        } catch (UniqueConstraintViolationException $e) {
            // concurrent duplicate submit lost the race on payments.group_code
            return $this->existing($groupCode, $tenant->id) ?? throw $e;
        }
    }

    private function existing(string $groupCode, int $tenantId): ?Order
    {
        return Order::where('payment_group', $groupCode)->where('tenant_id', $tenantId)->first();
    }

    /**
     * Merge duplicate lines, load products scoped to the tenant, price from DB.
     *
     * @return array<int, array{type:string,product:Makanan|Minuman,qty:int,price:int,subtotal:int}>
     */
    private function priceLines(int $tenantId, array $cart): array
    {
        $merged = [];
        foreach ($cart as $line) {
            $type = $line['type'] ?? null;
            if (! in_array($type, ['makanan', 'minuman'], true)) {
                throw ValidationException::withMessages(['cart' => 'Ada menu yang tidak valid.']);
            }
            $ids = OptionPricing::normalize($line['options'] ?? []);
            $key = $type.':'.(int) $line['id'].':'.implode('.', $ids);
            $merged[$key] ??= ['type' => $type, 'id' => (int) $line['id'], 'qty' => 0, 'options' => $ids];
            $merged[$key]['qty'] += (int) $line['qty'];
        }
        if (! $merged) {
            throw ValidationException::withMessages(['cart' => 'Pilih menu dulu.']);
        }

        $lines = [];
        $max = (int) config('njajan.max_order_total');
        $sum = 0;
        foreach ($merged as $m) {
            $model = $m['type'] === 'makanan' ? Makanan::class : Minuman::class;
            // another tenant's id is simply "not found"
            $product = $model::where('tenant_id', $tenantId)->find($m['id']);

            if (! $product) {
                throw ValidationException::withMessages(['cart' => 'Ada menu yang tidak tersedia. Muat ulang halaman kasir.']);
            }
            if (! $product->is_available || $product->price === null) {
                throw ValidationException::withMessages(['cart' => "{$product->name} baru saja habis. Hapus dari pesanan untuk lanjut."]);
            }
            if ($m['qty'] < 1 || $m['qty'] > self::MAX_QTY) {
                throw ValidationException::withMessages(['cart' => "Jumlah {$product->name} harus 1–".self::MAX_QTY.'.']);
            }

            $picked = OptionPricing::resolve($product, $m['options']);
            $price = (int) round((float) $product->price) + $picked['delta'];
            $sum += $price * $m['qty'];
            if ($price * $m['qty'] > $max || $sum > $max) {
                throw ValidationException::withMessages(['cart' => 'Total pesanan melebihi batas Rp'.number_format($max, 0, ',', '.').'. Kurangi jumlah atau menu.']);
            }
            $lines[] = ['type' => $m['type'], 'product' => $product, 'qty' => $m['qty'], 'price' => $price, 'options' => $picked['snapshot'] ?: null, 'subtotal' => $price * $m['qty']];
        }

        return $lines;
    }
}
