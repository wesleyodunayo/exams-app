@extends('layouts.staff')

@section('title', 'Check-in')

@php
    $muted = 'text-slate-600 dark:text-slate-300';
    $now = now();
@endphp

@section('content')
<x-page-head title="Check-in" :subtitle="\App\Support\OrgType::caption('check_in')" />

@if ($today->isNotEmpty())
    @php
        $notReady = $today->reject(fn ($s) => $s->paper?->isFrozen());
    @endphp
    <details class="panel mb-8" open data-exam-day-checklist>
        <summary class="cursor-pointer font-display text-lg font-bold">Before {{ \App\Support\OrgType::people() }} arrive</summary>
        <p class="mt-1 text-sm {{ $muted }}">Go through this for every sitting today. The ticks are only for you and are not saved.</p>
        <ul class="mt-3 space-y-2.5 text-sm">
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0">
                <span><b>Open this page at least 30 minutes before the start.</b>@unless (\App\Support\HallPackage::state()) On the free server the first page of the day can take up to a minute while the server wakes up. After that it stays awake while people are using it.@endunless</span></label></li>
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0" @checked($notReady->isEmpty())>
                <span><b>Every paper is ready.</b> {{ ucfirst(\App\Support\OrgType::people()) }} cannot start until their sitting's paper is frozen.
                    @if ($notReady->isEmpty())
                        <span class="font-semibold text-emerald-700 dark:text-emerald-400">All papers for today are ready.</span>
                    @else
                        <span class="font-semibold text-red-700 dark:text-red-400">Not ready yet: {{ $notReady->map(fn ($s) => $s->exam->title.' · '.$s->name)->implode(', ') }}. Ask the exam officer to freeze the paper.</span>
                    @endif
                </span></label></li>
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0">
                <span><b>Test one lab computer.</b> Run the <a href="{{ route('practice.index') }}" target="_blank" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">practice exam</a> on it: check it loads quickly, goes full screen, and the timer runs. {{ ucfirst(\App\Support\OrgType::people()) }} who arrive early can try it too.</span></label></li>
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0">
                <span><b>Know where the tools are.</b> Open a sitting below to check {{ \App\Support\OrgType::people() }} in, admit them, reissue a lost PIN or unlock an account.</span></label></li>
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0">
                <span><b>If the power or network fails,</b> pause the sitting from its page. Every clock stops and nobody loses time.</span></label></li>
            <li><label class="flex gap-2.5"><input type="checkbox" class="mt-0.5 shrink-0">
                <span><b>No site updates today.</b> Tell whoever updates the site. An update restarts the server mid-exam and deletes uploaded intern documents.</span></label></li>
        </ul>
    </details>
@endif

<h2 class="mb-3 text-xl font-bold">Today</h2>
@if ($today->isEmpty())
    <div class="panel mb-8 text-sm {{ $muted }}">No sittings today.</div>
@else
    <div class="mb-8 grid grid-cols-1 gap-4 lg:grid-cols-2">
        @foreach ($today as $s)
            @php
                $c = $counts->get($s->id, collect());
                $total = max(1, ($c['assigned'] ?? 0) + ($c['checked_in'] ?? 0) + ($c['admitted'] ?? 0) + ($c['in_progress'] ?? 0) + ($c['completed'] ?? 0) + ($c['absent'] ?? 0));
                $arrived = $total - ($c['assigned'] ?? 0) - ($c['absent'] ?? 0);
                $opens = $s->starts_at->copy()->subHours(\App\Support\Settings::int('checkin.opens_hours_before'));
                [$stateText, $stateChip] = $now->lt($opens) ? ['Check-in opens '.$opens->format('g:i A'), 'chip-neutral']
                    : ($now->gt($s->ends_at) ? ['Ended', 'chip-muted'] : ['Check-in open', 'chip-good']);
            @endphp
            <a href="{{ route('invigilator.sittings.show', $s) }}" class="panel group block transition-colors hover:border-blue-600 dark:hover:border-blue-400">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-display text-xl font-bold leading-tight group-hover:text-blue-800 dark:group-hover:text-blue-300">{{ $s->exam->title }}</p>
                        <p class="text-sm {{ $muted }}">{{ $s->name }}@if ($s->venue) · {{ $s->venue }}@endif</p>
                        <p class="text-sm {{ $muted }}">{{ $s->starts_at->format('g:i A') }} to {{ $s->ends_at->format('g:i A') }}</p>
                    </div>
                    <span class="chip {{ $stateChip }} shrink-0">{{ $stateText }}</span>
                </div>
                @unless ($s->paper?->isFrozen())
                    <p class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm font-semibold text-red-800 dark:bg-red-950 dark:text-red-300">Paper not ready: {{ \App\Support\OrgType::people() }} cannot start yet.</p>
                @endunless

                <div class="mt-4 flex items-baseline justify-between text-sm">
                    <span class="{{ $muted }}">Arrived</span>
                    <b class="font-display text-lg tabular-nums">{{ $arrived }} <span class="text-sm font-semibold {{ $muted }}">of {{ $total }}</span></b>
                </div>
                <div class="mt-1.5"><x-meter :value="$arrived" :max="$total" label="{{ ucfirst(\App\Support\OrgType::people()) }} arrived" /></div>

                <dl class="mt-4 grid grid-cols-4 gap-2 text-center">
                    <div><dd class="font-display text-2xl font-bold tabular-nums">{{ $c['assigned'] ?? 0 }}</dd><dt class="text-xs {{ $muted }}">Not arrived</dt></div>
                    <div><dd class="font-display text-2xl font-bold tabular-nums">{{ $c['checked_in'] ?? 0 }}</dd><dt class="text-xs {{ $muted }}">Checked in</dt></div>
                    <div><dd class="font-display text-2xl font-bold tabular-nums">{{ $c['admitted'] ?? 0 }}</dd><dt class="text-xs {{ $muted }}">Admitted</dt></div>
                    <div><dd class="font-display text-2xl font-bold tabular-nums">{{ $c['absent'] ?? 0 }}</dd><dt class="text-xs {{ $muted }}">Absent</dt></div>
                </dl>
            </a>
        @endforeach
    </div>
@endif

@if ($upcoming->isNotEmpty())
    <h2 class="mb-3 text-xl font-bold">Coming up</h2>
    <section class="panel !p-0">
        <ul class="divide-y divide-slate-200 dark:divide-slate-700">
            @foreach ($upcoming as $s)
                <li>
                    <a href="{{ route('invigilator.sittings.show', $s) }}" class="flex flex-wrap items-center justify-between gap-x-6 gap-y-1 px-5 py-3.5 hover:bg-blue-50 dark:hover:bg-slate-700">
                        <span><b class="font-display text-base">{{ $s->exam->title }}</b> <span class="{{ $muted }}">· {{ $s->name }}</span></span>
                        <span class="text-sm {{ $muted }}">{{ $s->starts_at->format('D j M, g:i A') }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
@endsection
