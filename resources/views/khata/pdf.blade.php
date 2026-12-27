<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><title>Khata · {{ $c->name }}</title>
<style>
    @page { margin: 32px 34px 44px; }
    * { font-family: 'DejaVu Sans', sans-serif; }
    body { font-size: 10px; color: #1e293b; }
    .logo { float: left; width: 46px; height: 46px; margin-right: 10px; }
    .biz { font-size: 16px; font-weight: bold; }
    .m { color: #64748b; font-size: 9px; }
    .head { border-bottom: 3px solid #0f766e; padding-bottom: 10px; margin-bottom: 14px; min-height: 48px; }
    table { width: 100%; border-collapse: collapse; }
    .sum td { background: #f0fdfa; padding: 9px 10px; width: 33%; }
    .sum b { font-size: 14px; }
    .d { margin-top: 14px; }
    .d th { background: #0f766e; color: #fff; font-size: 9px; padding: 6px; text-align: left; }
    .d td { padding: 6px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    .r { text-align: right !important; white-space: nowrap; }
    .red { color: #be123c; } .green { color: #047857; }
    .foot { position: fixed; bottom: -26px; left: 0; right: 0; text-align: center; color: #94a3b8; font-size: 8px; }
</style>
</head>
<body>
<div class="foot">Khata of {{ $c->name }} · made {{ now()->format('d M Y, h:i A') }}</div>
<div class="head">
    @if ($logo)<img class="logo" src="{{ $logo }}">@endif
    <div class="biz">{{ \App\Models\Setting::get('business_name') }}</div>
    <div class="m">{{ implode(' · ', array_filter([\App\Models\Setting::get('business_address'), \App\Models\Setting::get('business_phone')])) }}</div>
</div>
<p><b style="font-size:13px">{{ $c->name }}</b><br><span class="m">Khata statement up to {{ now()->format('d M Y') }}</span></p>
<table class="sum"><tr>
    <td>Total credit<br><b>{{ money($given) }}</b></td><td>Paid<br><b class="green">{{ money($got) }}</b></td>
    <td>{{ $balance < 0 ? 'Advance' : 'Balance due' }}<br><b class="{{ $balance > 0 ? 'red' : 'green' }}">{{ money(abs($balance)) }}</b></td>
</tr></table>
<table class="d">
    <thead><tr><th>Date</th><th>Details</th><th class="r">Credit</th><th class="r">Paid</th><th class="r">Balance</th></tr></thead>
    <tbody>
    @foreach ($rows as $e)
        <tr><td style="white-space:nowrap">{{ $e->date->format('d M Y') }}</td><td>{{ $e->title() }}{{ $e->note ? ' · '.$e->note : '' }}</td>
            <td class="r red">{{ $e->isCredit() ? money($e->amount) : '' }}</td><td class="r green">{{ $e->isCredit() ? '' : money($e->amount) }}</td><td class="r">{{ \App\Services\Khata::balanceText($e->running) }}</td></tr>
    @endforeach
    </tbody>
</table>
</body>
</html>
