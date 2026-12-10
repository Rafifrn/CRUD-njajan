<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Livewire\Concerns\PicksRevenueMonth;
use App\Services\RevenueReport;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/** Tenant omzet page. The tenant id always comes from the session user, never from component state. */
class TenantRevenue extends Component
{
    use AuthorizesTenant, PicksRevenueMonth;

    public function render()
    {
        $tenant = Auth::user()->tenant;

        return view('livewire.tenant-revenue', [
            'tenant' => $tenant,
            'months' => RevenueReport::months(),
            'r' => RevenueReport::summary($tenant->id, $this->bulan),
            'exportUrl' => route('tenant.omzet.export', ['bulan' => $this->bulan]),
        ]);
    }
}
