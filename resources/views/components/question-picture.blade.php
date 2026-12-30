@props(['src', 'alt' => 'The picture for this question', 'size' => 'lg'])
{{-- A picture on a question or answer, for staff pages. Opens full size in a new tab. See App\Support\QuestionImages. --}}
@php $height = ['sm' => 'max-h-24', 'md' => 'max-h-40', 'lg' => 'max-h-80'][$size] ?? 'max-h-80'; @endphp
@if ($src)
    <a href="{{ $src }}" target="_blank" rel="noopener" {{ $attributes->merge(['class' => 'block w-fit']) }} title="Open the picture full size">
        <img src="{{ $src }}" alt="{{ $alt }}" loading="lazy" class="{{ $height }} w-auto max-w-full rounded-lg border border-slate-200 bg-white object-contain dark:border-slate-700">
    </a>
@endif
