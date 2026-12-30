{{-- Shown once, on the first page after signing in: what is waiting for the person. The bell keeps it afterwards. --}}
<section class="mb-5 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100" role="status" data-pending-after-sign-in>
    <p class="flex items-center gap-2 font-semibold"><x-icon name="bell" class="h-4 w-4 shrink-0" />Waiting for you</p>
    <ul class="mt-1.5 space-y-1">
        @foreach (array_slice($pendingWork, 0, 5) as $item)
            <li><a href="{{ $item['route'] }}" class="underline">{{ $item['text'] }}</a></li>
        @endforeach
    </ul>
    @if (count($pendingWork) > 5)
        <p class="mt-1.5">{{ count($pendingWork) - 5 }} more under the bell at the top of the page.</p>
    @endif
</section>
