@extends('layouts.guest')

@section('title', 'Practice tests sign-in')

@include('prep._aside')

@section('content')
<h1 class="text-3xl">Practice tests</h1>
<p class="mt-2 text-slate-600 dark:text-slate-300">Sign in to take your practice tests.</p>

<div class="mt-5">@include('partials.flash')</div>

@if ($errors->any())
    <div class="alert-error" role="alert">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ route('prep.login.store') }}">
    @csrf
    <label for="email" class="field-label">Email address</label>
    <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email" class="field">

    <label for="password" class="field-label">Password</label>
    <input id="password" name="password" type="password" required autocomplete="current-password" class="field">

    <label class="mt-4 flex items-center gap-2 text-sm"><input type="checkbox" name="remember" value="1"> Keep me signed in on this device</label>

    <button type="submit" class="btn btn-primary mt-6 w-full py-3">Sign in</button>
</form>

<div class="mt-8 space-y-2 border-t border-slate-200 pt-5 text-sm text-slate-600 dark:border-slate-700 dark:text-slate-300">
    <p>Have a new access code? <a href="{{ route('prep.join') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Join</a></p>
    @if (\App\Support\MailGate::enabled())
        <p>Forgot your password? <a href="{{ route('prep.password.request') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Get a link by email</a></p>
    @else
        <p>Forgot your password? Ask the centre that gave you your code to set a new one.</p>
    @endif
</div>
@endsection
