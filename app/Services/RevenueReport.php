<?php

namespace App\Services;

use App\Models\CashCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Revenue figures for a date range, grouped by day / week / month.
 * Grouping is done in PHP (≤ a few hundred rows per range) so it is identical on SQLite and MySQL.
 */
class RevenueReport
{
    public const PRESETS = [
        'today' => 'Today',
        'week' => 'This week',
        'month' => 'This month',
        'last_month' => 'Last month',
        '30d' => 'Last 30 days',
        'fy' => 'This financial year',
        'year' => 'This year',
        'custom' => 'Custom',
    ];

    public function __construct(public Carbon $from, public Carbon $to, public string $group = 'day') {}

    /** @return array{0: Carbon, 1: Carbon} */
    public static function presetRange(string $preset, int $fyStartMonth = 4): array
    {
        $t = today();

        return match ($preset) {
            'today' => [$t->copy(), $t->copy()],
            'week' => [$t->copy()->startOfWeek(), $t->copy()],
            'last_month' => [$t->copy()->subMonthNoOverflow()->startOfMonth(), $t->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            '30d' => [$t->copy()->subDays(29), $t->copy()],
            'fy' => [self::fyStart($t, $fyStartMonth), $t->copy()],
            'year' => [$t->copy()->startOfYear(), $t->copy()],
            default => [$t->copy()->startOfMonth(), $t->copy()],
        };
    }

    public static function fyStart(Carbon $date, int $startMonth = 4): Carbon
    {
        $year = $date->month >= $startMonth ? $date->year : $date->year - 1;

        return Carbon::create($year, $startMonth, 1)->startOfDay();
    }

    public function entries(): Collection
    {
        return CashCollection::between($this->from, $this->to)->orderBy('date')->get();
    }

    /** Rows grouped by period, newest first, each with cash/upi/online/total/days. */
    public function rows(): Collection
    {
        return $this->entries()
            ->groupBy(fn ($e) => $this->periodKey($e->date))
            ->map(function (Collection $items, string $key) {
                $first = $items->first()->date;

                return [
                    'key' => $key,
                    'label' => $this->periodLabel($first),
                    'sub' => $this->group === 'day' ? $first->format('l') : $items->count().' day(s)',
                    'cash' => (float) $items->sum('cash'),
                    'upi' => (float) $items->sum('upi'),
                    'online' => (float) $items->sum('online'),
                    'total' => (float) $items->sum('total'),
                    'days' => $items->count(),
                ];
            })
            ->sortByDesc('key')
            ->values();
    }

    public function totals(): array
    {
        return CashCollection::totals(CashCollection::between($this->from, $this->to));
    }

    /** Daily series (oldest → newest) for the trend chart; empty days are 0. */
    public function dailySeries(): array
    {
        $byDate = $this->entries()->keyBy(fn ($e) => $e->date->toDateString());
        $labels = $values = [];
        $days = (int) $this->from->diffInDays($this->to) + 1;

        // Long ranges are charted per month to stay readable.
        if ($days > 62) {
            $months = [];
            foreach ($byDate as $d => $e) {
                $k = substr($d, 0, 7);
                $months[$k] = ($months[$k] ?? 0) + (float) $e->total;
            }
            for ($m = $this->from->copy()->startOfMonth(); $m->lte($this->to); $m->addMonthNoOverflow()) {
                $labels[] = $m->format('M y');
                $values[] = round($months[$m->format('Y-m')] ?? 0, 2);
            }

            return compact('labels', 'values');
        }

        for ($d = $this->from->copy(); $d->lte($this->to); $d->addDay()) {
            $labels[] = $d->format('d M');
            $values[] = round((float) ($byDate[$d->toDateString()]->total ?? 0), 2);
        }

        return compact('labels', 'values');
    }

    /** Average sales for each weekday, over the days that have an entry. @return list<array{label: string, average: float}> */
    public function weekdays(): array
    {
        $by = $this->entries()->groupBy(fn ($e) => $e->date->dayOfWeekIso);

        return array_map(fn ($n, $l) => ['label' => $l, 'average' => round((float) ($by->get($n)?->avg('total') ?? 0), 2)],
            range(1, 7), ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']);
    }

    /**
     * The period to compare with. Ranges starting on the 1st compare with the same dates of the earlier month(s);
     * anything else with the same number of days just before.
     * @return array{0: Carbon, 1: Carbon}
     */
    public function previousRange(): array
    {
        if ($this->from->day === 1) {
            $n = ($this->to->year - $this->from->year) * 12 + $this->to->month - $this->from->month + 1;
            $to = $this->to->copy()->subMonthsNoOverflow($n);

            return [$this->from->copy()->subMonthsNoOverflow($n), $this->to->isLastOfMonth() ? $to->endOfMonth()->startOfDay() : $to];
        }
        $days = (int) $this->from->diffInDays($this->to) + 1;

        return [$this->from->copy()->subDays($days), $this->from->copy()->subDay()];
    }

    /** Headline figures. `growth` is null when there is nothing earlier to compare with. */
    public function summary(): array
    {
        $t = $this->totals();
        [$pf, $pt] = $this->previousRange();
        $prev = CashCollection::totals(CashCollection::between($pf, $pt))['total'];
        $best = $this->rows()->sortByDesc('total')->first();

        return [
            'average' => $t['days'] ? round($t['total'] / $t['days'], 2) : 0.0,
            'best' => $best ? ['label' => $best['label'], 'total' => $best['total']] : null,
            'digital_share' => $t['total'] > 0 ? round(($t['upi'] + $t['online']) / $t['total'] * 100, 1) : null,
            'previous' => ['from' => $pf->toDateString(), 'to' => $pt->toDateString(), 'total' => $prev],
            'growth' => $prev > 0 ? round(($t['total'] - $prev) / $prev * 100, 1) : null,
        ];
    }

    /** Same shape as ReportBuilder reports, plus charts, so the shared PDF and Excel templates can print it. */
    public function document(): array
    {
        $t = $this->totals();
        $s = $this->summary();
        $rows = $this->rows()->reverse()->values();

        return [
            'title' => 'Revenue log',
            'subtitle' => $this->from->format('d M Y').' – '.$this->to->format('d M Y'),
            'kpis' => [
                ['Total revenue', $t['total'], 'money'], ['Average / day', $s['average'], 'money'],
                ['Best '.$this->group.($s['best'] ? ' · '.$s['best']['label'] : ''), $s['best']['total'] ?? 0, 'money'],
                ['Digital share', $s['digital_share'] ?? 0, 'pct'], ['Previous period', $s['previous']['total'], 'money'],
                ['Growth', $s['growth'] === null ? '' : $s['growth'], $s['growth'] === null ? 'text' : 'pct'],
            ],
            'charts' => ['series' => $this->dailySeries(), 'split' => ['Cash' => $t['cash'], 'UPI' => $t['upi'], 'Online' => $t['online']]],
            'sections' => [[
                'title' => 'Revenue by '.$this->group,
                'columns' => [['Period', 'text'], ['Days', 'int'], ['Cash', 'money'], ['UPI', 'money'], ['Online', 'money'], ['Total', 'money']],
                'rows' => $rows->map(fn ($r) => [$r['label'], $r['days'], $r['cash'], $r['upi'], $r['online'], $r['total']])->all(),
                'totals' => ['Total', $t['days'], $t['cash'], $t['upi'], $t['online'], $t['total']],
            ]],
            'notes' => ['Previous period: '.Carbon::parse($s['previous']['from'])->format('d M Y').' – '.Carbon::parse($s['previous']['to'])->format('d M Y').'.'],
        ];
    }

    private function periodKey(Carbon $d): string
    {
        return match ($this->group) {
            'week' => $d->copy()->startOfWeek()->toDateString(),
            'month' => $d->format('Y-m'),
            default => $d->toDateString(),
        };
    }

    private function periodLabel(Carbon $d): string
    {
        return match ($this->group) {
            'week' => $d->copy()->startOfWeek()->format('d M').' – '.$d->copy()->endOfWeek()->format('d M Y'),
            'month' => $d->format('F Y'),
            default => $d->format('d M Y'),
        };
    }
}
