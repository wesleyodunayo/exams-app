@props(['name', 'role' => null, 'logout', 'password' => null])
{{-- The signed-in person: their name, and a small menu with the password page and signing out. A <details> element, so it works without script. --}}
<details class="group relative" data-user-menu>
    <summary class="flex cursor-pointer list-none items-center gap-2.5 rounded-lg py-1 pl-1 pr-2 hover:bg-slate-100 dark:hover:bg-slate-800 [&::-webkit-details-marker]:hidden">
        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-blue-100 text-xs font-bold text-blue-800 dark:bg-blue-500/20 dark:text-blue-200" aria-hidden="true">{{ \Illuminate\Support\Str::of($name)->explode(' ')->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('') }}</span>
        <span class="hidden min-w-0 text-left leading-tight sm:block">
            <span class="block max-w-40 truncate text-sm font-semibold text-slate-900 dark:text-white">{{ $name }}</span>
            @if ($role)<span class="block max-w-40 truncate text-xs text-slate-500 dark:text-slate-400">{{ $role }}</span>@endif
        </span>
        <x-icon name="chevron-down" class="h-4 w-4 text-slate-400 transition-transform group-open:rotate-180" />
    </summary>
    <div class="absolute right-0 z-40 mt-2 w-56 overflow-hidden rounded-xl border border-slate-200 bg-white py-1 shadow-lg dark:border-slate-700 dark:bg-slate-800">
        <div class="border-b border-slate-200 px-4 py-2.5 sm:hidden dark:border-slate-700">
            <p class="truncate text-sm font-semibold">{{ $name }}</p>
            @if ($role)<p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ $role }}</p>@endif
        </div>
        {{ $slot }}
        @if ($password)
            <a href="{{ $password }}" class="flex items-center gap-2.5 px-4 py-2 text-sm hover:bg-slate-50 dark:hover:bg-slate-700"><x-icon name="key" class="h-4 w-4 text-slate-400" />Password</a>
        @endif
        <form method="POST" action="{{ $logout }}">
            @csrf
            <button type="submit" class="flex w-full items-center gap-2.5 px-4 py-2 text-left text-sm hover:bg-slate-50 dark:hover:bg-slate-700"><x-icon name="logout" class="h-4 w-4 text-slate-400" />Sign out</button>
        </form>
    </div>
</details>
