<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\RevenueReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class RevenueController extends Controller
{
    /** GET /revenue?preset=month&group=day — or preset=custom with from= and to=. Same figures as the website's Revenue Log. */
    public function __invoke(Request $request)
    {
        $d = $request->validate([
            'preset' => ['nullable', Rule::in(array_keys(RevenueReport::PRESETS))],
            'from' => ['required_if:preset,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:preset,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group' => ['nullable', 'in:day,week,month'],
        ]);
        $preset = $d['preset'] ?? 'month';
        [$from, $to] = $preset === 'custom'
            ? [Carbon::parse($d['from']), Carbon::parse($d['to'])]
            : RevenueReport::presetRange($preset, (int) Setting::get('fy_start_month', '4'));
        $r = new RevenueReport($from, $to, $d['group'] ?? 'day');
        $q = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'group' => $r->group];
        $file = fn ($f) => route('api.revenue.export', $q + ['format' => $f]);

        return response()->json($q + [
            'preset' => $preset, 'totals' => $r->totals(), 'summary' => $r->summary(), 'series' => $r->dailySeries(),
            'weekdays' => $r->weekdays(), 'rows' => $r->rows(),
            'downloads' => ['pdf' => $file('pdf'), 'xlsx' => $file('xlsx'), 'csv' => $file('csv')],
        ]);
    }
}
