@extends('layouts.staff')

@section('title', 'Question analysis')

@php
    $card = 'panel';
    $muted = 'text-slate-500 dark:text-slate-400';
@endphp

@section('content')
<x-page-head :back="route('results.exams.show', $exam)" :back-label="$exam->title" title="Question analysis" subtitle="How each question performed, hardest first. Very low scores can mean a wrong answer key or a badly worded question. Very high scores may mean it is too easy to tell candidates apart." />

<section class="{{ $card }}">
    @if ($rows->isEmpty())
        <p class="text-sm {{ $muted }}">No submitted attempts yet.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Question</th><th class="hidden px-2 py-2 md:table-cell">Section</th><th class="hidden px-2 py-2 text-right md:table-cell">Asked</th><th class="px-2 py-2 text-right">Correct</th><th class="hidden px-2 py-2 text-right md:table-cell">Blank</th><th class="hidden px-2 py-2 text-right md:table-cell">Timed out</th><th class="hidden px-2 py-2 md:table-cell">Note</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($rows as $r)
                    <tr class="border-b border-slate-200 align-top dark:border-slate-700">
                        <td class="py-2.5 pr-2"><a href="{{ route('bank.questions.show', $r['question']) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">{{ \Illuminate\Support\Str::limit($r['question']->stem, 110) }}</a><div class="text-xs {{ $muted }}">{{ $r['question']->topic->name }}</div><div class="mt-1 text-xs text-slate-500 md:hidden dark:text-slate-400">{{ $r['section']?->title }} · asked {{ $r['total'] }} · blank {{ $r['unansweredPct'] }}% · timed out {{ $r['timedOutPct'] }}%@if ($r['correctPct'] < 30) · <span class="text-red-700 dark:text-red-400">Very hard. Check the answer key.</span>@elseif ($r['correctPct'] > 95) · <span class="text-amber-700 dark:text-amber-400">Very easy.</span>@elseif ($r['timedOutPct'] >= 20) · <span class="text-amber-700 dark:text-amber-400">Often runs out of time.</span>@endif</div></td>
                        <td class="hidden px-2 py-2.5 md:table-cell">{{ $r['section']?->title }}</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['total'] }}</td>
                        <td class="px-2 py-2.5 text-right font-bold tabular-nums {{ $r['correctPct'] < 30 ? 'text-red-700 dark:text-red-400' : ($r['correctPct'] > 95 ? 'text-amber-700 dark:text-amber-400' : '') }}">{{ $r['correctPct'] }}%</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['unansweredPct'] }}%</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['timedOutPct'] }}%</td>
                        <td class="hidden px-2 py-2.5 text-xs md:table-cell">
                            @if ($r['correctPct'] < 30)<span class="text-red-700 dark:text-red-400">Very hard. Check the answer key.</span>
                            @elseif ($r['correctPct'] > 95)<span class="text-amber-700 dark:text-amber-400">Very easy.</span>
                            @elseif ($r['timedOutPct'] >= 20)<span class="text-amber-700 dark:text-amber-400">Often runs out of time.</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection
