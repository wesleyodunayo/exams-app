@extends('layouts.guest')

@section('title', 'Set up two-step sign-in')

@section('aside')
    <p class="font-display text-3xl font-bold leading-tight tracking-tight">A password alone should not open results and marks.</p>
    <p class="mt-4 text-sm leading-relaxed text-blue-100">With two-step sign-in, someone who learns your password still cannot get in without your phone.</p>
@endsection

@section('content')
<h1 class="text-3xl">Set up two-step sign-in</h1>
@if ($required)
    <p class="mt-2 text-slate-600 dark:text-slate-300">Every super admin needs it. It takes about a minute.</p>
@endif
<ol class="mt-3 list-decimal space-y-1 pl-5 text-slate-600 dark:text-slate-300">
    <li>Open an authenticator app on your phone (Google Authenticator, Microsoft Authenticator, 1Password or similar).</li>
    <li>Add an account by scanning this code.</li>
    <li>Type the six-digit code the app shows.</li>
</ol>

<div class="mt-5 flex justify-center rounded-xl bg-white p-4 [&_svg]:h-48 [&_svg]:w-48" role="img" aria-label="QR code for your authenticator app">{!! $qr !!}</div>

<details class="mt-3 text-sm">
    <summary class="cursor-pointer text-slate-600 dark:text-slate-300">Can't scan it? Type this key instead</summary>
    <p class="mt-2 break-all rounded-lg bg-slate-100 px-3 py-2 font-mono tracking-wider dark:bg-slate-800">{{ $secret }}</p>
</details>

@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('two-step.confirm') }}">
    @csrf
    <label for="code" class="field-label">Code from the app</label>
    <input id="code" name="code" required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" autofocus class="field font-mono text-2xl tracking-[0.3em]">
    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Turn on two-step sign-in</button>
</form>

@if ($required)
    <form method="POST" action="{{ route('logout') }}" class="mt-4 text-center">
        @csrf
        <button class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-300">Sign out</button>
    </form>
@else
    <p class="mt-4 text-center"><a href="{{ route('account.password.edit') }}" class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-300">Not now</a></p>
@endif
@endsection
