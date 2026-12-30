@extends('layouts.app')

@section('body')
@php $student = auth('prep')->user(); @endphp
<header class="sticky top-0 z-30 border-b border-slate-200 bg-white/85 backdrop-blur-md dark:border-slate-800 dark:bg-slate-900/85">
    <div class="mx-auto flex h-16 max-w-4xl items-center justify-between gap-3 px-5">
        <a href="{{ route('prep.home') }}"><x-brand :sub="false" class="text-slate-900 dark:text-white" /></a>
        <div class="flex items-center gap-3 text-sm">
            <x-theme-switch />
            @if ($student)
                <span class="hidden text-slate-600 sm:inline dark:text-slate-300">{{ $student->name }}</span>
                <form method="POST" action="{{ route('prep.logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline btn-sm"><x-icon name="logout" class="h-4 w-4" />Sign out</button>
                </form>
            @endif
        </div>
    </div>
</header>

<main id="main" class="mx-auto max-w-4xl px-5 py-8 pb-14">
    @include('partials.flash')

    @yield('content')
</main>
@endsection
