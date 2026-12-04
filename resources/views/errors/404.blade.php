@extends('errors::layout')

@php
    // A 404 raised with a reason (a missing file, a slip not ready yet) says so; anything else gets the general text
    $text = trim((string) ($exception?->getMessage() ?? ''));
    $generic = $text === '' || str_starts_with($text, 'No query results') || str_contains($text, 'could not be found');
@endphp

@section('code', '404')
@section('heading', 'We can’t find that page')
@section('message')
<p>{{ $generic ? 'The link may be old or mistyped. Nothing has been lost.' : $text }}</p>
@endsection
@section('actions')
<a href="{{ url('/') }}" class="inline-flex items-center rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white hover:bg-blue-800">Go to the start page</a>
@endsection
