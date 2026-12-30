@extends('layouts.prep')

@section('title', 'Your score: '.$attempt->test->title)

@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp

@section('content')
<x-page-head :title="$attempt->test->title" :subtitle="'Finished '.$attempt->finished_at->format('j M Y, g:i A')" :back="route('prep.home')" back-label="My practice tests" />

<div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-3">
    <x-stat label="Score" :value="$attempt->percentage().'%'" />
    <x-stat label="Right" :value="$attempt->correct_count.' of '.$attempt->question_count" />
    <x-stat label="Time taken" :value="\Carbon\CarbonInterval::seconds($attempt->started_at->diffInSeconds($attempt->finished_at))->cascade()->forHumans(['short' => true, 'parts' => 2])" />
</div>

<form method="POST" action="{{ route('prep.tests.start', $attempt->test) }}" class="mb-6">
    @csrf
    <button class="btn btn-primary">Try this test again</button>
</form>

<h2 class="mb-3 text-lg font-semibold">Every question, with the right answer</h2>
<ol class="space-y-4" data-prep-review>
    @foreach ($attempt->questions as $item)
        @php $question = $item->question; $chosen = $item->chosen ?? []; @endphp
        <li class="panel">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <span class="text-sm {{ $muted }}">Question {{ $item->position }} · {{ $question->topic?->name }}</span>
                @if (! $item->isAnswered())<span class="chip chip-muted">Not answered</span>@elseif ($item->is_correct)<span class="chip chip-good">Right</span>@else<span class="chip chip-bad">Wrong</span>@endif
            </div>
            <p class="font-semibold whitespace-pre-line">{{ $question->stem }}</p>
            <x-question-picture class="mt-2" size="sm" :src="\App\Support\QuestionImages::questionUrl($question, 'prep')" />
            <ul class="mt-3 space-y-1 text-sm">
                @foreach ($question->options->sortBy('position') as $option)
                    @php $picked = in_array($option->id, $chosen, true); @endphp
                    <li class="flex items-start gap-2 {{ $option->is_correct ? 'font-semibold text-emerald-800 dark:text-emerald-300' : ($picked ? 'text-red-800 dark:text-red-300' : '') }}">
                        <span>{{ chr(64 + $loop->iteration) }}.</span>
                        <span class="flex flex-col gap-1">{{ $option->label() }}<x-question-picture size="sm" :src="\App\Support\QuestionImages::optionUrl($option, 'prep')" :alt="'Picture for answer '.chr(64 + $loop->iteration)" /></span>
                        @if ($option->is_correct)<span>(right answer)</span>@endif
                        @if ($picked)<span class="{{ $muted }} font-normal">(your answer)</span>@endif
                    </li>
                @endforeach
            </ul>
            @if ($question->explanation)
                <p class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-sm whitespace-pre-line dark:bg-slate-800">{{ $question->explanation }}</p>
            @endif
        </li>
    @endforeach
</ol>
@endsection
