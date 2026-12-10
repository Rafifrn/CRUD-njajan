<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesAdmin;
use App\Livewire\Concerns\PicksRevenueMonth;
use App\Models\Tenant;
use App\Services\RevenueReport;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Admin omzet ranking for all tenants, with a per-tenant drill-down drawer (?tenant=ID). */
class AdminRevenue extends Component
{
    use AuthorizesAdmin, PicksRevenueMonth;

    #[Url(as: 'tenant')]
    public ?int $tenantId = null;

    public string $search = '';

    public function mount(): void
    {
        $this->updatedTenantId();
    }

    public function updatedTenantId(): void
    {
        if ($this->tenantId !== null && ! Tenant::whereKey($this->tenantId)->exists()) {
            $this->tenantId = null;
        }
    }

    public function open(int $id): void
    {
        $this->tenantId = $id;
        $this->updatedTenantId();
    }

    public function close(): void
    {
        $this->tenantId = null;
    }

    public function render()
    {
        $report = RevenueReport::perTenant($this->bulan);
        $needle = mb_strtolower(trim($this->search));
        $rows = collect($report['rows'])->map(fn ($r, $i) => $r + ['rank' => $i + 1])
            ->when($needle !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['name']), $needle)))
            ->values();

        $tenant = $this->tenantId ? Tenant::find($this->tenantId) : null;

        return view('livewire.admin-revenue', [
            'months' => RevenueReport::months(),
            'report' => $report,
            'rows' => $rows,
            'tenant' => $tenant,
            'detail' => $tenant ? RevenueReport::summary($tenant->id, $this->bulan) : null,
            'exportUrl' => route('admin.omzet.export', ['bulan' => $this->bulan]),
        ]);
    }
}
