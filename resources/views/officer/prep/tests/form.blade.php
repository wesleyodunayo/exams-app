@extends('layouts.staff')

@php
    $creating = ! $test->exists;
    $muted = 'text-slate-500 dark:text-slate-400';
@endphp

@section('title', $creating ? 'New practice test' : 'Edit '.$test->title)

@section('content')
<x-page-head :title="$creating ? 'New practice test' : $test->title" :subtitle="\App\Support\OrgType::caption('prep_test_draw', ['topics' => 'topics'])" :back="route('officer.prep.tests.index')" back-label="Practice tests" />

<form method="POST" action="{{ $creating ? route('officer.prep.tests.store') : route('officer.prep.tests.update', $test) }}" class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    @csrf
    @unless ($creating) @method('PUT') @endunless

    <section class="panel lg:col-span-2">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-3">
            <h2 class="text-lg font-semibold">Questions drawn from each topic</h2>
            <span class="text-sm font-semibold" id="prep-total"></span>
        </div>

        @if ($topics->isEmpty())
            <p class="text-sm {{ $muted }}">There are no topics yet. Add some under Topics.</p>
        @else
            <div class="overflow-x-auto">
                <table class="ledger w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                            <th class="py-2 pr-2">Topic</th><th class="px-2 py-2">Scope</th><th class="px-2 py-2 text-right">Approved in practice bank</th><th class="px-2 py-2">Draw</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach ($topics as $topic)
                        <tr class="border-b border-slate-200 dark:border-slate-700">
                            <td class="py-2.5 pr-2 font-semibold">{{ $topic->name }}</td>
                            <td class="px-2 py-2.5">{{ $topic->displayScope() }}</td>
                            <td class="px-2 py-2.5 text-right tabular-nums">
                                <a href="{{ route('bank.questions.index', ['bank' => 'practice', 'topic' => $topic->id, 'status' => 'approved']) }}" class="text-blue-700 hover:underline dark:text-blue-400">{{ $topic->approved_count }}</a>
                            </td>
                            <td class="px-2 py-2.5">
                                <input type="number" min="0" max="{{ \App\Models\PrepTest::MOST_PER_TOPIC }}" name="counts[{{ $topic->id }}]" value="{{ old('counts.'.$topic->id, $counts[$topic->id] ?? 0) }}"
                                       data-pool="{{ $topic->approved_count }}" aria-label="Questions from {{ $topic->name }}" class="prep-count field-sm w-24">
                                <span class="prep-hint ml-2 text-xs font-semibold text-amber-700 dark:text-amber-400"></span>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="panel">
        <h2 class="mb-1 text-lg font-semibold">The test</h2>
        <x-form-errors />

        <label for="title" class="mb-1 mt-3 block text-sm font-semibold">Title</label>
        <input id="title" name="title" value="{{ old('title', $test->title) }}" required maxlength="255" placeholder="Mathematics mock 1" class="field">

        <label for="description" class="mb-1 mt-3 block text-sm font-semibold">What students see about it <span class="font-normal {{ $muted }}">(optional)</span></label>
        <textarea id="description" name="description" rows="3" maxlength="2000" class="field">{{ old('description', $test->description) }}</textarea>

        <fieldset class="mt-3">
            <legend class="mb-1 text-sm font-semibold">Answers</legend>
            @foreach (\App\Models\PrepTest::MODES as $key => $label)
                <label class="mt-1 flex items-start gap-2 text-sm">
                    <input type="radio" name="mode" value="{{ $key }}" @checked(old('mode', $test->mode) === $key) class="mt-0.5"> {{ $label }}
                </label>
            @endforeach
        </fieldset>

        <label for="minutes" class="mb-1 mt-3 block text-sm font-semibold">Time limit in minutes <span class="font-normal {{ $muted }}">(leave empty for none)</span></label>
        <input id="minutes" name="minutes" type="number" min="1" max="600" value="{{ old('minutes', $test->minutes) }}" class="field">

        <input type="hidden" name="is_published" value="0">
        <label class="mt-4 flex items-start gap-2 text-sm">
            <input type="checkbox" name="is_published" value="1" @checked(old('is_published', $test->is_published)) class="mt-0.5">
            <span><b>Published.</b> Students with a code for this test can take it. Leave it off while you are still preparing.</span>
        </label>

        <button type="submit" class="btn btn-primary mt-5 w-full">Save practice test</button>
    </section>
</form>

<script>
    const prepInputs = document.querySelectorAll('.prep-count');
    const prepTotal = document.getElementById('prep-total');
    function prepRefresh() {
        let total = 0;
        prepInputs.forEach(i => {
            const draw = +i.value || 0, pool = +i.dataset.pool || 0;
            total += draw;
            i.parentElement.querySelector('.prep-hint').textContent = draw > pool ? 'Only ' + pool + ' approved' : '';
        });
        if (prepTotal) prepTotal.textContent = total + ' question' + (total === 1 ? '' : 's');
    }
    prepInputs.forEach(i => i.addEventListener('input', prepRefresh));
    prepRefresh();
</script>
@endsection
