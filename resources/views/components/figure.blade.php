@props(['figure', 'against' => 'the period before'])
{{--
    One figure card: a label, the value, and its change against $against, green when the change is good news and red when it is not.
    $figure is ['key', 'label', 'value', 'change' => ?float, 'unit' => '%'|'pts', 'better' => 'up'|'down'|null] (App\Support\ExamAnalytics).
--}}
@php
    $change = $figure['change'];
    $good = $change !== null && $change != 0 && $figure['better'] !== null ? ($change > 0) === ($figure['better'] === 'up') : null;
@endphp
<div {{ $attributes->merge(['class' => 'panel']) }} data-figure="{{ $figure['key'] }}">
    <p class="text-sm font-medium text-slate-600 dark:text-slate-300">{{ $figure['label'] }}</p>
    <p class="mt-2 flex flex-wrap items-baseline gap-x-2 gap-y-1">
        <span class="text-3xl font-bold leading-none tracking-tight tabular-nums text-slate-900 dark:text-white">{{ $figure['value'] }}</span>
        @if ($change !== null)
            <span class="inline-flex items-center gap-0.5 text-xs font-semibold tabular-nums {{ $good === null ? 'text-slate-500 dark:text-slate-400' : ($good ? 'text-emerald-700 dark:text-emerald-400' : 'text-red-600 dark:text-red-400') }}" title="Against {{ $against }}">
                @if ($change > 0)<x-icon name="arrow-up" class="h-3 w-3" />@elseif ($change < 0)<x-icon name="arrow-down" class="h-3 w-3" />@endif
                {{ ($change > 0 ? '+' : '').rtrim(rtrim(number_format($change, 1), '0'), '.') }}{{ $figure['unit'] === '%' ? '%' : ' pts' }}
                <span class="sr-only">{{ $change > 0 ? 'up' : ($change < 0 ? 'down' : 'no change') }} on {{ $against }}</span>
            </span>
        @endif
    </p>
</div>
