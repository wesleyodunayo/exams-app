{{-- Result slips for the PDF (App\Support\ResultSlipPdf): plain tables and inline CSS, which is all dompdf draws. Same wording as results/partials/slip-card. --}}
@php
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Result slips · {{ $exam->title }}</title>
<style>
    @page { margin: 14mm 12mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #131e1a; }
    .slip { page-break-after: always; }
    .slip:last-child { page-break-after: auto; }
    .head { text-align: center; border-bottom: 3pt solid {{ $brandColour }}; padding-bottom: 8pt; }
    .head img { max-height: 48pt; max-width: 160pt; }
    .org { font-size: 15pt; font-weight: bold; margin-top: 4pt; }
    .sub { font-size: 7pt; letter-spacing: 1pt; text-transform: uppercase; color: #66786f; margin-top: 2pt; }
    h1 { font-size: 13pt; text-align: center; margin: 10pt 0 8pt; }
    table { width: 100%; border-collapse: collapse; }
    .details td { padding: 3pt 0; }
    .details td.label { color: #66786f; width: 38%; }
    .details td.value { font-weight: bold; text-align: right; }
    .marks { margin-top: 10pt; }
    .marks th { font-size: 7.5pt; text-transform: uppercase; color: #66786f; text-align: left; border-bottom: 1pt solid #93a29b; padding: 3pt 0; }
    .marks td { border-bottom: 0.5pt solid #dce4e0; padding: 3pt 0; }
    .marks .right { text-align: right; }
    .marks tr.total td { font-weight: bold; border-bottom: none; padding-top: 5pt; }
    .verdict { margin-top: 14pt; border: 2pt solid; padding: 8pt; text-align: center; }
    .verdict.pass { border-color: #16a34a; color: #166534; }
    .verdict.fail { border-color: #dc2626; color: #991b1b; }
    .verdict .label { font-size: 9pt; font-weight: bold; }
    .verdict .word { font-size: 20pt; font-weight: bold; }
    .issued { margin-top: 12pt; text-align: center; font-size: 8pt; color: #66786f; }
</style>
</head>
<body>
@foreach ($rows as $row)
    @php $r = $row['result']; @endphp
    <div class="slip">
        <div class="head">
            @if ($logo)<img src="{{ $logo }}" alt="">@endif
            <div class="org">{{ $brandName }}</div>
            <div class="sub">Every Exam. One Platform.</div>
        </div>

        <h1>Result slip</h1>

        <table class="details">
            <tr><td class="label">Name</td><td class="value">{{ $row['name'] }}</td></tr>
            <tr><td class="label">{{ $row['registration']->candidate_type === 'staff' ? ucfirst(\App\Support\OrgType::idWord()) : 'Application no.' }}</td><td class="value">{{ $row['number'] }}</td></tr>
            <tr><td class="label">Examination</td><td class="value">{{ $exam->title }}</td></tr>
            <tr><td class="label">Date</td><td class="value">{{ $r->attempt->started_at->format('j M Y') }}</td></tr>
        </table>

        @if ($exam->result_release === 'full_breakdown')
            <table class="marks">
                <thead><tr><th>Section</th><th class="right">Marks</th></tr></thead>
                <tbody>
                @foreach ($exam->sections as $s)
                    @php $sr = $r->sections->firstWhere('exam_section_id', $s->id); @endphp
                    <tr><td>{{ $s->title }}</td><td class="right">{{ $num($sr?->marks ?? 0) }} / {{ $num($sr?->max_marks ?? 0) }}</td></tr>
                @endforeach
                @if ($r->penaltyApplied() > 0 || $r->deductionApplied() > 0)
                    <tr><td>Score from the answers</td><td class="right">{{ $num($r->rawMarks()) }}</td></tr>
                @endif
                @if ($r->penaltyApplied() > 0)
                    <tr><td>Penalty for leaving the exam tab</td><td class="right">−{{ $num($r->penaltyApplied()) }}</td></tr>
                @endif
                @if ($r->deductionApplied() > 0)
                    <tr><td>Taken off by the exam office</td><td class="right">−{{ $num($r->deductionApplied()) }}</td></tr>
                @endif
                <tr class="total"><td>Total</td><td class="right">{{ $num($r->total_marks) }} / {{ $num($r->max_marks) }} ({{ $num($r->percentage) }}%)</td></tr>
                </tbody>
            </table>
        @endif

        <div class="verdict {{ $r->passed ? 'pass' : 'fail' }}">
            <div class="label">Result</div>
            <div class="word">{{ $r->passed ? 'PASS' : 'FAIL' }}</div>
            @if ($exam->top_n && $row['shortlisted'])<div class="label">Shortlisted</div>@endif
        </div>

        @if ($signing['signature'] || $signing['seal'] || $signing['name'])
            <div style="margin-top: 14pt; width: 70mm;">@include('partials.pdf-signature')</div>
        @endif

        <p class="issued">Issued {{ $exam->results_released_at->format('j M Y') }}</p>
    </div>
@endforeach
</body>
</html>
