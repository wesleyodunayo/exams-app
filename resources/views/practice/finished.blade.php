@extends('layouts.focus')

@section('title', 'Practice finished')

@section('content')
<div class="panel p-6 sm:p-8" data-practice-finished>
    <h1 class="text-3xl">Practice finished</h1>
    <p class="mt-2 text-slate-600 dark:text-slate-300">You got <b>{{ $score }} of {{ $rows->count() }}</b> right. This was only practice: nothing was marked or saved.</p>

    <ol class="mt-5 divide-y divide-slate-200 text-sm dark:divide-slate-700">
        @foreach ($rows as $row)
            <li class="py-3">
                <p class="font-semibold">{{ $row['number'] }}. {{ $row['stem'] }}</p>
                <p class="mt-1 {{ $row['right'] ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400' }}">
                    {{ $row['right'] ? 'Right' : 'Not right' }}. You chose: {{ $row['chosen'] !== '' ? $row['chosen'] : 'nothing' }}.
                    @unless ($row['right'])<span class="text-slate-600 dark:text-slate-300">The answer: {{ $row['correct'] }}.</span>@endunless
                </p>
            </li>
        @endforeach
    </ol>

    <div class="mt-5 rounded-lg bg-slate-100 p-4 text-sm dark:bg-slate-900">
        @if ($awayCount === 0 && $fullscreenExits === 0)
            <p>You stayed on the exam page the whole time. That is what to do on exam day.</p>
        @else
            @if ($awayCount > 0)<p>You left the exam page {{ $awayCount }} {{ \Illuminate\Support\Str::plural('time', $awayCount) }}, for {{ $awaySeconds }} seconds in all. On exam day this is recorded and can cost marks.</p>@endif
            @if ($fullscreenExits > 0)<p class="{{ $awayCount > 0 ? 'mt-1' : '' }}">You left full screen {{ $fullscreenExits }} {{ \Illuminate\Support\Str::plural('time', $fullscreenExits) }}. On exam day this is recorded.</p>@endif
        @endif
    </div>

    <form method="POST" action="{{ route('practice.start') }}">
        @csrf
        <button type="submit" class="btn btn-primary mt-6 w-full py-3">Practise again</button>
    </form>
    <p class="mt-4 text-center text-sm"><a href="{{ route('home') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Back to the start page</a></p>
</div>
@endsection
