@extends('layouts.intern')

@section('title', 'Ask for a remark')

@section('content')
<a href="{{ route('intern.dashboard') }}" class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-300">← My application</a>
<h1 class="page-title mt-3">Ask for a remark</h1>
<p class="mb-6 mt-1.5 text-slate-600 dark:text-slate-300">{{ $result->exam->title }}. Marking is automatic, so a check looks for a wrong answer key, time lost to a fault, or saved answers that look wrong. It never changes what you answered.</p>

<div class="panel">
    @include('candidate.appeals._form', ['action' => route('intern.remark.store', $result), 'cancel' => route('intern.dashboard')])
</div>
@endsection
