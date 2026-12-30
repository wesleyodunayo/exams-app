@extends('layouts.staff')

@section('title', $batch->name)

@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $unused = $counts->total - $counts->used - $counts->withdrawn;
@endphp

@section('content')
<x-page-head :title="$batch->name" :subtitle="$batch->coverLabel().' · '.$batch->days.' days of access'" :back="route('officer.prep.codes.index')" back-label="Access codes">
    <x-slot:actions>
        <a href="{{ route('officer.prep.codes.download', [$batch, 'format' => 'xlsx']) }}" class="btn btn-primary btn-sm">Download unused codes (Excel)</a>
        <a href="{{ route('officer.prep.codes.download', $batch) }}" class="btn btn-neutral btn-sm">CSV</a>
        <a href="{{ route('officer.prep.codes.download', [$batch, 'all' => 1, 'format' => 'xlsx']) }}" class="btn btn-neutral btn-sm">All codes</a>
    </x-slot:actions>
</x-page-head>

<div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <x-stat label="Codes" :value="$counts->total" />
    <x-stat label="Used" :value="$counts->used" />
    <x-stat label="Unused" :value="$unused" />
    <x-stat label="Withdrawn" :value="(int) $counts->withdrawn" />
</div>

<section class="panel">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm {{ $muted }}">Made {{ $batch->created_at->format('j M Y, g:i A') }}{{ $batch->creator ? ' by '.$batch->creator->name : '' }}. Keep these codes safe: anyone with one can use it.</p>
        @if ($unused > 0)
            <form method="POST" action="{{ route('officer.prep.codes.withdraw', $batch) }}" data-confirm="Stop all {{ $unused }} unused codes in this batch from working? Codes already used keep working. This cannot be undone.">
                @csrf
                <button class="btn btn-outline btn-sm">Withdraw unused codes</button>
            </form>
        @endif
    </div>
    <div class="overflow-x-auto">
        <table class="ledger w-full text-left text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                    <th class="py-2 pr-2">Code</th><th class="px-2 py-2">State</th><th class="px-2 py-2">Student</th><th class="px-2 py-2">First used</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($codes as $code)
                @php $state = $code->state(); @endphp
                <tr class="border-b border-slate-200 dark:border-slate-700">
                    <td class="py-2 pr-2 font-mono tracking-wider">{{ $code->code }}</td>
                    <td class="px-2 py-2"><span class="chip {{ ['used' => 'chip-good', 'withdrawn' => 'chip-muted', 'unused' => 'chip-info'][$state] }}">{{ ucfirst($state) }}</span></td>
                    <td class="px-2 py-2">@if ($code->student)<a href="{{ route('officer.prep.students.show', $code->student) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">{{ $code->student->name }}</a>@endif</td>
                    <td class="px-2 py-2">{{ $code->used_at?->format('j M Y') ?? '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $codes->links() }}</div>
</section>
@endsection
