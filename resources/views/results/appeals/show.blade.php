@extends('layouts.staff')

@section('title', $appeal->reference ?? 'Remark request')

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $chip = ['open' => 'chip-warn', 'in_review' => 'chip-info', 'decided' => 'chip-good'];
    $fig = fn ($s) => $s ? $num($s['total']).' / '.$num($s['max']).' ('.$num($s['percentage']).'%) · '.($s['passed'] ? 'Pass' : 'Fail') : '–';
@endphp

@section('content')
<x-page-head :title="$appeal->reference" :subtitle="($candidate?->full_name ?? ucfirst(\App\Support\OrgType::person())).' · '.$exam->title" :back="route('appeals.index')" back-label="Remarks">
    <x-slot:badge><span class="chip {{ $chip[$appeal->status] ?? 'chip-neutral' }}">{{ $appeal->statusLabel() }}</span></x-slot:badge>
    <x-slot:actions>
        @if ($attempt && auth()->user()->hasAnyRight(\App\Enums\StaffRight::ManageResults, \App\Enums\StaffRight::DeductMarks))<a href="{{ route('results.attempts.show', $attempt) }}" class="btn btn-neutral btn-sm">Review the attempt</a>@endif
        <a href="{{ route('registrations.history', $registration) }}" class="btn btn-neutral btn-sm">{{ ucfirst(\App\Support\OrgType::person()) }} history</a>
    </x-slot:actions>
</x-page-head>

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
        <section class="panel">
            <h2 class="font-display text-xl font-bold">The request</h2>
            <p class="mt-3 font-semibold">{{ $appeal->categoryLabel() }}</p>
            <p class="mt-2 whitespace-pre-line text-sm">{{ $appeal->details }}</p>
            <p class="mt-3 text-xs {{ $muted }}">
                Sent {{ $appeal->submitted_at->format('j M Y, g:i A') }}
                @if ($appeal->raised_via === 'office') · logged by {{ $appeal->raiser?->name ?? 'the exam office' }}@else · by the {{ \App\Support\OrgType::person() }} @endif
                · {{ $candidate?->file_number ?? $candidate?->application_number }}
            </p>
        </section>

        <section class="panel">
            <h2 class="font-display text-xl font-bold">What the record shows</h2>
            <p class="mb-4 mt-1 text-sm text-slate-600 dark:text-slate-300">Taken from the exam log, to help decide. Leaving the tab is flagged for review, never a penalty.</p>
            @if ($attempt)
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    @foreach ([['Times left the tab', $evidence['tab_leaves']], ['Seconds away', $evidence['seconds_away']], ['Questions timed out', $evidence['timeouts']], ['Times signed back in', $evidence['resumes']], ['Time given back on the day', $evidence['time_given_back']]] as [$label, $value])
                        <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700"><dt class="text-xs {{ $muted }}">{{ $label }}</dt><dd class="font-display text-2xl font-bold tabular-nums">{{ $value }}</dd></div>
                    @endforeach
                </dl>
            @else
                <p class="text-sm {{ $muted }}">There is no submitted attempt for this {{ \App\Support\OrgType::person() }}.</p>
            @endif
        </section>

        <section class="panel">
            <h2 class="font-display text-xl font-bold">The result</h2>
            <table class="mt-3 w-full text-left text-sm">
                <tbody>
                    <tr class="border-b border-slate-200 dark:border-slate-700"><th class="w-48 py-2 pr-2 text-xs font-semibold {{ $muted }}">Now</th><td class="py-2">{{ $fig(\App\Services\AttemptService::snapshot($result)) }}</td></tr>
                    @if ($appeal->result_before)<tr class="border-b border-slate-200 dark:border-slate-700"><th class="py-2 pr-2 text-xs font-semibold {{ $muted }}">When the check began</th><td class="py-2">{{ $fig($appeal->result_before) }}</td></tr>@endif
                    @if ($appeal->result_after)<tr><th class="py-2 pr-2 text-xs font-semibold {{ $muted }}">When it was decided</th><td class="py-2">{{ $fig($appeal->result_after) }}</td></tr>@endif
                </tbody>
            </table>

            @if ($appeal->corrections->isNotEmpty())
                <h3 class="mt-5 font-semibold">Answer keys corrected for this request</h3>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
                    @foreach ($appeal->corrections as $k)<li>{{ \Illuminate\Support\Str::limit($k->question?->stem, 100) }}, {{ $k->attempts_rescored }} attempt(s) marked again, {{ $k->results_changed }} result(s) changed</li>@endforeach
                </ul>
            @endif
        </section>
    </div>

    <aside class="space-y-5">
        @if ($appeal->isDecided())
            <section class="panel">
                <h2 class="font-display text-xl font-bold">Decision</h2>
                <p class="mt-3"><span class="chip {{ $appeal->outcome === 'result_corrected' ? 'chip-good' : 'chip-neutral' }}">{{ $appeal->outcomeLabel() }}</span></p>
                <p class="mt-3 whitespace-pre-line text-sm">{{ $appeal->decision_note }}</p>
                <p class="mt-3 text-xs {{ $muted }}">{{ $appeal->decider?->name }} · {{ $appeal->decided_at->format('j M Y, g:i A') }}. The {{ \App\Support\OrgType::person() }} reads the note with their result.</p>
            </section>
        @elseif ($canAct)
            <section class="panel">
                <h2 class="font-display text-xl font-bold">Check it</h2>
                @if ($appeal->isOpen())
                    <p class="mb-3 mt-2 text-sm text-slate-600 dark:text-slate-300">Start checking to keep the result as it stands now. Then you can mark the attempt again or correct an answer key.</p>
                    <form method="POST" action="{{ route('appeals.start', $appeal) }}">@csrf<button type="submit" class="btn btn-primary w-full">Start checking</button></form>
                @else
                    <p class="mb-3 mt-2 text-sm text-slate-600 dark:text-slate-300">Checking since {{ $appeal->review_started_at->format('j M, g:i A') }}{{ $appeal->reviewer ? ' by '.$appeal->reviewer->name : '' }}.</p>
                    <div class="space-y-2">
                        @if ($attempt)
                            <form method="POST" action="{{ route('appeals.rescore', $appeal) }}" data-confirm="Mark this attempt again from the saved answers? The {{ \App\Support\OrgType::person() }}'s answers are not changed.">@csrf<button type="submit" class="btn btn-neutral w-full">Mark attempt again</button></form>
                        @endif
                        @if (auth()->user()->hasRight(\App\Enums\StaffRight::ManageResults))
                        <a href="{{ route('results.exams.keycorrection', ['exam' => $exam, 'appeal' => $appeal->id]) }}" class="btn btn-neutral w-full">Correct an answer key</a>
                        @endif
                    </div>
                @endif
            </section>

            <section class="panel">
                <h2 class="font-display text-xl font-bold">Decide</h2>
                <x-form-errors />
                <form method="POST" action="{{ route('appeals.decide', $appeal) }}" class="mt-3 space-y-4">
                    @csrf
                    <fieldset>
                        <legend class="field-label">Outcome</legend>
                        @foreach (\App\Models\Appeal::OUTCOMES as $value => $label)
                            <label class="mt-1.5 flex items-center gap-2 text-sm"><input type="radio" name="outcome" value="{{ $value }}" @checked(old('outcome') === $value) required> {{ $label }}</label>
                        @endforeach
                    </fieldset>
                    <div>
                        <label for="decision_note" class="field-label">Note for the {{ \App\Support\OrgType::person() }}</label>
                        <textarea id="decision_note" name="decision_note" rows="5" maxlength="2000" required class="field">{{ old('decision_note') }}</textarea>
                        <p class="field-hint">The {{ \App\Support\OrgType::person() }} reads this. Do not put marks or ranks in it. At least 10 characters.</p>
                    </div>
                    <button type="submit" class="btn btn-primary w-full" data-confirm="Record this decision? It cannot be changed afterwards.">Record the decision</button>
                </form>
            </section>
        @else
            <section class="panel"><p class="text-sm {{ $muted }}">You can read this request. Exam officers decide it.</p></section>
        @endif
    </aside>
</div>
@endsection
