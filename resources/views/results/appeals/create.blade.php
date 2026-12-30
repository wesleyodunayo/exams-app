@extends('layouts.staff')

@section('title', 'Log a remark request')

@section('content')
<x-page-head title="Log a request for {{ \App\Support\OrgType::aPerson() }}" :subtitle="($candidate?->full_name ?? ucfirst(\App\Support\OrgType::person())).' · '.$registration->exam->title" :back="route('appeals.index')" back-label="Remarks" />

<x-form-errors />

<div class="panel max-w-2xl">
    <p class="mb-5 text-sm text-slate-600 dark:text-slate-300">Use this when {{ \App\Support\OrgType::aPerson() }} asks in person or by phone. It ignores the time limit for online requests, but not when another request is still open.</p>
    <form method="POST" action="{{ route('appeals.store', $registration) }}" class="space-y-5">
        @csrf
        <div>
            <label for="category" class="field-label">What is it about?</label>
            <select id="category" name="category" required class="field">
                <option value="">Choose…</option>
                @foreach (\App\Models\Appeal::CATEGORIES as $value => $label)<option value="{{ $value }}" @selected(old('category') === $value)>{{ $label }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="details" class="field-label">What the {{ \App\Support\OrgType::person() }} told you</label>
            <textarea id="details" name="details" rows="5" maxlength="2000" required class="field">{{ old('details') }}</textarea>
        </div>
        <button type="submit" class="btn btn-primary px-6 py-3">Log the request</button>
    </form>
</div>
@endsection
