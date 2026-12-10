<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesAdmin;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RevenueReport;
use Livewire\Attributes\Computed;
use Livewire\Component;

class AdminDashboard extends Component
{
    use AuthorizesAdmin;

    #[Computed]
    public function stats(): array
    {
        return [
            'totalOrder' => Order::count(),
            'orderHariIni' => Order::whereBetween('order_date', [today(), today()->endOfDay()])->count(),
            'orderPending' => Order::where('status', 'pending')->count(),
            'orderDiproses' => Order::where('status', 'diproses')->count(),
            'orderSelesai' => Order::where('status', 'selesai')->count(),
            'totalTenant' => Tenant::count(),
            'totalUser' => User::where('role', 'user')->count(),
            'totalProduk' => Makanan::count() + Minuman::count(),
            // same definition as the Omzet pages (paid, not cancelled, from NJAJAN_REVENUE_START)
            'omzetBulanIni' => RevenueReport::summary(null, RevenueReport::currentMonth())['total'],
            'omzetHariIni' => RevenueReport::today(),
        ];
    }

    #[Computed]
    public function topTenants(): array
    {
        return collect(RevenueReport::perTenant(RevenueReport::currentMonth())['rows'])
            ->where('total', '>', 0)->take(5)->values()->all();
    }

    #[Computed]
    public function orderTerbaru()
    {
        return Order::with(['user', 'tenant'])
            ->latest('order_date')
            ->take(8)
            ->get();
    }

    public function render()
    {
        return view('livewire.admin-dashboard', [
            'stats' => $this->stats(),
            'topTenants' => $this->topTenants(),
            'orderTerbaru' => $this->orderTerbaru(),
        ]);
    }
}
