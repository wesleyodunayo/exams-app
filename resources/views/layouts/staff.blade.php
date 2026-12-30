@extends('layouts.app')

@php
    $staff = auth()->user();
    $isSuperAdmin = $staff->hasStaffRole(\App\Enums\StaffRole::SuperAdmin);
    $icons = \App\Enums\StaffRole::ICONS;
    $pendingWork = (new \App\Support\StaffDashboard($staff))->pending();
    $justSignedIn = session()->pull('just_signed_in', false);
@endphp

@section('body')
<div class="min-h-screen lg:pl-64">
    <aside id="rail" class="fixed inset-y-0 left-0 z-40 hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex dark:border-slate-800 dark:bg-slate-900 max-lg:w-full max-lg:max-w-xs max-lg:overflow-y-auto max-lg:overscroll-contain max-lg:shadow-xl [&.open]:flex">
        <div class="flex h-16 shrink-0 items-center justify-between gap-2 px-5">
            <a href="{{ route('staff.dashboard') }}" class="min-w-0"><x-brand :sub="false" class="text-slate-900 dark:text-white" /></a>
            <button type="button" data-rail-close class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 lg:hidden dark:hover:bg-slate-800"><x-icon name="menu" /><span class="sr-only">Close the menu</span></button>
        </div>

        <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 py-3" aria-label="Main">
            @foreach (\App\Support\StaffMenu::links($staff) as [$label, $route, $pattern])
                <a href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif class="nav-link">
                    <x-icon :name="$icons[$route] ?? 'grid'" class="h-5 w-5 shrink-0" />
                    {{ $label }}
                    @if ($route === 'appeals.index' && ($waiting = \App\Models\Appeal::waitingCount()) > 0)
                        <span class="ml-auto rounded-full bg-marker-400 px-2 py-0.5 text-xs font-bold text-slate-900" title="{{ $waiting }} waiting"><span class="sr-only">{{ $waiting }} waiting</span><span aria-hidden="true">{{ $waiting }}</span></span>
                    @endif
                </a>
            @endforeach
        </nav>

        <div class="border-t border-slate-200 px-5 py-4 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
            {{ \App\Support\Branding::current()->name() }}
        </div>
    </aside>

    {{-- Top bar: the menu button on small screens, then the theme and the signed-in person --}}
    <header class="sticky top-0 z-30 flex h-16 items-center justify-between gap-3 border-b border-slate-200 bg-white/85 px-4 backdrop-blur-md sm:px-6 lg:px-10 dark:border-slate-800 dark:bg-slate-900/85">
        <div class="flex min-w-0 items-center gap-2">
            <button type="button" id="rail-toggle" aria-expanded="false" aria-controls="rail" class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 lg:hidden dark:text-slate-300 dark:hover:bg-slate-800">
                <x-icon name="menu" /><span class="sr-only">Menu</span>
            </button>
            <a href="{{ route('staff.dashboard') }}" class="lg:hidden"><x-brand :sub="false" class="text-slate-900 dark:text-white [&_.font-display]:hidden sm:[&_.font-display]:block" /></a>
        </div>
        <div class="flex items-center gap-2 sm:gap-3">
            <x-pending-work :items="$pendingWork" />
            <x-theme-switch />
            <x-user-menu :name="$staff->name" :role="$staff->roleLabel()" :logout="route('logout')" :password="route('account.password.edit')" />
        </div>
    </header>

    <main id="main" class="mx-auto max-w-7xl px-4 py-8 pb-14 sm:px-6 lg:px-10">
        @include('partials.flash')
        @if ($justSignedIn && $pendingWork !== [])
            @include('partials.pending-after-sign-in')
        @endif

        @yield('content')
    </main>
</div>

<script>
    const rail = document.getElementById('rail'), toggle = document.getElementById('rail-toggle');
    const scrim = document.createElement('div');
    scrim.className = 'fixed inset-0 z-30 hidden bg-slate-900/50 lg:hidden';
    document.body.appendChild(scrim);

    function setMenu(open) {
        rail.classList.toggle('hidden', !open);
        rail.classList.toggle('open', open);
        scrim.classList.toggle('hidden', !open);
        toggle.setAttribute('aria-expanded', open);
        document.body.classList.toggle('overflow-hidden', open);
    }

    toggle.addEventListener('click', () => setMenu(rail.classList.contains('hidden')));
    rail.querySelector('[data-rail-close]').addEventListener('click', () => setMenu(false));
    scrim.addEventListener('click', () => setMenu(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setMenu(false); });
</script>
@endsection
