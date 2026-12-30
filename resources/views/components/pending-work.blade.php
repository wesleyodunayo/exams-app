@props(['items'])
{{-- The bell: what is waiting for the signed-in person, each linking to where it is done. A <details> element, so it works without script. --}}
@php $dots = ['bad' => 'bg-red-600', 'warn' => 'bg-marker-400', 'info' => 'bg-blue-600']; @endphp
<details class="group relative" data-pending-work>
    <summary class="relative grid h-10 w-10 cursor-pointer list-none place-items-center rounded-lg text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 [&::-webkit-details-marker]:hidden">
        <x-icon name="bell" />
        <span class="sr-only">{{ $items === [] ? 'Notifications: nothing is waiting for you' : 'Notifications: '.count($items).' waiting for you' }}</span>
        @if ($items !== [])
            <span class="absolute right-0.5 top-0.5 grid h-5 min-w-5 place-items-center rounded-full bg-marker-400 px-1 text-xs font-bold text-slate-900" aria-hidden="true" data-pending-count>{{ count($items) }}</span>
        @endif
    </summary>
    <div class="fixed inset-x-4 top-16 z-40 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-2 sm:w-96 dark:border-slate-700 dark:bg-slate-800">
        <p class="border-b border-slate-200 px-4 py-2.5 text-sm font-semibold dark:border-slate-700">Waiting for you</p>
        @if ($items === [])
            <p class="px-4 py-4 text-sm text-slate-600 dark:text-slate-300">Nothing is waiting for you.</p>
        @else
            <ul class="max-h-[70vh] overflow-y-auto">
                @foreach ($items as $item)
                    <li class="border-t border-slate-200 first:border-t-0 dark:border-slate-700">
                        <a href="{{ $item['route'] }}" class="flex items-start gap-3 px-4 py-3 text-sm hover:bg-slate-50 dark:hover:bg-slate-700">
                            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $dots[$item['tone']] }}" aria-hidden="true"></span>
                            <span class="min-w-0">
                                <span class="block font-semibold">{{ $item['text'] }}</span>
                                @if ($item['detail'])<span class="block text-slate-600 dark:text-slate-300">{{ $item['detail'] }}</span>@endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</details>
