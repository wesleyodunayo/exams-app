@props(['dark' => false, 'sub' => true])
{{-- The logo plus the name: the organisation's own (see App\Support\Branding), else the ExamSphere mark and APP_NAME. An organisation's logo sits in a white tile on dark surfaces so it stays readable; the ExamSphere mark is its own tile. --}}
@php
    $branding = \App\Support\Branding::current();
    $size = 'max-h-8 max-w-9';
@endphp
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-3']) }}>
    @if ($branding->hasLogo())
        <span class="grid h-11 w-11 shrink-0 place-items-center rounded-xl {{ $dark ? 'bg-white shadow-sm' : 'dark:bg-white' }}"><img src="{{ $branding->logoUrl() }}" alt="" class="{{ $size }} w-auto"></span>
    @else
        <img src="{{ $branding->logoUrl() }}" alt="" width="256" height="256" class="h-11 w-11 shrink-0 rounded-xl {{ $dark ? 'shadow-md ring-1 ring-white/30' : '' }}">
    @endif
    <span class="leading-none">
        <span class="font-display block text-[1.2rem] font-extrabold tracking-tight">{{ $branding->name() }}</span>
        @if ($sub)<span class="mt-1 block text-xs {{ $dark ? 'text-blue-200' : 'text-slate-600 dark:text-slate-300' }}">Every Exam. One Platform.</span>@endif
    </span>
</span>
