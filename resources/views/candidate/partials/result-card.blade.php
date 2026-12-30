{{-- One released result, as the candidate sees it. It shows what the exam is set to show and never a rank. --}}
@php
    $exam = $result->exam;
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $full = $exam->result_release === 'full_breakdown';
    $muted = 'text-slate-600 dark:text-slate-300';
@endphp
<article class="panel">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="font-display text-xl font-bold leading-tight">{{ $exam->title }}</h2>
            <p class="text-sm {{ $muted }}">Taken {{ $result->attempt->started_at->format('j M Y') }} · released {{ $exam->results_released_at->format('j M Y') }}</p>
        </div>
        @if ($exam->top_n && $result->shortlisted)<span class="chip chip-info">Shortlisted</span>@endif
    </div>

    <div class="mt-4 flex items-center gap-4 rounded-xl p-4 {{ $result->passed ? 'bg-emerald-50 dark:bg-emerald-950' : 'bg-red-50 dark:bg-red-950' }}">
        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-full text-white {{ $result->passed ? 'bg-emerald-700' : 'bg-red-700' }}" aria-hidden="true">
            @if ($result->passed)<x-icon name="check" class="h-7 w-7" />@else<svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>@endif
        </span>
        <div>
            <p class="font-display text-3xl font-extrabold leading-none {{ $result->passed ? 'text-emerald-800 dark:text-emerald-300' : 'text-red-800 dark:text-red-300' }}">{{ $result->passed ? 'Passed' : 'Did not pass' }}</p>
            @if ($full)<p class="mt-1 text-sm {{ $muted }}">Pass mark: {{ $num($exam->pass_mark) }}{{ $exam->pass_mark_type === 'percentage' ? '%' : ' marks' }}</p>@endif
        </div>
    </div>

    @if ($full)
        <table class="mt-5 w-full text-left text-sm">
            <caption class="sr-only">Marks by section</caption>
            <thead><tr class="border-b border-slate-200 text-xs font-semibold {{ $muted }} dark:border-slate-700"><th class="py-2 pr-2">Section</th><th class="py-2 pl-2 text-right">Marks</th></tr></thead>
            <tbody>
                @foreach ($exam->sections as $s)
                    @php $sr = $result->sections->firstWhere('exam_section_id', $s->id); @endphp
                    <tr class="border-b border-slate-100 dark:border-slate-700">
                        <td class="py-2.5 pr-2">
                            <div class="font-semibold">{{ $s->title }}</div>
                            <div class="mt-1.5 max-w-[14rem]"><x-meter :value="(float) ($sr?->marks ?? 0)" :max="max(1, (float) ($sr?->max_marks ?? 0))" :label="$s->title.' marks'" /></div>
                        </td>
                        <td class="py-2.5 pl-2 text-right align-top font-display text-lg font-bold tabular-nums">{{ $num($sr?->marks ?? 0) }} <span class="text-sm font-semibold {{ $muted }}">/ {{ $num($sr?->max_marks ?? 0) }}</span></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                @if ($result->penaltyApplied() > 0 || $result->deductionApplied() > 0)
                    <tr><td class="pt-3">Score from your answers</td><td class="pt-3 text-right font-semibold tabular-nums">{{ $num($result->rawMarks()) }}</td></tr>
                @endif
                @if ($result->penaltyApplied() > 0)
                    <tr><td class="pt-1">Taken off for leaving the exam tab</td><td class="pt-1 text-right font-semibold tabular-nums">−{{ $num($result->penaltyApplied()) }}</td></tr>
                @endif
                @if ($result->deductionApplied() > 0)
                    <tr><td class="pt-1">Taken off by the exam office</td><td class="pt-1 text-right font-semibold tabular-nums">−{{ $num($result->deductionApplied()) }}</td></tr>
                @endif
                <tr><td class="pt-3 font-bold">Total</td><td class="pt-3 text-right font-display text-xl font-extrabold tabular-nums">{{ $num($result->total_marks) }} <span class="text-sm font-semibold {{ $muted }}">/ {{ $num($result->max_marks) }} ({{ $num($result->percentage) }}%)</span></td></tr>
            </tfoot>
        </table>
    @endif

    @if ($result->penaltyApplied() > 0)
        <div class="mt-5 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200" data-penalty>
            <p class="font-semibold">Marks were taken off for leaving the exam tab</p>
            <p class="mt-1">{{ $result->penaltyReason() }}</p>
        </div>
    @endif

    @if ($result->deductionApplied() > 0)
        <div class="mt-5 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200" data-deductions>
            <p class="font-semibold">Marks were taken off your score</p>
            <ul class="mt-1 space-y-1">
                @foreach ($result->deductions->reject->isCancelled() as $deduction)
                    <li>{{ $num($deduction->marks) }} {{ (float) $deduction->marks == 1 ? 'mark' : 'marks' }}: {{ $deduction->reason }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- A request to have this result checked: its status or decision, and the button to ask --}}
    @php
        $appeal = \App\Models\Appeal::latestFor($result->exam_registration_id);
        $canAsk = isset($remarkUrl) && \App\Models\Appeal::blockedReason($result) === null;
    @endphp
    @if ($appeal)
        <div class="mt-5 rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700" @if ($appeal->isDecided()) data-appeal="decided" @else data-appeal="waiting" @endif>
            <p class="font-semibold">Request {{ $appeal->reference }}</p>
            @if ($appeal->isDecided())
                <p class="mt-1"><span class="chip {{ $appeal->outcome === 'result_corrected' ? 'chip-good' : 'chip-neutral' }}">{{ $appeal->outcomeLabel() }}</span> <span class="{{ $muted }}">{{ $appeal->decided_at->format('j M Y') }}</span></p>
                <p class="mt-2 whitespace-pre-line">{{ $appeal->decision_note }}</p>
            @else
                <p class="mt-1 {{ $muted }}">Sent {{ $appeal->submitted_at->format('j M Y') }}. The exam office is checking it. The decision will appear here.</p>
            @endif
        </div>
    @endif
    @if ($canAsk)
        <div class="mt-4 print:hidden">
            <a href="{{ $remarkUrl }}" class="btn btn-outline btn-sm">Ask for a remark</a>
            <p class="mt-1.5 text-xs {{ $muted }}">If you think something went wrong, you can ask the exam office to check this result.</p>
        </div>
    @endif
</article>
