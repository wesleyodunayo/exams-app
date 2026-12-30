@extends('layouts.staff')

@section('title', 'Remarks')

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $tabs = ['todo' => 'To do', 'decided' => 'Decided', 'all' => 'All'];
    $chip = ['open' => 'chip-warn', 'in_review' => 'chip-info', 'decided' => 'chip-good'];
@endphp

@section('content')
<x-page-head title="Remarks" :subtitle="\App\Support\OrgType::caption('appeals')" />

<nav class="mb-4 flex flex-wrap gap-2" aria-label="Filter requests">
    @foreach ($tabs as $key => $label)
        <a href="{{ route('appeals.index', array_filter(['tab' => $key, 'exam' => $examId, 'q' => $term])) }}"
           @if ($tab === $key) aria-current="page" @endif
           class="rounded-full border px-4 py-1.5 text-sm font-semibold {{ $tab === $key ? 'border-blue-700 bg-blue-700 text-white' : 'border-slate-300 hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-700' }}">
            {{ $label }} <span class="tabular-nums {{ $tab === $key ? 'text-white/80' : $muted }}">{{ $counts[$key] }}</span>
        </a>
    @endforeach
</nav>

<form method="GET" action="{{ route('appeals.index') }}" class="mb-5 flex flex-wrap items-end gap-3">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div>
        <label for="exam" class="field-label">Exam</label>
        <select id="exam" name="exam" class="field-sm">
            <option value="">All exams</option>
            @foreach ($exams as $e)<option value="{{ $e->id }}" @selected($examId === $e->id)>{{ $e->title }}</option>@endforeach
        </select>
    </div>
    <div>
        <label for="q" class="field-label">Reference</label>
        <input id="q" name="q" value="{{ $term }}" placeholder="Search by reference" class="field-sm font-mono">
    </div>
    <button type="submit" class="btn btn-outline btn-sm">Filter</button>
</form>

<section class="panel overflow-x-auto">
    @if ($appeals->isEmpty())
        <p class="text-sm {{ $muted }}">{{ $tab === 'todo' ? 'Nothing is waiting. Requests from '.\App\Support\OrgType::people().' appear here.' : 'No requests match.' }}</p>
    @else
        <table class="ledger w-full text-left text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs font-semibold {{ $muted }} dark:border-slate-700">
                    <th class="py-2 pr-2">Reference</th><th class="px-2 py-2">{{ ucfirst(\App\Support\OrgType::person()) }}</th><th class="px-2 py-2">Exam</th><th class="px-2 py-2">What it is about</th><th class="px-2 py-2">Sent</th><th class="px-2 py-2">Status</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($appeals as $a)
                @php $c = $a->registration?->candidate; @endphp
                <tr class="border-b border-slate-200 dark:border-slate-700">
                    <td class="py-3 pr-2"><a href="{{ route('appeals.show', $a) }}" class="font-mono font-bold text-blue-800 hover:underline dark:text-blue-300">{{ $a->reference }}</a></td>
                    <td class="px-2 py-2.5"><div class="font-semibold">{{ $c?->full_name ?? '–' }}</div><div class="font-mono text-xs {{ $muted }}">{{ $c?->file_number ?? $c?->application_number }}</div></td>
                    <td class="px-2 py-2.5">{{ $a->exam->title }}</td>
                    <td class="max-w-[16rem] px-2 py-2.5">{{ $a->categoryLabel() }}</td>
                    <td class="whitespace-nowrap px-2 py-2.5">{{ $a->submitted_at->format('j M Y') }}<div class="text-xs {{ $muted }}">{{ $a->raised_via === 'office' ? 'logged by office' : 'by '.\App\Support\OrgType::person() }}</div></td>
                    <td class="px-2 py-2.5"><span class="chip {{ $chip[$a->status] ?? 'chip-neutral' }}">{{ $a->statusLabel() }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <div class="mt-4">{{ $appeals->links() }}</div>
    @endif
</section>
@if ($canAct)
    <p class="mt-4 text-sm {{ $muted }}">To log a request for {{ \App\Support\OrgType::aPerson() }} who came to the office, open the exam's results, find the {{ \App\Support\OrgType::person() }} and use the link on their review page.</p>
@endif
@endsection
