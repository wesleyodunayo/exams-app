@extends('layouts.focus')

@section('title', 'Exam paused')

@section('content')
<div class="panel p-6 text-center sm:p-8" role="status" aria-live="polite">
    <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100" aria-hidden="true">
        <svg viewBox="0 0 24 24" class="h-7 w-7" fill="currentColor"><rect x="6" y="5" width="4" height="14" rx="1"/><rect x="14" y="5" width="4" height="14" rx="1"/></svg>
    </div>
    <h1 class="text-3xl">The exam is paused</h1>
    <p class="mt-3 text-slate-600 dark:text-slate-300">The invigilator has stopped the clock for everyone. <b>You are not losing any time.</b></p>
    <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">Stay on this page and wait. It will carry on by itself when the exam resumes. Your answers are saved.</p>
    <a href="{{ route('candidate.exam.take') }}" class="btn btn-neutral mt-6">Check again</a>
</div>

<script>
    // When the invigilator resumes, go straight back to the question
    setInterval(async () => {
        try {
            const r = await fetch(@json(route('candidate.exam.state')), { headers: { 'Accept': 'application/json' } });
            if (r.ok && !(await r.json()).paused) location.reload();
        } catch (e) { /* offline: try again shortly */ }
    }, 4000);
</script>
@endsection
