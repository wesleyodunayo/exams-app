@extends('layouts.guest')

@section('title', 'Choose a new password')

@include('prep._aside')

@section('content')
<h1 class="text-3xl">Choose a new password</h1>
<p class="mt-2 text-slate-600 dark:text-slate-300">You will be signed out on every other device.</p>

@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('prep.password.update') }}">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">

    <label for="email" class="field-label">Email address</label>
    <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autocomplete="email" class="field">

    <label for="password" class="field-label">New password</label>
    <input id="password" name="password" type="password" required autofocus autocomplete="new-password" class="field">
    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">At least 8 characters, with letters and numbers.</p>

    <label for="password_confirmation" class="field-label">Type it again</label>
    <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="field">

    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Save new password</button>
</form>

<p class="mt-8 border-t border-slate-200 pt-5 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300">
    Link expired? <a href="{{ route('prep.password.request') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Ask for a new one</a>
</p>
@endsection
