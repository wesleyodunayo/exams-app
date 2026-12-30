{{-- One question. Swapped into the exam page without a reload; the server decides what is current. --}}
@php
    // With one time limit for the whole exam the clock is the exam's; moving freely adds the navigator, Back and flags
    $wholeExam ??= false;
    $free ??= false;
    $navigator ??= [];
    $totalMs ??= $aq->seconds_allowed * 1000;
    $urls ??= \App\Support\ExamScreenUrls::real();
    // Pictures belong to bank questions only; the practice exam's questions have none
    $picture = $question instanceof \App\Models\Question ? \App\Support\QuestionImages::questionUrl($question, forCandidate: true) : null;
@endphp
<div data-screen="question"
     data-title="Question {{ $number }}"
     data-question="{{ $aq->id }}"
     data-position="{{ $number }}"
     data-remaining-ms="{{ $remainingMs }}"
     data-total-ms="{{ $totalMs }}"
     data-whole-exam="{{ $wholeExam ? 1 : 0 }}"
     data-free="{{ $free ? 1 : 0 }}"
     data-is-last="{{ $isLast ? 1 : 0 }}">

    <div class="drip" aria-hidden="true"><div id="bar" data-level="ok"></div></div>

    <header class="mb-5 flex items-end justify-between gap-4">
        <div class="min-w-0">
            <p class="truncate text-sm font-semibold text-slate-600 dark:text-slate-300">{{ $section->title }}</p>
            <h1 id="screen-heading" tabindex="-1" class="font-display text-3xl font-bold leading-none tracking-tight focus:outline-none sm:text-4xl">Question {{ $number }} <span class="text-xl font-semibold text-slate-400 sm:text-2xl">of {{ $total }}</span></h1>
        </div>
        <div class="shrink-0 text-right">
            <div id="timer" class="clock text-4xl sm:text-5xl" data-level="ok" aria-live="off">0:00</div>
            @if ($wholeExam)<p class="mt-1 text-xs text-slate-600 dark:text-slate-300">left for the exam</p>@endif
            <p id="timer-note" class="mt-1 hidden text-xs font-semibold text-slate-600 dark:text-slate-300">Time is almost up</p>
        </div>
    </header>

    <form id="answer-form" method="POST" action="{{ $urls['next'] }}" class="panel p-5 sm:p-7">
        @csrf
        <input type="hidden" name="question" value="{{ $aq->id }}">

        <p class="exam-no-copy font-display whitespace-pre-line text-xl font-semibold leading-snug sm:text-2xl">
    {{ $question->stem }}
    </p>
        @if ($picture)
            <img src="{{ $picture }}" alt="The picture for question {{ $number }}" draggable="false" oncontextmenu="return false" class="exam-no-copy mt-4 max-h-[26rem] w-auto max-w-full rounded-xl border border-slate-200 bg-white object-contain dark:border-slate-700" data-question-image>
        @endif
        <p class="mt-2.5 text-sm text-slate-600 dark:text-slate-300">{{ $multi ? 'Choose every answer that is correct.' : 'Choose one answer.' }}</p>

        <div class="mt-5 space-y-2.5" role="{{ $multi ? 'group' : 'radiogroup' }}">
            @foreach ($options as $option)
                <label class="choice {{ $multi ? 'choice-multi' : '' }}">
                    <input type="{{ $multi ? 'checkbox' : 'radio' }}" name="selected[]" value="{{ $option->id }}" @checked(in_array($option->id, $selected, true)) class="sr-only">
                    <span class="choice-bubble" aria-hidden="true">{{ chr(65 + $loop->index) }}</span>
                    <span class="exam-copy flex min-w-0 flex-col gap-2 pt-1 text-base leading-snug sm:text-lg">
                        @if ($option->body !== '')<span>{{ $option->body }}</span>@endif
                        @if ($option instanceof \App\Models\QuestionOption && $option->image_path)
                            <img src="{{ \App\Support\QuestionImages::optionUrl($option, forCandidate: true) }}" alt="Picture for answer {{ chr(65 + $loop->index) }}" draggable="false" oncontextmenu="return false" class="max-h-40 w-auto max-w-full rounded-lg border border-slate-200 bg-white object-contain dark:border-slate-700" data-option-image>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>

        <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-5 dark:border-slate-700">
            <span id="save-status" class="text-sm text-slate-600 dark:text-slate-300" aria-live="polite">&nbsp;</span>
            <div class="flex flex-wrap items-center gap-2">
                @if ($free)
                    <button type="button" id="flag-btn" aria-pressed="{{ $aq->flagged ? 'true' : 'false' }}" class="btn btn-outline px-4 py-3">{{ $aq->flagged ? 'Flagged ⚑' : 'Flag for review' }}</button>
                    @if ($number > 1)<button type="button" id="back-btn" class="btn btn-outline px-5 py-3">Back</button>@endif
                @endif
                <button type="submit" id="next-btn" class="btn btn-primary px-8 py-3 text-lg">{{ $isLast ? 'Finish exam' : 'Next question' }}</button>
            </div>
        </div>
    </form>

    @if ($free)
        <nav class="panel mt-4 p-4" aria-label="Questions">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold">Go to a question</h2>
                <p class="text-xs text-slate-600 dark:text-slate-300">
                    <span class="mr-2"><span class="inline-block h-2.5 w-2.5 rounded-sm bg-blue-700 align-middle"></span> answered</span>
                    <span class="mr-2"><span class="inline-block h-2.5 w-2.5 rounded-sm border border-slate-400 align-middle"></span> not answered</span>
                    <span>⚑ flagged</span>
                </p>
            </div>
            <div class="mt-3 grid grid-cols-[repeat(auto-fill,minmax(2.75rem,1fr))] gap-1.5" id="navigator">
                @foreach ($navigator as $item)
                    <button type="button" data-to="{{ $item['position'] }}" data-answered="{{ $item['answered'] ? 1 : 0 }}" data-flagged="{{ $item['flagged'] ? 1 : 0 }}"
                            @if ($item['position'] === $number) aria-current="true" @endif
                            aria-label="Question {{ $item['position'] }}{{ $item['answered'] ? ', answered' : ', not answered' }}{{ $item['flagged'] ? ', flagged' : '' }}"
                            class="nav-q relative h-10 rounded-md border text-sm font-semibold tabular-nums">{{ $item['position'] }}</button>
                @endforeach
            </div>
            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-3 dark:border-slate-700">
                <p class="text-xs text-slate-600 dark:text-slate-300" id="navigator-count"></p>
                <button type="button" id="finish-btn" class="btn btn-outline btn-sm">Finish exam</button>
            </div>
        </nav>
    @endif

    <p class="mt-4 text-center text-xs text-slate-500 dark:text-slate-400">
        @if ($free)
            Your answer is saved as you choose it. You can come back to any question until the time is up.
        @else
            You cannot go back to earlier questions. Your answer is saved as you choose it.
        @endif
    </p>
</div>
