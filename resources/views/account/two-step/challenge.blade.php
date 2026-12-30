@extends('layouts.guest')

@section('title', 'Two-step sign-in')

@section('content')
<h1 class="text-3xl">Two-step sign-in</h1>
<p class="mt-2 text-slate-600 dark:text-slate-300">Type the six-digit code your authenticator app shows.</p>

@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('two-step.verify') }}">
    @csrf
    <label for="code" class="field-label">Code</label>
    <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" autofocus class="field font-mono text-2xl tracking-[0.3em]">
    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Continue</button>
</form>

<details class="mt-6" @if ($errors->has('recovery_code')) open @endif>
    <summary class="cursor-pointer text-sm font-semibold text-blue-700 dark:text-blue-300">No phone? Use a recovery code</summary>
    <form method="POST" action="{{ route('two-step.verify') }}" class="mt-3">
        @csrf
        <label for="recovery_code" class="field-label !mt-0">Recovery code</label>
        <input id="recovery_code" name="recovery_code" required autocomplete="off" autocapitalize="none" class="field font-mono" placeholder="abcde-fghij">
        <p class="field-hint">Each one works once.</p>
        <button type="submit" class="btn btn-outline mt-3">Use it</button>
    </form>
</details>

<form method="POST" action="{{ route('logout') }}" class="mt-6 text-center">
    @csrf
    <button class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-300">Sign out</button>
</form>
@endsection
