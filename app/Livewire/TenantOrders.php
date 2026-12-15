<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Models\Order;
use App\Support\QueueEta;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

class TenantOrders extends Component
{
    use AuthorizesTenant;

    public string $tab = 'aktif'; // aktif | nonaktif

    public string $tanggal;

    public function mount()
    {
        $this->tanggal = now()->toDateString();
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
    }

    #[Computed]
    public function tenant()
    {
        return Auth::user()->tenant;
    }

    #[Computed]
    public function ordersAktif()
    {
        return Order::with(['user', 'orderItems', 'payment'])
            ->where('tenant_id', $this->tenant->id)
            // today's tab also lists Tertunda orders (pending since a previous day): they left the line, not the tenant's to-do
            ->where(fn ($d) => $d->whereDate('order_date', $this->tanggal)->when($this->tanggal === now()->toDateString(), fn ($q) => $q->orWhere(fn ($s) => $s->stale())))
            ->active() // includes ready orders until they auto-complete
            ->orderBy('created_at') // arrival order: queue numbers repeat (docs/adr/0003)
            ->orderBy('id')
            ->get()
            ->tap(fn ($orders) => QueueEta::attach($orders));
    }

    #[Computed]
    public function ordersNonaktif()
    {
        return Order::with(['user', 'orderItems', 'payment'])
            ->where('tenant_id', $this->tenant->id)
            ->whereDate('order_date', $this->tanggal)
            ->inactive()
            ->everPaid()
            ->orderBy('order_date', 'desc')
            ->get();
    }

    /** Tenant transitions only move forward; cancelling is admin-only (DECISIONS #5). */
    public const TRANSITIONS = [
        'pending' => ['diproses', 'selesai'],
        'diproses' => ['selesai'],
        'selesai' => ['diambil'], // "Sudah diambil": complete early instead of waiting for the auto-complete window
    ];

    public function updateStatus(int $orderId, string $status): void
    {
        $order = Order::where('tenant_id', $this->tenant->id)->findOrFail($orderId);

        if (! in_array($status, self::TRANSITIONS[$order->status] ?? [], true)) {
            return;
        }

        $order->changeStatus($status, Auth::user());
    }

    public function render()
    {
        return view('livewire.tenant-orders', [
            'tenant' => $this->tenant,
            'ordersAktif' => $this->ordersAktif,
            'ordersNonaktif' => $this->ordersNonaktif,
        ]);
    }
}
