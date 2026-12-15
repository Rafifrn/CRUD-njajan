<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Tenant;
use App\Services\RevenueReport;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Omzet CSV downloads. Tenant scope comes from the session user only; admin may pick any tenant.
 * Customer phone numbers are never exported (DECISIONS #4).
 */
class RevenueExportController extends Controller
{
    public function tenant(Request $request): StreamedResponse
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant, 403);
        $ym = $this->month($request);

        return $this->ordersCsv($tenant, $ym);
    }

    public function admin(Request $request): StreamedResponse
    {
        $ym = $this->month($request);
        if ($request->filled('tenant')) {
            return $this->ordersCsv(Tenant::findOrFail((int) $request->query('tenant')), $ym);
        }

        $report = RevenueReport::perTenant($ym);
        $rows = [['Peringkat', 'Tenant', 'Status', 'Pesanan', 'Pesanan kasir', 'Omzet (Rp)', 'Porsi (%)', 'vs bulan lalu']];
        foreach ($report['rows'] as $i => $r) {
            $rows[] = [$i + 1, $r['name'], $r['active'] ? 'Aktif' : 'Nonaktif', $r['count'], $r['walk_in'], $r['total'], $r['share'], self::growth($r['growth'])];
        }
        $rows[] = ['', 'Total', '', $report['count'], $report['walk_in'], $report['total'], $report['total'] ? 100 : 0, self::growth($report['growth'])];

        return Csv::download("omzet-semua-tenant-{$ym}.csv", $rows);
    }

    private function month(Request $request): string
    {
        $ym = $request->query('bulan', RevenueReport::currentMonth());
        abort_unless(RevenueReport::isValidMonth($ym), 404);

        return $ym;
    }

    private static function growth(?float $g): string
    {
        return $g === null ? '' : ($g >= 0 ? 'naik ' : 'turun ').str_replace('.', ',', (string) abs($g)).'%';
    }

    private function ordersCsv(Tenant $tenant, string $ym): StreamedResponse
    {
        $query = RevenueReport::orders($tenant->id, $ym);

        $rows = function () use ($query) {
            yield ['Tanggal (WIB)', 'Kode', 'Pelanggan', 'Sumber', 'Metode bayar', 'Item', 'Total (Rp)', 'Status'];
            $count = $total = 0;
            foreach ($query?->lazy(500) ?? [] as $o) {
                /** @var Order $o */
                $walkIn = $o->isWalkIn();
                $count++;
                $total += $t = (int) round((float) $o->total);
                yield [
                    $o->order_date->format('d/m/Y H:i'),
                    $o->kode,
                    $o->customer_label,
                    $walkIn ? 'Kasir' : 'Online',
                    $walkIn ? ($o->payment?->methodLabel() ?? '-') : ($o->payment?->isMidtrans() ? 'Online (Midtrans, mode uji)' : 'Online (belum terverifikasi, mode demo)'),
                    $o->orderItems->map(fn ($i) => "{$i->qty}x {$i->name}")->implode(', '),
                    $t,
                    ucfirst($o->status),
                ];
            }
            yield ['', 'TOTAL', "{$count} pesanan", '', '', '', $total, ''];
        };

        return Csv::download('omzet-'.Str::slug($tenant->slug ?: $tenant->name)."-{$ym}.csv", $rows());
    }
}
