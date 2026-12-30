{{-- The message a redirect left: done (status, with an Undo button when there is an undo) or not done (error). --}}
@if (session('status'))
    <div class="mb-5 flex items-start gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200" role="status"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0 flex-1">{{ session('status') }}</span>
        @if ($undo = session('undo'))
            <form method="POST" action="{{ $undo['url'] }}" class="shrink-0" data-undo>
                @csrf @method($undo['method'])
                @foreach ($undo['fields'] ?? [] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                <button class="font-semibold underline">Undo</button>
            </form>
        @endif
    </div>
@endif
@if (session('error'))
    <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/50 dark:text-red-200" role="alert">{{ session('error') }}</div>
@endif
