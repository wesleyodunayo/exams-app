@extends('layouts.dashboard')

@section('title', 'Dashboard')

@php
    $cand = $registration->candidate;
    $isStaff = $registration->candidate_type === 'staff';
    $initials = \Illuminate\Support\Str::of($cand->full_name)->explode(' ')->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('');
    $passValue = rtrim(rtrim(number_format((float) $exam->pass_mark, 2), '0'), '.');
    $passLabel = $exam->pass_mark_type === 'percentage' ? $passValue.'%' : $passValue.' marks';
    $duration = \Carbon\CarbonInterval::seconds($totals['seconds'])->cascade()->forHumans(['short' => true, 'parts' => 2]);
    $session = $registration->examSession;
    $card = 'panel';
    $row = 'flex justify-between gap-3 border-b border-slate-200 py-2 text-sm last:border-0 dark:border-slate-700';
@endphp

@section('logout_action', route('candidate.logout'))
@section('who', $cand->full_name)

@section('content')
@if (session('notice'))
    <div class="mb-5 rounded-lg border border-blue-300 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-700 dark:bg-blue-950 dark:text-blue-100" role="status">{{ session('notice') }}</div>
@endif

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">

        <section class="{{ $card }}">
            <span class="inline-block rounded-full border border-emerald-600 px-3 py-0.5 text-sm font-semibold text-emerald-700 dark:border-emerald-400 dark:text-emerald-400">{{ $attempt ? 'Exam in progress' : 'Ready to begin' }}</span>
            <h1 class="mt-2.5 text-2xl font-bold">{{ $exam->title }}</h1>
            <p class="text-sm text-slate-500 dark:text-slate-400">Read the overview and the rules below, then start when you are ready.</p>

            <div class="mt-4 grid grid-cols-3 gap-3">
                <div class="rounded-xl bg-blue-50 px-3 py-2.5 dark:bg-slate-700"><b class="font-display block text-3xl font-bold leading-tight">{{ $totals['questions'] }}</b><span class="text-xs text-slate-500 dark:text-slate-400">Questions</span></div>
                <div class="rounded-xl bg-blue-50 px-3 py-2.5 dark:bg-slate-700"><b class="font-display block text-3xl font-bold leading-tight">{{ $duration ?: '–' }}</b><span class="text-xs text-slate-500 dark:text-slate-400">Total time</span></div>
                <div class="rounded-xl bg-blue-50 px-3 py-2.5 dark:bg-slate-700"><b class="font-display block text-3xl font-bold leading-tight">{{ $passLabel }}</b><span class="text-xs text-slate-500 dark:text-slate-400">Pass mark</span></div>
            </div>
            @if ($multiplier > 1)
                <p class="mt-3 text-sm text-slate-500 dark:text-slate-400">Your timers include extra time (×{{ rtrim(rtrim(number_format($multiplier, 2), '0'), '.') }}).</p>
            @endif
        </section>

        <section class="{{ $card }}">
            <h2 class="mb-3 text-lg font-semibold">Exam overview</h2>
            @if ($sections->isEmpty())
                <p class="text-sm text-slate-500 dark:text-slate-400">The sections for this exam have not been set up yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="ledger w-full text-left text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                                <th class="py-2 pr-2">Section</th><th class="px-2 py-2 text-right">Questions</th>@unless ($exam->isWholeExamTimed())<th class="px-2 py-2 text-right">Time per question</th>@endunless<th class="py-2 pl-2 text-right">Marks</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach ($sections as $s)
                            @php $secs = (int) round($s->seconds_per_question * $multiplier); @endphp
                            <tr class="border-b border-slate-200 dark:border-slate-700">
                                <td class="py-2.5 pr-2">{{ $loop->iteration }}. {{ $s->title }}</td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ $s->question_count }}</td>
                                @unless ($exam->isWholeExamTimed())<td class="px-2 py-2.5 text-right tabular-nums">{{ $secs }} sec</td>@endunless
                                <td class="py-2.5 pl-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($s->question_count * $s->marks_per_question, 2), '0'), '.') }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="font-bold">
                                <td class="py-2.5 pr-2">Total</td><td class="px-2 py-2.5 text-right tabular-nums">{{ $totals['questions'] }}</td>@unless ($exam->isWholeExamTimed())<td></td>@endunless
                                <td class="py-2.5 pl-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($totals['marks'], 2), '0'), '.') }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        <section class="{{ $card }}">
            <h2 class="mb-3 text-lg font-semibold">Rules</h2>
            <ul class="mb-4 list-disc space-y-1.5 pl-5">
                @if ($exam->allowsMovingFreely())
                    <li>You will see <b>one question at a time</b>. You can go back to any question, change your answer, and flag questions to look at again.</li>
                    <li>You have <b>{{ $duration }}</b> for the whole exam. When it runs out, the exam is submitted with the answers you have chosen.</li>
                @elseif ($exam->isWholeExamTimed())
                    <li>You will see <b>one question at a time</b> and cannot go back to an earlier question.</li>
                    <li>You have <b>{{ $duration }}</b> for the whole exam. When it runs out, the exam is submitted with the answers you have chosen.</li>
                @else
                    <li>You will see <b>one question at a time</b> and cannot go back to an earlier question.</li>
                    <li>Each question has its own timer. When it runs out, your selection is saved and the next question appears.</li>
                @endif
                @if ($exam->shuffle_questions || $exam->shuffle_options)
                    <li>{{ $exam->shuffle_questions && $exam->shuffle_options ? 'Questions and options appear' : ($exam->shuffle_questions ? 'Questions appear' : 'Answer options appear') }} in a different order for each {{ \App\Support\OrgType::person() }}.</li>
                @endif
                <li>Your answers are saved as you go. If you are disconnected, sign in again and you will continue where you stopped.</li>
                @php $tabRule = \App\Services\TabAwayService::currentRule(); @endphp
                @if ($tabRule && $tabRule['marks_each'] > 0 && $tabRule['cap'] > 0)
                    <li>
                        <b>Stay on the exam tab.</b> Leaving it is recorded and timed. If you are away for more than <b>{{ $tabRule['allowed_seconds'] }} seconds</b> at a time,
                        it counts against you. @if ($tabRule['free_absences'] > 0)The first {{ $tabRule['free_absences'] }} {{ $tabRule['free_absences'] === 1 ? 'time is' : 'times are' }} forgiven. After that, @else Each time, @endif
                        you lose {{ $tabRule['marks_each'] }} mark{{ $tabRule['marks_each'] === 1 ? '' : 's' }}, up to {{ $tabRule['cap'] }} marks in total. Your score can never go below zero.
                    </li>
                @else
                    <li>Leaving the exam tab is recorded and flagged for review.</li>
                @endif
                @if (\App\Support\SoundClips::takenFor($exam))
                    <li data-microphone-rule><b>Your microphone listens throughout the exam.</b> Nothing is recorded while it is quiet. If there is talking or noise, a short clip is kept for the invigilators to check. Your browser will ask to use the microphone. If you have none, or say no, you can still write the exam; this is noted. Clips are kept for {{ \App\Support\SoundClips::KEEP_DAYS }} days, then deleted.</li>
                @endif
                @if (\App\Support\Snapshots::takenFor($exam))
                    <li data-camera-rule><b>Your camera takes photos of you</b> when you start, now and then during the exam, and when you come back to the exam tab, so the invigilators can check it is you. Your browser will ask to use the camera. If you have no camera, or say no, you can still write the exam; this is noted. The photos are kept for {{ \App\Support\Snapshots::KEEP_DAYS }} days, then deleted.</li>
                @endif
                <li>The exam fills the screen once you start answering. Leaving full screen is recorded for review, and the question stays covered until you go back.</li>
                <li>Do not communicate with other {{ \App\Support\OrgType::people() }}. Raise your hand if you need an invigilator.</li>
            </ul>

            @if (! $paperReady)
                <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">The paper for your sitting is not ready yet. Please tell the invigilator.</div>
            @else
                <form method="POST" action="{{ route('candidate.begin') }}">
                    @csrf
                    @unless ($attempt)
                        <label class="flex items-start gap-2.5">
                            <input type="checkbox" name="agree" value="1" id="agree" class="mt-1 h-5 w-5 accent-blue-700">
                            <span>I have read the rules and I am ready to begin.</span>
                        </label>
                    @endunless
                    <button type="submit" id="begin-btn" @disabled(! $attempt)
                            class="mt-4 btn btn-primary px-6 py-3 disabled:cursor-not-allowed disabled:opacity-50">{{ $attempt ? 'Resume exam' : 'Start exam' }}</button>
                </form>
            @endif
        </section>
    </div>

    <aside class="space-y-5">
        <section class="{{ $card }}">
            <div class="mb-3 flex h-14 w-14 items-center justify-center rounded-full bg-blue-50 text-xl font-bold text-blue-700 dark:bg-slate-700 dark:text-blue-400" aria-hidden="true">{{ $initials }}</div>
            <h2 class="text-lg font-semibold">{{ $cand->full_name }}</h2>
            <p class="mb-2 text-sm text-slate-500 dark:text-slate-400">{{ $isStaff ? ucfirst(\App\Support\OrgType::person()) : 'Intern applicant' }}</p>
            <div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">{{ $isStaff ? ucfirst(\App\Support\OrgType::idWord()) : 'Application no.' }}</span><b>{{ $isStaff ? $cand->file_number : $cand->application_number }}</b></div>
            @if ($isStaff)
                @if ($cand->cadre)<div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Group</span><b>{{ trim($cand->cadre.' '.$cand->level) }}</b></div>@endif
                @if ($cand->department)<div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Department</span><b>{{ $cand->department }}</b></div>@endif
            @endif
            @if ($registration->seat_number)<div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Seat</span><b>{{ $registration->seat_number }}</b></div>@endif
        </section>

        <section class="{{ $card }}">
            <h2 class="mb-1 text-lg font-semibold">Your sitting</h2>
            <div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Sitting</span><b>{{ $session->name }}</b></div>
            @if ($session->venue)<div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Venue</span><b>{{ $session->venue }}</b></div>@endif
            <div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Opened</span><b>{{ $session->starts_at->format('g:i A') }}</b></div>
            <div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Closes</span><b>{{ $session->ends_at->format('g:i A') }}</b></div>
            <div class="{{ $row }}"><span class="text-slate-500 dark:text-slate-400">Closes in</span><b id="closes-in" data-end="{{ $session->ends_at->toIso8601String() }}">–</b></div>
        </section>
    </aside>
</div>

<script>
    const agree = document.getElementById('agree'), btn = document.getElementById('begin-btn');
    if (agree) agree.addEventListener('change', () => { btn.disabled = !agree.checked; });

    const el = document.getElementById('closes-in'), end = new Date(el.dataset.end).getTime();
    function tick() {
        const s = Math.max(0, Math.floor((end - Date.now()) / 1000));
        const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
        el.textContent = s === 0 ? 'Closed' : (h ? h + ' h ' : '') + m + ' min';
    }
    tick(); setInterval(tick, 30000);
</script>
@endsection
