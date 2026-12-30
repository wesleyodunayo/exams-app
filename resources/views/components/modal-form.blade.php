{{--
    A form in a pop-up box (resources/js/modal.js). Open it with any button that has
    data-modal-open="{id}". It opens again by itself when its form comes back with errors.
--}}
@props(['id', 'title', 'open' => null, 'wide' => false])
@php $open ??= old('_modal') === $id; @endphp
<dialog id="{{ $id }}" {{ $attributes->class(['modal-dialog', 'max-w-2xl' => $wide, 'max-w-lg' => ! $wide]) }} aria-labelledby="{{ $id }}-title" data-modal @if ($open) data-modal-start-open @endif>
    <div class="sticky top-0 z-10 flex items-center justify-between gap-4 border-b border-slate-200 bg-white px-6 py-4 dark:border-slate-700 dark:bg-slate-800">
        <h2 id="{{ $id }}-title" class="text-lg font-semibold">{{ $title }}</h2>
        <button type="button" class="grid h-8 w-8 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-700 dark:hover:text-white" data-modal-close aria-label="Close">
            <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
        </button>
    </div>
    <div class="px-6 pb-6 pt-3">
        {{ $slot }}
    </div>
</dialog>
