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
    foreach ($role->workAreas() as $area) {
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
{{-- Greeting band --}}
<section class="omr-field relative mb-6 overflow-hidden rounded-2xl px-6 py-7 text-white sm:px-8" data-dashboard-hero>
    {{-- Fade the answer-sheet pattern behind the words so it never sits on the text --}}
    <div class="pointer-events-none absolute inset-0 bg-linear-to-r from-blue-900 via-blue-900/90 to-blue-900/30" aria-hidden="true"></div>
    <div class="relative flex flex-wrap items-end justify-between gap-x-8 gap-y-4">
        <div class="min-w-0">
            <p class="text-sm font-semibold text-blue-100">{{ now()->format('l j F Y') }}</p>
            <h1 class="mt-1 font-display text-3xl font-extrabold leading-tight tracking-tight sm:text-4xl">{{ $greeting }}, {{ $firstName }}</h1>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-blue-100">
                <span class="rounded-full bg-white/15 px-2.5 py-0.5 text-xs font-semibold text-white">{{ $role->label() }}</span>
                @if ($attention === [])
                    <span>Nothing needs your attention right now.</span>
                @else
                    <span>{{ count($attention) }} {{ \Illuminate\Support\Str::plural('thing', count($attention)) }} {{ count($attention) === 1 ? 'needs' : 'need' }} your attention.</span>
                @endif
            </p>
        </div>
        @if ($nextSitting)
            <a href="{{ route('invigilator.sittings.show', $nextSitting) }}" class="group rounded-xl bg-blue-950/80 px-4 py-3 ring-1 ring-white/20 backdrop-blur-sm transition-colors hover:bg-blue-950">
                <span class="block text-xs font-semibold uppercase tracking-wide text-blue-100">Next sitting</span>
                <span class="mt-0.5 block font-display text-lg font-bold leading-tight">{{ $nextSitting->exam->title }}</span>
                <span class="block text-sm text-blue-100">{{ $nextSitting->starts_at->isToday() ? 'Today' : $nextSitting->starts_at->format('D j M') }}, {{ $nextSitting->starts_at->format('g:i A') }} · {{ $nextSitting->starts_at->diffForHumans() }}</span>
            </a>
        @endif
    </div>
</section>

{{-- Live figures --}}
@if ($stats !== [])
    @php $statCols = [1 => 'lg:grid-cols-1', 2 => 'lg:grid-cols-2', 3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4'][count($stats)]; @endphp
    <div class="mb-6 grid grid-cols-2 gap-3 {{ $statCols }}">
        @foreach ($stats as $stat)
            <a href="{{ $stat['route'] }}" class="panel group block !p-4 transition-colors hover:border-blue-600 dark:hover:border-blue-400">
                <p class="text-sm {{ $muted }}">{{ $stat['label'] }}</p>
                <p class="mt-1 flex items-baseline gap-2">
                    <span class="font-display text-3xl font-bold leading-none tabular-nums {{ $stat['tone'] === 'warn' ? 'text-amber-700 dark:text-amber-300' : 'group-hover:text-blue-700 dark:group-hover:text-blue-300' }}">{{ $stat['value'] }}</span>
                    @if ($stat['sub'])<span class="text-sm font-semibold text-slate-500 dark:text-slate-400">{{ $stat['sub'] }}</span>@endif
                </p>
            </a>
        @endforeach
    </div>
@endif

<div class="mb-8 grid grid-cols-1 items-start gap-6 {{ $upcoming->isNotEmpty() ? 'xl:grid-cols-5' : '' }}">
    {{-- What needs doing --}}
    <section class="panel !p-0 {{ $upcoming->isNotEmpty() ? 'xl:col-span-3' : '' }}" data-attention>
        <h2 class="px-5 pb-2 pt-5 font-display text-lg font-bold">Needs your attention</h2>
        @if ($attention === [])
            <div class="flex items-center gap-3 px-5 pb-5 pt-1">
                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-200"><x-icon name="check" class="h-5 w-5" /></span>
                <p class="text-sm {{ $muted }}">All clear. Nothing is waiting on you.</p>
            </div>
        @else
            <ul class="pb-2">
                @foreach ($attention as $item)
                    <li class="border-t border-slate-200 first:border-t-0 dark:border-slate-700">
                        <a href="{{ $item['route'] }}" class="group flex items-start gap-3 px-5 py-3.5 hover:bg-blue-50 dark:hover:bg-slate-700">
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
                        <a href="{{ route('invigilator.sittings.show', $s) }}" class="flex items-center gap-4 px-5 py-3 hover:bg-blue-50 dark:hover:bg-slate-700">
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
