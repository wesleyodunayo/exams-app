@extends('layouts.prep')

@section('title', $attempt->test->title)

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $multi = $question->type === 'multi_select';
    $chosen = $item->chosen ?? [];
    $showAnswer = $attempt->isStudy() && $item->isAnswered();
    $answered = $items->filter->isAnswered()->count();
@endphp

@section('content')
<div class="mb-5 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="font-display text-2xl font-bold">{{ $attempt->test->title }}</h1>
        <p class="text-sm {{ $muted }}">Question {{ $item->position }} of {{ $attempt->question_count }} · {{ $answered }} answered</p>
    </div>
    @if ($attempt->deadline_at)
        <p class="font-display rounded-lg border border-slate-300 px-3 py-1.5 text-lg font-bold tabular-nums dark:border-slate-600" data-prep-timer data-ends="{{ $attempt->deadline_at->toIso8601String() }}" aria-live="off">--:--</p>
    @endif
</div>

<nav class="mb-5 flex flex-wrap gap-1.5" aria-label="Questions">
    @foreach ($items as $each)
        <a href="{{ route('prep.attempts.show', [$attempt, 'q' => $each->position]) }}" @if ($each->position === $item->position) aria-current="step" @endif
           class="grid h-8 min-w-8 place-items-center rounded-md px-1.5 text-sm font-semibold {{ $each->position === $item->position ? 'bg-blue-700 text-white' : ($each->isAnswered() ? ($attempt->isStudy() ? ($each->is_correct ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100' : 'bg-red-100 text-red-900 dark:bg-red-900 dark:text-red-100') : 'bg-slate-200 dark:bg-slate-700') : 'border border-slate-300 dark:border-slate-600') }}">{{ $each->position }}</a>
    @endforeach
</nav>

<form method="POST" action="{{ route('prep.attempts.answer', $attempt) }}" class="panel">
    @csrf
    <input type="hidden" name="position" value="{{ $item->position }}">
    <p class="text-lg font-semibold whitespace-pre-line">{{ $question->stem }}</p>
    <x-question-picture class="mt-3" size="md" :src="\App\Support\QuestionImages::questionUrl($question, 'prep')" />
    <p class="mt-2 text-sm {{ $muted }}">{{ $multi ? 'Choose all that are right.' : 'Choose one answer.' }}</p>

    @error('options')<div class="alert-error" role="alert">{{ $message }}</div>@enderror

    <fieldset class="mt-4 space-y-2" @disabled($showAnswer)>
        <legend class="sr-only">Answers</legend>
        @foreach ($question->options->sortBy('position') as $option)
            @php
                $picked = in_array($option->id, $chosen, true);
                $tone = $showAnswer ? ($option->is_correct ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950' : ($picked ? 'border-red-500 bg-red-50 dark:bg-red-950' : 'border-slate-200 dark:border-slate-700')) : 'border-slate-200 hover:border-blue-400 dark:border-slate-700';
            @endphp
            <label class="flex cursor-pointer items-start gap-3 rounded-lg border-2 px-4 py-3 {{ $tone }}">
                <input type="{{ $multi ? 'checkbox' : 'radio' }}" name="options[]" value="{{ $option->id }}" @checked($picked) class="mt-1">
                <span class="flex flex-col gap-2">
                    <span><b>{{ chr(64 + $loop->iteration) }}.</b> {{ $option->body }}</span>
                    <x-question-picture size="sm" :src="\App\Support\QuestionImages::optionUrl($option, 'prep')" :alt="'Picture for answer '.chr(64 + $loop->iteration)" />
                    @if ($showAnswer && $option->is_correct)<span class="text-sm font-semibold text-emerald-800 dark:text-emerald-300">Right answer</span>@endif
                </span>
            </label>
        @endforeach
    </fieldset>

    @if ($showAnswer)
        <div class="mt-4 rounded-lg px-4 py-3 text-sm {{ $item->is_correct ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100' : 'bg-red-50 text-red-900 dark:bg-red-950 dark:text-red-100' }}" data-prep-feedback>
            <b>{{ $item->is_correct ? 'Right.' : 'Not quite.' }}</b>
            @if ($question->explanation) <span class="whitespace-pre-line">{{ $question->explanation }}</span>@endif
        </div>
    @endif

    <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
        <div class="flex gap-2">
            @if ($item->position > 1)
                <a href="{{ route('prep.attempts.show', [$attempt, 'q' => $item->position - 1]) }}" class="btn btn-neutral btn-sm">Back</a>
            @endif
            @if ($showAnswer && $item->position < $attempt->question_count)
                <a href="{{ route('prep.attempts.show', [$attempt, 'q' => $item->position + 1]) }}" class="btn btn-primary btn-sm">Next question</a>
            @endif
        </div>
        @unless ($showAnswer)
            <button class="btn btn-primary">{{ $attempt->isStudy() ? 'Check my answer' : ($item->position < $attempt->question_count ? 'Save and next' : 'Save answer') }}</button>
        @endunless
    </div>
</form>

<form method="POST" action="{{ route('prep.attempts.finish', $attempt) }}" class="mt-5 text-right" id="prep-finish"
      data-confirm="{{ $answered < $attempt->question_count ? 'You have answered '.$answered.' of '.$attempt->question_count.' questions. Finish anyway? Questions left blank count as wrong.' : 'Finish and see your score?' }}">
    @csrf
    <button class="btn btn-outline">Finish test</button>
</form>

@if ($attempt->deadline_at)
<script>
    (() => {
        const timer = document.querySelector('[data-prep-timer]');
        const ends = new Date(timer.dataset.ends).getTime();
        const tick = () => {
            const left = Math.max(0, Math.round((ends - Date.now()) / 1000));
            timer.textContent = String(Math.floor(left / 60)).padStart(2, '0') + ':' + String(left % 60).padStart(2, '0');
            if (left <= 60) timer.classList.add('text-red-700', 'dark:text-red-400');
            if (left === 0) { clearInterval(handle); const form = document.getElementById('prep-finish'); form.removeAttribute('data-confirm'); form.submit(); }
        };
        const handle = setInterval(tick, 1000);
        tick();
    })();
</script>
@endif
@endsection
