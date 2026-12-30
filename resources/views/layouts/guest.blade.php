@extends('layouts.app')

@section('body')
<div class="grid grid-cols-1 min-h-screen lg:grid-cols-[5fr_6fr]">
    <aside class="omr-field relative hidden flex-col justify-between overflow-hidden p-10 text-white lg:sticky lg:top-0 lg:flex lg:h-screen" aria-hidden="false">
        <x-brand :dark="true" class="relative" />

        <div class="relative max-w-md rounded-2xl bg-white/10 p-7 ring-1 ring-white/15 backdrop-blur-sm">
            @hasSection('aside')
                @yield('aside')
            @else
                <p class="font-display text-3xl font-bold leading-tight tracking-tight">Same questions for everyone in your category. Different order for each {{ \App\Support\OrgType::person() }}.</p>
                <p class="mt-4 text-sm leading-relaxed text-blue-100">The server keeps the clock, so refreshing the page never gives you extra time. Your answers save as you choose them.</p>
            @endif
        </div>

        <p class="relative text-xs text-blue-100">Fair, timed, on screen.</p>
    </aside>

    <main id="main" class="relative flex min-h-screen flex-col justify-center bg-white px-5 py-10 sm:px-10 dark:bg-slate-900">
        <x-theme-switch class="absolute right-4 top-4 sm:right-6 sm:top-6" />
        <div class="mx-auto w-full max-w-md">
            <x-brand class="mb-8 text-slate-900 dark:text-white lg:hidden" />
            @yield('content')
        </div>
    </main>
</div>
@endsection
