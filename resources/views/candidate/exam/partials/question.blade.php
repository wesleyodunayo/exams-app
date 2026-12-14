{{-- One question. Swapped into the exam page without a reload; the server decides what is current. --}}
<div data-screen="question"
     data-title="Question {{ $number }}"
     data-question="{{ $aq->id }}"
     data-remaining-ms="{{ $remainingMs }}"
     data-total-ms="{{ $aq->seconds_allowed * 1000 }}"
     data-is-last="{{ $isLast ? 1 : 0 }}">

    <div class="drip" aria-hidden="true"><div id="bar" data-level="ok"></div></div>

    <header class="mb-5 flex items-end justify-between gap-4">
        <div class="min-w-0">
            <p class="truncate text-sm font-semibold text-slate-600 dark:text-slate-300">{{ $section->title }}</p>
            <h1 id="screen-heading" tabindex="-1" class="font-display text-3xl font-bold leading-none tracking-tight focus:outline-none sm:text-4xl">Question {{ $number }} <span class="text-xl font-semibold text-slate-400 sm:text-2xl">of {{ $total }}</span></h1>
        </div>
        <div class="shrink-0 text-right">
            <div id="timer" class="clock text-4xl sm:text-5xl" data-level="ok" aria-live="off">0:00</div>
            <p id="timer-note" class="mt-1 hidden text-xs font-semibold text-slate-600 dark:text-slate-300">Time is almost up</p>
        </div>
    </header>

    <form id="answer-form" method="POST" action="{{ ($urls ?? \App\Support\ExamScreenUrls::real())['next'] }}" class="panel p-5 sm:p-7">
        @csrf
        <input type="hidden" name="question" value="{{ $aq->id }}">

        <p class="exam-no-copy font-display whitespace-pre-line text-xl font-semibold leading-snug sm:text-2xl">
    {{ $question->stem }}
    </p>
        <p class="mt-2.5 text-sm text-slate-600 dark:text-slate-300">{{ $multi ? 'Choose every answer that is correct.' : 'Choose one answer.' }}</p>

        <div class="mt-5 space-y-2.5" role="{{ $multi ? 'group' : 'radiogroup' }}">
            @foreach ($options as $option)
                <label class="choice {{ $multi ? 'choice-multi' : '' }}">
                    <input type="{{ $multi ? 'checkbox' : 'radio' }}" name="selected[]" value="{{ $option->id }}" @checked(in_array($option->id, $selected, true)) class="sr-only">
                    <span class="choice-bubble" aria-hidden="true">{{ chr(65 + $loop->index) }}</span>
                    <span class="exam-copy pt-1 text-base leading-snug sm:text-lg">{{ $option->body }}</span>
                </label>
            @endforeach
        </div>

        <div class="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-5 dark:border-slate-700">
            <span id="save-status" class="text-sm text-slate-600 dark:text-slate-300" aria-live="polite">&nbsp;</span>
            <button type="submit" id="next-btn" class="btn btn-primary px-8 py-3 text-lg">{{ $isLast ? 'Finish exam' : 'Next question' }}</button>
        </div>
    </form>

    <p class="mt-4 text-center text-xs text-slate-500 dark:text-slate-400">You cannot go back to earlier questions. Your answer is saved as you choose it.</p>
</div>
