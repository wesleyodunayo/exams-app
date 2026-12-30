@extends('layouts.focus')

@section('title', 'Exam submitted')

@section('content')
<div class="panel p-7 text-center sm:p-9">
    <div class="mx-auto mb-4 grid h-14 w-14 place-items-center rounded-full bg-blue-700 text-white" aria-hidden="true"><x-icon name="check" class="h-7 w-7" /></div>
    <h1 class="text-3xl">Your exam has been submitted</h1>
    <p class="mt-2 font-semibold text-slate-600 dark:text-slate-300">{{ $registration->exam->title }}</p>
    @if ($result)
        @php $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); @endphp
        <div class="mt-5 rounded-xl border border-slate-200 p-5 dark:border-slate-700" data-instant-score>
            <p class="text-sm font-semibold text-slate-600 dark:text-slate-300">Your score</p>
            <p class="mt-1 font-display text-4xl font-extrabold tabular-nums">{{ $num($result->total_marks) }} <span class="text-xl font-bold text-slate-500 dark:text-slate-400">out of {{ $num($result->max_marks) }}</span></p>
            <p class="mt-1 text-lg font-semibold tabular-nums">{{ $num($result->percentage) }}%</p>
            <p class="mt-2 font-bold {{ $result->passed ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-700 dark:text-red-400' }}">{{ $result->passed ? 'Passed' : 'Not passed' }}</p>
            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">This can still change if the exam office corrects a question.</p>
        </div>
        <p class="mt-5 text-sm">Your answers are saved. You do not need to do anything else.</p>
    @else
    <p class="mt-5 text-sm">Your answers are saved. The exam office will release the results. You do not need to do anything else.</p>
    @endif
    <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">Please sign out and leave quietly so others can finish.</p>

    <form method="POST" action="{{ route('candidate.logout') }}">
        @csrf
        <button type="submit" class="btn btn-primary mt-6 w-full py-3">Sign out</button>
    </form>
</div>
{{-- Nothing kept in this browser is needed any more --}}
<script>try { localStorage.removeItem(@js(\App\Http\Controllers\Candidate\ExamTakeController::backupKey($registration->id))); } catch (e) {}</script>
@endsection
