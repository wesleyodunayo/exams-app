@extends('layouts.app')

@section('title', $title)

@php
    // The practice exam runs this same page against its own addresses (see PracticeController)
    $urls ??= \App\Support\ExamScreenUrls::real();
    $practice ??= false;
@endphp

@section('body')
{{--
    The exam page. It stays loaded for the whole exam: each section start and each question is
    swapped into #exam-screen without a reload, so full screen and the tab tracking carry on
    across questions. The server still decides what is current; the page only asks it.
--}}
@if ($practice)
    <div class="bg-marker-400 px-4 py-2 text-center text-sm font-semibold text-blue-950" data-practice-banner>
        Practice exam. Nothing here is marked or saved, and leaving the page costs nothing. On exam day the screen works the same way.
        <a href="{{ route('practice.index') }}" class="ml-1 underline">Stop</a>
    </div>
@endif
<div id="exam" class="mx-auto max-w-3xl px-4 pb-10 pt-6 sm:px-6"
     data-csrf="{{ csrf_token() }}"
     data-take-url="{{ $urls['take'] }}"
     data-save-url="{{ $urls['save'] }}"
     data-event-url="{{ $urls['event'] }}"
     data-state-url="{{ $urls['state'] }}"
     data-warn-seconds="{{ \App\Support\Settings::int('exam.warn_seconds') }}"
     data-critical-seconds="{{ min(\App\Support\Settings::int('exam.critical_seconds'), \App\Support\Settings::int('exam.warn_seconds') - 1) }}"
     data-tab-grace-ms="{{ \App\Support\Settings::int('exam.tab_grace_seconds') * 1000 }}">

    <div id="fullscreen-cover" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/90 p-6" role="dialog" aria-modal="true" aria-labelledby="fullscreen-title">
        <div class="panel max-w-md p-6 text-center">
            <h2 id="fullscreen-title" class="text-2xl font-bold">You left full screen</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">This has been recorded. <b>Your clock is still running.</b> Return to full screen to carry on.</p>
            <button type="button" id="fullscreen-return" class="btn btn-primary mt-5 w-full py-3 text-lg">Return to full screen</button>
        </div>
    </div>

    <div id="away-warning" class="mb-4 hidden rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200" role="alert"></div>

    <div id="exam-screen">@include('candidate.exam.partials.'.$screen, $data + ['urls' => $urls])</div>
</div>

<script>
(() => {
    const root = document.getElementById('exam');
    const csrf = root.dataset.csrf;
    const screenBox = document.getElementById('exam-screen');
    const titleSuffix = ' · ExamSphere';
    const WARN_S = Number(root.dataset.warnSeconds) || 10;          // the clock turns amber ...
    const CRITICAL_S = Number(root.dataset.criticalSeconds) || 5;   // ... then red (both set under System settings)

    let leaving = false;   // true while the browser is really leaving this page (sign-out, pause screen, finished, reload)
    let busy = false;      // true while the next screen is on its way
    let dialogAt = 0;      // browsers leave full screen to show a confirm box; that is not the candidate leaving
    const ask = (message) => { dialogAt = Date.now(); return confirm(message); };

    // The question on screen. Empty on a section start.
    let q = null;
    let timeUp = false;

    // ---- Moving between screens without a reload ----

    // Go somewhere the exam page cannot show itself: the pause screen, the end, or a sign-in page
    function navigate(url) { leaving = true; location.assign(url); }

    // Ask the server for the current screen, or send a form and get the screen that follows
    async function fetchScreen(url, form = null) {
        busy = true;
        try {
            const r = await fetch(url, {
                method: form ? 'POST' : 'GET',
                body: form ? new FormData(form) : undefined,
                headers: { 'Accept': 'application/json', 'X-Exam-Screen': '1', 'X-CSRF-TOKEN': csrf },
            });
            const data = r.ok && (r.headers.get('Content-Type') || '').includes('json') ? await r.json() : null;
            if (!data) { navigate(root.dataset.takeUrl); return false; }   // signed out, or something unexpected: let the server decide
            if (data.redirect) { navigate(data.redirect); return true; }
            show(data);
            return true;
        } catch (e) {
            return false;   // offline: the caller says so and the candidate can try again
        } finally {
            busy = false;
        }
    }

    function show(data) {
        screenBox.innerHTML = data.html;
        document.getElementById('away-warning').classList.add('hidden');
        start();
        window.scrollTo(0, 0);
        document.getElementById('screen-heading')?.focus({ preventScroll: true });
    }

    // Wire up whatever screen is now in the box
    function start() {
        const el = screenBox.firstElementChild;
        document.title = el.dataset.title + titleSuffix;
        timeUp = false;
        q = null;

        if (el.dataset.screen === 'intro') {
            const begin = document.getElementById('begin-form');
            begin.addEventListener('submit', async e => {
                e.preventDefault();
                begin.querySelector('button').disabled = true;
                if (!await fetchScreen(begin.action, begin)) { begin.querySelector('button').disabled = false; }
            });
            return;
        }

        q = {
            id: +el.dataset.question,
            totalMs: +el.dataset.totalMs,
            end: performance.now() + (+el.dataset.remainingMs),
            isLast: el.dataset.isLast === '1',
            form: document.getElementById('answer-form'),
            status: document.getElementById('save-status'),
            timer: document.getElementById('timer'),
            bar: document.getElementById('bar'),
            note: document.getElementById('timer-note'),
        };
        q.form.addEventListener('change', save);
        q.form.addEventListener('submit', next);
        saving = Promise.resolve();
        tick();
    }

    // ---- Timer (the server holds the real deadline; this only displays it) ----
    function tick() {
        if (!q) return;
        const ms = Math.max(0, q.end - performance.now());
        const s = Math.ceil(ms / 1000);
        q.timer.textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        q.bar.style.width = Math.min(100, ms / q.totalMs * 100) + '%';

        const level = s <= CRITICAL_S ? 'bad' : s <= WARN_S ? 'warn' : 'ok';
        q.timer.dataset.level = level;
        q.bar.dataset.level = level;
        q.note.classList.toggle('hidden', level === 'ok' || timeUp);

        if (ms <= 0 && !timeUp) {
            timeUp = true;
            q.timer.textContent = 'Time up';
            q.form.querySelectorAll('input, button').forEach(i => i.disabled = true);
            q.status.textContent = 'Time is up. Moving to the next question…';
            // The server closes the question and serves the next one
            setTimeout(async () => { if (!await fetchScreen(root.dataset.takeUrl)) navigate(root.dataset.takeUrl); }, 900);
        }
    }
    setInterval(tick, 200);

    // ---- Heartbeat, and paused by the invigilator: show the pause screen as soon as the server says so ----
    // It only says whether the page counts as seen. The server keeps the times.
    async function heartbeat() {
        if (leaving) return;
        try {
            const r = await fetch(root.dataset.stateUrl + '?visible=' + (reported ? 0 : 1), { headers: { 'Accept': 'application/json' } });
            if (r.ok && (await r.json()).paused) navigate(root.dataset.takeUrl);
        } catch (e) { /* offline: the server clock still decides */ }
    }

    // ---- Autosave ----
    let saving = Promise.resolve();
    function selected() { return [...q.form.querySelectorAll('input[name="selected[]"]:checked')].map(i => +i.value); }

    function save() {
        const current = q;
        saving = saving.then(async () => {
            if (q !== current) return;
            current.status.textContent = 'Saving…';
            try {
                const r = await fetch(root.dataset.saveUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ question: current.id, selected: selected() }),
                });
                if (r.status === 409) { if (q === current && !busy) await fetchScreen(root.dataset.takeUrl); return; }
                if (!r.ok) throw new Error('save failed');
                current.status.textContent = 'Saved ✓';
            } catch (e) {
                current.status.textContent = 'Not saved. Check your connection. Your choice will be sent when you press Next.';
            }
        });
    }

    // ---- Next / Finish ----
    async function next(e) {
        e.preventDefault();
        if (busy) return;
        const current = q;

        if (!timeUp) {
            if (!selected().length && !ask('You have not chosen an answer. Move on without one?')) return;
            if (current.isLast && !ask('This is the last question. Finish and submit the exam?')) return;
        }

        const button = document.getElementById('next-btn');
        button.disabled = true;
        current.status.textContent = 'Sending…';
        await saving;   // let a save already on its way land first

        if (q === current && !await fetchScreen(current.form.action, current.form)) {
            button.disabled = false;
            current.status.textContent = 'Not sent. Check your connection and press the button again.';
        }
    }

    // ---- Integrity events (always recorded; cost marks only if the tab-away penalty is switched on) ----
    // The exam page is never replaced between questions, so a "hidden" page is the candidate leaving,
    // unless the browser is really leaving it (leaving = true). A glance shorter than the grace is not reported.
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
    // Browsers allow full screen only in answer to a click or key press, so it starts with the first one
    // (usually "Begin section") and then lasts across questions, since the page is no longer replaced.
    // Leaving it on purpose (Esc) is recorded and the question is covered until the candidate goes back.
    // Where full screen is not available (for example on an iPhone) none of this runs.
    if (document.fullscreenEnabled) {
        const cover = document.getElementById('fullscreen-cover');
        const showCover = (on) => { cover.classList.toggle('hidden', !on); cover.classList.toggle('flex', on); };
        let wasFull = false;

        const enter = () => {
            if (document.fullscreenElement || leaving) return Promise.resolve();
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
            } else if (wasFull && !leaving) {
                wasFull = false;
                send('fullscreen_exit');
                showCover(true);
            }
        });

        // If the browser will not go back to full screen, let the candidate carry on rather than lose time
        document.getElementById('fullscreen-return').addEventListener('click', e => {
            e.stopPropagation();
            enter().then(() => { if (!document.fullscreenElement) showCover(false); });
        });
    }

    start();
    heartbeat();
    setInterval(heartbeat, {{ \App\Services\TabAwayService::HEARTBEAT_SECONDS * 1000 }});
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
