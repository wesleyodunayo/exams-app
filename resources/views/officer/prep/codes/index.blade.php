@extends('layouts.staff')

@section('title', 'Access codes')

@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp

@section('content')
<x-page-head title="Practice tests" :subtitle="\App\Support\OrgType::caption('prep_codes')">
    <x-slot:actions><button type="button" class="btn btn-primary btn-sm" data-modal-open="add-codes">Make a batch of codes</button></x-slot:actions>
</x-page-head>

@include('officer.prep._tabs')

<section class="panel">
    @if ($batches->isEmpty())
        <p class="text-sm {{ $muted }}">No access codes yet. Use Make a batch of codes to make the first one.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Batch</th><th class="px-2 py-2">Opens</th><th class="px-2 py-2 text-right">Days</th><th class="px-2 py-2 text-right">Used</th><th class="px-2 py-2">Made</th><th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($batches as $batch)
                    <tr class="border-b border-slate-200 dark:border-slate-700" data-code-batch="{{ $batch->id }}">
                        <td class="py-2.5 pr-2 font-semibold">{{ $batch->name }}</td>
                        <td class="px-2 py-2.5">{{ $batch->coverLabel() }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $batch->days }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $batch->used_count }} of {{ $batch->codes_count }}</td>
                        <td class="px-2 py-2.5">{{ $batch->created_at->format('j M Y') }}</td>
                        <td class="py-2.5 pl-2 text-right"><a href="{{ route('officer.prep.codes.show', $batch) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Open</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<x-modal-form id="add-codes" title="Make a batch of codes">
    <x-form-errors />
    <form method="POST" action="{{ route('officer.prep.codes.store') }}">
        @csrf
        <label for="name" class="mb-1 mt-3 block text-sm font-semibold">Name</label>
        <input id="name" name="name" value="{{ old('name') }}" required maxlength="255" placeholder="January weekend class" class="field">

        <label for="count" class="mb-1 mt-3 block text-sm font-semibold">How many codes</label>
        <input id="count" name="count" type="number" min="1" max="{{ \App\Models\PrepCodeBatch::MOST_CODES }}" value="{{ old('count', 50) }}" required class="field">

        <label for="days" class="mb-1 mt-3 block text-sm font-semibold">Days of access</label>
        <input id="days" name="days" type="number" min="1" max="{{ \App\Models\PrepCodeBatch::MOST_DAYS }}" value="{{ old('days', 30) }}" required class="field">
        <p class="mt-1 text-xs {{ $muted }}">Counted from the day a student first uses the code.</p>

        <fieldset class="mt-3">
            <legend class="mb-1 text-sm font-semibold">The codes open</legend>
            <label class="mt-1 flex items-center gap-2 text-sm"><input type="radio" name="all_tests" value="1" @checked(old('all_tests', '1') === '1')> Every practice test, including ones added later</label>
            <label class="mt-1 flex items-center gap-2 text-sm"><input type="radio" name="all_tests" value="0" @checked(old('all_tests') === '0')> Only the tests ticked below</label>
            <div class="mt-2 max-h-48 space-y-1 overflow-y-auto pl-6">
                @forelse ($tests as $test)
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="tests[]" value="{{ $test->id }}" @checked(in_array($test->id, old('tests', []))) > {{ $test->title }}</label>
                @empty
                    <p class="text-xs {{ $muted }}">No practice tests yet.</p>
                @endforelse
            </div>
        </fieldset>

        <button type="submit" class="btn btn-primary mt-5 w-full">Make codes</button>
    </form>
</x-modal-form>
@endsection
