@extends('layouts.guest')

@section('title', 'Forgot your password?')

@include('prep._aside')

@section('content')
<h1 class="text-3xl">Forgot your password?</h1>
<p class="mt-2 text-slate-600 dark:text-slate-300">Type the email address you joined with. We will send you a link to choose a new password.</p>

<div class="mt-5">@include('partials.flash')</div>
@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('prep.password.email') }}">
    @csrf
    <label for="email" class="field-label">Email address</label>
    <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email" class="field">

    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Send me a link</button>
</form>

<p class="mt-8 border-t border-slate-200 pt-5 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300">
    Remembered it? <a href="{{ route('prep.login') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Sign in</a>
</p>
@endsection
