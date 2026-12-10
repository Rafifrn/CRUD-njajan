<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Services\WalkInOrderService;
use App\Support\SafeLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Kasir (POS) for walk-in customers. The cart lives in Alpine and is sent with pay();
 * the server only trusts type/id/qty and recomputes every price and total.
 */
class TenantKasir extends Component
{
    use AuthorizesTenant;

    public const RATE_LIMIT = 30; // pay attempts per minute per kasir

    /** @var array<int, array{type:string,id:int,qty:int}> */
    public array $cart = [];

    public string $customerName = '';

    public string $customerPhone = '';

    public string $method = 'cash';

    public ?int $cashReceived = null;

    public bool $qrisConfirmed = false;

    #[Locked]
    public string $idempotencyKey = '';

    #[Locked]
    public ?int $lastOrderId = null;

    public function mount(): void
    {
        abort_unless($this->tenant()->is_active, 403, 'Toko kamu sedang dinonaktifkan admin.');
        $this->idempotencyKey = (string) Str::uuid();
    }

    protected function rules(): array
    {
        return [
            'cart' => 'required|array|min:1|max:50',
            'cart.*.type' => 'required|in:makanan,minuman',
            'cart.*.id' => 'required|integer',
            'cart.*.qty' => 'required|integer|min:1|max:'.WalkInOrderService::MAX_QTY,
            'cart.*.options' => 'nullable|array|max:30',
            'cart.*.options.*' => 'integer',
            'customerName' => 'nullable|string|max:50',
            'customerPhone' => ['nullable', 'regex:/^(\+62|62|0)8[0-9]{7,12}$/'],
            'method' => 'required|in:'.implode(',', WalkInOrderService::METHODS),
            'cashReceived' => 'nullable|required_if:method,cash|integer|min:0|max:'.WalkInOrderService::MAX_CASH,
            'qrisConfirmed' => 'accepted_if:method,qris_static',
        ];
    }

    protected function messages(): array
    {
        return [
            'cart.required' => 'Pilih menu dulu.',
            'cart.min' => 'Pilih menu dulu.',
            'cart.max' => 'Maksimal 50 menu berbeda per pesanan.',
            'cart.*.qty' => 'Jumlah per menu harus 1–'.WalkInOrderService::MAX_QTY.'.',
            'cart.*.type' => 'Ada menu yang tidak valid. Muat ulang halaman kasir.',
            'cart.*.id' => 'Ada menu yang tidak valid. Muat ulang halaman kasir.',
            'cart.*.options' => 'Pilihan opsi tidak valid. Muat ulang halaman kasir.',
            'cart.*.options.*' => 'Pilihan opsi tidak valid. Muat ulang halaman kasir.',
            'customerName.max' => 'Nama pelanggan maksimal 50 karakter.',
            'customerPhone.regex' => 'No. HP tidak valid. Contoh: 081234567890.',
            'cashReceived.required_if' => 'Isi uang diterima.',
            'cashReceived' => 'Uang diterima tidak valid.',
            'qrisConfirmed.accepted_if' => 'Centang konfirmasi bahwa dana QRIS sudah masuk.',
        ];
    }

    #[Computed]
    public function tenant()
    {
        return Auth::user()->tenant;
    }

    /** Own tenant's menu (sold-out items included so they render as "Habis"). */
    #[Computed]
    public function products(): array
    {
        $tid = $this->tenant()->id;
        $map = fn ($p, string $type, string $cat) => [
            'key' => "{$type}-{$p->id}",
            'type' => $type,
            'id' => $p->id,
            'name' => $p->name,
            'price' => (int) round((float) $p->price),
            'cat' => $cat,
            'available' => (bool) $p->is_available && $p->price !== null,
            'calories' => $p->calories,
            'groups' => $p->optionGroups->filter(fn ($g) => $g->options->isNotEmpty())->map(fn ($g) => [
                'id' => $g->id, 'name' => $g->name, 'selection' => $g->selection, 'required' => (bool) $g->is_required,
                'options' => $g->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'delta' => (int) $o->price_delta])->values()->all(),
            ])->values()->all(),
            'img' => $p->image ? (str_starts_with($p->image, 'http') ? $p->image : asset('storage/'.$p->image)) : null,
        ];

        return Makanan::with('optionGroups.options')->where('tenant_id', $tid)->orderBy('name')->get()
            ->map(fn ($p) => $map($p, 'makanan', $p->category === 'jajanan' ? 'Jajanan' : 'Makanan'))
            ->concat(Minuman::with('optionGroups.options')->where('tenant_id', $tid)->orderBy('name')->get()->map(fn ($p) => $map($p, 'minuman', 'Minuman')))
            ->values()->all();
    }

    #[Computed]
    public function lastOrder(): ?Order
    {
        return $this->lastOrderId
            ? Order::with('payment')->where('tenant_id', $this->tenant()->id)->find($this->lastOrderId)
            : null;
    }

    public function pay(WalkInOrderService $service): void
    {
        if ($this->lastOrderId) {
            return; // success screen already shown: a queued second tap must not create another order
        }

        $this->validate();

        $key = 'kasir:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT)) {
            $this->addError('pay', 'Terlalu banyak percobaan. Tunggu '.RateLimiter::availableIn($key).' detik.');

            return;
        }
        RateLimiter::hit($key, 60);

        try {
            $order = $service->create(
                Auth::user(),
                $this->cart,
                $this->customerName,
                $this->customerPhone,
                $this->method,
                $this->method === 'cash' ? $this->cashReceived : null,
                $this->idempotencyKey,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Kasir walk-in gagal', SafeLog::context($e, ['user_id' => Auth::id(), 'tenant_id' => $this->tenant()->id]));
            $this->addError('pay', 'Pesanan belum tersimpan. Uang jangan dikembalikan dulu — ketuk Bayar lagi.');

            return;
        }

        $this->lastOrderId = $order->id;
        unset($this->lastOrder);
        $this->dispatch('kasir-paid');
    }

    public function newOrder(): void
    {
        $this->reset(['cart', 'customerName', 'customerPhone', 'method', 'cashReceived', 'qrisConfirmed', 'lastOrderId']);
        $this->resetValidation();
        $this->idempotencyKey = (string) Str::uuid();
        $this->dispatch('kasir-reset');
    }

    public function render()
    {
        return view('livewire.tenant-kasir');
    }
}
