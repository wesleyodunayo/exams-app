@props([
    'label',
    'labels' => [],
    'series' => [],
    'type' => 'bar',
    'unit' => '',
    'max' => null,
    'stacked' => false,
    'slant' => false,
    'centre' => null,
    'height' => 260,
    'empty' => 'Nothing to show yet.',
])
{{--
    A chart drawn by resources/js/charts.js. $series is a list of ['label' => ..., 'data' => [...], 'colour' => ...]; each data list
    lines up with $labels. A colour is a slot 1..6 or 'good', 'warn', 'bad', 'muted', or a list of those, one per bar (or ring segment).
    A doughnut ($type) has its key under it, with each part's count and share. Under every chart, the same figures as a table,
    for screen readers, print and anyone who prefers numbers.
--}}
@php
    $series = array_values($series);
    $labels = array_values($labels);
    $hasData = collect($series)->contains(fn (array $s) => collect($s['data'])->contains(fn ($v) => (float) $v != 0));
    $spec = ['type' => $type, 'labels' => $labels, 'unit' => $unit, 'max' => $max, 'stacked' => $stacked, 'slant' => $slant, 'centre' => $centre,
        'series' => array_map(fn (array $s) => ['label' => $s['label'], 'data' => array_values($s['data']), 'colour' => $s['colour'] ?? null], $series)];
    $show = fn ($v) => (is_float($v) ? rtrim(rtrim(number_format($v, 1), '0'), '.') : number_format((int) $v)).($unit === '%' ? '%' : '');
    $ring = $type === 'doughnut';
@endphp
<figure {{ $attributes->merge(['class' => 'min-w-0']) }} data-chart-figure>
    @if ($hasData)
        @if ($ring)
            @php
                $values = array_map('intval', array_values($series[0]['data']));
                $total = max(1, array_sum($values));
                $colours = (array) ($series[0]['colour'] ?? []);
            @endphp
            <div class="flex flex-col items-center gap-4">
                <div class="chart-box shrink-0" style="height: {{ (int) $height }}px; width: {{ (int) $height }}px">
                    <canvas role="img" aria-label="{{ $label }}" data-chart="{{ json_encode($spec) }}"></canvas>
                </div>
                {{-- The key, under the ring: each part's name, then its count and share --}}
                <ul class="grid w-full grid-cols-2 gap-x-4 gap-y-2 border-t border-slate-200 pt-4 sm:grid-cols-3 dark:border-slate-700" data-chart-key>
                    @foreach ($labels as $i => $part)
                        <li class="flex min-w-0 items-start gap-2 text-sm">
                            <span class="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full" style="background: var(--chart-{{ $colours[$i] ?? $i + 1 }})" aria-hidden="true"></span>
                            <span class="min-w-0">
                                <span class="block font-medium leading-snug text-slate-800 dark:text-slate-100">{{ $part }}</span>
                                <span class="block text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ number_format($values[$i] ?? 0) }} · {{ round(($values[$i] ?? 0) / $total * 100) }}%</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @else
            <div class="chart-box" style="height: {{ (int) $height }}px">
                <canvas role="img" aria-label="{{ $label }}" data-chart="{{ json_encode($spec) }}"></canvas>
            </div>
        @endif
        <details class="chart-table">
            <summary><x-icon name="table" class="h-3.5 w-3.5" />Show as a table</summary>
            <table>
                <thead><tr><th scope="col"><span class="sr-only">{{ $label }}</span></th>@foreach ($series as $s)<th scope="col">{{ $s['label'] }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($labels as $i => $rowLabel)
                        <tr><th scope="row" class="font-normal">{{ $rowLabel }}</th>@foreach ($series as $s)<td>{{ $show(array_values($s['data'])[$i] ?? 0) }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        </details>
    @else
        <div class="grid place-items-center rounded-lg border border-dashed border-slate-300 text-center text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400" style="height: {{ (int) $height }}px">
            <span class="flex flex-col items-center gap-2"><x-icon name="chart" class="h-6 w-6 text-slate-400" />{{ $empty }}</span>
        </div>
    @endif
</figure>
