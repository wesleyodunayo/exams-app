@props(['key', 'title', 'subtitle' => null, 'chart'])
{{-- A chart in a panel with its title. $chart is what x-chart takes, as an array (see App\Support\ExamAnalytics for examples). --}}
<section {{ $attributes->merge(['class' => 'panel']) }} data-chart-card="{{ $key }}">
    <h2 class="text-base font-semibold text-slate-900 dark:text-white">{{ $title }}</h2>
    @if ($subtitle)<p class="text-sm text-slate-600 dark:text-slate-300">{{ $subtitle }}</p>@endif
    <x-chart class="mt-4" :label="$chart['label']" :labels="$chart['labels']" :series="$chart['series']" :type="$chart['type']"
             :unit="$chart['unit'] ?? ''" :max="$chart['max'] ?? null" :stacked="$chart['stacked'] ?? false" :slant="$chart['slant'] ?? false"
             :centre="$chart['centre'] ?? null" :empty="$chart['empty'] ?? 'Nothing to show yet.'" :height="$chart['height'] ?? ($chart['type'] === 'doughnut' ? 200 : 240)" />
</section>
