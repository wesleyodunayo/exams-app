@extends('layouts.staff')

@section('title', $student->name)

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $endsAt = $student->accessEndsAt();
@endphp

@section('content')
<x-page-head :title="$student->name" :subtitle="$student->email.' · joined '.$student->created_at->format('j M Y')" :back="route('officer.prep.students.index')" back-label="Students">
    <x-slot:badge>
        @if (! $student->is_active)<span class="chip chip-bad">Access turned off</span>
        @elseif ($endsAt?->isFuture())<span class="chip chip-good">Access until {{ $endsAt->format('j M Y') }}</span>
        @else<span class="chip chip-muted">Access ended</span>@endif
    </x-slot:badge>
</x-page-head>

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
        <section class="panel">
            <h2 class="mb-3 text-lg font-semibold">Scores</h2>
            @if ($attempts->isEmpty())
                <p class="text-sm {{ $muted }}">No tests finished yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="ledger w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400"><th class="py-2 pr-2">Test</th><th class="px-2 py-2">Finished</th><th class="px-2 py-2 text-right">Right</th><th class="px-2 py-2 text-right">Score</th></tr>
                        </thead>
                        <tbody>
                        @foreach ($attempts as $attempt)
                            <tr class="border-b border-slate-200 dark:border-slate-700">
                                <td class="py-2 pr-2 font-semibold">{{ $attempt->test->title }}</td>
                                <td class="px-2 py-2">{{ $attempt->finished_at->format('j M Y, g:i A') }}</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ $attempt->correct_count }} of {{ $attempt->question_count }}</td>
                                <td class="px-2 py-2 text-right font-semibold tabular-nums">{{ $attempt->percentage() }}%</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="panel">
            <h2 class="mb-3 text-lg font-semibold">By topic</h2>
            @if ($progress->isEmpty())
                <p class="text-sm {{ $muted }}">Nothing yet.</p>
            @else
                <ul class="space-y-3">
                    @foreach ($progress as $row)
                        @php $pct = (int) round($row->correct * 100 / max(1, $row->answered)); @endphp
                        <li>
                            <div class="mb-1 flex justify-between gap-3 text-sm"><span class="font-semibold">{{ $row->topic }}</span><span class="tabular-nums">{{ $pct }}% <span class="{{ $muted }}">({{ $row->correct }} of {{ $row->answered }})</span></span></div>
                            <x-meter :value="$row->correct" :max="$row->answered" :tone="$pct < 50 ? 'bad' : ($pct < 70 ? 'warn' : null)" :label="$row->topic" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <div class="space-y-5">
        @if ($purchases->isNotEmpty())
            <section class="panel" data-student-purchases>
                <h2 class="mb-3 text-lg font-semibold">Paid online</h2>
                <ul class="divide-y divide-slate-200 text-sm dark:divide-slate-700">
                    @foreach ($purchases as $purchase)
                        <li class="py-2"><span class="font-semibold">{{ $purchase->amountLabel() }}</span> for {{ $purchase->package_name }}<span class="block text-xs {{ $muted }}">{{ $purchase->paid_at?->format('j M Y') }} · <span class="font-mono">{{ $purchase->reference }}</span></span></li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="panel">
            <h2 class="mb-3 text-lg font-semibold">Codes used</h2>
            <ul class="divide-y divide-slate-200 text-sm dark:divide-slate-700">
                @foreach ($codes as $code)
                    <li class="py-2">
                        <a href="{{ route('officer.prep.codes.show', $code->batch) }}" class="font-mono font-semibold text-blue-700 hover:underline dark:text-blue-400">{{ $code->code }}</a>
                        <span class="block text-xs {{ $muted }}">{{ $code->batch->name }} · used {{ $code->used_at?->format('j M Y') }} · until {{ $code->access_ends_at?->format('j M Y') }}</span>
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="panel">
            <h2 class="mb-1 text-lg font-semibold">Forgot their password?</h2>
            <p class="text-sm {{ $muted }}">Set a new one and give it to them.</p>
            <x-form-errors />
            <form method="POST" action="{{ route('officer.prep.students.password', $student) }}" class="mt-3">
                @csrf
                <label for="password" class="mb-1 block text-sm font-semibold">New password</label>
                <input id="password" name="password" type="text" required autocomplete="off" class="field">
                <button class="btn btn-neutral mt-3 w-full">Set new password</button>
            </form>
        </section>

        <form method="POST" action="{{ route('officer.prep.students.access', $student) }}" class="panel"
              @if ($student->is_active) data-confirm="Turn off {{ $student->name }}'s access? They are signed out and cannot sign in until you turn it back on." @endif>
            @csrf
            <input type="hidden" name="is_active" value="{{ $student->is_active ? 0 : 1 }}">
            <h2 class="mb-1 text-lg font-semibold">Access</h2>
            <p class="text-sm {{ $muted }}">Turn access off if an account is being shared. Their codes and scores are kept.</p>
            <button class="btn {{ $student->is_active ? 'btn-outline' : 'btn-primary' }} mt-3 w-full">{{ $student->is_active ? 'Turn off access' : 'Turn access back on' }}</button>
        </form>
    </div>
</div>
@endsection
