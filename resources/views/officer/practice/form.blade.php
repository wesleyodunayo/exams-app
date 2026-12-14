@extends('layouts.staff')

@php
    $editing = $question->exists;
    $type = old('type', $question->type);
    $options = old('options', $question->options ?? []);
    $correct = collect(old('correct', $question->correct ?? []))->map(fn ($n) => (int) $n)->all();
@endphp

@section('title', $editing ? 'Edit practice question' : 'Add a practice question')

@section('content')
<x-page-head :title="$editing ? 'Edit practice question' : 'Add a practice question'" subtitle="Anyone can see this question, so never use one from a real exam." :back="route('officer.practice.index')" back-label="Practice exam" />

<x-form-errors />

<form method="POST" action="{{ $editing ? route('officer.practice.update', $question) : route('officer.practice.store') }}" class="max-w-2xl" id="practice-form">
    @csrf
    @if ($editing) @method('PUT') @endif

    <x-form-section title="Question">
        <label for="stem" class="field-label !mt-0">Question</label>
        <textarea id="stem" name="stem" rows="3" required maxlength="1000" class="field">{{ old('stem', $question->stem) }}</textarea>

        <label for="type" class="field-label">Kind of question</label>
        <select id="type" name="type" class="field">
            @foreach (\App\Models\PracticeQuestion::TYPES as $value => $label)
                <option value="{{ $value }}" @selected($type === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </x-form-section>

    <x-form-section title="Answers" hint="Tick the correct answer. Leave a box empty to leave it out." class="mt-5">
        <div id="choice-rows" class="space-y-2.5 {{ $type === 'true_false' ? 'hidden' : '' }}">
            @for ($i = 1; $i <= \App\Models\PracticeQuestion::MAX_OPTIONS; $i++)
                <div class="flex items-center gap-3">
                    <span class="w-5 text-center font-display font-bold text-slate-500">{{ chr(64 + $i) }}</span>
                    <input name="options[]" value="{{ $type === 'true_false' ? '' : ($options[$i - 1] ?? '') }}" maxlength="300" aria-label="Answer {{ chr(64 + $i) }}" class="field flex-1">
                    <label class="flex shrink-0 items-center gap-1.5 text-sm"><input type="checkbox" name="correct[]" value="{{ $i }}" @checked($type !== 'true_false' && in_array($i, $correct, true)) class="h-4 w-4 accent-green-700"> Correct</label>
                </div>
            @endfor
        </div>

        <div id="true-false-rows" class="space-y-2.5 {{ $type === 'true_false' ? '' : 'hidden' }}">
            @foreach (['True', 'False'] as $i => $label)
                <label class="flex items-center gap-3 text-sm"><input type="radio" name="correct[]" value="{{ $i + 1 }}" @checked($type === 'true_false' && in_array($i + 1, $correct, true)) @disabled($type !== 'true_false') class="h-4 w-4 accent-green-700"> <span class="font-semibold">{{ $label }}</span> is correct</label>
            @endforeach
        </div>
    </x-form-section>

    <x-form-section title="Order and use" class="mt-5">
        <label for="position" class="field-label !mt-0">Order</label>
        <input id="position" name="position" type="number" min="0" max="1000" required value="{{ old('position', $question->position) }}" class="field w-28">
        <p class="field-hint">Lower numbers come first.</p>

        <label class="mt-4 flex items-center gap-2 text-sm">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $question->is_active)) class="h-4 w-4 accent-blue-700"> <span>In use</span>
        </label>
    </x-form-section>

    <div class="formbar mt-5 flex flex-wrap items-center gap-3">
        <button type="submit" class="btn btn-primary px-7 py-3">{{ $editing ? 'Save question' : 'Add question' }}</button>
        <a href="{{ route('officer.practice.index') }}" class="btn btn-neutral py-3">Cancel</a>
    </div>
</form>

<script>
    // True or false has fixed answers: swap the answer boxes for two choices
    (() => {
        const type = document.getElementById('type');
        const choices = document.getElementById('choice-rows');
        const tf = document.getElementById('true-false-rows');
        const sync = () => {
            const isTf = type.value === 'true_false';
            choices.classList.toggle('hidden', isTf);
            tf.classList.toggle('hidden', !isTf);
            choices.querySelectorAll('input').forEach(i => i.disabled = isTf);
            tf.querySelectorAll('input').forEach(i => i.disabled = !isTf);
        };
        type.addEventListener('change', sync);
        sync();
    })();
</script>
@endsection
