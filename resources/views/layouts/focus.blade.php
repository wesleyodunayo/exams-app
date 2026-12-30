@extends('layouts.app')

@section('body')
<x-theme-switch class="fixed right-4 top-4 z-30" />
<main id="main" class="mx-auto flex min-h-screen max-w-xl flex-col justify-center px-4 py-10">
    <x-brand class="mb-6 self-center text-slate-900 dark:text-white" :sub="false" />
    @yield('content')
</main>
@endsection
