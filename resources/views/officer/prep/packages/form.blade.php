@extends('layouts.staff')

@php
    $creating = ! $package->exists;
    $muted = 'text-slate-500 dark:text-slate-400';
    $chosen = old('tests', $package->exists ? $package->tests->pluck('id')->all() : []);
    $allTests = (string) old('all_tests', $package->all_tests ? '1' : '0');
@endphp

@section('title', $creating ? 'Put access on sale' : 'Edit '.$package->name)

@section('content')
<x-page-head :title="$creating ? 'Put access on sale' : $package->name" :subtitle="\App\Support\OrgType::caption('prep_package_form')" :back="route('officer.prep.packages.index')" back-label="For sale" />

<form method="POST" action="{{ $creating ? route('officer.prep.packages.store') : route('officer.prep.packages.update', $package) }}" class="panel max-w-xl">
    @csrf
    @unless ($creating) @method('PUT') @endunless
    <x-form-errors />

    <label for="name" class="mb-1 block text-sm font-semibold">Name</label>
    <input id="name" name="name" value="{{ old('name', $package->name) }}" required maxlength="255" placeholder="All tests for a month" class="field">

    <label for="description" class="mb-1 mt-3 block text-sm font-semibold">A few words for students <span class="font-normal {{ $muted }}">(optional)</span></label>
    <textarea id="description" name="description" rows="2" maxlength="1000" class="field">{{ old('description', $package->description) }}</textarea>

    <div class="mt-3 grid grid-cols-2 gap-4">
        <div>
            <label for="price_naira" class="mb-1 block text-sm font-semibold">Price in naira</label>
            <input id="price_naira" name="price_naira" type="number" min="100" max="{{ \App\Models\PrepPackage::MOST_NAIRA }}" value="{{ old('price_naira', $package->price_naira) }}" required class="field">
        </div>
        <div>
            <label for="days" class="mb-1 block text-sm font-semibold">Days of access</label>
            <input id="days" name="days" type="number" min="1" max="{{ \App\Models\PrepCodeBatch::MOST_DAYS }}" value="{{ old('days', $package->days) }}" required class="field">
        </div>
    </div>

    <fieldset class="mt-3">
        <legend class="mb-1 text-sm font-semibold">It opens</legend>
        <label class="mt-1 flex items-center gap-2 text-sm"><input type="radio" name="all_tests" value="1" @checked($allTests === '1')> Every practice test, including ones added later</label>
        <label class="mt-1 flex items-center gap-2 text-sm"><input type="radio" name="all_tests" value="0" @checked($allTests === '0')> Only the tests ticked below</label>
        <div class="mt-2 max-h-48 space-y-1 overflow-y-auto pl-6">
            @forelse ($tests as $test)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="tests[]" value="{{ $test->id }}" @checked(in_array($test->id, array_map('intval', $chosen), true))> {{ $test->title }}</label>
            @empty
                <p class="text-xs {{ $muted }}">No practice tests yet.</p>
            @endforelse
        </div>
    </fieldset>

    <input type="hidden" name="is_on_sale" value="0">
    <label class="mt-4 flex items-start gap-2 text-sm">
        <input type="checkbox" name="is_on_sale" value="1" @checked(old('is_on_sale', $package->is_on_sale)) class="mt-0.5">
        <span><b>On sale.</b> Students can buy it. Untick to stop selling it; access already bought keeps working.</span>
    </label>

    <button type="submit" class="btn btn-primary mt-5">Save</button>
</form>
@endsection
