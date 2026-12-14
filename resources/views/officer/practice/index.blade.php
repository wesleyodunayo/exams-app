@extends('layouts.staff')

@section('title', 'Practice exam')

@php $muted = 'text-slate-600 dark:text-slate-300'; @endphp

@section('content')
<x-page-head title="Practice exam" subtitle="The short exam anyone can try before exam day, on the real exam screen. Nothing is marked or saved.">
    <x-slot:actions>
        <a href="{{ route('practice.index') }}" target="_blank" class="btn btn-neutral btn-sm">Try it</a>
        @if ($questions->count() < \App\Models\PracticeQuestion::MAX_QUESTIONS)
            <a href="{{ route('officer.practice.create') }}" class="btn btn-primary btn-sm">Add a question</a>
        @endif
    </x-slot:actions>
</x-page-head>

<div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
    <b>Anyone can see these questions.</b> Use everyday questions about using the screen, never questions from a real exam.
</div>

@php $active = $questions->where('is_active', true)->count(); @endphp
<p class="mb-4 text-sm {{ $muted }}">
    {{ $active }} of {{ $questions->count() }} {{ \Illuminate\Support\Str::plural('question', $questions->count()) }} in use, {{ $seconds }} seconds each.
    The time is set in <a href="{{ route('admin.settings.edit') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">System settings</a>{{ auth()->user()->role === 'super_admin' ? '' : ' by the super admin' }}.
    @if ($active === 0)<b class="text-red-700 dark:text-red-400">With none in use, the practice exam is switched off.</b>@endif
</p>

<section class="panel !p-0">
    @if ($questions->isEmpty())
        <p class="p-5 text-sm {{ $muted }}">No questions yet. Add the first one.</p>
    @else
        <ol class="divide-y divide-slate-200 dark:divide-slate-700">
            @foreach ($questions as $q)
                <li class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2 px-5 py-4 {{ $q->is_active ? '' : 'opacity-60' }}">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">{{ $loop->iteration }}. {{ $q->stem }}</p>
                        <p class="mt-1 text-sm {{ $muted }}">{{ $q->typeLabel() }} · {{ implode(' · ', $q->options) }}</p>
                        <p class="mt-0.5 text-sm text-green-700 dark:text-green-400">Correct: {{ $q->correctText() }}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-3 text-sm">
                        @unless ($q->is_active)<span class="chip chip-muted">Not in use</span>@endunless
                        <a href="{{ route('officer.practice.edit', $q) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Edit</a>
                        <form method="POST" action="{{ route('officer.practice.destroy', $q) }}" onsubmit="return confirm('Delete this practice question?')">
                            @csrf @method('DELETE')
                            <button class="font-semibold text-red-700 hover:underline dark:text-red-400">Delete</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
</section>
@endsection
