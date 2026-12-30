@extends('layouts.staff')

@section('title', 'Correct an answer key')

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $multi = $question?->type === 'multi_select';
    $bodies = fn (array $ids) => $question ? $question->options->whereIn('id', $ids)->map->label()->implode('; ') : '';
@endphp

@section('content')
<x-page-head title="Correct an answer key" :subtitle="\App\Support\OrgType::caption('key_correction', ['exam' => $exam->title])" :back="route('results.exams.show', $exam)" back-label="Results" />

<x-form-errors />
@if ($problem)
    <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-950 dark:text-red-200" role="alert">{{ $problem }}</div>
@endif

<div class="space-y-5">
    {{-- 1. Which question --}}
    <section class="panel">
        <h2 class="font-display text-xl font-bold">1. Choose the question</h2>
        <form method="GET" action="{{ route('results.exams.keycorrection', $exam) }}" class="mt-3 flex flex-wrap items-end gap-3">
            @if ($appealId)<input type="hidden" name="appeal" value="{{ $appealId }}">@endif
            <div class="min-w-0 flex-1">
                <label for="question" class="field-label">Question asked in this exam</label>
                <select id="question" name="question" class="field" required>
                    <option value="">Choose…</option>
                    @foreach ($sections as $title => $items)
                        <optgroup label="{{ $title }}">
                            @foreach ($items as $pq)
                                @php $q = $questions[$pq->question_id] ?? null; @endphp
                                @if ($q)<option value="{{ $q->id }}" @selected($question?->id === $q->id)>#{{ $q->id }} · {{ \Illuminate\Support\Str::limit($q->stem, 90) }}</option>@endif
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-neutral">Show it</button>
        </form>
    </section>

    @if ($question)
        {{-- 2. The new key --}}
        <section class="panel">
            <h2 class="font-display text-xl font-bold">2. Set the correct answer</h2>
            <p class="mt-3 font-semibold">{{ $question->stem }}</p>
            <x-question-picture class="mt-3" size="md" :src="\App\Support\QuestionImages::questionUrl($question)" />
            <p class="mb-4 mt-1 text-sm {{ $muted }}">Now counted as correct: <b>{{ $bodies($currentKey) ?: '–' }}</b></p>

            @if ($history->isNotEmpty())
                <ul class="mb-4 list-disc pl-5 text-sm {{ $muted }}">
                    @foreach ($history as $h)<li>{{ $h->created_at->format('j M Y') }}: changed by {{ $h->correctedBy?->name ?? 'staff' }}. {{ $h->reason }}</li>@endforeach
                </ul>
            @endif

            <form method="POST" action="{{ route('results.exams.keycorrection.preview', $exam) }}" class="space-y-4">
                @csrf
                <input type="hidden" name="question_id" value="{{ $question->id }}">
                @if ($appealId)<input type="hidden" name="appeal_id" value="{{ $appealId }}">@endif

                <fieldset>
                    <legend class="field-label">{{ $multi ? 'Correct answers (choose all that apply)' : 'Correct answer' }}</legend>
                    <div class="mt-2 space-y-2">
                        @foreach ($question->options->sortBy('position') as $o)
                            <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm has-[:checked]:border-blue-700 has-[:checked]:bg-blue-50 dark:border-slate-700 dark:has-[:checked]:bg-slate-700">
                                <input type="{{ $multi ? 'checkbox' : 'radio' }}" name="correct[]" value="{{ $o->id }}" @checked(in_array($o->id, array_map('intval', $chosen), true)) class="mt-0.5">
                                <span class="flex flex-col gap-1.5"><span>{{ $o->label() }} @if (in_array($o->id, $currentKey, true))<span class="chip chip-neutral ml-1">current key</span>@endif</span><x-question-picture size="sm" :src="\App\Support\QuestionImages::optionUrl($o)" /></span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div>
                    <label for="reason" class="field-label">Why is the key being corrected?</label>
                    <textarea id="reason" name="reason" rows="3" maxlength="2000" required class="field">{{ $reason }}</textarea>
                    <p class="field-hint">Goes in the audit log. At least 10 characters.</p>
                </div>

                <button type="submit" class="btn btn-primary px-6 py-3">Preview what changes</button>
            </form>
        </section>
    @endif

    {{-- 3. Preview and confirm --}}
    @if ($preview)
        @php $changed = $preview['changed']; @endphp
        <section class="panel border-2 border-amber-400">
            <h2 class="font-display text-xl font-bold">3. Check, then confirm</h2>
            <p class="mt-2 text-sm">This is exactly what will happen. Nothing has been saved yet.</p>

            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ([['Attempts marked again', $preview['attempts']], ['Results that change', $changed->count()], ['Pass → fail', $preview['passed_to_failed']], ['Fail → pass', $preview['failed_to_passed']]] as [$label, $value])
                    <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700"><dt class="text-xs {{ $muted }}">{{ $label }}</dt><dd class="font-display text-2xl font-bold tabular-nums">{{ $value }}</dd></div>
                @endforeach
            </dl>

            @if ($changed->isNotEmpty())
                @php $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
                <div class="mt-4 overflow-x-auto">
                    <table class="ledger w-full text-left text-sm">
                        <thead><tr class="border-b border-slate-200 text-xs font-semibold {{ $muted }} dark:border-slate-700"><th class="py-2 pr-2">{{ ucfirst(\App\Support\OrgType::person()) }}</th><th class="px-2 py-2">Before</th><th class="px-2 py-2">After</th></tr></thead>
                        <tbody>
                        @foreach ($changed as $row)
                            @php $c = $row['registration']->candidate; @endphp
                            <tr class="border-b border-slate-200 dark:border-slate-700">
                                <td class="py-2 pr-2"><div class="font-semibold">{{ $c?->full_name ?? '–' }}</div><div class="font-mono text-xs {{ $muted }}">{{ $c?->file_number ?? $c?->application_number }}</div></td>
                                <td class="px-2 py-2 tabular-nums">{{ $fmt($row['before']['total']) }} / {{ $fmt($row['before']['max']) }} · {{ $row['before']['passed'] ? 'Pass' : 'Fail' }}</td>
                                <td class="px-2 py-2 tabular-nums">{{ $fmt($row['after']['total']) }} / {{ $fmt($row['after']['max']) }} · {{ $row['after']['passed'] ? 'Pass' : 'Fail' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mt-4 text-sm {{ $muted }}">No result changes. The key is still recorded, and everyone who met the question is marked again.</p>
            @endif

            <form method="POST" action="{{ route('results.exams.keycorrection.apply', $exam) }}" class="mt-5 space-y-3">
                @csrf
                <input type="hidden" name="question_id" value="{{ $question->id }}">
                <input type="hidden" name="reason" value="{{ $reason }}">
                @if ($appealId)<input type="hidden" name="appeal_id" value="{{ $appealId }}">@endif
                @foreach ($chosen as $id)<input type="hidden" name="correct[]" value="{{ $id }}">@endforeach

                @if ($exam->results_released_at && $exam->result_release !== 'hidden' && $changed->isNotEmpty())
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="notify" value="1" class="mt-0.5"> Email the {{ $changed->count() }} {{ \App\Support\OrgType::person() }}(s) whose result changed. The email never contains the result.</label>
                @endif

                <div class="flex flex-wrap gap-3">
                    <button type="submit" class="btn btn-danger px-6 py-3" data-confirm="Save this correction and mark everyone again?">Confirm and mark everyone again</button>
                    <a href="{{ route('results.exams.keycorrection', array_filter(['exam' => $exam, 'question' => $question->id, 'appeal' => $appealId])) }}" class="btn btn-neutral py-3">Change it</a>
                </div>
            </form>
        </section>
    @endif
</div>
@endsection
