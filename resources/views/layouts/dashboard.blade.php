@extends('layouts.app')

@section('body')
<header class="sticky top-0 z-30 border-b border-slate-200 bg-white/85 backdrop-blur-md dark:border-slate-800 dark:bg-slate-900/85">
    <div class="mx-auto flex h-16 max-w-5xl items-center justify-between gap-3 px-5">
        <x-brand :sub="false" class="text-slate-900 dark:text-white" />
        <div class="flex items-center gap-3 text-sm">
            <span class="hidden text-slate-600 sm:inline dark:text-slate-300">@yield('who')</span>
            <x-theme-switch />
            <form method="POST" action="@yield('logout_action')">
                @csrf
                <button type="submit" class="btn btn-outline btn-sm"><x-icon name="logout" class="h-4 w-4" />Sign out</button>
            </form>
        </div>
    </div>
</header>
<main id="main" class="mx-auto max-w-5xl px-5 py-8 pb-14">
    @yield('content')
</main>
@endsection
