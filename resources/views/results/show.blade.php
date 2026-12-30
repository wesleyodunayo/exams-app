@extends('layouts.staff')

@section('title', 'Results · '.$exam->title)

@php
    $card = 'panel';
    $input = 'field-sm py-2';
    $muted = 'text-slate-500 dark:text-slate-400';
    $btn = 'btn btn-outline btn-sm';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $seesLabels = ['hidden' => 'nothing', 'pass_fail' => 'pass or fail only', 'full_breakdown' => 'section scores and total'];
    $tieLabels = ['field_section_score' => 'higher '.($tieSection?->title ?? 'field section').' score', 'earliest_submission' => 'earliest submission'];
    $counts = $registrationCounts;
    $notStarted = ($counts['assigned'] ?? 0) + ($counts['checked_in'] ?? 0) + ($counts['admitted'] ?? 0);
    $chips = ['all' => 'All', 'pass' => 'Passed', 'fail' => 'Failed'] + ($exam->top_n ? ['shortlisted' => 'Shortlisted'] : []);
@endphp

@section('content')
<x-page-head :title="$exam->title" :subtitle="$exam->category->name.' · pass mark '.$num($exam->pass_mark).($exam->pass_mark_type === 'percentage' ? '%' : ' marks').($exam->top_n ? ' · shortlist: top '.$exam->top_n : '')" :back="route('results.index')" back-label="All results">
    <x-slot:actions>
        <a href="{{ route('results.exams.export', [$exam, 'format' => 'xlsx']) }}" class="btn btn-neutral btn-sm">Download (Excel)</a>
        <a href="{{ route('results.exams.export', $exam) }}" class="btn btn-neutral btn-sm">Download (CSV)</a>
        <a href="{{ route('results.exams.print', $exam) }}" target="_blank" class="btn btn-neutral btn-sm">Print ranked list</a>
        @if ($canManage)<a href="{{ route('results.exams.analysis', $exam) }}" class="btn btn-neutral btn-sm">Question analysis</a>@endif
        <a href="{{ route('appeals.index', ['exam' => $exam->id, 'tab' => 'all']) }}" class="btn btn-neutral btn-sm">Remarks</a>
        @if ($canManage)<a href="{{ route('results.exams.keycorrection', $exam) }}" class="btn btn-neutral btn-sm">Correct an answer key</a>@endif
    </x-slot:actions>
</x-page-head>

@include('officer.exams.partials.exam-tabs')

@if ($errors->any())
    <div class="mb-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300" role="alert">{{ $errors->first() }}</div>
@endif

@php $noEmail = $rows->filter(fn ($r) => $r['registration']->candidate_type === 'staff' && blank($r['candidate']->email))->count(); @endphp
@if ($noEmail > 0)
    <div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
        <b>{{ $noEmail }} {{ \App\Support\OrgType::person() }}{{ $noEmail === 1 ? ' has' : 's have' }} no email address on file.</b> They cannot get a code to see their result online, so give them a printed result slip.
    </div>
@endif

<div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <x-stat label="Submitted" :value="$stats['submitted']" />
    <x-stat label="Passed" :value="$stats['passed']" :sub="$stats['submitted'] ? round($stats['passed'] / $stats['submitted'] * 100).'%' : null">
        <div class="mt-3"><x-meter :value="$stats['passed']" :max="max(1, $stats['submitted'])" label="Pass rate" /></div>
    </x-stat>
    <x-stat label="Average score" :value="$stats['average'] !== null ? $stats['average'].'%' : '–'" />
    <x-stat label="Highest score" :value="$stats['highest'] !== null ? $num($stats['highest']).'%' : '–'" />
</div>

<div class="mb-5 grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <section class="{{ $card }} lg:col-span-2">
        <h2 class="mb-3 text-lg font-bold">Release</h2>
        @if ($exam->results_released_at)
            <p class="text-sm"><span class="chip chip-good">Released {{ $exam->results_released_at->format('j M Y, g:i A') }}</span></p>
        @else
            <p class="text-sm"><span class="chip chip-warn">Not released</span> {{ ucfirst(\App\Support\OrgType::people()) }} cannot see anything yet.</p>
        @endif
        <p class="mt-2 text-sm {{ $muted }}">When released, {{ \App\Support\OrgType::people() }} see: <b>{{ $seesLabels[$exam->result_release] ?? $exam->result_release }}</b>{{ $exam->show_score_on_submit ? ', and their score as soon as they submit' : '' }}.@if (in_array(auth()->user()->role, ['exam_officer', 'super_admin'], true)) <a href="{{ route('officer.exams.show', $exam) }}#vis-release" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Change</a>.@endif Ties are broken by {{ $tieLabels[$exam->tie_break_rule] ?? 'nothing ('.\App\Support\OrgType::people().' tied on marks share a rank)' }}.</p>

        <p class="mt-2 text-sm {{ $muted }}">
            Registered: <b>{{ array_sum($counts->all()) - ($counts['removed'] ?? 0) }}</b> ·
            finished: <b>{{ $counts['completed'] ?? 0 }}</b> ·
            writing: <b>{{ $counts['in_progress'] ?? 0 }}</b> ·
            not started: <b>{{ $notStarted }}</b> ·
            absent: <b>{{ $counts['absent'] ?? 0 }}</b>
        </p>

        @if ($canManage && $unfinished->isNotEmpty())
            @php
                $ready = $unfinished->where('abandoned', true)->count();
                $later = $unfinished->where('abandoned', false);
            @endphp
            <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100" data-unfinished>
                @if ($ready > 0)
                    <p><b>{{ $ready }} {{ $ready === 1 ? 'exam was' : 'exams were' }} left unfinished</b>, for example a computer that died or {{ \App\Support\OrgType::aPerson() }} who left. The sitting and the whole exam time are over, so {{ $ready === 1 ? 'it' : 'they' }} can be submitted with the answers saved so far. Results cannot be released until then. Releasing results does this for you.</p>
                    <form method="POST" action="{{ route('results.exams.finish-unfinished', $exam) }}" class="mt-2" data-confirm="Submit {{ $ready }} unfinished {{ $ready === 1 ? 'exam' : 'exams' }} with the answers saved so far?">
                        @csrf
                        <button class="btn btn-outline btn-sm">Submit {{ $ready }} unfinished {{ $ready === 1 ? 'exam' : 'exams' }}</button>
                    </form>
                @endif
                @if ($later->isNotEmpty())
                    <p class="{{ $ready > 0 ? 'mt-2' : '' }}">{{ $later->count() }} {{ $later->count() === 1 ? \App\Support\OrgType::person().' is' : \App\Support\OrgType::people().' are' }} still writing, or could be. If {{ $later->count() === 1 ? 'they have' : 'any have' }} left, {{ $later->count() === 1 ? 'the exam' : 'their exams' }} can be submitted from {{ $later->max('after')->format('g:i A, j M') }}.</p>
                @endif
            </div>
        @endif

        @if ($tiesAtCutoff)
            <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">{{ ucfirst(\App\Support\OrgType::people()) }} tied at the cut-off, so more than {{ $exam->top_n }} are shortlisted. Choose a tie-break on the exam if you want a stricter list.</p>
        @endif

        @if ($canManage)
            <div class="mt-4 flex flex-wrap items-center gap-2">
                @unless ($exam->results_released_at)
                    <form method="POST" action="{{ route('results.exams.release', $exam) }}" data-confirm="Release these results? Ranks and the shortlist will be saved." class="w-full">
                        @csrf
                        @if ($exam->result_release !== 'hidden' && \App\Support\MailGate::enabled())
                            <label class="mb-3 flex cursor-pointer items-start gap-2 text-sm">
                                <input type="checkbox" name="notify" value="1" checked class="mt-0.5 h-5 w-5 shrink-0 accent-blue-700">
                                <span><b>Email {{ \App\Support\OrgType::people() }} that their results are out.</b><br><span class="{{ $muted }}">The email only says the result is ready and how to open it. It never contains the result.</span></span>
                            </label>
                        @endif
                        <button class="btn btn-good btn-sm">Release results</button>
                    </form>
                @else
                    <a href="{{ route('results.exams.slips', $exam) }}" target="_blank" class="btn btn-primary btn-sm">Print all result slips</a>
                    @php $slipParts = \App\Support\ResultSlipPdf::parts($stats['submitted']); @endphp
                    @if (count($slipParts) === 1)
                        <a href="{{ route('results.exams.slips', [$exam, 'format' => 'pdf']) }}" class="{{ $btn }}">Download all slips (PDF)</a>
                    @else
                        @foreach ($slipParts as $part => $label)
                            <a href="{{ route('results.exams.slips', [$exam, 'format' => 'pdf', 'part' => $part]) }}" class="{{ $btn }}">Download {{ $label }} (PDF)</a>
                        @endforeach
                    @endif
                    <form method="POST" action="{{ route('results.exams.withdraw', $exam) }}" data-confirm="Withdraw the release? Results are hidden again.">@csrf<button class="{{ $btn }}">Withdraw release</button></form>
                @endunless
                <form method="POST" action="{{ route('results.exams.recalculate', $exam) }}">@csrf<button class="{{ $btn }}">Recalculate ranks</button></form>
            </div>

            @if ($exam->results_released_at && $exam->result_release !== 'hidden')
                @php $n = $notifications; $told = $n['sent']; @endphp
                <div class="mt-5 border-t border-slate-200 pt-4 dark:border-slate-700">
                    <h3 class="font-display text-base font-bold">Emails to {{ \App\Support\OrgType::people() }}</h3>
                    <div class="mt-2 flex items-baseline justify-between text-sm"><span class="{{ $muted }}">Told that their result is ready</span><b class="tabular-nums">{{ $told }} of {{ $n['total'] }}</b></div>
                    <div class="mt-1.5"><x-meter :value="$told" :max="max(1, $n['total'])" :tone="$n['failed'] > 0 ? 'warn' : null" label="{{ ucfirst(\App\Support\OrgType::people()) }} emailed" /></div>
                    <p class="mt-2 text-sm {{ $muted }}">
                        @if ($n['failed'] > 0)<b class="text-red-700 dark:text-red-400">{{ $n['failed'] }} could not be sent.</b> @endif
                        @if ($n['no_email'] > 0){{ $n['no_email'] }} have no email address, so they need a printed slip. @endif
                        @if ($n['waiting'] > 0){{ $n['waiting'] }} not emailed yet. @endif
                        @if ($n['failed'] === 0 && $n['no_email'] === 0 && $n['waiting'] === 0)Everyone has been told.@endif
                    </p>
                    @if (! \App\Support\MailGate::enabled())
                        <p class="mt-2 text-sm {{ $muted }}">Email is switched off, so {{ \App\Support\OrgType::people() }} cannot be emailed. Give them printed slips, or turn on "Send emails from the system" in System settings once a sending domain is set up.</p>
                    @elseif (($n['failed'] > 0 || $n['waiting'] > 0) && ! \App\Support\MailBudget::canSendNotice())
                        <p class="mt-2 text-sm {{ $muted }}" data-mail-limit>Today's limit of {{ \App\Support\MailBudget::noticeLimit() }} bulk emails has been reached, so the rest wait. Come back after {{ \App\Support\MailBudget::resetsAtLabel() }} to email them.</p>
                    @elseif ($n['failed'] > 0 || $n['waiting'] > 0)
                        <form method="POST" action="{{ route('results.exams.notify', $exam) }}" class="mt-3">@csrf<button class="btn btn-outline btn-sm">{{ $told === 0 && $n['failed'] === 0 ? 'Email '.\App\Support\OrgType::people().' now' : 'Email the ones not yet told' }}</button></form>
                        @if (($left = \App\Support\MailBudget::noticesLeftToday()) !== null && $left < $n['failed'] + $n['waiting'])
                            <p class="mt-2 text-xs {{ $muted }}" data-mail-limit>Up to {{ $left }} can be emailed today because of the daily email limit. Press the button again tomorrow for the rest.</p>
                        @endif
                    @endif
                </div>
            @endif
        @endif
    </section>

    <x-chart-card key="candidates" title="{{ ucfirst(\App\Support\OrgType::people()) }}" :subtitle="\App\Support\OrgType::caption('results_status')" :chart="$charts['candidates']" />
</div>

{{-- Charts cover the whole exam, whatever the list below is filtered to --}}
<div class="mb-6 grid grid-cols-1 gap-5 lg:grid-cols-3" data-result-charts>
    <x-chart-card key="scores" class="lg:col-span-2" title="Score spread" :subtitle="\App\Support\OrgType::caption('results_scores')" :chart="$charts['scores']" />
    <x-chart-card key="sections" title="Average by section" :subtitle="\App\Support\OrgType::caption('results_sections')" :chart="$charts['sections']" />
    @if (count($sittingAverages) > 1)
        <x-chart-card key="sittings" class="lg:col-span-3" title="Average by sitting" :subtitle="\App\Support\OrgType::caption('results_sittings')" :chart="$charts['sittings']" />
    @endif
</div>

<div class="mb-3 flex flex-wrap items-center gap-2 text-sm">
    <nav class="tabs" aria-label="Outcome">
    @foreach ($chips as $key => $label)
        <a href="{{ route('results.exams.show', array_merge(request()->except('outcome'), ['exam' => $exam, 'outcome' => $key])) }}"
           class="tab {{ $outcome === $key ? 'tab-on' : '' }}">{{ $label }}</a>
    @endforeach
    </nav>
    <form method="GET" action="{{ route('results.exams.show', $exam) }}" class="flex w-full gap-2 sm:ml-auto sm:w-auto">
        <input type="hidden" name="outcome" value="{{ $outcome }}">
        <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or number" class="{{ $input }} min-w-0 flex-1">
        <button class="{{ $btn }}">Find</button>
    </form>
</div>

<section class="{{ $card }} overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="text-sm {{ $muted }}">No results match.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Rank</th><th class="px-2 py-2">{{ ucfirst(\App\Support\OrgType::person()) }}</th><th class="hidden px-2 py-2 md:table-cell">Sitting</th>
                        @foreach ($exam->sections as $s)<th class="hidden px-2 py-2 text-right md:table-cell">{{ $s->title }}</th>@endforeach
                        <th class="px-2 py-2 text-right">Total</th><th class="px-2 py-2 text-right">%</th><th class="px-2 py-2">Result</th><th class="px-2 py-2 text-right" title="Times the {{ \App\Support\OrgType::person() }} left the exam tab">Flags</th>@if ($canReview)<th></th>@endif
                    </tr>
                </thead>
                <tbody>
                @foreach ($rows as $row)
                    @php $r = $row['result']; @endphp
                    <tr class="border-b border-slate-200 dark:border-slate-700">
                        <td class="font-display py-2.5 pr-2 text-xl font-bold tabular-nums">{{ $row['rank'] }}</td>
                        <td class="px-2 py-2.5"><div class="font-semibold">{{ $row['name'] }}</div><div class="font-mono text-xs {{ $muted }}">{{ $row['number'] }}</div></td>
                        <td class="hidden px-2 py-2.5 md:table-cell">{{ $row['sitting'] ?? '–' }}</td>
                        @foreach ($exam->sections as $s)
                            @php $sr = $r->sections->firstWhere('exam_section_id', $s->id); @endphp
                            <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $num($sr?->marks ?? 0) }}<span class="text-xs {{ $muted }}">/{{ $num($sr?->max_marks ?? 0) }}</span></td>
                        @endforeach
                        <td class="px-2 py-2.5 text-right font-bold tabular-nums">{{ $num($r->total_marks) }}<span class="text-xs font-normal {{ $muted }}">/{{ $num($r->max_marks) }}</span>
                            @if ($r->penaltyApplied() > 0)<div class="text-xs font-semibold text-amber-700 dark:text-amber-400" title="Score from the answers {{ $num($r->rawMarks()) }}, less a tab-away penalty">{{ $num($r->rawMarks()) }} −{{ $num($r->penaltyApplied()) }} tab</div>@endif
                            @if ($r->deductionApplied() > 0)<div class="text-xs font-semibold text-amber-700 dark:text-amber-400" title="Score from the answers {{ $num($r->rawMarks()) }}">−{{ $num($r->deductionApplied()) }} by staff</div>@endif
                        </td>
                        <td class="w-28 px-2 py-2.5">
                            <div class="text-right tabular-nums">{{ $num($r->percentage) }}</div>
                            <x-meter :value="(float) $r->percentage" :max="100" :tone="$r->passed ? null : 'bad'" :label="'Score percentage'" />
                        </td>
                        <td class="px-2 py-2.5">
                            <span class="chip {{ $r->passed ? 'chip-good' : 'chip-bad' }}">{{ $r->passed ? 'Pass' : 'Fail' }}</span>
                            @if ($row['shortlisted'])<span class="chip chip-info ml-1">Shortlisted</span>@endif
                        </td>
                        <td class="px-2 py-2.5 text-right tabular-nums {{ $row['flags'] >= 3 ? 'font-bold text-amber-700 dark:text-amber-400' : '' }}">{{ $row['flags'] ?: '–' }}</td>
                        @if ($canReview)<td class="py-2.5 pl-2 text-right"><a href="{{ route('results.attempts.show', $r->attempt_id) }}" class="text-xs font-semibold text-blue-700 hover:underline dark:text-blue-400">Review</a></td>@endif
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs {{ $muted }}">Flags count the times {{ \App\Support\OrgType::aPerson() }} left the exam tab. They are for review. Marks are taken only by a tab-away penalty, shown under the total as the score from the answers less the penalty.</p>
    @endif
</section>
@endsection
