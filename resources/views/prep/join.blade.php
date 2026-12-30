@extends('layouts.guest')

@section('title', 'Join practice tests')

@include('prep._aside')

@section('content')
<h1 class="text-3xl">Join practice tests</h1>
<p class="mt-2 text-slate-600 dark:text-slate-300">{{ $canBuy ? 'Type in the access code you were given, or leave it empty and buy access once you have joined.' : 'Type in the access code you were given, then make your account.' }}</p>

@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('prep.join.store') }}">
    @csrf
    <label for="code" class="field-label">Access code @if ($canBuy)<span class="font-normal text-slate-500 dark:text-slate-400">(if you have one)</span>@endif</label>
    <input id="code" name="code" value="{{ old('code') }}" @unless ($canBuy) required @endunless autofocus autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="K7QM-2XPA-9DRT" class="field font-mono uppercase tracking-wider">

    <label for="name" class="field-label">Your name</label>
    <input id="name" name="name" value="{{ old('name') }}" required maxlength="255" autocomplete="name" class="field">

    <label for="email" class="field-label">Email address</label>
    <input id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="255" autocomplete="email" class="field">

    <label for="password" class="field-label">Password</label>
    <input id="password" name="password" type="password" required autocomplete="new-password" class="field">
    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">At least 8 characters, with letters and numbers.</p>

    <label for="password_confirmation" class="field-label">Type the password again</label>
    <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="field">

    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Join</button>
</form>

<p class="mt-8 border-t border-slate-200 pt-5 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300">
    Already joined? <a href="{{ route('prep.login') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Sign in</a>. You can add a new code on your page.
</p>
@endsection
