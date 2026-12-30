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
     data-tab-grace-ms="{{ \App\Support\Settings::int('exam.tab_grace_seconds') * 1000 }}"
     data-timer-grace-ms="{{ \App\Support\Settings::int('exam.timer_grace_seconds') * 1000 }}"
     data-go-url="{{ $urls['go'] ?? '' }}"
     data-flag-url="{{ $urls['flag'] ?? '' }}"
     data-finish-url="{{ $urls['finish'] ?? '' }}"
     data-backup-key="{{ $backupKey ?? '' }}"
     data-snapshot-url="{{ $snapshotUrl ?? '' }}"
     data-snapshot-every="{{ \App\Support\Snapshots::EVERY_SECONDS }}"
     data-sound-url="{{ $soundUrl ?? '' }}"
     data-clip-seconds="{{ \App\Support\SoundClips::CLIP_SECONDS }}"
     data-clip-gap-seconds="{{ \App\Support\SoundClips::FEWEST_SECONDS_APART }}">

    <div class="mb-4 flex items-center justify-between gap-3">
        <div class="flex items-center gap-2.5 text-sm font-semibold text-slate-800 dark:text-slate-100" data-exam-brand>
            @if (\App\Support\Branding::current()->hasLogo())<span class="grid h-8 shrink-0 place-items-center rounded-lg px-1 dark:bg-white"><img src="{{ \App\Support\Branding::current()->logoUrl() }}" alt="" class="max-h-6 w-auto max-w-[5rem]"></span>@else<img src="{{ \App\Support\Branding::current()->logoUrl() }}" alt="" width="256" height="256" class="h-8 w-8 shrink-0 rounded-lg">@endif
            {{ \App\Support\Branding::current()->name() }}
        </div>
        <div class="flex items-center gap-3">
            @if ($soundUrl ?? null)
                <span id="mic-badge" class="hidden text-xs font-semibold text-slate-600 dark:text-slate-300" role="status" data-mic-badge></span>
            @endif
            @if ($snapshotUrl ?? null)
                <span id="camera-badge" class="hidden text-xs font-semibold text-slate-600 dark:text-slate-300" role="status" data-camera-badge></span>
            @endif
            <x-theme-switch />
        </div>
    </div>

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
    const titleSuffix = ' · ' + @js(\App\Support\Branding::current()->name());
    const WARN_S = Number(root.dataset.warnSeconds) || 10;          // the clock turns amber ...
    const CRITICAL_S = Number(root.dataset.criticalSeconds) || 5;   // ... then red (both set under System settings)

    let leaving = false;   // true while the browser is really leaving this page (sign-out, pause screen, finished, reload)
    let busy = false;      // true while the next screen is on its way
    // Questions to the candidate use the app's own box (resources/js/confirm.js), which keeps full screen
    const ask = (message, ok) => window.emsConfirm(message, { ok, tone: 'ask' });

    // The question on screen. Empty on a section start.
    let q = null;
    let timeUp = false;

    // ---- Moving between screens without a reload ----

    // Go somewhere the exam page cannot show itself: the pause screen, the end, or a sign-in page
    function navigate(url) { leaving = true; location.assign(url); }

    // Ask the server for the current screen, or send a form and get the screen that follows
    async function fetchScreen(url, form = null, extra = {}) {
        busy = true;
        try {
            const body = form ? new FormData(form) : undefined;
            for (const [k, v] of Object.entries(extra)) body.append(k, v);
            const r = await fetch(url, {
                method: form ? 'POST' : 'GET',
                body,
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
        document.querySelector('.confirm-dialog[open]')?.close('no');   // a question about the old screen no longer applies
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
            position: +el.dataset.position,
            totalMs: +el.dataset.totalMs,
            end: performance.now() + (+el.dataset.remainingMs),
            isLast: el.dataset.isLast === '1',
            wholeExam: el.dataset.wholeExam === '1',
            free: el.dataset.free === '1',
            form: document.getElementById('answer-form'),
            status: document.getElementById('save-status'),
            timer: document.getElementById('timer'),
            bar: document.getElementById('bar'),
            note: document.getElementById('timer-note'),
        };
        q.form.addEventListener('change', save);
        q.form.addEventListener('submit', next);
        saving = Promise.resolve();

        if (q.free) {
            document.getElementById('back-btn')?.addEventListener('click', () => move(q.position - 1));
            document.getElementById('flag-btn').addEventListener('click', toggleFlag);
            document.getElementById('finish-btn').addEventListener('click', finishExam);
            document.getElementById('navigator').addEventListener('click', e => {
                const b = e.target.closest('[data-to]');
                if (b && +b.dataset.to !== q.position) move(+b.dataset.to);
            });
            countNavigator();
        }

        // An answer chosen here before a power cut or a dropped connection, that never reached the server
        const unsent = backup.get()[q.id];
        if (unsent && !timeUp) {
            q.form.querySelectorAll('input[name="selected[]"]').forEach(i => { i.checked = unsent.includes(+i.value); });
            save();
        }
        backup.resend();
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
            document.querySelectorAll('#navigator button, #finish-btn').forEach(i => i.disabled = true);
            q.status.textContent = q.wholeExam ? 'Time is up. Handing in your exam…' : 'Time is up. Moving to the next question…';
            // The server closes the question and serves the next one, or hands the exam in once its own clock
            // (with its allowance for a slow connection) says the time is up
            const wait = q.wholeExam ? (Number(root.dataset.timerGraceMs) || 0) + 1200 : 900;
            setTimeout(async () => { if (!await fetchScreen(root.dataset.takeUrl)) navigate(root.dataset.takeUrl); }, wait);
        }
    }
    setInterval(tick, 200);

    // ---- Heartbeat, and paused by the invigilator: show the pause screen as soon as the server says so ----
    // It only says whether the page counts as seen. The server keeps the times.
    async function heartbeat() {
        if (leaving) return;
        backup.resend();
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
        const choice = selected();
        backup.keep(current.id, choice);   // kept in this browser until the server has it
        markAnswered(current, choice.length > 0);
        saving = saving.then(async () => {
            if (q !== current) return;
            current.status.textContent = 'Saving…';
            try {
                const r = await postAnswer(current.id, choice);
                if (r.status === 409) { backup.drop(current.id, choice); if (q === current && !busy) await fetchScreen(root.dataset.takeUrl); return; }
                if (!r.ok) throw new Error('save failed');
                backup.drop(current.id, choice);
                current.status.textContent = 'Saved ✓';
            } catch (e) {
                current.status.textContent = 'Not saved yet. It is kept on this computer and will be sent when the connection is back.';
            }
        });
    }

    function postAnswer(id, choice) {
        return fetch(root.dataset.saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ question: id, selected: choice }),
        });
    }

    // ---- Backup of unsent answers in this browser (localStorage) ----
    // Every choice is kept here until the server confirms it, and sent again when the connection comes back
    // or the page is opened again, for example after a power cut. The server still decides whether it counts:
    // an answer to a question that has closed is turned away and forgotten.
    const backup = (() => {
        const key = root.dataset.backupKey;
        const read = () => { try { return JSON.parse(localStorage.getItem(key) || '{}'); } catch (e) { return {}; } };
        const write = (all) => {
            try { Object.keys(all).length ? localStorage.setItem(key, JSON.stringify(all)) : localStorage.removeItem(key); } catch (e) { /* storage full or blocked: the server copy still counts */ }
        };
        let sending = false;

        return {
            get: () => key ? read() : {},
            keep(id, choice) { if (!key) return; const all = read(); all[id] = choice; write(all); },
            // Forget an answer once the server has it, unless it was changed again since
            drop(id, choice) {
                if (!key) return;
                const all = read();
                if (all[id] && JSON.stringify(all[id]) === JSON.stringify(choice)) { delete all[id]; write(all); }
            },
            async resend() {
                if (!key || sending || !navigator.onLine) return;
                sending = true;
                try {
                    for (const [id, choice] of Object.entries(read())) {
                        if (q && +id === q.id) continue;   // the question on screen saves itself
                        try {
                            const r = await postAnswer(+id, choice);
                            if (r.ok || r.status === 409) this.drop(id, choice);
                        } catch (e) { break; }   // still offline: try again later
                    }
                } finally { sending = false; }
            },
        };
    })();
    window.addEventListener('online', () => { backup.resend(); if (q && backup.get()[q.id]) save(); });

    // ---- Moving freely: Back, the navigator, flags and finishing ----
    function markAnswered(current, answered) {
        const item = document.querySelector('#navigator [data-to="' + current.position + '"]');
        if (!item) return;
        item.dataset.answered = answered ? '1' : '0';
        countNavigator();
    }

    function countNavigator() {
        const items = [...document.querySelectorAll('#navigator [data-to]')];
        const answered = items.filter(i => i.dataset.answered === '1').length;
        const flagged = items.filter(i => i.dataset.flagged === '1').length;
        const out = document.getElementById('navigator-count');
        if (out) out.textContent = answered + ' of ' + items.length + ' answered' + (flagged ? ' · ' + flagged + ' flagged' : '');
        return { answered, flagged, total: items.length };
    }

    async function move(to) {
        if (busy || timeUp) return;
        const current = q;
        current.status.textContent = 'Opening question ' + to + '…';
        await saving;
        if (q === current && !await fetchScreen(root.dataset.goUrl, current.form, { to })) {
            current.status.textContent = 'Could not open it. Check your connection and try again.';
        }
    }

    async function toggleFlag() {
        const button = document.getElementById('flag-btn');
        const flagged = button.getAttribute('aria-pressed') !== 'true';
        try {
            const r = await fetch(root.dataset.flagUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ question: q.id, flagged }),
            });
            if (!r.ok) throw new Error('flag failed');
            button.setAttribute('aria-pressed', flagged ? 'true' : 'false');
            button.textContent = flagged ? 'Flagged ⚑' : 'Flag for review';
            const item = document.querySelector('#navigator [data-to="' + q.position + '"]');
            if (item) item.dataset.flagged = flagged ? '1' : '0';
            countNavigator();
        } catch (e) {
            q.status.textContent = 'Could not change the flag. Check your connection.';
        }
    }

    async function finishExam() {
        if (busy || timeUp) return;
        const { answered, flagged, total } = countNavigator();
        const left = total - answered;
        const notes = [left ? left + ' not answered' : '', flagged ? flagged + ' flagged' : ''].filter(Boolean).join(' and ');
        const current = q;
        if (!await ask('Finish and hand in the exam? ' + (notes ? 'You have ' + notes + '. ' : '') + 'You cannot change your answers afterwards.', 'Hand in')) return;
        if (q !== current || timeUp || busy) return;   // the screen moved on while the box was open

        current.status.textContent = 'Handing in…';
        await saving;
        if (q === current && !await fetchScreen(root.dataset.finishUrl, current.form)) {
            current.status.textContent = 'Not handed in. Check your connection and try again.';
        }
    }

    // ---- Next / Finish ----
    async function next(e) {
        e.preventDefault();
        if (busy) return;
        const current = q;

        if (current.free) {
            if (current.isLast) return finishExam();
            return move(current.position + 1);
        }

        if (!timeUp) {
            if (!selected().length && !await ask('Move on without an answer? You have not chosen one.', 'Move on')) return;
            if (current.isLast && !await ask('Finish and submit the exam? This is the last question.', 'Submit')) return;
            if (q !== current || timeUp || busy) return;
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
                takePhoto?.('return');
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

    // ---- Webcam snapshots (an add-on, only on exams that ask for them) ----
    // A small photo at the start, then at a random moment in each few minutes, and on coming back to the tab.
    // A candidate with no camera, or who says no, writes on: the server only notes it.
    function takePhoto(reason) {
        const video = takePhoto.video;
        if (!video || !video.videoWidth || leaving) return;
        const canvas = document.createElement('canvas');
        canvas.width = 320;
        canvas.height = Math.round(320 * video.videoHeight / video.videoWidth);
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(blob => {
            if (!blob) return;
            const body = new FormData();
            body.append('photo', blob, 'photo.jpg');
            body.append('reason', reason);
            fetch(root.dataset.snapshotUrl, { method: 'POST', body, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } }).catch(() => {});
        }, 'image/jpeg', 0.6);
    }

    if (root.dataset.snapshotUrl) {
        const badge = document.getElementById('camera-badge');
        const EVERY_MS = (Number(root.dataset.snapshotEvery) || 300) * 1000;
        const say = (text, on) => { badge.textContent = text; badge.dataset.camera = on ? 'on' : 'off'; badge.classList.remove('hidden'); };
        const later = () => setTimeout(() => { takePhoto('interval'); later(); }, EVERY_MS * (0.5 + Math.random()));
        const failed = e => { say('Camera off', false); send(e && e.name === 'NotAllowedError' ? 'camera_refused' : 'camera_missing'); };

        if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices.getUserMedia({ video: { width: 320, height: 240, facingMode: 'user' }, audio: false })
                .then(stream => {
                    const video = document.createElement('video');
                    video.muted = true;
                    video.playsInline = true;
                    video.srcObject = stream;
                    takePhoto.video = video;
                    return video.play();
                })
                .then(() => { say('Camera on', true); setTimeout(() => takePhoto('start'), 1500); later(); })
                .catch(failed);
        } else {
            failed(null);
        }
    }

    // ---- Sound clips (an add-on, only on exams that ask for them) ----
    // The microphone is listened to for the whole exam, on this computer only: nothing is sent while it is quiet.
    // The room's usual level is learnt as it goes, so a steady hum does not count. When the sound stays well
    // above it for a moment, a short clip is recorded and sent. A candidate with no microphone writes on.
    if (root.dataset.soundUrl) {
        const badge = document.getElementById('mic-badge');
        const CLIP_MS = (Number(root.dataset.clipSeconds) || 15) * 1000;
        const GAP_MS = (Number(root.dataset.clipGapSeconds) || 30) * 1000;
        const TICK_MS = 200, LOUD_FOR_MS = 1200;
        const say = (text, on) => { badge.textContent = text; badge.dataset.microphone = on ? 'on' : 'off'; badge.classList.remove('hidden'); };
        const failed = e => { say('Microphone off', false); send(e && e.name === 'NotAllowedError' ? 'microphone_refused' : 'microphone_missing'); };

        const listen = stream => {
            const Context = window.AudioContext || window.webkitAudioContext;
            if (!Context || !window.MediaRecorder) throw new Error('This browser cannot record sound');

            // Browsers start sound only after a click or key press on the page, which answering soon gives
            const context = new Context();
            const wake = () => { if (context.state === 'suspended') context.resume().catch(() => {}); };
            document.addEventListener('click', wake);
            document.addEventListener('keydown', wake);
            wake();

            const analyser = context.createAnalyser();
            analyser.fftSize = 1024;
            context.createMediaStreamSource(stream).connect(analyser);
            const samples = new Float32Array(analyser.fftSize);
            const type = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg'].find(t => MediaRecorder.isTypeSupported(t)) || '';

            let usual = 0.01, loudFor = 0, recording = false, nextAllowed = 0, loudest = 0;

            const record = () => {
                recording = true;
                loudest = 0;
                nextAllowed = Date.now() + CLIP_MS + GAP_MS;
                const parts = [], began = Date.now();
                const recorder = new MediaRecorder(stream, type ? { mimeType: type, audioBitsPerSecond: 24000 } : { audioBitsPerSecond: 24000 });
                recorder.ondataavailable = e => { if (e.data.size) parts.push(e.data); };
                recorder.onstop = () => {
                    recording = false;
                    if (!parts.length || leaving) return;
                    const clip = new Blob(parts, { type: recorder.mimeType || type || 'audio/webm' });
                    const body = new FormData();
                    body.append('clip', clip, 'clip.' + (clip.type.includes('mp4') ? 'm4a' : clip.type.includes('ogg') ? 'ogg' : 'webm'));
                    body.append('seconds', String(Math.max(1, Math.round((Date.now() - began) / 1000))));
                    body.append('loudness', String(Math.min(100, Math.round(loudest * 300))));
                    fetch(root.dataset.soundUrl, { method: 'POST', body, headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } }).catch(() => {});
                };
                recorder.start();
                setTimeout(() => { if (recorder.state !== 'inactive') recorder.stop(); }, CLIP_MS);
            };

            setInterval(() => {
                if (context.state !== 'running') return;
                analyser.getFloatTimeDomainData(samples);
                let sum = 0;
                for (const s of samples) sum += s * s;
                const level = Math.sqrt(sum / samples.length);

                if (recording) { loudest = Math.max(loudest, level); return; }

                // The usual level falls quickly to a quiet room and rises only slowly with noise
                usual = level < usual ? usual * 0.9 + level * 0.1 : usual * 0.998 + level * 0.002;
                loudFor = level > Math.max(usual * 4, 0.02) ? loudFor + TICK_MS : 0;

                if (loudFor >= LOUD_FOR_MS && Date.now() >= nextAllowed && !leaving) {
                    loudFor = 0;
                    record();
                }
            }, TICK_MS);

            say('Microphone on', true);
        };

        if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices.getUserMedia({ audio: { autoGainControl: false }, video: false })
                .then(stream => listen(stream))
                .catch(failed);
        } else {
            failed(null);
        }
    }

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
