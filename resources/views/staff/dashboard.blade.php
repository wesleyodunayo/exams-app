@extends('layouts.staff')

@section('title', 'Dashboard')

@php
    $muted = 'text-slate-600 dark:text-slate-300';
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    $firstName = \Illuminate\Support\Str::before(trim($user->name), ' ') ?: $user->name;

    $stats = $dashboard->stats();
    $attention = $dashboard->attention();
    $upcoming = $dashboard->upcomingSittings();
    $nextSitting = $upcoming->first(fn ($s) => $s->starts_at->isFuture());

    // Group the work areas by where they sit in the life of an exam
    $groups = ['Prepare' => [], 'On exam day' => [], 'Afterwards' => [], 'Administration' => [], 'Coming soon' => []];
    foreach (\App\Support\StaffMenu::areas($user) as $area) {
        [$title, $text, $route] = $area;
        $key = match (true) {
            ! $route => 'Coming soon',
            str_starts_with($route, 'invigilator.') => 'On exam day',
            str_starts_with($route, 'results.'), str_starts_with($route, 'appeals.') => 'Afterwards',
            str_starts_with($route, 'admin.'), str_starts_with($route, 'audit.') => 'Administration',
            default => 'Prepare',
        };
        $groups[$key][] = $area;
    }

    $toneChip = ['bad' => 'chip-bad', 'warn' => 'chip-warn', 'info' => 'chip-info'];
    $toneWord = ['bad' => 'Urgent', 'warn' => 'Soon', 'info' => 'To do'];
@endphp

@section('content')
{{-- Greeting --}}
<header class="mb-7 flex flex-wrap items-end justify-between gap-x-8 gap-y-4" data-dashboard-hero>
    <div class="min-w-0">
        <p class="text-sm font-medium {{ $muted }}">{{ now()->format('l j F Y') }}</p>
        <h1 class="page-title mt-1">{{ $greeting }}, {{ $firstName }}</h1>
        <p class="mt-2 flex flex-wrap items-center gap-2 text-sm {{ $muted }}">
            <span class="chip chip-info">{{ $user->roleLabel() }}</span>
            @if ($attention === [])
                <span>Nothing needs your attention right now.</span>
            @else
                <span>{{ count($attention) }} {{ \Illuminate\Support\Str::plural('thing', count($attention)) }} {{ count($attention) === 1 ? 'needs' : 'need' }} your attention.</span>
            @endif
        </p>
    </div>
    @if ($nextSitting)
        <a href="{{ route('invigilator.sittings.show', $nextSitting) }}" class="panel group flex items-center gap-3.5 !py-3 transition-colors hover:border-blue-400">
            <span class="grid h-11 w-11 shrink-0 place-items-center rounded-lg bg-blue-700 text-white dark:bg-blue-600"><x-icon name="calendar" class="h-5 w-5" /></span>
            <span class="min-w-0">
                <span class="block text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Next sitting</span>
                <span class="block font-semibold leading-tight group-hover:text-blue-700 dark:group-hover:text-blue-300">{{ $nextSitting->exam->title }}</span>
                <span class="block text-sm {{ $muted }}">{{ $nextSitting->starts_at->isToday() ? 'Today' : $nextSitting->starts_at->format('D j M') }}, {{ $nextSitting->starts_at->format('g:i A') }} · {{ $nextSitting->starts_at->diffForHumans() }}</span>
            </span>
        </a>
    @endif
</header>

@if ($analytics = $dashboard->analytics())
    {{-- The period and exam the figures and charts cover --}}
    <form method="GET" action="{{ route('staff.dashboard') }}" class="mb-5 flex flex-wrap items-end gap-3" data-dashboard-filters>
        <label class="min-w-40">
            <span class="mb-1.5 block text-sm font-semibold">Period</span>
            <select name="period" class="field py-2!">
                @foreach (\App\Support\ExamAnalytics::PERIODS as $value => $text)
                    <option value="{{ $value }}" @selected($analytics->period === $value)>{{ $text }}</option>
                @endforeach
            </select>
        </label>
        <label class="min-w-56 max-w-xs flex-1">
            <span class="mb-1.5 block text-sm font-semibold">Exam</span>
            <select name="exam" class="field py-2!">
                <option value="">All exams</option>
                @foreach (\App\Support\ExamAnalytics::examChoices() as $exam)
                    <option value="{{ $exam->id }}" @selected($analytics->examId === $exam->id)>{{ $exam->title }}@if ($exam->cycle_year) {{ $exam->cycle_year }}@endif</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="btn btn-primary">Apply</button>
        <a href="{{ request()->fullUrl() }}" class="btn btn-outline ml-auto"><x-icon name="refresh" class="h-4 w-4" />Refresh</a>
    </form>

    {{-- The figures for the period, each against the period before --}}
    <div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4" data-dashboard-figures>
        @foreach ($analytics->figures() as $figure)
            <x-figure :figure="$figure" :against="'the '.\Illuminate\Support\Str::lower($analytics->periodLabel()).' before'" />
        @endforeach
    </div>
@elseif ($stats !== [])
    {{-- Live figures --}}
    @php $statCols = [1 => 'lg:grid-cols-1', 2 => 'lg:grid-cols-2', 3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4'][count($stats)]; @endphp
    <div class="mb-6 grid grid-cols-2 gap-4 {{ $statCols }}">
        @foreach ($stats as $stat)
            <a href="{{ $stat['route'] }}" class="panel group block transition-colors hover:border-blue-400 dark:hover:border-blue-500">
                <p class="flex items-center justify-between gap-2 text-sm font-medium {{ $muted }}">
                    {{ $stat['label'] }}
                    @if ($stat['tone'] === 'warn')<span class="h-2 w-2 shrink-0 rounded-full bg-marker-400" aria-hidden="true"></span>@endif
                </p>
                <p class="mt-2 flex items-baseline gap-2">
                    <span class="text-3xl font-bold leading-none tracking-tight tabular-nums text-slate-900 dark:text-white {{ $stat['tone'] === 'warn' ? '!text-amber-700 dark:!text-amber-300' : '' }}">{{ $stat['value'] }}</span>
                    @if ($stat['sub'])<span class="text-sm font-medium text-slate-500 dark:text-slate-400">{{ $stat['sub'] }}</span>@endif
                </p>
            </a>
        @endforeach
    </div>
@endif

{{-- Charts --}}
@if (($charts = $dashboard->charts()) !== [])
    @php
        // Three columns: a wide chart takes two. The last chart stretches to close any gap at the end of its row.
        $spans = array_map(fn ($c) => $c['wide'] ? 2 : 1, $charts);
        $gap = (3 - array_sum($spans) % 3) % 3;
        $spans[array_key_last($spans)] += $gap;
        $spanClass = [1 => '', 2 => 'xl:col-span-2', 3 => 'xl:col-span-3'];
    @endphp
    <div class="mb-6 grid grid-cols-1 gap-4 xl:grid-cols-3" data-dashboard-charts>
        @foreach ($charts as $i => $c)
            <x-chart-card :key="$c['key']" :title="$c['title']" :subtitle="$c['subtitle']" :chart="$c['chart']" class="{{ $spanClass[min(3, $spans[$i])] }}" />
        @endforeach
    </div>
@endif

<div class="mb-8 grid grid-cols-1 items-start gap-6 {{ $upcoming->isNotEmpty() ? 'xl:grid-cols-5' : '' }}">
    {{-- What needs doing --}}
    <section class="panel !p-0 {{ $upcoming->isNotEmpty() ? 'xl:col-span-3' : '' }}" data-attention>
        <h2 class="px-5 pb-2 pt-5 font-display text-lg font-bold">Needs your attention</h2>
        @if ($attention === [])
            <div class="flex items-center gap-3 px-5 pb-5 pt-1">
                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900 dark:text-emerald-200"><x-icon name="check" class="h-5 w-5" /></span>
                <p class="text-sm {{ $muted }}">All clear. Nothing is waiting on you.</p>
            </div>
        @else
            <ul class="pb-2">
                @foreach ($attention as $item)
                    <li class="border-t border-slate-200 first:border-t-0 dark:border-slate-700">
                        <a href="{{ $item['route'] }}" class="group flex items-start gap-3 px-5 py-3.5 hover:bg-slate-50 dark:hover:bg-slate-700/50">
                            <span class="chip {{ $toneChip[$item['tone']] }} mt-0.5 shrink-0">{{ $toneWord[$item['tone']] }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold group-hover:text-blue-700 dark:group-hover:text-blue-300">{{ $item['text'] }}</span>
                                @if ($item['detail'])<span class="block text-sm {{ $muted }}">{{ $item['detail'] }}</span>@endif
                            </span>
                            <svg viewBox="0 0 24 24" class="mt-0.5 h-5 w-5 shrink-0 text-slate-400 group-hover:text-blue-700 dark:group-hover:text-blue-300" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- The week ahead --}}
    @if ($upcoming->isNotEmpty())
        <section class="panel !p-0 xl:col-span-2" data-upcoming>
            <h2 class="px-5 pb-2 pt-5 font-display text-lg font-bold">The week ahead</h2>
            <ul class="pb-2">
                @foreach ($upcoming->take(6) as $s)
                    <li class="border-t border-slate-200 first:border-t-0 dark:border-slate-700">
                        <a href="{{ route('invigilator.sittings.show', $s) }}" class="flex items-center gap-4 px-5 py-3 hover:bg-slate-50 dark:hover:bg-slate-700/50">
                            <span class="grid w-12 shrink-0 place-items-center rounded-lg py-1 text-center {{ $s->starts_at->isToday() ? 'bg-blue-700 text-white' : 'bg-slate-100 dark:bg-slate-700' }}">
                                <span class="text-[0.65rem] font-semibold uppercase tracking-wide">{{ $s->starts_at->isToday() ? 'Today' : $s->starts_at->format('D') }}</span>
                                <span class="font-display text-lg font-bold leading-none">{{ $s->starts_at->format('j') }}</span>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold leading-snug sm:truncate">{{ $s->exam->title }}</span>
                                <span class="block text-sm sm:truncate {{ $muted }}">{{ $s->name }} · {{ $s->starts_at->format('g:i A') }}@if ($s->venue) · {{ $s->venue }}@endif</span>
                            </span>
                            @if ($s->paper?->isFrozen())
                                <span class="chip chip-good shrink-0">Paper ready</span>
                            @else
                                <span class="chip chip-warn shrink-0">No paper</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
            @if ($upcoming->count() > 6)
                <a href="{{ route('invigilator.sittings.index') }}" class="block border-t border-slate-200 px-5 py-3 text-sm font-semibold text-blue-700 hover:underline dark:border-slate-700 dark:text-blue-300">All {{ $upcoming->count() }} sittings</a>
            @endif
        </section>
    @endif
</div>

{{-- Where to go --}}
@foreach ($groups as $heading => $areas)
    @continue(empty($areas))
    <section class="mb-6">
        <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide {{ $heading === 'Coming soon' ? 'text-slate-400 dark:text-slate-500' : 'text-slate-500 dark:text-slate-400' }}">{{ $heading }}</h2>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($areas as [$title, $text, $route])
                @if ($route)
                    <a href="{{ route($route) }}" class="panel group flex items-start gap-3.5 !p-4 transition-colors hover:border-blue-600 dark:hover:border-blue-400">
                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-blue-50 text-blue-700 group-hover:bg-blue-700 group-hover:text-white dark:bg-slate-700 dark:text-blue-300">
                            <x-icon :name="\App\Enums\StaffRole::ICONS[$route] ?? 'grid'" class="h-5 w-5" />
                        </span>
                        <span class="min-w-0">
                            <span class="block font-semibold group-hover:text-blue-700 dark:group-hover:text-blue-300">{{ $title }}</span>
                            <span class="mt-0.5 block text-sm {{ $muted }}">{{ $text }}</span>
                        </span>
                    </a>
                @else
                    <div class="flex items-start gap-3.5 rounded-[14px] border border-dashed border-slate-300 p-4 dark:border-slate-600">
                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-slate-100 text-slate-400 dark:bg-slate-800"><x-icon name="grid" class="h-5 w-5" /></span>
                        <span class="min-w-0">
                            <span class="block font-semibold text-slate-500 dark:text-slate-400">{{ $title }}</span>
                            <span class="mt-0.5 block text-sm text-slate-500 dark:text-slate-400">{{ $text }}</span>
                        </span>
                    </div>
                @endif
            @endforeach
        </div>
    </section>
@endforeach
@endsection
