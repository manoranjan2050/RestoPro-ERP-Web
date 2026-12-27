{{-- Bar chart + pie for PDF reports, drawn as SVG images (dompdf has no JavaScript). Needs $series{labels, values} and $split{label => amount}. --}}
@php
    $vals = $series['values'];
    $n = max(count($vals), 1);
    $max = max($vals ?: [0]) ?: 1;
    $W = 620; $H = 190; $slot = $W / $n; $bw = min($slot * .68, 46);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$W.'" height="'.$H.'" viewBox="0 0 '.$W.' '.$H.'">';
    foreach ([0, .25, .5, .75, 1] as $g) {
        $y = round(5 + ($H - 10) * (1 - $g), 1);
        $svg .= '<rect x="0" y="'.$y.'" width="'.$W.'" height="0.8" fill="#e2e8f0"/>';
    }
    foreach ($vals as $i => $v) {
        $h = round(($H - 10) * $v / $max, 1);
        if ($h > 0) {
            $svg .= '<rect x="'.round($i * $slot + ($slot - $bw) / 2, 1).'" y="'.round($H - 5 - $h, 1).'" width="'.round($bw, 1).'" height="'.$h.'" fill="'.($v >= $max ? '#e11d48' : '#f97316').'"/>';
        }
    }
    $bars = 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>');

    $colors = ['#10b981', '#8b5cf6', '#0ea5e9'];
    $sum = array_sum($split);
    $pie = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 200 200">';
    $a = -M_PI / 2; $i = 0;
    foreach ($split as $v) {
        $f = $sum > 0 ? $v / $sum : 0;
        if ($f > .9999) {
            $pie .= '<circle cx="100" cy="100" r="95" fill="'.$colors[$i].'"/>';
        } elseif ($f > 0) {
            $b = $a + 2 * M_PI * $f;
            $pie .= sprintf('<path d="M100 100 L%.2F %.2F A95 95 0 %d 1 %.2F %.2F Z" fill="%s"/>',
                100 + 95 * cos($a), 100 + 95 * sin($a), $f > .5 ? 1 : 0, 100 + 95 * cos($b), 100 + 95 * sin($b), $colors[$i]);
            $a = $b;
        }
        $i++;
    }
    $pie = 'data:image/svg+xml;base64,'.base64_encode($pie.'<circle cx="100" cy="100" r="52" fill="#ffffff"/></svg>');
    $step = max(1, (int) ceil($n / 10));
@endphp
@if ($sum > 0)
<table style="width: 100%; border-collapse: collapse; margin: 6px 0 4px; page-break-inside: avoid;">
    <tr>
        <td style="width: 68%; vertical-align: top; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px;">
            <div style="font-weight: bold; margin-bottom: 5px;">Sales trend <span style="color: #64748b; font-weight: normal;">· highest {{ money($max) }}</span></div>
            <img src="{{ $bars }}" style="width: 100%; height: 128px;" alt="">
            <table style="width: 100%; border-collapse: collapse; table-layout: fixed;">
                <tr>
                    @foreach (array_chunk($series['labels'], $step) as $chunk)
                        <td style="font-size: 7px; color: #64748b; white-space: nowrap;">{{ $chunk[0] }}</td>
                    @endforeach
                </tr>
            </table>
        </td>
        <td style="width: 2%;"></td>
        <td style="width: 30%; vertical-align: top; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px; text-align: center;">
            <div style="font-weight: bold; margin-bottom: 5px; text-align: left;">How customers paid</div>
            <img src="{{ $pie }}" style="width: 88px; height: 88px;" alt="">
            <table style="width: 100%; margin-top: 4px;">
                @foreach ($split as $label => $v)
                    <tr>
                        <td style="text-align: left; font-size: 8.5px;"><span style="color: {{ $colors[$loop->index] }};">&#9632;</span> {{ $label }}</td>
                        <td style="text-align: right; font-size: 8.5px;"><b>{{ money($v) }}</b> {{ round($v / $sum * 100) }}%</td>
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
</table>
@endif
