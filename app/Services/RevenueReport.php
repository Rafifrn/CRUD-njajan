<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Omzet (gross revenue), one definition for every screen:
 *   payment_status = paid AND status <> dibatalkan, bucketed by orders.order_date (stored as
 *   Asia/Jakarta wall-clock time), and only from config('njajan.revenue_start') on.
 * Ranges are half-open-safe whereBetween(startOfDay, endOfDay) on the raw column so the
 * (tenant_id, order_date) / (order_date) indexes stay usable; sums happen in SQL.
 */
class RevenueReport
{
    /** Past months can still change through a late admin cancellation, so cache briefly. */
    public const PAST_TTL = 600;

    public static function start(): CarbonImmutable
    {
        $raw = (string) config('njajan.revenue_start');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw);
            if ($date && $date->format('Y-m-d') === $raw) {
                return $date;
            }
        }

        return CarbonImmutable::today(); // unset/invalid: deploy must set NJAJAN_REVENUE_START
    }

    /** Selectable months, newest first: ['2026-12' => 'Desember 2026', ...]. Always holds the current month. */
    public static function months(): array
    {
        $first = self::start()->startOfMonth();
        $month = CarbonImmutable::now()->startOfMonth();
        $out = [];
        do {
            $out[$month->format('Y-m')] = $month->translatedFormat('F Y');
            $month = $month->subMonthNoOverflow();
        } while ($month >= $first);

        return $out;
    }

    public static function isValidMonth(mixed $ym): bool
    {
        return is_string($ym) && array_key_exists($ym, self::months());
    }

    public static function currentMonth(): string
    {
        return CarbonImmutable::now()->format('Y-m');
    }

    private static function month(string $ym): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $ym)->startOfMonth();
    }

    /** Clip [from, to] to the revenue start; null when nothing of it is countable. */
    private static function clip(CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $from = $from->max(self::start());

        return $from <= $to ? [$from, $to] : null;
    }

    /** Counted orders of ONE tenant. The tenant scope is mandatory so a null id can never widen to all tenants. */
    private static function counted(int $tenantId, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return self::countedAll($from, $to)->where('orders.tenant_id', $tenantId);
    }

    /** Counted orders across every tenant: admin-wide totals only. */
    private static function countedAll(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Order::query()
            ->where('orders.payment_status', 'paid')
            ->where('orders.status', '!=', 'dibatalkan')
            ->whereBetween('orders.order_date', [$from->startOfDay(), $to->endOfDay()]);
    }

    private static function cached(string $key, CarbonImmutable $month, callable $build): array
    {
        if ($month->isSameMonth(CarbonImmutable::now())) {
            return $build();
        }

        return Cache::remember("omzet:v1:{$key}:{$month->format('Y-m')}:".self::start()->format('Ymd'), self::PAST_TTL, $build);
    }

    /**
     * Comparison window in the previous month: the same day range (1–10 Nov for a running 1–10 Dec),
     * full month for closed months; null when it lies before the revenue start.
     */
    private static function previousRange(CarbonImmutable $month, CarbonImmutable $from): ?array
    {
        $now = CarbonImmutable::now();
        $prev = $month->subMonthNoOverflow();
        $dayTo = $month->isSameMonth($now) ? $now->day : $prev->daysInMonth;
        if ($from->day > $prev->daysInMonth) {
            return null;
        }
        $range = self::clip($prev->day($from->day), $prev->day(min($dayTo, $prev->daysInMonth)));
        if (! $range) {
            return null;
        }
        [$pFrom, $pTo] = $range;
        $label = $pFrom->day === 1 && $pTo->day === $prev->daysInMonth
            ? $prev->translatedFormat('F Y')
            : "{$pFrom->day}–{$pTo->day} ".$prev->translatedFormat('F Y');

        return [$pFrom, $pTo, $label];
    }

    private static function growth(int $total, ?int $previous): ?float
    {
        return $previous ? round(($total - $previous) / $previous * 100, 1) : null;
    }

    /** Detail for one tenant and month 'Y-m'. */
    public static function summary(int $tenantId, string $ym): array
    {
        $month = self::month($ym);

        return self::cached("t{$tenantId}", $month,
            fn () => self::buildSummary(fn ($from, $to) => self::counted($tenantId, $from, $to), $month));
    }

    /** Detail across all tenants (admin) for month 'Y-m'. */
    public static function summaryAll(string $ym): array
    {
        $month = self::month($ym);

        return self::cached('all', $month, fn () => self::buildSummary(self::countedAll(...), $month));
    }

    /** @param  \Closure(CarbonImmutable, CarbonImmutable): Builder  $counted  already tenant-scoped (or explicitly all) */
    private static function buildSummary(\Closure $counted, CarbonImmutable $month): array
    {
        $now = CarbonImmutable::now();
        $start = self::start();
        $bucket = fn () => ['total' => 0, 'count' => 0];

        $daily = [];
        foreach (range(1, $month->daysInMonth) as $d) {
            $date = $month->day($d);
            $daily[$d] = [
                'day' => $d, 'weekday' => $date->translatedFormat('D'), 'total' => 0, 'count' => 0,
                'future' => $date->startOfDay() > $now, 'before_start' => $date < $start,
            ];
        }

        $result = [
            'month' => $month->format('Y-m'), 'label' => $month->translatedFormat('F Y'),
            'current' => $month->isSameMonth($now), 'total' => 0, 'count' => 0, 'average' => 0,
            'split' => ['online' => $bucket(), 'kasir' => $bucket(), 'cash' => $bucket(), 'qris' => $bucket()],
            'daily' => $daily, 'best' => null, 'top' => [], 'previous' => null, 'growth' => null,
        ];

        $range = self::clip($month, $month->endOfMonth());
        if (! $range) {
            return $result;
        }
        [$from, $to] = $range;

        $rows = $counted($from, $to)->toBase()
            ->leftJoin('payments', 'payments.group_code', '=', 'orders.payment_group')
            ->groupBy('orders.source', 'payments.method')
            ->selectRaw('orders.source as source, payments.method as method, COUNT(*) as n, SUM(orders.total) as t')
            ->get();
        foreach ($rows as $r) {
            $t = (int) round((float) $r->t);
            $n = (int) $r->n;
            $keys = $r->source === Order::SOURCE_WALK_IN
                ? ['kasir', ...match ($r->method) {
                    'cash' => ['cash'], 'qris_static' => ['qris'], default => []
                }]
                : ['online'];
            foreach ($keys as $k) {
                $result['split'][$k]['total'] += $t;
                $result['split'][$k]['count'] += $n;
            }
            $result['total'] += $t;
            $result['count'] += $n;
        }
        $result['average'] = $result['count'] ? (int) round($result['total'] / $result['count']) : 0;

        // DATE() only in SELECT/GROUP BY; the WHERE stays index-friendly
        $days = $counted($from, $to)->toBase()
            ->selectRaw('DATE(orders.order_date) as d, COUNT(*) as n, SUM(orders.total) as t')
            ->groupByRaw('DATE(orders.order_date)')
            ->get();
        foreach ($days as $r) {
            $d = (int) substr((string) $r->d, 8, 2);
            $result['daily'][$d]['total'] = (int) round((float) $r->t);
            $result['daily'][$d]['count'] = (int) $r->n;
        }
        $best = collect($result['daily'])->where('total', '>', 0)->sortByDesc('total')->first();
        $result['best'] = $best ? ['day' => $best['day'], 'weekday' => $best['weekday'], 'total' => $best['total']] : null;

        $result['top'] = $counted($from, $to)->toBase()
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->groupBy('order_items.name')
            ->selectRaw('order_items.name as name, SUM(order_items.qty) as qty, SUM(order_items.subtotal) as total')
            ->orderByDesc('total')->orderBy('order_items.name')
            ->limit(5)->get()
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'total' => (int) round((float) $r->total)])
            ->all();

        if ($prev = self::previousRange($month, $from)) {
            [$pFrom, $pTo, $label] = $prev;
            $pTotal = (int) round((float) $counted($pFrom, $pTo)->sum('orders.total'));
            $result['previous'] = ['total' => $pTotal, 'label' => $label];
            $result['growth'] = self::growth($result['total'], $pTotal);
        }

        return $result;
    }

    /** Every tenant (inactive and zero-sales included) for month 'Y-m', ranked by omzet. */
    public static function perTenant(string $ym): array
    {
        $month = self::month($ym);

        return self::cached('tenants', $month, fn () => self::buildPerTenant($month));
    }

    private static function buildPerTenant(CarbonImmutable $month): array
    {
        $range = self::clip($month, $month->endOfMonth());
        $prev = $range ? self::previousRange($month, $range[0]) : null;

        $aggregate = fn (array $r) => self::countedAll($r[0], $r[1])->toBase()
            ->groupBy('orders.tenant_id')
            ->selectRaw('orders.tenant_id as tenant_id, COUNT(*) as n, SUM(orders.total) as t, SUM(CASE WHEN orders.source = ? THEN 1 ELSE 0 END) as w', [Order::SOURCE_WALK_IN])
            ->get()->keyBy(fn ($r) => (string) $r->tenant_id);
        $now = $range ? $aggregate($range) : collect();
        $before = $prev ? $aggregate($prev) : collect();

        $row = function (?int $id, string $name, bool $active) use ($now, $before) {
            $a = $now->get((string) $id);
            $total = (int) round((float) ($a->t ?? 0));
            $prevTotal = $before->has((string) $id) ? (int) round((float) $before->get((string) $id)->t) : 0;

            return [
                'id' => $id, 'name' => $name, 'active' => $active, 'total' => $total,
                'count' => (int) ($a->n ?? 0), 'walk_in' => (int) ($a->w ?? 0),
                'average' => ($a->n ?? 0) ? (int) round($total / $a->n) : 0,
                'previous' => $prevTotal, 'growth' => self::growth($total, $prevTotal),
            ];
        };

        $rows = Tenant::orderBy('name')->get(['id', 'name', 'is_active'])
            ->map(fn ($t) => $row($t->id, $t->name, (bool) $t->is_active));
        if ($now->has('')) { // orders whose tenant was deleted still count in the grand total
            $rows->push($row(null, 'Tenant terhapus', false));
        }

        $total = $rows->sum('total');
        $rows = $rows->sortBy([['total', 'desc'], ['name', 'asc']])->values()
            ->map(fn ($r) => $r + ['share' => $total ? round($r['total'] / $total * 100, 1) : 0.0])
            ->all();
        $prevTotal = (int) collect($rows)->sum('previous');

        return [
            'label' => $month->translatedFormat('F Y'),
            'rows' => $rows,
            'total' => $total,
            'count' => (int) collect($rows)->sum('count'),
            'walk_in' => (int) collect($rows)->sum('walk_in'),
            'selling' => collect($rows)->where('total', '>', 0)->count(),
            'previous' => $prev ? ['total' => $prevTotal, 'label' => $prev[2]] : null,
            'growth' => $prev ? self::growth($total, $prevTotal) : null,
        ];
    }

    /** Omzet for today (dashboard), same definition. */
    public static function today(): int
    {
        $range = self::clip(CarbonImmutable::today(), CarbonImmutable::today());

        return $range ? (int) round((float) self::countedAll(...$range)->sum('orders.total')) : 0;
    }

    /** Counted orders of a month for CSV export, oldest first; null when the month is before the start. */
    public static function orders(int $tenantId, string $ym): ?Builder
    {
        $month = self::month($ym);
        $range = self::clip($month, $month->endOfMonth());

        return $range
            ? self::counted($tenantId, ...$range)->with(['user:id,name', 'payment:group_code,method,provider', 'orderItems:id,order_id,name,qty'])
                ->orderBy('orders.order_date')->orderBy('orders.id')
            : null;
    }
}
