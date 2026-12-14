#!/usr/bin/env node
/**
 * Exam-day load test for ExamSphere.
 *
 * Plays many candidates at once, each doing what the real exam page does:
 * sign in, start the exam, begin the section, then for every question send a heartbeat
 * every 5 seconds, autosave a choice and press Next, until the exam is submitted.
 * It reports how fast the server answered and how many requests failed.
 *
 * Prepare the candidates on the site first (never on the live site):
 *   php artisan exams:load-test --candidates=100 --pin=123456
 *
 * Then run from your own computer (Node 18 or later, nothing to install):
 *   node tests/Load/exam-load-test.mjs --url=https://your-copy.onrender.com --candidates=100 --pin=123456
 *
 * Options:
 *   --url          the site to test (required)
 *   --candidates   how many candidates to play (default 100; must not exceed what was prepared)
 *   --pin          the PIN the setup command printed (required)
 *   --start        first candidate number, to split a run across machines (default 1)
 *   --ramp         seconds over which candidates sign in; 0 = all at once like a real start (default 30)
 *   --think-min    shortest time a candidate spends on a question, in seconds (default 5)
 *   --think-max    longest time a candidate spends on a question, in seconds (default 20)
 *   --heartbeat    seconds between heartbeats, as the exam page does (default 15)
 *   --max-minutes  stop everything after this long (default 60)
 *
 * Remove the candidates afterwards: php artisan exams:load-test --cleanup
 */

// ---------- Options ----------

const args = Object.fromEntries(process.argv.slice(2).map(a => {
    const [k, ...v] = a.replace(/^--/, '').split('=');
    return [k, v.length ? v.join('=') : 'true'];
}));

const BASE = (args.url || '').replace(/\/+$/, '');
const PIN = args.pin || '';
const COUNT = Number(args.candidates ?? 100);
const FIRST = Number(args.start ?? 1);
const RAMP_S = Number(args.ramp ?? 30);
const THINK_MIN_S = Number(args['think-min'] ?? 5);
const THINK_MAX_S = Number(args['think-max'] ?? 20);
const HEARTBEAT_S = Number(args.heartbeat ?? 15);
const MAX_MINUTES = Number(args['max-minutes'] ?? 60);
const REQUEST_TIMEOUT_MS = 30_000;

if (!BASE || !/^\d{6}$/.test(PIN)) {
    console.error('Usage: node tests/Load/exam-load-test.mjs --url=https://your-copy.onrender.com --pin=123456 [--candidates=100]');
    console.error('Prepare candidates first with: php artisan exams:load-test --candidates=100 --pin=123456');
    process.exit(1);
}

const number = i => 'LT' + String(i).padStart(4, '0');
const sleep = ms => new Promise(r => setTimeout(r, ms));
const between = (min, max) => min + Math.random() * (max - min);

// ---------- Measurements ----------

const stats = new Map();   // label -> { times: [], errors: 0, statuses: Map }
const startedAt = Date.now();
let requests = 0, failures = 0, finished = 0, gaveUp = 0, active = 0, stopping = false;

function record(label, ms, ok, status) {
    if (!stats.has(label)) stats.set(label, { times: [], errors: 0, statuses: new Map() });
    const s = stats.get(label);
    s.times.push(ms);
    s.statuses.set(status, (s.statuses.get(status) || 0) + 1);
    requests++;
    if (!ok) { s.errors++; failures++; }
}

function percentile(sorted, p) {
    if (!sorted.length) return 0;
    return sorted[Math.min(sorted.length - 1, Math.ceil(p / 100 * sorted.length) - 1)];
}

// ---------- One candidate's browser ----------

class Candidate {
    constructor(i) {
        this.i = i;
        this.number = number(i);
        this.cookies = new Map();
        this.token = null;
        this.screen = null;     // { question, options[], isLast } for the question on screen
    }

    cookieHeader() {
        return [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ');
    }

    keepCookies(response) {
        for (const c of response.headers.getSetCookie?.() ?? []) {
            const [pair] = c.split(';');
            const at = pair.indexOf('=');
            this.cookies.set(pair.slice(0, at).trim(), pair.slice(at + 1).trim());
        }
    }

    /** One request, timed. ok() decides whether the answer counts as a success. */
    async send(label, path, { method = 'GET', form, json, screen = false, ok = r => r.status < 400 } = {}) {
        const headers = { 'Accept': screen || json !== undefined ? 'application/json' : 'text/html', 'Cookie': this.cookieHeader() };
        let body;
        if (form) {
            const p = new URLSearchParams();
            for (const [k, v] of Object.entries(form)) (Array.isArray(v) ? v : [v]).forEach(x => p.append(Array.isArray(v) ? k + '[]' : k, String(x)));
            body = p.toString();
            headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        if (json) { body = JSON.stringify(json); headers['Content-Type'] = 'application/json'; }
        if (method !== 'GET' && this.token) headers['X-CSRF-TOKEN'] = this.token;
        if (screen) headers['X-Exam-Screen'] = '1';

        const t0 = performance.now();
        let response;
        try {
            response = await fetch(BASE + path, { method, headers, body, redirect: 'manual', signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS) });
            this.keepCookies(response);
            const text = await response.text();
            const ms = performance.now() - t0;
            const good = ok(response);
            record(label, ms, good, response.status);
            return { status: response.status, location: response.headers.get('location') || '', text, good };
        } catch (e) {
            record(label, performance.now() - t0, false, e.name === 'TimeoutError' ? 'timeout' : 'network');
            return { status: 0, location: '', text: '', good: false };
        }
    }

    readToken(html) {
        const m = html.match(/name="_token" value="([^"]+)"/) || html.match(/data-csrf="([^"]+)"/);
        if (m) this.token = m[1];
    }

    readQuestion(html) {
        const question = Number((html.match(/data-question="(\d+)"/) || [])[1]);
        if (!question) return null;
        const options = [...html.matchAll(/name="selected\[\]" value="(\d+)"/g)].map(m => Number(m[1]));
        return { question, options, isLast: /data-is-last="1"/.test(html) };
    }

    /** Takes a JSON screen from the server. Returns 'question', 'finished' or 'lost'. */
    takeScreen(r) {
        if (!r.good) return 'lost';
        let data;
        try { data = JSON.parse(r.text); } catch { return 'lost'; }
        if (data.redirect) return data.redirect.includes('/exam/finished') ? 'finished' : 'lost';
        this.screen = this.readQuestion(data.html || '');
        return this.screen ? 'question' : 'lost';
    }

    async signIn() {
        const page = await this.send('1 login page', '/exam/login');
        this.readToken(page.text);
        const login = await this.send('2 sign in', '/exam/login', {
            method: 'POST', form: { _token: this.token, exam_number: this.number, pin: PIN },
            ok: r => r.status === 302 && (r.headers.get('location') || '').includes('/exam/dashboard'),
        });
        if (!login.good) throw new Error(`could not sign in (status ${login.status}${login.location ? ' to ' + login.location : ''})`);

        const dashboard = await this.send('3 dashboard', '/exam/dashboard');
        this.readToken(dashboard.text);
        const begin = await this.send('4 start exam', '/exam/begin', {
            method: 'POST', form: { _token: this.token, agree: 1 },
            ok: r => r.status === 302 && (r.headers.get('location') || '').includes('/exam/take'),
        });
        if (!begin.good) throw new Error(`could not start the exam (status ${begin.status})`);

        const take = await this.send('5 exam page', '/exam/take');
        this.readToken(take.text);
    }

    async heartbeatLoop(signal) {
        while (!signal.stop && !stopping) {
            await sleep(HEARTBEAT_S * 1000);
            if (signal.stop || stopping) break;
            await this.send('7 heartbeat', '/exam/take/state?visible=1', { json: null });
        }
    }

    async run() {
        await this.signIn();

        let state = this.takeScreen(await this.send('6 begin section', '/exam/take/section', { method: 'POST', form: { _token: this.token }, screen: true }));
        const beat = { stop: false };
        const beating = this.heartbeatLoop(beat);

        try {
            while (state === 'question' && !stopping) {
                const { question, options } = this.screen;
                const choice = options[Math.floor(Math.random() * options.length)];

                // Reading the question, then choosing (autosaved), sometimes changing their mind
                await sleep(between(THINK_MIN_S, THINK_MAX_S) * 1000 * 0.6);
                let save = await this.send('8 autosave', '/exam/take/answer', { method: 'POST', json: { question, selected: [choice] }, ok: r => r.status === 200 });
                if (Math.random() < 0.25) {
                    await sleep(between(1, 3) * 1000);
                    save = await this.send('8 autosave', '/exam/take/answer', { method: 'POST', json: { question, selected: [options[0]] }, ok: r => r.status === 200 });
                }
                await sleep(between(THINK_MIN_S, THINK_MAX_S) * 1000 * 0.4);

                // 409 means the server moved on (time ran out): ask for the current screen, as the page does
                if (save.status === 409) {
                    state = this.takeScreen(await this.send('9 resync', '/exam/take', { screen: true }));
                    continue;
                }

                state = this.takeScreen(await this.send('9 next question', '/exam/take/next', {
                    method: 'POST', form: { _token: this.token, question, selected: [choice] }, screen: true,
                }));
            }
        } finally {
            beat.stop = true;
            await beating;
        }

        if (state === 'finished') {
            await this.send('10 finished page', '/exam/finished');
            return true;
        }
        throw new Error(stopping ? 'stopped at the time limit' : 'lost the exam page (see failed requests)');
    }
}

// ---------- Run ----------

const problems = new Map();

async function play(i) {
    await sleep(COUNT > 1 ? (RAMP_S * 1000 * (i - FIRST)) / (COUNT - 1) : 0);
    if (stopping) return;
    active++;
    try {
        await new Candidate(i).run();
        finished++;
    } catch (e) {
        gaveUp++;
        problems.set(e.message, (problems.get(e.message) || 0) + 1);
    } finally {
        active--;
    }
}

function progress() {
    const secs = Math.round((Date.now() - startedAt) / 1000);
    const rate = (requests / Math.max(1, secs)).toFixed(1);
    console.log(`[${String(Math.floor(secs / 60)).padStart(2, '0')}:${String(secs % 60).padStart(2, '0')}] taking the exam ${active}, finished ${finished}, gave up ${gaveUp} | requests ${requests} (${rate}/s), failed ${failures}`);
}

function report() {
    const secs = (Date.now() - startedAt) / 1000;
    console.log('\n=== Results ===');
    console.log(`${COUNT} candidates over ${Math.round(secs)}s: ${finished} finished, ${gaveUp} gave up.`);
    console.log(`${requests} requests, ${(requests / secs).toFixed(1)} per second on average, ${failures} failed (${(100 * failures / Math.max(1, requests)).toFixed(2)}%).\n`);

    const rows = [...stats].sort(([a], [b]) => parseInt(a) - parseInt(b)).map(([label, s]) => {
        const t = [...s.times].sort((a, b) => a - b);
        const codes = [...s.statuses].map(([k, v]) => `${k}×${v}`).join(' ');
        return { step: label.replace(/^\d+ /, ''), requests: t.length, failed: s.errors, 'median ms': Math.round(percentile(t, 50)), 'p95 ms': Math.round(percentile(t, 95)), 'p99 ms': Math.round(percentile(t, 99)), 'max ms': Math.round(t[t.length - 1] || 0), statuses: codes };
    });
    console.table(rows);

    if (problems.size) {
        console.log('Why candidates gave up:');
        for (const [why, n] of problems) console.log(`  ${n} × ${why}`);
    }

    // What matters on exam day: autosave and Next must stay quick, and nothing may fail
    const key = ['8 autosave', '9 next question', '7 heartbeat'].map(l => stats.get(l)).filter(Boolean);
    const p95 = Math.max(0, ...key.map(s => percentile([...s.times].sort((a, b) => a - b), 95)));
    const failRate = failures / Math.max(1, requests);
    console.log('\nVerdict:');
    if (gaveUp === 0 && failRate === 0 && p95 < 1000) console.log(`  PASS: every candidate finished, nothing failed, and 95% of exam requests answered within ${Math.round(p95)} ms.`);
    else if (gaveUp === 0 && failRate < 0.005 && p95 < 2500) console.log(`  BORDERLINE: everyone finished, but the slowest 5% of exam requests took up to ${Math.round(p95)} ms. Candidates would notice; consider a bigger server.`);
    else console.log(`  FAIL: ${gaveUp} candidates gave up, ${(100 * failRate).toFixed(2)}% of requests failed, slowest 5% took ${Math.round(p95)} ms. This server is not ready for ${COUNT} candidates.`);
}

console.log(`Load test against ${BASE}: candidates ${number(FIRST)} to ${number(FIRST + COUNT - 1)}, signing in over ${RAMP_S}s, ${THINK_MIN_S}-${THINK_MAX_S}s per question.\n`);
const ticker = setInterval(progress, 10_000);
const limit = setTimeout(() => { stopping = true; console.log(`\nStopping: reached --max-minutes=${MAX_MINUTES}.`); }, MAX_MINUTES * 60_000);
process.on('SIGINT', () => { if (stopping) process.exit(1); stopping = true; console.log('\nStopping (Ctrl+C again to quit at once)...'); });

await Promise.all(Array.from({ length: COUNT }, (_, k) => play(FIRST + k)));

clearInterval(ticker);
clearTimeout(limit);
progress();
report();
process.exit(gaveUp === 0 && failures === 0 ? 0 : 1);
