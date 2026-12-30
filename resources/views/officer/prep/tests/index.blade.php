@extends('layouts.staff')

@section('title', 'Practice tests')

@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp

@section('content')
<x-page-head title="Practice tests" :subtitle="\App\Support\OrgType::caption('prep_tests')">
    <x-slot:actions>
        <a href="{{ route('officer.prep.tests.create') }}" class="btn btn-primary btn-sm">New practice test</a>
    </x-slot:actions>
</x-page-head>

@include('officer.prep._tabs')

<section class="panel">
    @if ($tests->isEmpty())
        <p class="text-sm {{ $muted }}">No practice tests yet. Write questions in the practice bank, then make the first test.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Test</th><th class="px-2 py-2">Mode</th><th class="px-2 py-2">Time limit</th><th class="px-2 py-2 text-right">Questions</th><th class="px-2 py-2">State</th><th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($tests as $test)
                    @php $available = $test->questionsAvailable(); $asked = $test->questionCount(); @endphp
                    <tr class="border-b border-slate-200 dark:border-slate-700" data-prep-test="{{ $test->id }}">
                        <td class="py-2.5 pr-2">
                            <span class="font-semibold">{{ $test->title }}</span>
                            <span class="block text-xs {{ $muted }}">{{ $test->topics->pluck('name')->join(', ') }}</span>
                        </td>
                        <td class="px-2 py-2.5">{{ $test->modeLabel() }}</td>
                        <td class="px-2 py-2.5">{{ $test->minutes ? $test->minutes.' min' : 'None' }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">
                            {{ $available }}
                            @if ($available < $asked)<span class="block text-xs font-semibold text-amber-700 dark:text-amber-400">of {{ $asked }} asked for</span>@endif
                        </td>
                        <td class="px-2 py-2.5">
                            @if ($test->is_published)<span class="chip chip-good">Published</span>@else<span class="chip chip-muted">Hidden</span>@endif
                        </td>
                        <td class="py-2.5 pl-2 text-right"><a href="{{ route('officer.prep.tests.edit', $test) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Edit</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs {{ $muted }}">Each time a student starts a test, they get a fresh draw of questions from its topics. A topic with fewer approved practice questions than asked for gives all it has.</p>
    @endif
</section>
@endsection
