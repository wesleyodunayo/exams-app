@extends('layouts.staff')

@section('title', 'Question analysis')

@php
    $card = 'panel';
    $muted = 'text-slate-500 dark:text-slate-400';
    $tellsApart = $analytics ? collect($analytics['questions'])->pluck('discrimination')->filter(fn ($d) => $d !== null) : collect();
@endphp

@section('content')
<x-page-head :back="route('results.exams.show', $exam)" :back-label="$exam->title" title="Question analysis" :subtitle="\App\Support\OrgType::caption('analysis')" />

@if ($rows->isNotEmpty())
    <div class="mb-6 grid grid-cols-2 gap-3 {{ $tellsApart->isNotEmpty() ? 'lg:grid-cols-5' : 'lg:grid-cols-4' }}" data-analysis-figures>
        <x-stat label="Questions asked" :value="$figures['questions']" />
        <x-stat label="Very hard" :value="$figures['hard']" sub="under 30% right" />
        <x-stat label="Very easy" :value="$figures['easy']" sub="over 95% right" />
        <x-stat label="Often run out of time" :value="$figures['timed_out']" sub="20% or more timed out" />
        @if ($tellsApart->isNotEmpty())
            <x-stat label="Weak at telling apart" :value="$tellsApart->filter(fn ($d) => $d < 0.2)->count()" sub="top and bottom groups score alike" />
        @endif
    </div>

    @if ($analytics)
        <p class="mb-6 text-sm {{ $muted }}" data-analytics-note>
            @if ($analytics['grouped'])
                <b class="text-slate-700 dark:text-slate-200">Tells apart</b> compares the top 27% of {{ \App\Support\OrgType::people() }} by total score with the bottom 27%: the share of the top group who got a question right, less the share of the bottom group. 0.3 or more is good. Below 0, weaker {{ \App\Support\OrgType::people() }} did better, which often means a wrong answer key. Open <b class="text-slate-700 dark:text-slate-200">Answer choices</b> under a question to see how often each answer was chosen.
            @else
                How well each question tells stronger and weaker {{ \App\Support\OrgType::people() }} apart shows from {{ \App\Support\QuestionAnalytics::FEWEST_CANDIDATES }} {{ \App\Support\OrgType::people() }}. Open <b class="text-slate-700 dark:text-slate-200">Answer choices</b> under a question to see how often each answer was chosen.
            @endif
        </p>
    @endif

    <div class="mb-6 grid grid-cols-1 gap-5 lg:grid-cols-2" data-analysis-charts>
        <x-chart-card key="difficulty" title="How hard the questions were" :subtitle="\App\Support\OrgType::caption('analysis_difficulty')" :chart="$charts['difficulty']" />
        <x-chart-card key="answers" title="Answers by section" :subtitle="\App\Support\OrgType::caption('analysis_answers')" :chart="$charts['answers']" />
    </div>
@endif

<section class="{{ $card }}">
    @if ($rows->isEmpty())
        <p class="text-sm {{ $muted }}">No submitted attempts yet.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Question</th><th class="hidden px-2 py-2 md:table-cell">Section</th><th class="hidden px-2 py-2 text-right md:table-cell">Asked</th><th class="px-2 py-2 text-right">Correct</th><th class="hidden px-2 py-2 text-right md:table-cell">Blank</th><th class="hidden px-2 py-2 text-right md:table-cell">Timed out</th>@if ($analytics)<th class="px-2 py-2 text-right">Tells apart</th>@endif<th class="hidden px-2 py-2 md:table-cell">Note</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($rows as $r)
                    @php
                        $item = $analytics['questions'][$r['question']->id] ?? null;
                        $verdict = \App\Support\QuestionAnalytics::verdict($item['discrimination'] ?? null);
                    @endphp
                    <tr class="border-b border-slate-200 align-top dark:border-slate-700">
                        <td class="py-2.5 pr-2"><a href="{{ route('bank.questions.show', $r['question']) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">{{ \Illuminate\Support\Str::limit($r['question']->stem, 110) }}</a><div class="text-xs {{ $muted }}">{{ $r['question']->topic->name }}</div><div class="mt-1 text-xs text-slate-500 md:hidden dark:text-slate-400">{{ $r['section']?->title }} · asked {{ $r['total'] }} · blank {{ $r['unansweredPct'] }}% · timed out {{ $r['timedOutPct'] }}%@if ($r['correctPct'] < 30) · <span class="text-red-700 dark:text-red-400">Very hard. Check the answer key.</span>@elseif ($r['correctPct'] > 95) · <span class="text-amber-700 dark:text-amber-400">Very easy.</span>@elseif ($r['timedOutPct'] >= 20) · <span class="text-amber-700 dark:text-amber-400">Often runs out of time.</span>@endif</div>
                            @if ($item && $item['options'] !== [])
                                <details class="mt-2" data-answer-choices>
                                    <summary class="cursor-pointer text-xs font-semibold text-blue-700 dark:text-blue-400">Answer choices</summary>
                                    <table class="mt-2 w-full text-xs">
                                        <thead><tr class="{{ $muted }}"><th class="py-1 pr-2 text-left font-semibold">Answer</th><th class="px-2 py-1 text-right font-semibold">Chosen</th>@if ($analytics['grouped'])<th class="px-2 py-1 text-right font-semibold">Top group</th><th class="px-2 py-1 text-right font-semibold">Bottom group</th>@endif</tr></thead>
                                        <tbody>
                                        @foreach ($item['options'] as $option)
                                            <tr class="border-t border-slate-100 align-top dark:border-slate-700/60">
                                                <td class="py-1 pr-2">
                                                    @if ($option['is_correct'])<b class="text-emerald-700 dark:text-emerald-400">Right answer:</b>@endif
                                                    {{ \Illuminate\Support\Str::limit($option['body'], 90) }}
                                                    @if ($option['note'])<div class="text-amber-700 dark:text-amber-400">{{ $option['note'] }}</div>@endif
                                                </td>
                                                <td class="px-2 py-1 text-right tabular-nums">{{ $option['chosenPct'] }}%</td>
                                                @if ($analytics['grouped'])
                                                    <td class="px-2 py-1 text-right tabular-nums">{{ $option['upperPct'] === null ? '–' : $option['upperPct'].'%' }}</td>
                                                    <td class="px-2 py-1 text-right tabular-nums">{{ $option['lowerPct'] === null ? '–' : $option['lowerPct'].'%' }}</td>
                                                @endif
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    </table>
                                </details>
                            @endif
                        </td>
                        <td class="hidden px-2 py-2.5 md:table-cell">{{ $r['section']?->title }}</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['total'] }}</td>
                        <td class="px-2 py-2.5 text-right font-bold tabular-nums {{ $r['correctPct'] < 30 ? 'text-red-700 dark:text-red-400' : ($r['correctPct'] > 95 ? 'text-amber-700 dark:text-amber-400' : '') }}">{{ $r['correctPct'] }}%</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['unansweredPct'] }}%</td>
                        <td class="hidden px-2 py-2.5 text-right tabular-nums md:table-cell">{{ $r['timedOutPct'] }}%</td>
                        @if ($analytics)
                            <td class="px-2 py-2.5 text-right tabular-nums" data-tells-apart>
                                @if ($verdict)
                                    <span class="font-bold {{ $verdict === 'Check the key' ? 'text-red-700 dark:text-red-400' : ($verdict === 'Weak' ? 'text-amber-700 dark:text-amber-400' : '') }}">{{ number_format($item['discrimination'], 2) }}</span>
                                    <div class="text-xs {{ $muted }}">{{ $verdict }}</div>
                                @else
                                    <span class="{{ $muted }}">–</span>
                                @endif
                            </td>
                        @endif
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
