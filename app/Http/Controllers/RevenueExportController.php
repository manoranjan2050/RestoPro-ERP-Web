<?php

namespace App\Http\Controllers;

use App\Exports\ReportExport;
use App\Models\Setting;
use App\Services\RevenueReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;

class RevenueExportController extends Controller
{
    public function __invoke(Request $request)
    {
        $v = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group' => ['nullable', 'in:day,week,month'],
            'format' => ['nullable', 'in:csv,pdf,xlsx'],
        ]);

        $report = new RevenueReport(Carbon::parse($v['from']), Carbon::parse($v['to']), $v['group'] ?? 'day');
        $format = $v['format'] ?? 'csv';
        if ($format !== 'csv') {
            $doc = $report->document();
            $business = (string) Setting::get('business_name');
            $file = "revenue_{$v['from']}_to_{$v['to']}.{$format}";

            return $format === 'xlsx'
                ? Excel::download(new ReportExport($doc, $business), $file)
                : Pdf::loadView('reports.pdf', ['report' => $doc, 'business' => $business])->setPaper('a4')
                    ->setOption('isFontSubsettingEnabled', true)->download($file);
        }
        $rows = $report->rows()->sortBy('key');
        $totals = $report->totals();
        $name = "revenue_{$v['from']}_to_{$v['to']}.csv";

        return response()->streamDownload(function () use ($rows, $totals) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it cleanly
            fputcsv($out, ['Period', 'Days', 'Cash', 'UPI', 'Online', 'Total']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['label'], $r['days'], $r['cash'], $r['upi'], $r['online'], $r['total']]);
            }
            fputcsv($out, ['TOTAL', $totals['days'], $totals['cash'], $totals['upi'], $totals['online'], $totals['total']]);
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
