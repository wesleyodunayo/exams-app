@extends('layouts.staff')

@section('title', 'Give time back')

@php
    $muted = 'text-slate-600 dark:text-slate-300';
    $q = $plan['question'];
    $mins = fn (int $s) => $s >= 120 ? round($s / 60, 1).' minutes' : $s.' seconds';
    $out = $limited && $used >= $limit;
    $number = $candidate?->file_number ?? $candidate?->application_number;
@endphp

@section('content')
<x-page-head title="Give time back" :subtitle="($candidate?->full_name ?? 'Candidate').' · '.$number.' · seat '.$registration->seat_number" :back="route('invigilator.sittings.show', $sitting)" back-label="Check-in" />

@if ($errors->any())<div class="alert-error !mt-0 mb-5" role="alert">{{ $errors->first() }}</div>@endif

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-5">
    <section class="panel lg:col-span-3">
        <h2 class="font-display text-xl font-bold">What the system found</h2>

        @if (! $q)
            <p class="mt-3 text-sm">{{ $plan['why'] }}</p>
        @else
            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700"><dt class="text-xs {{ $muted }}">Question</dt><dd class="font-display text-2xl font-bold tabular-nums">{{ $q->position }} <span class="text-base font-normal {{ $muted }}">of {{ $total }}</span></dd></div>
                <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700"><dt class="text-xs {{ $muted }}">Time allowed</dt><dd class="font-display text-2xl font-bold tabular-nums">{{ $q->seconds_allowed }}s</dd></div>
                <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700"><dt class="text-xs {{ $muted }}">Answer saved</dt><dd class="font-display text-2xl font-bold">{{ ! empty($q->selected_option_ids) ? 'Yes' : 'No' }}</dd></div>
            </dl>

            <p class="mt-4 text-sm">
                @if ($plan['mode'] === 'extend' && $plan['gap'] > 0)
                    This question ran out {{ $mins($plan['gap']) }} ago and has not been closed yet, because the candidate has not come back to it.
                @elseif ($plan['mode'] === 'extend')
                    This question is still running. Giving time back restarts its clock, but never makes it shorter.
                @elseif ($plan['mode'] === 'reopen_submitted')
                    The exam ended because the last question ran out. Giving time back reopens the exam at that question. The result will be worked out again when they finish.
                @else
                    This question ran out and was closed. The candidate has since been moved to the next one. Giving time back puts this one back, with the answer they had saved.
                @endif
            </p>

            @if ($plan['mode'] !== 'extend' || $plan['gap'] > 0)
                <p class="mt-3 rounded-lg px-3 py-2 text-sm {{ $plan['likely'] ? 'bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-100' : 'bg-slate-100 dark:bg-slate-800' }}">
                    @if ($plan['likely'])
                        <b>This looks like a lost connection.</b> The question was only closed {{ $mins($plan['gap']) }} after its time was up. A normal timeout is closed within a second or two.
                    @else
                        <b>This looks like an ordinary timeout.</b> The question was closed within {{ max(1, $plan['gap']) }} {{ $plan['gap'] === 1 ? 'second' : 'seconds' }} of its time being up, so the candidate was probably connected and simply ran out of time. Only give time back if you saw a fault yourself.
                    @endif
                </p>
            @endif
        @endif

        <h3 class="mt-6 font-semibold">Recent activity</h3>
        @if ($events->isEmpty())
            <p class="mt-1 text-sm {{ $muted }}">Nothing recorded yet.</p>
        @else
            <ul class="mt-2 space-y-1 text-sm">
                @foreach ($events as $e)
                    <li class="flex justify-between gap-3"><span>{{ str_replace('_', ' ', $e->event_type) }}</span><span class="{{ $muted }} tabular-nums">{{ $e->created_at->format('g:i:s A') }}</span></li>
                @endforeach
            </ul>
        @endif
        @if ($attempt->last_seen_at)<p class="mt-3 text-xs {{ $muted }}">Their page last loaded at {{ $attempt->last_seen_at->format('g:i:s A') }}.</p>@endif
    </section>

    <section class="panel lg:col-span-2">
        <h2 class="font-display text-xl font-bold">Give it back</h2>

        @if ($limited)
            <p class="mt-2 text-sm {{ $muted }}">You have used <b>{{ $used }} of {{ $limit }}</b> for this candidate. After that, an exam officer decides.</p>
        @endif

        @if (! $q)
            <p class="mt-3 text-sm {{ $muted }}">There is nothing to give back.</p>
        @elseif ($out)
            <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">The limit has been reached. Ask an exam officer.</p>
        @else
            <form method="POST" action="{{ route('invigilator.time.store', $registration) }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label for="seconds" class="field-label">Seconds to give back</label>
                    <input id="seconds" name="seconds" type="number" min="5" max="{{ $q->seconds_allowed }}" required value="{{ old('seconds', $q->seconds_allowed) }}" class="field">
                    <p class="field-hint">At most {{ $q->seconds_allowed }}, one full timer for this question. Give only what was lost.</p>
                </div>
                <div>
                    <label for="reason" class="field-label">What happened</label>
                    <textarea id="reason" name="reason" rows="3" maxlength="500" required class="field" placeholder="For example: power cut in the lab at about 10:12, back at 10:15">{{ old('reason') }}</textarea>
                    <p class="field-hint">This is logged with your name and checked afterwards.</p>
                </div>
                <button type="submit" class="btn btn-primary w-full" onclick="return confirm('Give this time back?')">Give time back</button>
            </form>
        @endif
    </section>
</div>
@endsection
