@extends('layouts.focus')

@section('title', 'Practice exam')

@section('content')
<div class="panel p-6 sm:p-8">
    <p class="text-sm font-semibold text-blue-700 dark:text-blue-300">Before exam day</p>
    <h1 class="mt-1 text-3xl">Try a practice exam</h1>
    <p class="mt-3 text-slate-600 dark:text-slate-300">See how the exam screen works, with {{ $count }} easy {{ \Illuminate\Support\Str::plural('question', $count) }}. Nothing is marked or saved, and you do not need to sign in.</p>

    <ul class="mt-5 space-y-2.5 text-sm">
        <li class="flex gap-2.5"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-700 dark:text-blue-300" /><span>Each question has its own timer, here {{ $seconds }} seconds. When it runs out, the exam moves on by itself.</span></li>
        <li class="flex gap-2.5"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-700 dark:text-blue-300" /><span>Your answer is saved as soon as you choose it. You cannot go back to an earlier question.</span></li>
        <li class="flex gap-2.5"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-700 dark:text-blue-300" /><span>The exam fills the screen. Leaving it, or switching to another window or tab, is recorded on exam day and can cost marks.</span></li>
        <li class="flex gap-2.5"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-blue-700 dark:text-blue-300" /><span>At the end you see which answers were right, and how often you left the page.</span></li>
    </ul>

    @if ($count > 0)
        <form method="POST" action="{{ route('practice.start') }}">
            @csrf
            <button type="submit" class="btn btn-primary mt-7 w-full py-3.5 text-lg">Start the practice exam</button>
        </form>
    @else
        <p class="mt-7 rounded-lg bg-slate-100 p-4 text-center text-sm font-semibold dark:bg-slate-900">The practice exam is not available right now. Please try again later.</p>
    @endif

    <p class="mt-5 text-center text-sm"><a href="{{ route('home') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Back to the start page</a></p>
</div>
@endsection
