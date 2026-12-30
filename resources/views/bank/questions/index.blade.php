@extends('layouts.staff')

@section('title', 'Question bank')

@php
    $user = auth()->user();
    $card = 'panel';
    $input = 'field-sm py-2';
    $canReview = $user->hasRight(\App\Enums\StaffRight::ReviewQuestions);
    $chips = ['all' => 'All'] + \App\Models\Question::STATUSES;
    $isAuthor = ! $user->seesAllQuestions();
@endphp

@section('content')
<x-page-head title="Question bank" :subtitle="$isAuthor ? \App\Support\OrgType::caption('questions_author') : \App\Support\OrgType::caption('questions_all')">
    <x-slot:actions>
        @can('create', \App\Models\Question::class)
            <a href="{{ route('bank.import.create', $bank === 'practice' ? ['bank' => 'practice'] : []) }}" class="btn btn-outline">Import CSV</a>
            <a href="{{ route('bank.questions.create', $bank === 'practice' ? ['bank' => 'practice'] : []) }}" class="btn btn-primary">{{ $bank === 'practice' ? 'New practice question' : 'New question' }}</a>
        @endcan
    </x-slot:actions>
</x-page-head>

@if ($myDrafts > 0)
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-blue-300 bg-blue-50 px-4 py-3 text-sm dark:border-blue-700 dark:bg-blue-950">
        <span>You have <b>{{ $myDrafts }}</b> draft question(s).</span>
        <form method="POST" action="{{ route('bank.questions.submit-all') }}">@csrf
            <button class="rounded-lg bg-blue-700 px-4 py-1.5 font-semibold text-white hover:bg-blue-800">Send all my drafts for review</button>
        </form>
    </div>
@endif

@if ($hasPracticeBank)
    <nav class="mb-4 inline-flex rounded-lg border border-slate-300 p-1 text-sm dark:border-slate-600" aria-label="Bank" data-bank-switch>
        @foreach (\App\Models\Question::BANKS as $key => $label)
            <a href="{{ route('bank.questions.index', $key === 'practice' ? ['bank' => 'practice'] : []) }}" @if ($bank === $key) aria-current="page" @endif
               class="rounded-md px-3 py-1.5 font-semibold {{ $bank === $key ? 'bg-blue-700 text-white' : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-700' }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if ($bank === 'practice')
        <p class="mb-4 text-sm text-slate-600 dark:text-slate-300">Questions for practice tests only. They are never used in exams, and exam questions never appear in practice.</p>
    @endif
@endif

<nav class="tabs mb-4" aria-label="Status">
    @foreach ($chips as $key => $label)
        @php $n = $key === 'all' ? $counts->sum() : ($counts[$key] ?? 0); @endphp
        <a href="{{ route('bank.questions.index', array_merge(request()->except(['page', 'status']), ['status' => $key])) }}"
           class="tab {{ $status === $key && ! request()->boolean('overdue') ? 'tab-on' : '' }}">{{ $label }} <span class="opacity-70">{{ $n }}</span></a>
    @endforeach
    <a href="{{ route('bank.questions.index', ['status' => 'approved', 'overdue' => 1] + ($bank === 'practice' ? ['bank' => 'practice'] : [])) }}" class="tab {{ request()->boolean('overdue') ? 'tab-on' : 'text-amber-800 dark:text-amber-300' }}">Review overdue</a>
</nav>

<form method="GET" action="{{ route('bank.questions.index') }}" class="mb-4 grid grid-cols-1 gap-2 sm:grid-cols-6">
    <input type="hidden" name="status" value="{{ $status }}">
    @if ($bank === 'practice')<input type="hidden" name="bank" value="practice">@endif
    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search the question text" class="{{ $input }} sm:col-span-2">
    <select name="topic" class="{{ $input }} sm:col-span-2">
        <option value="">All topics</option>
        @foreach ($topics as $t)
            <option value="{{ $t->id }}" @selected((string) request('topic') === (string) $t->id)>{{ $t->name }} ({{ $t->category?->name ?? 'Shared' }})</option>
        @endforeach
    </select>
    <select name="type" class="{{ $input }}">
        <option value="">All types</option>
        @foreach (\App\Models\Question::TYPES as $value => $label)
            <option value="{{ $value }}" @selected(request('type') === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <button class="btn btn-outline btn-sm">Filter</button>
</form>

<form method="POST" action="{{ route('bank.questions.delete-selected') }}" class="{{ $card }} !p-4 sm:!p-5">
    @csrf
    <input type="hidden" name="status" value="{{ $status }}">
    @if ($bank === 'practice')<input type="hidden" name="bank" value="practice">@endif

    @if ($canReview && in_array($status, ['draft', 'in_review'], true) && $questions->isNotEmpty())
        <div class="mb-3 flex items-center justify-between gap-3">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" id="select-all" class="h-4 w-4 accent-blue-700"> <span>Select all</span></label>
            <div class="flex gap-2">
                @if ($status === 'in_review')
                    <button formaction="{{ route('bank.questions.approve-selected') }}" class="btn btn-good btn-sm">Approve selected</button>
                @endif
                <button type="submit" data-confirm="Delete the selected questions?" class="btn btn-danger btn-sm">Delete selected</button>
            </div>
        </div>
    @endif

    @if ($questions->isEmpty())
        <p class="text-sm text-slate-500 dark:text-slate-400">No questions here yet.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="w-6 py-2"></th><th class="py-2 pr-2">Question</th><th class="hidden px-2 py-2 md:table-cell">Topic</th><th class="hidden px-2 py-2 md:table-cell">Type</th>
                        <th class="hidden px-2 py-2 md:table-cell">Status</th><th class="hidden px-2 py-2 text-right lg:table-cell">Ver.</th><th class="hidden px-2 py-2 lg:table-cell">Author</th><th class="hidden px-2 py-2 lg:table-cell">Updated</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($questions as $q)
                    <tr class="border-b border-slate-200 align-top dark:border-slate-700">
                        <td class="py-2.5">@if ($canReview) @canany(['delete', 'review'], $q)<input type="checkbox" name="ids[]" value="{{ $q->id }}" class="row-check h-4 w-4 accent-blue-700" aria-label="Select question">@endcanany @endif</td>
                        <td class="py-2.5 pr-2">
                            <a href="{{ route('bank.questions.show', $q) }}" class="text-base font-semibold text-slate-900 hover:text-blue-700 hover:underline dark:text-slate-100 dark:hover:text-blue-300">{{ \Illuminate\Support\Str::limit($q->stem, 110) }}</a>@if ($q->image_path)<span class="chip chip-neutral ml-1.5 align-middle"><x-icon name="image" class="h-3 w-3" />Picture</span>@endif
                            @if ($q->isReviewOverdue())<span class="chip chip-warn ml-1">Review due</span>@endif
                            <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 md:hidden dark:text-slate-400">
                                @include('bank.partials.status-badge', ['status' => $q->status])
                                <span>{{ $q->topic->name }} · {{ \App\Models\Question::TYPES[$q->type] ?? $q->type }}</span>
                            </div>
                        </td>
                        <td class="hidden px-2 py-2.5 md:table-cell">{{ $q->topic->name }}<div class="text-xs text-slate-500">{{ $q->category?->name ?? 'Shared' }}</div></td>
                        <td class="hidden whitespace-nowrap px-2 py-2.5 md:table-cell">{{ \App\Models\Question::TYPES[$q->type] ?? $q->type }}</td>
                        <td class="hidden px-2 py-2.5 md:table-cell">@include('bank.partials.status-badge', ['status' => $q->status])</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums lg:table-cell">{{ $q->version }}</td>
                        <td class="hidden whitespace-nowrap px-2 py-2.5 lg:table-cell">{{ $q->creator?->name ?? '–' }}</td>
                        <td class="hidden whitespace-nowrap px-2 py-2.5 text-slate-500 lg:table-cell">{{ $q->updated_at->diffForHumans() }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $questions->links() }}</div>
    @endif
</form>

<script>
    const all = document.getElementById('select-all');
    if (all) all.addEventListener('change', () => document.querySelectorAll('.row-check').forEach(c => c.checked = all.checked));
</script>
@endsection
