@extends('layouts.staff')

@section('title', 'Import questions')

@php
    $card = 'panel';
@endphp

@section('content')
<x-page-head title="Import questions" :subtitle="\App\Support\OrgType::caption('import')" :back="route('bank.questions.index')" back-label="Question bank" />

@if (session('import_errors'))
    <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300" role="alert">
        <b>{{ session('import_error_total') }} problem(s) found.</b> Nothing was imported.
        <ul class="mt-2 list-disc space-y-0.5 pl-5">
            @foreach (session('import_errors') as $message)<li>{{ $message }}</li>@endforeach
        </ul>
        @if (session('import_error_total') > count(session('import_errors')))
            <p class="mt-2">Showing the first {{ count(session('import_errors')) }}. Fix these and upload again to see the rest.</p>
        @endif
    </div>
@endif

@if ($errors->any())
    <div class="mb-5 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300" role="alert">{{ $errors->first() }}</div>
@endif

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <section class="{{ $card }} lg:col-span-2">
        <h2 class="mb-3 text-lg font-semibold">Upload</h2>
        <form method="POST" action="{{ route('bank.import.store') }}" enctype="multipart/form-data">
            @csrf
            @if (\App\Support\AddOns::has(\App\Enums\AddOn::PracticeTests))
                <fieldset class="mb-4" data-import-bank>
                    <legend class="mb-1 text-sm font-semibold">Into which bank?</legend>
                    @foreach (\App\Models\Question::BANKS as $key => $label)
                        <label class="mr-5 inline-flex items-center gap-2 text-sm">
                            <input type="radio" name="bank" value="{{ $key }}" @checked(old('bank', request('bank', 'exam')) === $key) class="accent-blue-700">
                            {{ $label }}
                        </label>
                    @endforeach
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Practice questions are only for practice tests, and are never used in exams.</p>
                </fieldset>
            @endif
            <input type="file" name="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required
                   class="block w-full">
            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Up to 1,000 questions and 2 MB per file. If any row has a problem, nothing is imported.</p>
            <button type="submit" class="mt-4 btn btn-primary px-6">Import</button>
        </form>
    </section>

    <section class="{{ $card }}">
        <h2 class="mb-2 text-lg font-semibold">Template</h2>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('bank.import.template', ['format' => 'xlsx']) }}" class="inline-block rounded-lg border border-blue-700 px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50 dark:border-blue-400 dark:text-blue-400 dark:hover:bg-slate-700">Template (Excel)</a>
            <a href="{{ route('bank.import.template') }}" class="inline-block rounded-lg border border-blue-700 px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50 dark:border-blue-400 dark:text-blue-400 dark:hover:bg-slate-700">Template (CSV)</a>
        </div>
        <h3 class="mb-1 mt-4 text-sm font-semibold">Columns</h3>
        <ul class="space-y-1 text-sm text-slate-600 dark:text-slate-300">
            <li><b>topic</b>: one from the list below</li>
            <li><b>type</b>: single_choice, multi_select or true_false (blank means single_choice)</li>
            <li><b>question</b>: the question text</li>
            <li><b>option_a</b> to <b>option_f</b>: the options (2 to 6)</li>
            <li><b>correct</b>: a letter such as <code>B</code>, several such as <code>A;C</code>, or <code>true</code> / <code>false</code></li>
            <li><b>explanation</b>: optional</li>
        </ul>
    </section>
</div>

<section class="{{ $card }} mt-5">
    <h2 class="mb-2 text-lg font-semibold">Topics you can use</h2>
    @if ($topics->isEmpty())
        <p class="text-sm text-slate-500 dark:text-slate-400">There are no topics yet. An exam officer needs to add them first.</p>
    @else
        <div class="flex flex-wrap gap-2 text-sm">
            @foreach ($topics as $t)
                <span class="rounded-full border border-slate-300 px-3 py-1 dark:border-slate-600">{{ $t->name }} <span class="text-slate-500">· {{ $t->category?->name ?? 'Shared' }}</span></span>
            @endforeach
        </div>
    @endif
</section>
@endsection
