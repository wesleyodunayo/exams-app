/**
 * Exam-day load test for ExamSphere, for k6 (https://k6.io). Plays many candidates at once, each doing what
 * the real exam page does: sign in, start the exam, then for every question read it, choose an answer
 * (saved at once, sometimes changed), send the heartbeat every 15 seconds and press Next, until the
 * exam is handed in. It works with all three exam movements: a timer on each question, one time limit
 * forward only, and one time limit moving freely (pressing Finish on the last question).
 *
 * 1. Prepare the candidates on a copy of the site, never on the live one:
 *      php artisan exams:load-test --candidates=500 --pin=123456
 *    Add --movement=whole_free (or whole_forward) to test that kind of exam.
 *
 * 2. Run from a computer other than the server, so the test does not slow the server down itself:
 *      k6 run -e URL=https://loadtest.example.com -e CANDIDATES=500 -e PIN=123456 tests/Load/exam-load-test.k6.js
 *
 *    Settings (all with -e NAME=value):
 *      URL          the site's address (required)
 *      PIN          the PIN the setup command printed (required)
 *      CANDIDATES   how many candidates to play (default 500; no more than were prepared)
 *      START        the first candidate number, to split a run across computers (default 1)
 *      RAMP         seconds over which candidates sign in; 0 = all at the same moment (default 60)
 *      THINK_MIN    shortest time on a question, in seconds (default 5)
 *      THINK_MAX    longest time on a question, in seconds (default 20)
 *      HEARTBEAT    seconds between heartbeats, as the exam page (default 15)
 *      MAX_MINUTES  stop after this long (default 60)
 *
 * 3. Read the verdict at the end. k6 also exits with an error when a limit was missed:
 *    - no candidate gave up, and fewer than 1 request in 200 failed;
 *    - 95% of autosaves, Next presses and heartbeats answered within 1 second.
 *
 * 4. Remove the candidates: the same setup command with --cleanup instead of the other options.
 */

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';

const BASE = (__ENV.URL || '').replace(/\/+$/, '');
const PIN = __ENV.PIN || '';
const COUNT = Number(__ENV.CANDIDATES || 500);
const FIRST = Number(__ENV.START || 1);
const RAMP_S = Number(__ENV.RAMP ?? 60);
const THINK_MIN_S = Number(__ENV.THINK_MIN || 5);
const THINK_MAX_S = Number(__ENV.THINK_MAX || 20);
const HEARTBEAT_S = Number(__ENV.HEARTBEAT || 15);
const MAX_MINUTES = Number(__ENV.MAX_MINUTES || 60);

if (!BASE || !/^\d{6}$/.test(PIN)) {
    throw new Error('Give the address and the PIN: k6 run -e URL=https://loadtest.example.com -e PIN=123456 tests/Load/exam-load-test.k6.js');
}

const finished = new Counter('candidates_finished');
const gaveUp = new Counter('candidates_gave_up');

// What the exam needs to stay usable
const EXAM_REQUESTS = ['autosave', 'next question', 'heartbeat'];

export const options = {
    scenarios: {
        exam: { executor: 'per-vu-iterations', vus: COUNT, iterations: 1, maxDuration: `${MAX_MINUTES}m`, gracefulStop: '30s' },
    },
    thresholds: {
        candidates_gave_up: ['count==0'],
        http_req_failed: ['rate<0.005'],
        ...Object.fromEntries(EXAM_REQUESTS.map(name => [`http_req_duration{name:${name}}`, ['p(95)<1000']])),
    },
    summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

const OK = http.expectedStatuses(200, 302);
// 409: the server moved on (the question's time ran out); the page asks for the current screen
const SAVED_OR_MOVED_ON = http.expectedStatuses(200, 409);

const number = i => 'LT' + String(i).padStart(4, '0');
const between = (min, max) => min + Math.random() * (max - min);

/** Form fields, with selected[] repeated as the exam page sends it. */
function form(fields) {
    return Object.entries(fields)
        .flatMap(([key, value]) => Array.isArray(value)
            ? value.map(v => `${encodeURIComponent(key + '[]')}=${encodeURIComponent(v)}`)
            : [`${encodeURIComponent(key)}=${encodeURIComponent(value)}`])
        .join('&');
}

class Candidate {
    constructor(i) {
        this.number = number(i);
        this.token = '';
        this.screen = null; // { question, options, isLast, free } for the question on screen
        this.lastBeat = Date.now();
    }

    request(method, path, name, { body = null, json = false, screen = false, expect = OK } = {}) {
        const headers = { Accept: screen || json ? 'application/json' : 'text/html' };
        if (screen) headers['X-Exam-Screen'] = '1';
        if (method !== 'GET' && this.token) headers['X-CSRF-TOKEN'] = this.token;
        if (body !== null) headers['Content-Type'] = json ? 'application/json' : 'application/x-www-form-urlencoded';

        return http.request(method, BASE + path, body, { headers, redirects: 0, tags: { name }, responseCallback: expect, timeout: '30s' });
    }

    readToken(html) {
        const match = (html || '').match(/name="_token" value="([^"]+)"/) || (html || '').match(/data-csrf="([^"]+)"/);
        if (match) this.token = match[1];
    }

    /** The question in a screen's HTML, or null. */
    readQuestion(html) {
        const question = Number(((html || '').match(/data-question="(\d+)"/) || [])[1]);
        if (!question) return null;
        const options = [...html.matchAll(/name="selected\[\]" value="(\d+)"/g)].map(m => Number(m[1]));
        return { question, options, isLast: /data-is-last="1"/.test(html), free: /data-free="1"/.test(html) };
    }

    /** What the server sent: 'question', 'start' (a section or exam to begin), 'paused', 'finished' or 'lost'. */
    takeScreen(response) {
        if (response.status !== 200) return 'lost';
        let data;
        try { data = response.json(); } catch (e) { return 'lost'; }
        if (data.redirect) {
            if (data.redirect.includes('/exam/finished')) return 'finished';
            return /\/exam\/take$/.test(data.redirect) ? 'paused' : 'lost';
        }
        if (data.screen === 'intro' || data.screen === 'start') return 'start';
        this.screen = this.readQuestion(data.html);
        return this.screen ? 'question' : 'lost';
    }

    /** Wait as a candidate reads, with the heartbeat going out on time as the page sends it. */
    wait(seconds) {
        const until = Date.now() + seconds * 1000;
        while (Date.now() < until) {
            const nextBeat = this.lastBeat + HEARTBEAT_S * 1000;
            if (nextBeat <= Date.now()) {
                this.request('GET', '/exam/take/state?visible=1', 'heartbeat', { json: true });
                this.lastBeat = Date.now();
                continue;
            }
            sleep(Math.max(0, Math.min(until, nextBeat) - Date.now()) / 1000);
        }
    }

    signIn() {
        const page = this.request('GET', '/exam/login', 'login page');
        this.readToken(page.body);

        const login = this.request('POST', '/exam/login', 'sign in', { body: form({ _token: this.token, exam_number: this.number, pin: PIN }) });
        if (!check(login, { 'signed in': r => r.status === 302 && (r.headers.Location || '').includes('/exam/dashboard') })) {
            throw new Error(`could not sign in (status ${login.status})`);
        }

        const dashboard = this.request('GET', '/exam/dashboard', 'dashboard');
        this.readToken(dashboard.body);

        const begin = this.request('POST', '/exam/begin', 'start exam', { body: form({ _token: this.token, agree: 1 }) });
        if (!check(begin, { 'exam started': r => r.status === 302 && (r.headers.Location || '').includes('/exam/take') })) {
            throw new Error(`could not start the exam (status ${begin.status})`);
        }

        const take = this.request('GET', '/exam/take', 'exam page');
        this.readToken(take.body);
        this.lastBeat = Date.now();
    }

    run() {
        this.signIn();
        let state = this.takeScreen(this.request('GET', '/exam/take', 'exam screen', { screen: true }));

        while (state === 'question' || state === 'start' || state === 'paused') {
            if (state === 'paused') {
                this.wait(HEARTBEAT_S); // the invigilator paused the sitting; the page waits, then asks again
                state = this.takeScreen(this.request('GET', '/exam/take', 'resync', { screen: true }));
                continue;
            }
            if (state === 'start') {
                this.wait(between(1, 3)); // reading the instructions
                state = this.takeScreen(this.request('POST', '/exam/take/section', 'begin', { body: form({ _token: this.token }), screen: true }));
                continue;
            }

            const { question, options, isLast, free } = this.screen;
            let choice = options[Math.floor(Math.random() * options.length)];
            const think = between(THINK_MIN_S, THINK_MAX_S);

            // Reading, then choosing (saved at once), sometimes changing their mind
            this.wait(think * 0.6);
            let save = this.request('POST', '/exam/take/answer', 'autosave', { body: JSON.stringify({ question, selected: [choice] }), json: true, expect: SAVED_OR_MOVED_ON });
            if (save.status === 200 && Math.random() < 0.25) {
                this.wait(between(1, 3));
                choice = options[0];
                save = this.request('POST', '/exam/take/answer', 'autosave', { body: JSON.stringify({ question, selected: [choice] }), json: true, expect: SAVED_OR_MOVED_ON });
            }
            check(save, { 'answer saved': r => r.status === 200 || r.status === 409 });
            this.wait(think * 0.4);

            if (save.status === 409) {
                state = this.takeScreen(this.request('GET', '/exam/take', 'resync', { screen: true }));
                continue;
            }

            const fields = form({ _token: this.token, question, selected: [choice] });
            state = free && isLast
                ? this.takeScreen(this.request('POST', '/exam/take/finish', 'finish', { body: fields, screen: true }))
                : this.takeScreen(this.request('POST', '/exam/take/next', 'next question', { body: fields, screen: true }));
        }

        if (state !== 'finished') {
            throw new Error('lost the exam page (see the failed requests)');
        }

        this.request('GET', '/exam/finished', 'finished page');
    }
}

export default function () {
    // Candidates arrive over RAMP seconds, as a hall fills up
    sleep(COUNT > 1 ? (RAMP_S * (__VU - 1)) / (COUNT - 1) : 0);

    const candidate = new Candidate(FIRST + __VU - 1);
    try {
        candidate.run();
        finished.add(1);
    } catch (e) {
        gaveUp.add(1);
        console.warn(`${candidate.number}: ${e.message}`);
    }
}

export function handleSummary(data) {
    const metric = name => data.metrics[name];
    const count = name => (metric(name) ? metric(name).values.count : 0);
    const rows = Object.keys(data.metrics)
        .filter(name => name.startsWith('http_req_duration{name:'))
        .map(name => {
            const v = data.metrics[name].values;
            return `  ${name.slice(23, -1).padEnd(15)} median ${String(Math.round(v.med)).padStart(6)} ms   p95 ${String(Math.round(v['p(95)'])).padStart(6)} ms   p99 ${String(Math.round(v['p(99)'])).padStart(6)} ms   max ${String(Math.round(v.max)).padStart(6)} ms`;
        });

    const failedRate = metric('http_req_failed') ? metric('http_req_failed').values.rate : 0;
    const p95 = Math.max(0, ...EXAM_REQUESTS.map(name => (data.metrics[`http_req_duration{name:${name}}`] || { values: { 'p(95)': 0 } }).values['p(95)']));
    const gave = count('candidates_gave_up');
    const verdict = gave === 0 && failedRate === 0 && p95 < 1000
        ? `PASS: every candidate finished, nothing failed, and 95% of exam requests answered within ${Math.round(p95)} ms.`
        : gave === 0 && failedRate < 0.005 && p95 < 2500
            ? `BORDERLINE: everyone finished, but the slowest 5% of exam requests took up to ${Math.round(p95)} ms. Candidates would notice; consider a bigger server.`
            : `FAIL: ${gave} candidates gave up, ${(100 * failedRate).toFixed(2)}% of requests failed, the slowest 5% of exam requests took ${Math.round(p95)} ms. This server is not ready for ${COUNT} candidates.`;

    const text = [
        '',
        '=== ExamSphere load test ===',
        `${COUNT} candidates (${number(FIRST)} to ${number(FIRST + COUNT - 1)}) against ${BASE}`,
        `${count('candidates_finished')} finished, ${gave} gave up. ${count('http_reqs')} requests, ${(100 * failedRate).toFixed(2)}% failed.`,
        '',
        'Time to answer, by step:',
        ...rows,
        '',
        `Verdict: ${verdict}`,
        '',
    ].join('\n');

    return { stdout: text };
}
