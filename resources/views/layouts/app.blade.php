<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ \App\Support\Branding::current()->colour() ?? \App\Support\Branding::STANDARD_COLOUR }}">
    <title>@yield('title', 'Exams') · {{ \App\Support\Branding::current()->name() }}</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    @include('partials.theme-head')
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- The organisation's colour, built from a checked #rrggbb value only --}}
    @if ($brandCss = \App\Support\Branding::current()->themeCss())<style>{!! $brandCss !!}</style>@endif
</head>
<body class="min-h-full bg-slate-50 text-slate-800 antialiased dark:bg-slate-900 dark:text-slate-100">
    <a href="#main" class="sr-only rounded-lg bg-white px-4 py-2 font-semibold text-blue-700 focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-50">Skip to content</a>
    @yield('body')
</body>
</html>
