<?php

namespace App\Livewire\Concerns;

use App\Services\RevenueReport;
use Livewire\Attributes\Url;

/**
 * Month picker for omzet pages. $bulan is client-controlled (URL/wire:model), so every
 * change is re-checked against the allowed months (revenue start .. current month).
 */
trait PicksRevenueMonth
{
    #[Url(as: 'bulan')]
    public string $bulan = '';

    public function mountPicksRevenueMonth(): void
    {
        $this->bulan = self::allowedMonth($this->bulan);
    }

    public function updatedBulan(): void
    {
        $this->bulan = self::allowedMonth($this->bulan);
    }

    /** -1 = previous (older) month, +1 = next month; stays within the allowed range. */
    public function shiftMonth(int $step): void
    {
        $keys = array_keys(RevenueReport::months()); // newest first
        $i = array_search($this->bulan, $keys, true);
        $target = $keys[($i === false ? 0 : $i) - $step] ?? null;
        if ($target) {
            $this->bulan = $target;
        }
    }

    private static function allowedMonth(mixed $ym): string
    {
        return RevenueReport::isValidMonth($ym) ? $ym : RevenueReport::currentMonth();
    }
}
