@extends('layouts.app')

@section('title', 'Question '.$number)

@section('body')
<div id="exam" class="mx-auto max-w-3xl px-4 pb-10 pt-6 sm:px-6"
     data-csrf="{{ csrf_token() }}"
     data-question="{{ $aq->id }}"
     data-remaining-ms="{{ $remainingMs }}"
     data-total-ms="{{ $aq->seconds_allowed * 1000 }}"
     data-save-url="{{ route('candidate.exam.answer') }}"
     data-event-url="{{ route('candidate.exam.event') }}"
     data-state-url="{{ route('candidate.exam.state') }}"
     data-warn-seconds="{{ \App\Support\Settings::int('exam.warn_seconds') }}"
     data-critical-seconds="{{ min(\App\Support\Settings::int('exam.critical_seconds'), \App\Support\Settings::int('exam.warn_seconds') - 1) }}"
     data-tab-grace-ms="{{ \App\Support\Settings::int('exam.tab_grace_seconds') * 1000 }}">

    <div class="drip" aria-hidden="true"><div id="bar" data-level="ok"></div></div>

    <header class="mb-5 flex items-end justify-between gap-4">
        <div class="min-w-0">
            <p class="truncate text-sm font-semibold text-slate-600 dark:text-slate-300">{{ $section->title }}</p>
            <p class="font-display text-3xl font-bold leading-none tracking-tight sm:text-4xl">Question {{ $number }} <span class="text-xl font-semibold text-slate-400 sm:text-2xl">of {{ $total }}</span></p>
        </div>
        <div class="shrink-0 text-right">
            <div id="timer" class="clock text-4xl sm:text-5xl" data-level="ok" aria-live="off">0:00</div>
            <p id="timer-note" class="mt-1 hidden text-xs font-semibold text-slate-600 dark:text-slate-300">Time is almost up</p>
        </div>
    </header>

    <div id="fullscreen-cover" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/90 p-6" role="dialog" aria-modal="true" aria-labelledby="fullscreen-title">
        <div class="panel max-w-md p-6 text-center">
            <h2 id="fullscreen-title" class="text-2xl font-bold">You left full screen</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">This has been recorded. <b>Your clock is still running.</b> Return to full screen to carry on.</p>
            <button type="button" id="fullscreen-return" class="btn btn-primary mt-5 w-full py-3 text-lg">Return to full screen</button>
        </div>
    </div>

    <div id="away-warning" class="mb-4 hidden rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200" role="alert"></div>

    <form id="answer-form" method="POST" action="{{ route('candidate.exam.next') }}" class="panel p-5 sm:p-7">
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

<script>
(() => {
    const root = document.getElementById('exam');
    const csrf = root.dataset.csrf, qid = +root.dataset.question, totalMs = +root.dataset.totalMs;
    const form = document.getElementById('answer-form'), status = document.getElementById('save-status');
    const timer = document.getElementById('timer'), bar = document.getElementById('bar'), note = document.getElementById('timer-note');
    const isLast = @json($isLast);
    const end = performance.now() + (+root.dataset.remainingMs);
    let timeUp = false;
    const WARN_S = Number(root.dataset.warnSeconds) || 10;          // the clock turns amber ...
    const CRITICAL_S = Number(root.dataset.criticalSeconds) || 5;   // ... then red (both set under System settings)
    let leaving = false;   // true while this page is being replaced by the next question (or reloaded)
    let dialogAt = 0;      // browsers leave full screen to show a confirm box; that is not the candidate leaving
    const ask = (message) => { dialogAt = Date.now(); return confirm(message); };

    // ---- Timer (the server holds the real deadline; this only displays it) ----
    function tick() {
        const ms = Math.max(0, end - performance.now());
        const s = Math.ceil(ms / 1000);
        timer.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        bar.style.width = Math.min(100, ms / totalMs * 100) + '%';

        const level = s <= CRITICAL_S ? 'bad' : s <= WARN_S ? 'warn' : 'ok';
        timer.dataset.level = level;
        bar.dataset.level = level;
        note.classList.toggle('hidden', level === 'ok' || timeUp);

        if (ms <= 0 && !timeUp) {
            timeUp = true;
            timer.textContent = 'Time up';
            form.querySelectorAll('input').forEach(i => i.disabled = true);
            status.textContent = 'Time is up. Moving to the next question…';
            leaving = true;
            setTimeout(() => location.reload(), 900);   // the server closes the question and serves the next one
        }
    }
    setInterval(tick, 200); tick();

    // ---- Heartbeat, and paused by the invigilator: stop the clock on screen as soon as the server says so ----
    // It only says whether the page counts as seen. The server keeps the times.
    async function heartbeat() {
        if (leaving || timeUp) return;
        try {
            const r = await fetch(root.dataset.stateUrl + '?visible=' + (reported ? 0 : 1), { headers: { 'Accept': 'application/json' } });
            if (r.ok && (await r.json()).paused) { leaving = true; location.reload(); }
        } catch (e) { /* offline: the server clock still decides */ }
    }

    // ---- Autosave ----
    let saving = Promise.resolve();
    function selected() { return [...form.querySelectorAll('input[name="selected[]"]:checked')].map(i => +i.value); }

    function save() {
        saving = saving.then(async () => {
            status.textContent = 'Saving…';
            try {
                const r = await fetch(root.dataset.saveUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ question: qid, selected: selected() }),
                });
                if (r.status === 409) { leaving = true; location.reload(); return; }
                if (!r.ok) throw new Error('save failed');
                status.textContent = 'Saved ✓';
            } catch (e) {
                status.textContent = 'Not saved. Check your connection. Your choice will be sent when you press Next.';
            }
        });
    }
    form.addEventListener('change', save);

    // ---- Next / Finish ----
    form.addEventListener('submit', e => {
        if (!timeUp) {
            if (!selected().length && !ask('You have not chosen an answer. Move on without one?')) { e.preventDefault(); return; }
            if (isLast && !ask('This is the last question. Finish and submit the exam?')) { e.preventDefault(); return; }
        }
        leaving = true;
        document.getElementById('next-btn').disabled = true;
    });

    // ---- Integrity events (always recorded; cost marks only if the tab-away penalty is switched on) ----
    // A browser also reports the page as "hidden" while it is being replaced, which happens on every
    // question change. That is not the candidate leaving. So an absence is reported only when this page
    // is still here and still hidden a moment later, and never while it is being replaced.
    // The page never says how long an absence lasted: the server times it from these reports.
    function send(type) {
        return fetch(root.dataset.eventUrl, {
            method: 'POST', keepalive: true,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ type }),
        }).then(r => r.ok ? r.json() : {}).catch(() => ({}));
    }

    const GRACE_MS = Number(root.dataset.tabGraceMs) || 1000;   // shorter than this is not counted as leaving
    const warning = document.getElementById('away-warning');
    let graceTimer = null, reported = false, blurTimer = null, blurred = false;

    window.addEventListener('pagehide', () => { leaving = true; });
    window.addEventListener('beforeunload', () => { leaving = true; });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            reported = false;
            graceTimer = setTimeout(() => {
                if (document.hidden && !leaving) { reported = true; send('tab_hidden'); }
            }, GRACE_MS);
        } else {
            clearTimeout(graceTimer);
            if (reported) {
                send('tab_visible').then(d => {
                    if (d.away_seconds == null) return;
                    warning.textContent = 'You were away for ' + d.away_seconds + 's. This has been recorded.';
                    warning.classList.remove('hidden');
                });
            }
            reported = false;
        }
    });

    // Focus moving to another window is recorded for review only. It never costs marks.
    window.addEventListener('blur', () => {
        blurTimer = setTimeout(() => {
            if (!document.hidden && !leaving) { blurred = true; send('window_blur'); }
        }, GRACE_MS);
    });
    window.addEventListener('focus', () => {
        clearTimeout(blurTimer);
        if (blurred) { blurred = false; send('window_focus'); }
    });

    // ---- Full screen (recorded for review only; it never costs marks) ----
    // Browsers allow full screen only in answer to a click or key press, and end it whenever the page
    // changes, which happens on every question. So it starts again on the first click or key press here.
    // Leaving it on purpose (Esc) is recorded and the question is covered until the candidate goes back.
    // Where full screen is not available (for example on an iPhone) none of this runs.
    if (document.fullscreenEnabled) {
        const cover = document.getElementById('fullscreen-cover');
        const showCover = (on) => { cover.classList.toggle('hidden', !on); cover.classList.toggle('flex', on); };
        let wasFull = false;

        const enter = (e) => {
            if (document.fullscreenElement || leaving || timeUp) return Promise.resolve();
            if (e?.target?.closest?.('#next-btn')) return Promise.resolve();   // the page is about to change anyway
            return document.documentElement.requestFullscreen({ navigationUI: 'hide' }).catch(() => {});
        };

        // After the click has done its job (choosing an answer), so the screen change cannot swallow it
        document.addEventListener('click', enter);
        document.addEventListener('keydown', enter);

        document.addEventListener('fullscreenchange', () => {
            if (document.fullscreenElement) {
                wasFull = true;
                showCover(false);
            } else if (Date.now() - dialogAt < 2000) {
                wasFull = false;                                // a confirm box took it; the next click restores it
            } else if (wasFull && !leaving && !timeUp) {
                wasFull = false;
                send('fullscreen_exit');
                showCover(true);
            }
        });

        // If the browser will not go back to full screen, let the candidate carry on rather than lose time
        document.getElementById('fullscreen-return').addEventListener('click', e => {
            e.stopPropagation();
            enter(e).then(() => { if (!document.fullscreenElement) showCover(false); });
        });
    }

    heartbeat();
    setInterval(heartbeat, 5000);
})();

// ---- Exam copy protection ----

const examArea = document.getElementById('exam');

// Disable right-click context menu
examArea.addEventListener('contextmenu', function(e) {
    e.preventDefault();
});

// Prevent copying and cutting
examArea.addEventListener('copy', function(e) {
    e.preventDefault();
});

examArea.addEventListener('cut', function(e) {
    e.preventDefault();
});

// Prevent keyboard shortcuts
document.addEventListener('keydown', function(e) {
    const key = e.key.toLowerCase();

    if ((e.ctrlKey || e.metaKey) &&
        ['c', 'x', 'a'].includes(key)) {
        e.preventDefault();
    }
});

</script>
@endsection
