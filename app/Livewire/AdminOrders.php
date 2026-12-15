<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesAdmin;
use App\Models\Order;
use App\Models\Tenant;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class AdminOrders extends Component
{
    use AuthorizesAdmin, WithPagination;

    public string $search = '';

    public string $filterStatus = 'semua';

    public string $filterTenant = 'semua';

    public string $cancelReason = '';

    /** Order shown in the detail dialog (admin may view any order; the boot trait guards every request). */
    public ?int $detailId = null;

    public function showDetail(int $orderId): void
    {
        $this->detailId = Order::findOrFail($orderId)->id;
    }

    public function closeDetail(): void
    {
        $this->detailId = null;
    }

    #[Computed]
    public function detail(): ?Order
    {
        return $this->detailId
            ? Order::with(['tenant', 'user', 'creator', 'orderItems', 'payment.receiver', 'statusLogs' => fn ($q) => $q->with('byUser')->orderBy('id')])
                ->find($this->detailId)
            : null;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterStatus(): void
    {
        $this->resetPage();
    }

    public function updatingFilterTenant(): void
    {
        $this->resetPage();
    }

    public function updateStatus(int $orderId, string $status): void
    {
        // cancelling needs a reason -> cancel(); a cancelled order is final
        if (! in_array($status, ['pending', 'diproses', 'selesai', 'diambil'], true)) {
            return;
        }
        $order = Order::findOrFail($orderId);
        // an unpaid online order cannot be moved into the line by hand (it has no payment, no number): only cancelled
        if ($order->status === 'dibatalkan' || $order->status === $status || $order->isAwaitingPayment()) {
            return;
        }
        $order->changeStatus($status, auth()->user());
    }

    /** Admin-only cancel of any order (online or walk-in), reason required and logged (DECISIONS #5). */
    public function cancel(int $orderId, string $reason): void
    {
        $this->cancelReason = trim($reason);
        $this->validate(
            ['cancelReason' => 'required|string|min:5|max:255'],
            ['cancelReason.*' => 'Alasan pembatalan wajib diisi (5–255 karakter).'],
        );

        $order = Order::findOrFail($orderId);
        if ($order->status !== 'dibatalkan') {
            $order->changeStatus('dibatalkan', auth()->user(), $this->cancelReason);
        }

        $this->reset('cancelReason');
        $this->dispatch('order-cancelled');
    }

    #[Computed]
    public function tenants()
    {
        return Tenant::orderBy('name')->get();
    }

    public function render()
    {
        $orders = Order::with(['user', 'tenant', 'orderItems', 'payment'])
            // grouped so the OR cannot escape the status/tenant filters below
            ->when($this->search, fn ($q) => $q->where(fn ($q) => $q
                ->where('kode', 'like', "%{$this->search}%")
                ->orWhere('customer_name', 'like', "%{$this->search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$this->search}%"))))
            ->when($this->filterStatus !== 'semua', fn ($q) => match ($this->filterStatus) {
                'selesai' => $q->ready(), // "Siap diambil", expired ones already count as Selesai
                'diambil' => $q->completed(),
                default => $q->where('status', $this->filterStatus),
            })
            ->when($this->filterTenant !== 'semua', fn ($q) => $q->whereHas('tenant', fn ($t) => $t->where('slug', $this->filterTenant)))
            ->orderByDesc('order_date')
            ->paginate(15);

        return view('livewire.admin-orders', [
            'orders' => $orders,
            'tenants' => $this->tenants(),
            'detail' => $this->detail(),
        ]);
    }
}
