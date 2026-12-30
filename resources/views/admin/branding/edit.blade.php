@extends('layouts.staff')

@section('title', 'Branding')

@php $muted = 'text-slate-600 dark:text-slate-300'; @endphp

@section('content')
<x-page-head title="Branding" :subtitle="\App\Support\OrgType::caption('branding', ['app' => config('app.name')])" />

<x-form-errors />

<form method="POST" action="{{ route('admin.branding.update') }}" enctype="multipart/form-data" class="max-w-3xl space-y-6">
    @csrf
    @method('PUT')

    <x-form-section title="Name" hint="Shown beside the logo, in the browser tab and on result slips.">
        <label for="name" class="field-label">Display name</label>
        <input id="name" name="name" value="{{ old('name', $branding->hasOwnName() ? $branding->name() : '') }}" maxlength="80" placeholder="{{ config('app.name') }}" class="field">
    </x-form-section>

    <x-form-section title="Colour" hint="Used for buttons, links and headings. It must be dark enough for white writing on it to be easy to read.">
        <div class="flex flex-wrap items-center gap-3">
            <input id="colour-picker" type="color" value="{{ old('colour', $branding->colour() ?? \App\Support\Branding::STANDARD_COLOUR) }}" aria-label="Pick a colour" class="h-11 w-16 cursor-pointer rounded-lg border border-slate-300 bg-white p-1 dark:border-slate-600 dark:bg-slate-800">
            <input id="colour" name="colour" value="{{ old('colour', $branding->colour() ?? \App\Support\Branding::STANDARD_COLOUR) }}" maxlength="7" pattern="#[0-9a-fA-F]{6}" aria-label="Colour code" class="field-sm w-32 font-mono">
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" name="standard_colour" value="1" @checked(old('standard_colour', $branding->colour() === null)) class="h-4 w-4 accent-blue-700">
                Use the standard colour
            </label>
        </div>
    </x-form-section>

    <x-form-section title="Logo" hint="A PNG, JPG or WebP picture up to 1 MB. A wide logo on a clear background works best.">
        <div class="flex flex-wrap items-center gap-5">
            <span class="grid h-20 w-28 place-items-center rounded-xl border border-slate-200 bg-white p-2 dark:border-slate-700">
                <img src="{{ $branding->logoUrl() }}" alt="{{ $branding->hasLogo() ? 'Your logo' : 'The standard emblem' }}" class="max-h-16 w-auto max-w-full" data-current-logo>
            </span>
            <div class="space-y-2">
                <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" class="block text-sm">
                @if ($branding->hasLogo())
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="remove_logo" value="1" class="h-4 w-4 accent-blue-700">
                        Remove the logo and show the standard emblem
                    </label>
                @endif
            </div>
        </div>
    </x-form-section>

    @php $signing = $branding->signing(); @endphp
    <x-form-section title="Signature and seal" :hint="\App\Support\OrgType::caption('signing')">
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="signer_name" class="field-label">Name of the signer</label>
                <input id="signer_name" name="signer_name" value="{{ old('signer_name', $branding->signerName()) }}" maxlength="80" placeholder="Leave empty to print the title only" class="field">
            </div>
            <div>
                <label for="signer_title" class="field-label">Title</label>
                <input id="signer_title" name="signer_title" value="{{ old('signer_title', $branding->hasOwnSignerTitle() ? $branding->signerTitle() : '') }}" maxlength="60" placeholder="{{ \App\Support\OrgType::caption('signer_title') }}" class="field">
            </div>
        </div>

        <div class="mt-5 grid gap-5 sm:grid-cols-2">
            @foreach (['signature' => ['Signature', 'A scan of the signature, in dark ink on white or a clear background.', $signing['signature']], 'seal' => ['Seal or stamp', 'A round seal or stamp works best. It is printed beside the signature.', $signing['seal']]] as $field => [$label, $help, $current])
                <div>
                    <p class="field-label">{{ $label }}</p>
                    <span class="grid h-24 w-40 place-items-center rounded-xl border border-slate-200 bg-white p-2 dark:border-slate-700" data-current-{{ $field }}>
                        @if ($current)
                            <img src="{{ $current }}" alt="Your {{ strtolower($label) }}" class="max-h-20 w-auto max-w-full">
                        @else
                            <span class="text-xs text-slate-500">None yet</span>
                        @endif
                    </span>
                    <p class="mt-1 text-xs {{ $muted }}">{{ $help }} PNG or JPG, up to 1 MB.</p>
                    <input id="{{ $field }}" name="{{ $field }}" type="file" accept="image/png,image/jpeg" aria-label="{{ $label }}" class="mt-2 block text-sm">
                    @if ($current)
                        <label class="mt-2 flex items-center gap-2 text-sm">
                            <input type="checkbox" name="remove_{{ $field }}" value="1" class="h-4 w-4 accent-blue-700">
                            Remove it
                        </label>
                    @endif
                </div>
            @endforeach
        </div>
    </x-form-section>

    <div class="formbar flex flex-wrap items-center gap-3">
        <button type="submit" class="btn btn-primary px-7 py-3">Save branding</button>
        <a href="{{ route('candidate.login') }}" target="_blank" class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-300">See the exam sign-in page</a>
    </div>
</form>

<script>
(() => {
    const picker = document.getElementById('colour-picker'), code = document.getElementById('colour');
    picker.addEventListener('input', () => { code.value = picker.value; });
    code.addEventListener('input', () => { if (/^#[0-9a-fA-F]{6}$/.test(code.value)) picker.value = code.value; });
})();
</script>
@endsection
