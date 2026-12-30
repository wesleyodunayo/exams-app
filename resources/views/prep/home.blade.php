@extends('layouts.prep')

@section('title', 'My practice tests')

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $canBuy = $packages->isNotEmpty();
    $intro = match (true) {
        $accessEndsAt?->isFuture() === true => 'Your access lasts until '.$accessEndsAt->format('j M Y').'.',
        $accessEndsAt === null => $canBuy ? 'Buy access or add a code below to start.' : 'Add an access code below to start.',
        default => 'Your access has ended. '.($canBuy ? 'Buy more or add a new code below to carry on.' : 'Add a new code below to carry on.'),
    };
@endphp

@section('content')
<x-page-head :title="'Hello, '.$student->name" :subtitle="$intro" />

<section class="mb-6" data-prep-tests>
    <h2 class="mb-3 text-lg font-semibold">Your tests</h2>
    @if ($tests->isEmpty())
        <p class="panel text-sm {{ $muted }}">No tests are open to you right now.</p>
    @else
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @foreach ($tests as $test)
                @php
                    $tries = $attemptsByTest->get($test->id, collect());
                    $finished = $tries->whereNotNull('finished_at');
                    $unfinished = $tries->firstWhere('finished_at', null);
                @endphp
                <article class="panel flex flex-col">
                    <h3 class="font-display text-lg font-bold">{{ $test->title }}</h3>
                    <p class="mt-1 text-sm {{ $muted }}">{{ $test->questionsAvailable() }} questions · {{ $test->minutes ? $test->minutes.' minutes' : 'No time limit' }} · {{ $test->mode === 'study' ? 'Answers after each question' : 'Answers at the end' }}</p>
                    @if ($test->description)<p class="mt-2 text-sm">{{ $test->description }}</p>@endif
                    @if ($finished->isNotEmpty())
                        <p class="mt-2 text-sm">Best score <b>{{ $finished->max(fn ($a) => $a->percentage()) }}%</b> · {{ $finished->count() }} {{ \Illuminate\Support\Str::plural('try', $finished->count()) }}</p>
                    @endif
                    <form method="POST" action="{{ route('prep.tests.start', $test) }}" class="mt-auto pt-4">
                        @csrf
                        <button class="btn btn-primary btn-sm">{{ $unfinished ? 'Carry on' : ($finished->isNotEmpty() ? 'Try again' : 'Start') }}</button>
                    </form>
                </article>
            @endforeach
        </div>
    @endif
</section>

@if ($packages->isNotEmpty())
    <section class="mb-6" data-prep-buy>
        <h2 class="mb-1 text-lg font-semibold">Buy access</h2>
        <p class="mb-3 text-sm {{ $muted }}">Pay online with a card, bank transfer or USSD. Your access starts as soon as you pay{{ $accessEndsAt && $accessEndsAt->isFuture() ? ', and runs alongside what you have' : '' }}.</p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @foreach ($packages as $package)
                <article class="panel flex flex-col">
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="font-display text-lg font-bold">{{ $package->name }}</h3>
                        <span class="font-display text-lg font-bold tabular-nums">{{ $package->priceLabel() }}</span>
                    </div>
                    <p class="mt-1 text-sm {{ $muted }}">{{ $package->coverLabel() }} · {{ $package->days }} days</p>
                    @if ($package->description)<p class="mt-2 text-sm">{{ $package->description }}</p>@endif
                    <form method="POST" action="{{ route('prep.buy', $package) }}" class="mt-auto pt-4">
                        @csrf
                        <button class="btn btn-primary btn-sm">Pay {{ $package->priceLabel() }}</button>
                    </form>
                </article>
            @endforeach
        </div>
    </section>
@endif

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-2">
    <section class="panel" data-prep-progress>
        <h2 class="mb-3 text-lg font-semibold">How you are doing by topic</h2>
        @if ($progress->isEmpty())
            <p class="text-sm {{ $muted }}">Finish a test to see this.</p>
        @else
            <ul class="space-y-3">
                @foreach ($progress as $row)
                    @php $pct = $row->answered ? (int) round($row->correct * 100 / $row->answered) : 0; @endphp
                    <li>
                        <div class="mb-1 flex justify-between gap-3 text-sm"><span class="font-semibold">{{ $row->topic }}</span><span class="tabular-nums">{{ $pct }}% <span class="{{ $muted }}">({{ $row->correct }} of {{ $row->answered }})</span></span></div>
                        <x-meter :value="$row->correct" :max="$row->answered" :tone="$pct < 50 ? 'bad' : ($pct < 70 ? 'warn' : null)" :label="$row->topic" />
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <div class="space-y-5">
        <section class="panel">
            <h2 class="mb-3 text-lg font-semibold">Recent scores</h2>
            @if ($recent->isEmpty())
                <p class="text-sm {{ $muted }}">None yet.</p>
            @else
                <ul class="divide-y divide-slate-200 text-sm dark:divide-slate-700">
                    @foreach ($recent as $attempt)
                        <li class="flex justify-between gap-3 py-2">
                            <a href="{{ route('prep.attempts.result', $attempt) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">{{ $attempt->test->title }}</a>
                            <span class="tabular-nums">{{ $attempt->percentage() }}% <span class="{{ $muted }}">· {{ $attempt->finished_at->format('j M') }}</span></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="panel">
            <h2 class="mb-1 text-lg font-semibold">Add an access code</h2>
            <p class="text-sm {{ $muted }}">A new code adds its days from today, and may open more tests.</p>
            @error('code')<div class="alert-error" role="alert">{{ $message }}</div>@enderror
            <form method="POST" action="{{ route('prep.codes.redeem') }}" class="mt-3 flex gap-2">
                @csrf
                <label for="code" class="sr-only">Access code</label>
                <input id="code" name="code" required autocomplete="off" placeholder="K7QM-2XPA-9DRT" class="field font-mono uppercase tracking-wider">
                <button class="btn btn-neutral shrink-0">Add</button>
            </form>
        </section>
    </div>
</div>
@endsection
