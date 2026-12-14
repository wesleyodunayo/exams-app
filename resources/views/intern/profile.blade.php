@extends('layouts.intern')

@section('title', 'My details')

@php
    $input = 'field';
    $label = 'mb-1.5 mt-4 block font-semibold';
    $hint = 'mt-1 text-xs text-slate-500 dark:text-slate-400';
@endphp

@section('content')
<div class="panel p-6">
    <h1 class="text-2xl font-bold">My details</h1>
    <p class="text-sm text-slate-500 dark:text-slate-400">Application {{ $applicant->application_number }}</p>

    @if ($applicant->review_note && $applicant->status === 'returned')
        <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200">
            <div class="font-semibold">What needs correcting</div>
            <p class="mt-1">{{ $applicant->review_note }}</p>
        </div>
    @endif

    @if ($lostFiles)
        <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200" role="alert" data-lost-files>
            <div class="font-semibold">Please upload {{ count($lostFiles) === 1 ? 'this file' : 'these files' }} again</div>
            <p class="mt-1">We could not keep {{ count($lostFiles) === 1 ? 'a file' : 'some files' }} you uploaded earlier. This was not your fault. Upload {{ count($lostFiles) === 1 ? 'it' : 'them' }} again below:</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($lostFiles as $name)<li>{{ $name }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if ($errors->any())
        <div class="mt-4 rounded-lg border border-red-300 bg-red-50 px-3.5 py-2.5 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300" role="alert">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('intern.profile.update') }}" enctype="multipart/form-data" class="mt-2">
        @csrf
        @method('PUT')

        <div class="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
            <div>
                <label for="surname" class="{{ $label }}">Surname</label>
                <input id="surname" name="surname" value="{{ old('surname', $applicant->surname) }}" required maxlength="255" class="{{ $input }}">
            </div>
            <div>
                <label for="first_name" class="{{ $label }}">First name</label>
                <input id="first_name" name="first_name" value="{{ old('first_name', $applicant->first_name) }}" required maxlength="255" class="{{ $input }}">
            </div>
        </div>

        <label for="other_names" class="{{ $label }}">Other names <span class="font-normal text-slate-500">(optional)</span></label>
        <input id="other_names" name="other_names" value="{{ old('other_names', $applicant->other_names) }}" maxlength="255" class="{{ $input }}">

        <label for="phone" class="{{ $label }}">Phone number</label>
        <input id="phone" name="phone" type="tel" value="{{ old('phone', $applicant->phone) }}" required maxlength="30" class="{{ $input }}">

        <label for="exam_category_id" class="{{ $label }}">Discipline</label>
        <select id="exam_category_id" name="exam_category_id" required class="{{ $input }}">
            <option value="">Choose your discipline</option>
            @foreach ($disciplines as $d)
                <option value="{{ $d->id }}" @selected((string) old('exam_category_id', $applicant->exam_category_id) === (string) $d->id)>{{ $d->name }}</option>
            @endforeach
        </select>
        <p class="{{ $hint }}">This is fixed once your documents are approved.</p>

        <label for="professional_reg_no" class="{{ $label }}">Professional registration number <span class="font-normal text-slate-500">(if you have one)</span></label>
        <input id="professional_reg_no" name="professional_reg_no" value="{{ old('professional_reg_no', $applicant->professional_reg_no) }}" maxlength="50" class="{{ $input }} uppercase">

        <label for="passport" class="{{ $label }}">Passport photograph</label>
        @if ($applicant->passport_path)
            <p class="{{ $hint }}">Uploaded. <a href="{{ route('intern.documents.show', 'passport') }}" target="_blank" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">View</a>. Choose a file only to replace it.</p>
        @endif
        <input id="passport" name="passport" type="file" accept="image/png,image/jpeg" class="{{ $input }}">
        <p class="{{ $hint }}">JPG or PNG, up to 2 MB. A clear photo of your face.</p>

        {{-- Credentials and supporting documents: as many as needed, up to the limit --}}
        @php
            $max = \App\Models\Applicant::MAX_DOCUMENTS;
            $have = $applicant->documents->count();
            $slots = max(0, $max - $have);
            $startRows = min($slots, max(0, $minDocuments - $have));
        @endphp
        <fieldset class="mt-6">
            <legend class="{{ $label }} !mt-0">Credentials and supporting documents</legend>
            <p class="{{ $hint }}">Upload at least <b>{{ $minDocuments }}</b> {{ \Illuminate\Support\Str::plural('document', $minDocuments) }}, for example your degree or certificate, statement of result, professional licence, or NYSC certificate. You can add up to {{ $max }}. PDF, JPG or PNG, up to 5 MB each.</p>

            @if ($have)
                <ul class="mt-3 space-y-2" aria-label="Documents you have uploaded">
                    @foreach ($applicant->documents as $doc)
                        <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-700">
                            <span class="min-w-0 truncate"><span class="font-semibold">{{ $doc->displayName() }}</span>@if ($doc->label && $doc->label !== $doc->original_name) <span class="text-slate-500 dark:text-slate-400">· {{ $doc->original_name }}</span>@endif</span>
                            <span class="flex shrink-0 gap-3">
                                <a href="{{ route('intern.documents.file', $doc) }}" target="_blank" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">View</a>
                                <button type="submit" form="remove-doc-{{ $doc->id }}" class="font-semibold text-red-700 hover:underline dark:text-red-400" onclick="return confirm('Remove this document?')">Remove</button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($have < $minDocuments)
                <p class="mt-3 text-sm font-semibold text-amber-800 dark:text-amber-300" id="doc-need">You still need to upload {{ $minDocuments - $have }} more {{ \Illuminate\Support\Str::plural('document', $minDocuments - $have) }}.</p>
            @endif

            <div id="doc-rows" class="mt-3 space-y-3" data-limit="{{ $slots }}" data-start="{{ $startRows }}"></div>
            @error('documents')<p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
            @if ($slots > 0)
                <button type="button" id="add-doc" class="btn btn-outline btn-sm mt-3"><span aria-hidden="true">+</span> Add another document</button>
                <span id="add-doc-note" class="ml-2 text-xs text-slate-500 dark:text-slate-400" aria-live="polite"></span>
            @else
                <p class="{{ $hint }}">You have reached the limit of {{ $max }} documents. Remove one to add another.</p>
            @endif
        </fieldset>

        <div class="mt-6 flex flex-wrap gap-3">
            <button type="submit" class="rounded-lg border border-blue-700 px-5 py-2.5 font-semibold text-blue-700 hover:bg-blue-50 dark:border-blue-400 dark:text-blue-400 dark:hover:bg-slate-700">Save</button>
            <button type="submit" formaction="{{ route('intern.profile.submit') }}"
                    onclick="return confirm('Submit your application for review? You will not be able to change it unless it is returned to you.')"
                    class="btn btn-primary">Save and submit for review</button>
            <a href="{{ route('intern.dashboard') }}" class="px-3 py-2.5 font-semibold text-slate-600 hover:underline dark:text-slate-300">Back</a>
        </div>
    </form>

    @foreach ($applicant->documents as $doc)
        <form id="remove-doc-{{ $doc->id }}" method="POST" action="{{ route('intern.documents.destroy', $doc) }}" class="hidden">@csrf @method('DELETE')</form>
    @endforeach
</div>

<template id="doc-row">
    <div class="doc-row rounded-lg border border-slate-200 p-3 dark:border-slate-700">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
                <label class="mb-1 block text-sm font-semibold">Document name <span class="font-normal text-slate-500">(optional)</span></label>
                <input type="text" name="documents[__i__][label]" maxlength="100" placeholder="For example: Degree certificate" class="field !mt-0">
            </div>
            <div>
                <label class="mb-1 block text-sm font-semibold">File</label>
                <input type="file" name="documents[__i__][file]" accept="application/pdf,image/png,image/jpeg" class="field !mt-0">
            </div>
        </div>
        <button type="button" class="remove-row mt-2 text-sm font-semibold text-red-700 hover:underline dark:text-red-400">Remove this row</button>
    </div>
</template>

<script>
    (() => {
        const rows = document.getElementById('doc-rows'), add = document.getElementById('add-doc'), note = document.getElementById('add-doc-note'), tpl = document.getElementById('doc-row');
        const limit = parseInt(rows.dataset.limit, 10);
        let next = 0;

        function refresh() {
            const left = limit - rows.children.length;
            if (add) { add.disabled = left <= 0; }
            if (note) { note.textContent = left <= 0 ? 'That is the most you can add. Remove a row or an uploaded document to add another.' : ''; }
        }

        function addRow() {
            if (rows.children.length >= limit) return;
            const node = tpl.content.firstElementChild.cloneNode(true);
            node.innerHTML = node.innerHTML.replaceAll('__i__', next++);
            node.querySelector('.remove-row').addEventListener('click', () => { node.remove(); refresh(); });
            rows.appendChild(node);
            refresh();
            return node;
        }

        for (let i = 0; i < parseInt(rows.dataset.start, 10); i++) addRow();
        if (add) add.addEventListener('click', () => addRow()?.querySelector('input[type=file]').focus());
        refresh();
    })();
</script>
@endsection
