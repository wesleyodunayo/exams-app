@props(['size' => 'md'])
{{-- The logo above the name, for slips, printouts and error pages: the organisation's own (see App\Support\Branding), else the ExamSphere mark and APP_NAME. --}}
@php
    $branding = \App\Support\Branding::current();
    $emblem = ['sm' => 'h-9', 'md' => 'h-12', 'lg' => 'h-20'][$size] ?? 'h-12';
    $name = ['sm' => 'text-lg', 'md' => 'text-2xl', 'lg' => 'text-4xl'][$size] ?? 'text-2xl';
@endphp
<div {{ $attributes->merge(['class' => 'flex flex-col items-center text-center']) }}>
    <img src="{{ $branding->logoUrl() }}" alt="" @unless ($branding->hasLogo()) width="256" height="256" @endunless class="{{ $emblem }} w-auto max-w-[16rem] object-contain">
    <span class="font-display mt-1 font-extrabold leading-none tracking-tight text-slate-900 dark:text-slate-100 {{ $name }}">{{ $branding->name() }}</span>
    <span class="mt-1 text-xs uppercase tracking-widest text-slate-500 dark:text-slate-400">Every Exam. One Platform.</span>
</div>
