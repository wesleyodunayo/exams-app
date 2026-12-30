@extends('layouts.staff')

@section('title', $exam->title)

@php
    $card = 'panel';
    $row = 'flex justify-between gap-4 border-b border-slate-200 py-2 text-sm last:border-0 dark:border-slate-700';
    $muted = 'text-slate-500 dark:text-slate-400';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $totalQuestions = $exam->sections->sum('question_count');
    $totalMarks = $exam->sections->sum(fn ($s) => $s->question_count * $s->marks_per_question);
    $totalSeconds = $exam->totalSeconds();
    $duration = \Carbon\CarbonInterval::seconds($totalSeconds)->cascade()->forHumans(['short' => true, 'parts' => 2]);
    $isCreator = $exam->created_by === auth()->id();
    $mayApproveOwn = auth()->user()->mayApproveOwnWork();
@endphp

@section('content')
<x-page-head :title="$exam->title" :subtitle="$exam->category->name.($exam->cycle_year ? ' · '.$exam->cycle_year : '')" :back="route('officer.exams.index')" back-label="All exams">
    <x-slot:badge>@include('officer.partials.status-badge', ['status' => $exam->status])</x-slot:badge>
    <x-slot:actions>
        @if ($exam->status === 'draft')
            <a href="{{ route('officer.exams.edit', $exam) }}" class="btn btn-outline btn-sm">Edit</a>
            <form method="POST" action="{{ route('officer.exams.submit', $exam) }}">@csrf
                <button class="btn btn-primary btn-sm">Send for review</button>
            </form>
        @elseif ($exam->status === 'in_review')
            <form method="POST" action="{{ route('officer.exams.reopen', $exam) }}">@csrf
                <button class="btn btn-neutral btn-sm">Return to draft</button>
            </form>
            @if (! $isCreator || $mayApproveOwn)
                <form method="POST" action="{{ route('officer.exams.approve', $exam) }}" @if ($isCreator) data-confirm="You created this exam. Approve it yourself, without a second person checking it? Its sections, timers and marks are then locked." data-confirm-ok="Approve it myself" @endif>@csrf
                    <button class="btn btn-good btn-sm">Approve</button>
                </form>
            @endif
        @endif
    </x-slot:actions>
</x-page-head>

@include('officer.exams.partials.exam-tabs')

<x-lifecycle :status="$exam->status" />

<div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <x-stat label="Questions" :value="$totalQuestions" />
    <x-stat label="Time to answer" :value="$duration" />
    <x-stat label="Total marks" :value="$num($totalMarks)" />
    <x-stat label="Pass mark" :value="$num($exam->pass_mark).($exam->pass_mark_type === 'percentage' ? '%' : '')" :sub="$exam->pass_mark_type === 'percentage' ? null : 'marks'" />
</div>

@if ($exam->status === 'in_review' && $isCreator)
    <div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
        {{ $mayApproveOwn ? 'You created this exam. As a super admin you may approve it yourself, but a second person checking it is safer.' : 'You created this exam, so another exam officer needs to approve it.' }}
    </div>
@endif
@if ($exam->status === 'approved')
    <div class="mb-5 rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950 dark:text-emerald-100">
        Approved{{ $exam->approver ? ' by '.$exam->approver->name : '' }}{{ $exam->approved_at ? ' on '.$exam->approved_at->format('j M Y, g:i A') : '' }}. Sections, timers and marks are locked.
    </div>
@endif

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <div class="space-y-5 lg:col-span-2">
        <section class="{{ $card }} !p-0">
            <h2 class="px-5 pb-3 pt-5 text-lg font-bold">The paper</h2>
            @if ($exam->sections->isEmpty())
                <p class="px-5 pb-5 text-sm {{ $muted }}">No sections yet.</p>
            @else
                <ol class="divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                    @foreach ($exam->sections as $s)
                        @php $st = $sectionStatus[$s->id] ?? ['have' => 0, 'need' => $s->question_count, 'ok' => false]; @endphp
                        <li class="flex flex-wrap items-center gap-x-5 gap-y-3 px-5 py-4">
                            <span class="font-display grid h-9 w-9 shrink-0 place-items-center rounded-full border-2 border-slate-300 text-base font-bold dark:border-slate-500" aria-hidden="true">{{ $s->position }}</span>
                            <div class="min-w-[12rem] flex-1">
                                <p class="font-display text-lg font-bold leading-tight">{{ $s->title }}</p>
                                <p class="text-sm {{ $muted }}">{{ $s->question_count }} questions · @unless ($exam->isWholeExamTimed()){{ $s->seconds_per_question }} sec each · @endunless{{ $num($s->marks_per_question) }} mark{{ (float) $s->marks_per_question === 1.0 ? '' : 's' }} each · {{ $num($s->question_count * $s->marks_per_question) }} marks</p>
                            </div>
                            <div class="w-44 shrink-0">
                                <div class="mb-1 flex items-baseline justify-between text-sm">
                                    <span class="{{ $st['ok'] ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400' }} font-semibold tabular-nums">{{ $st['have'] }} of {{ $st['need'] }}</span>
                                    <a href="{{ route('officer.exams.sections.questions.edit', [$exam, $s]) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">{{ $exam->status === 'draft' ? ($exam->paper_mode === 'fixed_set' ? 'Choose' : 'Set counts') : 'View' }}</a>
                                </div>
                                <x-meter :value="$st['have']" :max="max(1, $st['need'])" :tone="$st['ok'] ? null : 'warn'" :label="$s->title.' questions chosen'" />
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        @if (in_array($exam->status, ['draft', 'in_review'], true))
            <section class="{{ $card }}">
                <h2 class="mb-2 text-lg font-bold">Ready for review?</h2>
                @if (empty($issues))
                    <p class="flex items-center gap-2 text-sm font-semibold text-emerald-700 dark:text-emerald-400"><x-icon name="check" class="h-4 w-4" />Every section has its questions.</p>
                @else
                    <ul class="space-y-1.5 text-sm">
                        @foreach ($issues as $issue)
                            <li class="flex items-start gap-2 text-amber-800 dark:text-amber-300"><span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-marker-400" aria-hidden="true"></span>{{ $issue }}</li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif

        @if ($hallTransfer)
            <section class="{{ $card }} border-blue-300 dark:border-blue-700" data-hall>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold">At the exam hall</h2>
                    <span class="chip chip-info">Locked here</span>
                </div>
                <p class="mt-1 text-sm {{ $muted }}">Sent {{ $hallTransfer->sent_at->format('j M Y, g:i A') }}{{ $hallTransfer->sender ? ' by '.$hallTransfer->sender->name : '' }}. Nothing about this exam can change here, and its {{ \App\Support\OrgType::people() }} cannot sign in here, until its results come back from the hall.</p>

                <p class="mt-4 text-sm font-semibold">Hall key</p>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <span id="hall-key" class="rounded-lg bg-slate-100 px-3 py-1.5 font-mono text-lg tracking-wider dark:bg-slate-800">{{ $hallTransfer->hall_key }}</span>
                    <button type="button" class="btn btn-outline btn-sm" onclick="navigator.clipboard?.writeText(document.getElementById('hall-key').textContent); this.textContent = 'Copied'">Copy</button>
                </div>
                <p class="field-hint">It opens the package. Give it only to whoever sets up the hall computer, separately from the file.</p>

                <ol class="mt-4 list-decimal space-y-1.5 pl-5 text-sm">
                    <li><a href="{{ route('officer.exams.hall.export', $exam) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Download the hall package</a> and copy it to a flash drive.</li>
                    <li>On the hall computer, open <b>ExamSphere Exam Hall</b> and press <b>Load an exam</b>. Choose the file and type the hall key.</li>
                    <li>Press <b>Start</b>. It shows the address for the lab computers. Staff sign in there with their usual email and password.</li>
                    <li>After the exam, press <b>Save the results</b>, and bring the file back here.</li>
                </ol>
                @if (config('app.hall_setup_url'))
                    <p class="field-hint">Is ExamSphere Exam Hall not on that computer yet? <a href="{{ config('app.hall_setup_url') }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-300">Download the setup program</a> and open it there.</p>
                @endif

                <form method="POST" action="{{ route('officer.exams.hall.import', $exam) }}" enctype="multipart/form-data" class="mt-5 border-t border-slate-200 pt-4 dark:border-slate-700"
                      data-confirm="Add the results from the hall? The exam is unlocked here afterwards." data-confirm-ok="Add the results">
                    @csrf
                    <label for="results" class="text-sm font-semibold">Bring the results back</label>
                    <p class="field-hint !mt-0">The .{{ \App\Support\HallResults::EXTENSION }} file from the hall computer. Results already here stay as they are.</p>
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <input id="results" name="results" type="file" required class="block text-sm">
                        <button class="btn btn-primary btn-sm">Add the results</button>
                    </div>
                    @error('results')<p class="mt-1 text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                </form>

                <details class="mt-5 border-t border-slate-200 pt-4 dark:border-slate-700" @error('reason') open @enderror>
                    <summary class="cursor-pointer text-sm font-semibold">Call it back without results</summary>
                    <form method="POST" action="{{ route('officer.exams.hall.cancel', $exam) }}" class="mt-2"
                          data-confirm="Call the exam back from the hall? Anything done at the hall with this package can never be added here." data-confirm-ok="Call it back">
                        @csrf
                        <p class="field-hint !mt-0">For when the hall trip is off. The exam is unlocked here, and the package and hall key stop working for results.</p>
                        <label for="reason" class="mt-2 block text-sm font-semibold">Why?</label>
                        <textarea id="reason" name="reason" rows="2" maxlength="500" required class="field mt-1">{{ old('reason') }}</textarea>
                        @error('reason')<p class="mt-1 text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                        <button class="btn btn-outline btn-sm mt-2">Call it back</button>
                    </form>
                </details>
            </section>
        @elseif (in_array($exam->status, ['approved', 'scheduled'], true))
            <section class="{{ $card }}" data-hall>
                <h2 class="text-lg font-bold">Exam hall</h2>
                <p class="mt-1 text-sm {{ $muted }}">Run this exam on an exam-hall computer, with no internet needed. It is locked here until its results come back.</p>
                @if ($lastHallReturn)
                    <p class="mt-2 text-sm">Results came back from the hall on {{ $lastHallReturn->returned_at->format('j M Y, g:i A') }}.</p>
                @endif
                @if ($hallProblems)
                    <ul class="mt-3 space-y-1.5 text-sm">
                        @foreach ($hallProblems as $problem)
                            <li class="flex items-start gap-2 text-amber-800 dark:text-amber-300"><span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-marker-400" aria-hidden="true"></span>{{ $problem }}</li>
                        @endforeach
                    </ul>
                @else
                    <form method="POST" action="{{ route('officer.exams.hall.send', $exam) }}" class="mt-3" data-confirm="Send this exam to the exam hall? It is locked here until its results come back." data-confirm-ok="Send it">
                        @csrf
                        <button class="btn btn-primary btn-sm">Send to the exam hall</button>
                    </form>
                @endif
            </section>
        @endif

        <section class="{{ $card }} !p-0">
            <h2 class="px-5 pb-2 pt-5 text-lg font-bold">Then</h2>
            <ul class="divide-y divide-slate-200 dark:divide-slate-700">
                <li><a href="{{ route('officer.exams.candidates.index', $exam) }}" class="block px-5 py-3 hover:bg-blue-50 dark:hover:bg-slate-700"><span class="font-semibold">{{ ucfirst(\App\Support\OrgType::people()) }}</span><span class="block text-sm {{ $muted }}">Import the eligible list, or see approved applicants.</span></a></li>
                <li><a href="{{ route('officer.exams.sittings.index', $exam) }}" class="block px-5 py-3 hover:bg-blue-50 dark:hover:bg-slate-700"><span class="font-semibold">Sittings and papers</span><span class="block text-sm {{ $muted }}">Schedule sittings, assign seats, then generate and freeze each paper.</span></a></li>
            </ul>
        </section>
    </div>

    <aside class="{{ $card }}">
        <h2 class="mb-1 text-lg font-bold">Rules</h2>
        <p class="mt-3 text-xs font-semibold {{ $muted }}">Paper</p>
        <div class="{{ $row }}"><span class="{{ $muted }}">Paper mode</span><b>{{ $exam->paper_mode === 'fixed_set' ? 'Fixed set' : 'Pool draw' }}</b></div>
        <div class="{{ $row }}"><span class="{{ $muted }}">Shuffle questions</span><b>{{ $exam->shuffle_questions ? 'Yes' : 'No' }}</b></div>
        <div class="{{ $row }}"><span class="{{ $muted }}">Shuffle options</span><b>{{ $exam->shuffle_options ? 'Yes' : 'No' }}</b></div>
        @if (\App\Support\AddOns::has(\App\Enums\AddOn::SoundClips))
            <div class="{{ $row }} items-center" data-sound-switch>
                <span class="{{ $muted }}">Sound clips</span>
                <span class="flex items-center gap-2">
                    <b>{{ $exam->sound_clips ? 'On' : 'Off' }}</b>
                    @unless ($exam->isInHall())
                        <form method="POST" action="{{ route('officer.exams.sound', $exam) }}">
                            @csrf
                            <input type="hidden" name="sound_clips" value="{{ $exam->sound_clips ? 0 : 1 }}">
                            <button type="submit" class="btn-mini">{{ $exam->sound_clips ? 'Switch off' : 'Switch on' }}</button>
                        </form>
                    @endunless
                </span>
            </div>
        @endif
        @if (\App\Support\AddOns::has(\App\Enums\AddOn::WebcamSnapshots))
            <div class="{{ $row }} items-center" data-webcam-switch>
                <span class="{{ $muted }}">Webcam photos</span>
                <span class="flex items-center gap-2">
                    <b>{{ $exam->webcam_snapshots ? 'On' : 'Off' }}</b>
                    @unless ($exam->isInHall())
                        <form method="POST" action="{{ route('officer.exams.webcam', $exam) }}">
                            @csrf
                            <input type="hidden" name="webcam_snapshots" value="{{ $exam->webcam_snapshots ? 0 : 1 }}">
                            <button type="submit" class="btn-mini">{{ $exam->webcam_snapshots ? 'Switch off' : 'Switch on' }}</button>
                        </form>
                    @endunless
                </span>
            </div>
        @endif
        @if (\App\Support\CentreNetwork::enabled())<div class="{{ $row }}"><span class="{{ $muted }}">Network</span><b class="text-right">{{ $exam->allowed_networks ? implode(', ', $exam->allowed_networks) : 'Any address' }}</b></div>@endif
        <div class="{{ $row }}"><span class="{{ $muted }}">Timing</span><b>{{ \App\Models\Exam::MOVEMENT[$exam->movement()][2] }}</b></div>
        <p class="mt-4 text-xs font-semibold {{ $muted }}">Scoring</p>
        <div class="{{ $row }}"><span class="{{ $muted }}">Negative marking</span><b>{{ (float) $exam->negative_mark_fraction > 0 ? '−'.$num($exam->negative_mark_fraction).' of a mark' : 'Off' }}</b></div>
        <div class="{{ $row }}"><span class="{{ $muted }}">Tie-break</span><b>{{ ['field_section_score' => 'Field section score', 'earliest_submission' => 'Earliest submission'][$exam->tie_break_rule] ?? 'None' }}</b></div>
        @if ($exam->top_n)<div class="{{ $row }}"><span class="{{ $muted }}">Shortlist size</span><b>Top {{ $exam->top_n }}</b></div>@endif
        <p class="mt-4 text-xs font-semibold {{ $muted }}">Results</p>
        <form method="POST" action="{{ route('officer.exams.visibility', $exam) }}" class="border-b border-slate-200 py-2 text-sm dark:border-slate-700" data-visibility-form>
            @csrf @method('PUT')
            <label for="vis-release" class="{{ $muted }}">What {{ \App\Support\OrgType::people() }} see</label>
            <select id="vis-release" name="result_release" class="field mt-1 !py-1.5 text-sm">
                <option value="hidden" @selected($exam->result_release === 'hidden')>Nothing until results are released</option>
                <option value="pass_fail" @selected($exam->result_release === 'pass_fail')>Pass or fail only, once released</option>
                <option value="full_breakdown" @selected($exam->result_release === 'full_breakdown')>Section scores and total, once released</option>
            </select>
            <label class="mt-2 flex items-start gap-2">
                <input type="hidden" name="show_score_on_submit" value="0">
                <input type="checkbox" name="show_score_on_submit" value="1" @checked($exam->show_score_on_submit) class="mt-0.5 h-4 w-4 accent-blue-700">
                <span>Show the score as soon as they submit</span>
            </label>
            <button type="submit" class="btn-mini mt-2">Save</button>
            <p class="mt-1 text-xs {{ $muted }}">You can change these at any time, even after results are released.</p>
        </form>
        <div class="{{ $row }}"><span class="{{ $muted }}">Created by</span><b>{{ $exam->creator?->name ?? '–' }}</b></div>
    </aside>
</div>
@endsection
