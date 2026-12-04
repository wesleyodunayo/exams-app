<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Appeal;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptQuestion;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Services\AttemptService;
use App\Services\TimeGrantService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

/*
 * Time lost to a power or network fault. An outage is simulated the way it really happens: time passes while the
 * candidate is offline, then their page loads again and the server closes the question that ran out.
 */

function tgUser(string $role = 'exam_officer', ?string $fileNumber = null): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false, 'file_number' => $fileNumber])->save();

    return $user;
}

/** A sitting that is under way, with a paper of $n questions (60 seconds each). */
function tgSitting(int $n = 4, array $exam = []): array
{
    $tag = uniqid();
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => "Cadre {$tag}", 'code' => "T{$tag}"]);
    $exam = Exam::create($exam + ['exam_category_id' => $category->id, 'title' => "Time Exam {$tag}", 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown']);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => $n, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $topic = Topic::create(['name' => "Topic {$tag}"]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 20, 'status' => 'open', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subDay(), 'frozen_at' => now()->subDay()]);

    $questions = collect(range(1, $n))->map(function ($i) use ($topic, $paper, $section) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}: which is right?", 'status' => 'approved']);
        foreach (['A', 'B', 'C', 'D'] as $k => $l) {
            QuestionOption::create(['question_id' => $q->id, 'body' => "Option {$l}", 'is_correct' => $k === 0, 'position' => $k + 1]);
        }
        ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);

        return $q->load('options');
    });

    return compact('exam', 'section', 'sitting', 'paper', 'questions');
}

/** A candidate who is part-way through the exam. Q1 has been served and its clock is running. */
function tgCandidate(array $w, array $o = []): array
{
    $tag = uniqid();
    $c = StaffCandidate::create(['file_number' => $o['file'] ?? "FN/{$tag}", 'surname' => 'Okoro', 'first_name' => 'Ada', 'email' => "ada{$tag}@example.com"]);
    $reg = ExamRegistration::create([
        'exam_id' => $w['exam']->id, 'exam_session_id' => $w['sitting']->id, 'candidate_type' => 'staff', 'candidate_id' => $c->id, 'seat_number' => '1',
        'status' => 'in_progress', 'admitted_at' => now()->subMinutes(50), 'pin_hash' => bcrypt('123456'), 'pin_expires_at' => $w['sitting']->ends_at->copy()->addHour(),
    ]);
    $attempt = Attempt::create(['exam_registration_id' => $reg->id, 'exam_paper_id' => $w['paper']->id, 'status' => 'in_progress', 'started_at' => now(), 'session_token_hash' => hash('sha256', 'tok')]);

    $aqs = collect();
    foreach ($w['questions'] as $i => $q) {
        $pq = ExamPaperQuestion::where('exam_paper_id', $w['paper']->id)->where('question_id', $q->id)->first();
        $aqs->push(AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $w['section']->id, 'position' => $i + 1,
            'option_order' => $q->options->sortBy('position')->pluck('id')->all(), 'seconds_allowed' => 60, 'status' => 'pending',
        ]));
    }

    // Q1 is on screen with its clock running
    $aqs[0]->update(['served_at' => now(), 'deadline_at' => now()->addSeconds(60)]);

    return ['registration' => $reg, 'attempt' => $attempt, 'aqs' => $aqs->map->fresh(), 'candidate' => $c];
}

function tgSession(ExamRegistration $reg): array
{
    return [CandidateAuth::SESSION_KEY => $reg->id, 'attempt_token' => 'tok'];
}

/** The candidate's page loads (as after the connection comes back). */
function tgReconnect(array $cand)
{
    return test()->withSession(tgSession($cand['registration']))->get(route('candidate.exam.take'));
}

function tgPick(AttemptQuestion $aq, int $position = 2): void
{
    $aq->update(['selected_option_ids' => [$aq->paperQuestion->question->options->sortBy('position')[$position - 1]->id], 'answered_at' => now()]);
}

function tgGrant(array $cand, int $seconds = 60, string $reason = 'Power cut in the lab', ?User $by = null)
{
    return test()->actingAs($by ?? tgUser())->post(route('invigilator.time.store', $cand['registration']), ['seconds' => $seconds, 'reason' => $reason]);
}

/** Q1 ran out while the candidate was offline for $minutes; they have just reconnected. */
function tgOutage(array $cand, int $minutes = 5): void
{
    test()->travel($minutes)->minutes();
    tgReconnect($cand);
}

// ---------------------------------------------------------------------------------------------------------------
// What a lost connection does, and putting it right
// ---------------------------------------------------------------------------------------------------------------

it('closes the question that ran out during an outage, and shows the evidence for giving it back', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgPick($cand['aqs'][0]);

    tgOutage($cand);

    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out')->and($cand['aqs'][1]->fresh()->served_at)->not->toBeNull();

    $plan = app(TimeGrantService::class)->plan($cand['attempt']->fresh());
    expect($plan['mode'])->toBe('reopen')->and($plan['question']->position)->toBe(1)->and($plan['likely'])->toBeTrue()->and($plan['gap'])->toBeGreaterThanOrEqual(200);

    $this->actingAs(tgUser())->get(route('invigilator.time.create', $cand['registration']))->assertOk()
        ->assertSee('This looks like a lost connection')->assertSee('Question')->assertSee('Give time back');
});

it('puts the lost question back with its saved answer, and starts the next one again afterwards', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgPick($cand['aqs'][0], 3);
    $saved = $cand['aqs'][0]->fresh()->selected_option_ids;

    tgOutage($cand);
    tgGrant($cand, 45)->assertRedirect(route('invigilator.sittings.show', $w['sitting']))->assertSessionHas('status', fn ($s) => str_contains($s, 'Question 1 was put back with 45 seconds'));

    [$q1, $q2] = [$cand['aqs'][0]->fresh(), $cand['aqs'][1]->fresh()];
    expect($q1->status)->toBe('pending')->and($q1->selected_option_ids)->toBe($saved)->and($q1->is_correct)->toBeNull()->and($q1->marks_awarded)->toBeNull()
        ->and($q1->deadline_at->diffInSeconds(now(), true))->toBeBetween(44, 46)
        ->and($q2->served_at)->toBeNull()->and($q2->deadline_at)->toBeNull();

    // After a refresh the candidate is back on question 1 with the time given
    tgReconnect($cand)->assertOk()->assertSee('Question 1');
    expect($q1->fresh()->status)->toBe('pending');

    $event = AttemptEvent::where('event_type', 'time_granted')->first();
    expect($event->meta)->toMatchArray(['mode' => 'reopen', 'position' => 1, 'seconds' => 45, 'reason' => 'Power cut in the lab', 'outage_likely' => true])
        ->and($event->recorded_by)->not->toBeNull();
});

it('logs a grant as a sensitive audit entry against the candidate', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $officer = tgUser();
    tgOutage($cand);

    tgGrant($cand, 60, 'Power cut in the lab', $officer);

    $log = AuditLog::where('action', 'reg.time_granted')->first();
    expect($log)->not->toBeNull()->and($log->isSensitive())->toBeTrue()->and($log->actor_id)->toBe($officer->id)
        ->and($log->subject_id)->toBe($cand['registration']->id)->and($log->reason)->toBe('Power cut in the lab');
});

it('extends a question that has run out but has not been closed yet', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $this->travel(5)->minutes();   // offline; nobody has reloaded the page, so nothing has been closed

    expect($cand['aqs'][0]->fresh()->status)->toBe('pending')->and(app(TimeGrantService::class)->plan($cand['attempt'])['mode'])->toBe('extend');

    tgGrant($cand, 30)->assertSessionHas('status', fn ($s) => str_contains($s, 'now has 30 seconds'));

    expect($cand['aqs'][0]->fresh()->deadline_at->diffInSeconds(now(), true))->toBeBetween(29, 31);
    tgReconnect($cand)->assertOk();
    expect($cand['aqs'][0]->fresh()->status)->toBe('pending');   // not timed out when they come back
});

it('never makes a running question shorter', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $before = $cand['aqs'][0]->deadline_at;   // 60 seconds left

    tgGrant($cand, 10);

    expect($cand['aqs'][0]->fresh()->deadline_at->getTimestamp())->toBe($before->getTimestamp());
});

it('gives back at most one full timer, however much is asked for', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgOutage($cand);

    tgGrant($cand, 3600);

    expect(AttemptEvent::where('event_type', 'time_granted')->first()->meta['seconds'])->toBe(60);
    $this->actingAs(tgUser())->post(route('invigilator.time.store', $cand['registration']), ['seconds' => 2, 'reason' => 'Too little'])->assertSessionHasErrors('seconds');
});

it('needs a reason', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgOutage($cand);

    tgGrant($cand, 60, '')->assertSessionHasErrors('reason');
    tgGrant($cand, 60, 'no')->assertSessionHasErrors('reason');

    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out')->and(AttemptEvent::where('event_type', 'time_granted')->count())->toBe(0);
});

it('cannot put a question back once the candidate has moved on and answered the next one', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgOutage($cand);
    tgPick($cand['aqs'][1]->fresh());

    $plan = app(TimeGrantService::class)->plan($cand['attempt']->fresh());
    expect($plan['mode'])->toBeNull()->and($plan['why'])->toContain('moved on');

    tgGrant($cand)->assertSessionHas('error');
    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out');
});

it('has nothing to give back when no question was lost', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $cand['aqs'][0]->update(['status' => 'answered']);   // finished normally; Q2 not started

    expect(app(TimeGrantService::class)->plan($cand['attempt'])['mode'])->toBeNull();
    $this->actingAs(tgUser())->get(route('invigilator.time.create', $cand['registration']))->assertOk()->assertSee('nothing to give back');
});

it('tells an ordinary timeout from a lost connection', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);

    $this->travel(61)->seconds();   // the candidate was online: the page reloads and the question closes at once
    tgReconnect($cand);

    $plan = app(TimeGrantService::class)->plan($cand['attempt']->fresh());
    expect($plan['mode'])->toBe('reopen')->and($plan['likely'])->toBeFalse();

    $this->actingAs(tgUser())->get(route('invigilator.time.create', $cand['registration']))->assertOk()->assertSee('This looks like an ordinary timeout');

    // The invigilator can still decide for themselves, and the log records that no outage was evident
    tgGrant($cand, 60, 'I saw the screen freeze');
    expect(AttemptEvent::where('event_type', 'time_granted')->first()->meta['outage_likely'])->toBeFalse();
});

// ---------------------------------------------------------------------------------------------------------------
// Limits
// ---------------------------------------------------------------------------------------------------------------

it('limits an invigilator, but not an exam officer', function () {
    $w = tgSitting(6);
    $cand = tgCandidate($w);
    $invigilator = tgUser('invigilator');
    $limit = Settings::int('exam.max_time_grants');

    for ($i = 0; $i < $limit; $i++) {
        tgOutage($cand, 2);
        tgGrant($cand, 60, "Outage number {$i}", $invigilator)->assertSessionHas('status');
    }

    tgOutage($cand, 2);
    tgGrant($cand, 60, 'One more outage', $invigilator)->assertSessionHas('error', fn ($e) => str_contains($e, 'Ask an exam officer'));
    $this->actingAs($invigilator)->get(route('invigilator.time.create', $cand['registration']))->assertOk()->assertSee("{$limit} of {$limit}")->assertSee('The limit has been reached');

    tgGrant($cand, 60, 'Officer decides it is fair', tgUser('exam_officer'))->assertSessionHas('status');
    tgOutage($cand, 2);
    tgGrant($cand, 60, 'Super admin too', tgUser('super_admin'))->assertSessionHas('status');

    expect(AttemptEvent::where('event_type', 'time_granted')->count())->toBe($limit + 2);
});

it('follows the limit set in system settings', function () {
    app(Settings::class)->save(['exam.max_time_grants' => 1], null);
    $w = tgSitting(4);
    $cand = tgCandidate($w);
    $invigilator = tgUser('invigilator');

    tgOutage($cand, 2);
    tgGrant($cand, 60, 'First outage', $invigilator)->assertSessionHas('status');
    tgOutage($cand, 2);
    tgGrant($cand, 60, 'Second outage', $invigilator)->assertSessionHas('error');
});

// ---------------------------------------------------------------------------------------------------------------
// The last question
// ---------------------------------------------------------------------------------------------------------------

it('reopens an exam that ended because the last question ran out during an outage, while results are not out', function () {
    $w = tgSitting(1);
    $cand = tgCandidate($w);
    tgPick($cand['aqs'][0], 1);   // the correct option, saved before the fault

    tgOutage($cand);   // reconnecting closes the only question, which finishes the exam
    expect($cand['attempt']->fresh()->status)->toBe('submitted')->and(Result::where('attempt_id', $cand['attempt']->id)->exists())->toBeTrue();

    tgGrant($cand, 60)->assertSessionHas('status', fn ($s) => str_contains($s, 'exam was reopened'));

    expect($cand['attempt']->fresh()->status)->toBe('in_progress')->and($cand['attempt']->fresh()->submitted_at)->toBeNull()
        ->and($cand['registration']->fresh()->status)->toBe('in_progress')
        ->and(Result::where('attempt_id', $cand['attempt']->id)->exists())->toBeFalse()
        ->and($cand['aqs'][0]->fresh()->status)->toBe('pending');

    // The candidate finishes the exam and the result is worked out again, with their saved answer
    $this->withSession(tgSession($cand['registration']))->post(route('candidate.exam.next'), ['question' => $cand['aqs'][0]->id, 'selected' => [$cand['aqs'][0]->fresh()->selected_option_ids[0]]]);
    tgReconnect($cand)->assertRedirect(route('candidate.exam.finished'));
    $result = Result::where('attempt_id', $cand['attempt']->id)->first();
    expect($cand['attempt']->fresh()->status)->toBe('submitted')->and($result)->not->toBeNull()->and((float) $result->total_marks)->toBe(1.0);
});

it('will not reopen a finished exam once results are released', function () {
    $w = tgSitting(1, ['results_released_at' => now()]);
    $cand = tgCandidate($w);
    tgOutage($cand);

    $plan = app(TimeGrantService::class)->plan($cand['attempt']->fresh());
    expect($plan['mode'])->toBeNull()->and($plan['why'])->toContain('remark');
    tgGrant($cand)->assertSessionHas('error');
    expect($cand['attempt']->fresh()->status)->toBe('submitted');
});

// ---------------------------------------------------------------------------------------------------------------
// Pausing the whole sitting
// ---------------------------------------------------------------------------------------------------------------

it('stops every clock while a sitting is paused, and hands back exactly the time left when it resumes', function () {
    $this->freezeTime();   // the clock only moves when the test moves it, so "30 seconds left" is exact
    $w = tgSitting(4);
    $cand = tgCandidate($w);
    $officer = tgUser();

    $this->travel(30)->seconds();   // Q1 has 30 seconds left
    $this->actingAs($officer)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Network switch down'])->assertSessionHas('status');
    expect($w['sitting']->fresh()->isPaused())->toBeTrue();

    // Candidates see a waiting screen, nothing is saved, and nothing times out however long it lasts
    $this->travel(10)->minutes();
    tgReconnect($cand)->assertOk()->assertSee('The exam is paused')->assertSee('not losing any time');
    $this->withSession(tgSession($cand['registration']))->postJson(route('candidate.exam.answer'), ['question' => $cand['aqs'][0]->id, 'selected' => [1]])->assertStatus(409)->assertJson(['paused' => true]);
    $this->withSession(tgSession($cand['registration']))->post(route('candidate.exam.next'), ['question' => $cand['aqs'][0]->id])->assertRedirect(route('candidate.exam.take'));
    $this->withSession(tgSession($cand['registration']))->getJson(route('candidate.exam.state'))->assertJson(['paused' => true]);
    expect($cand['aqs'][0]->fresh()->status)->toBe('pending');

    $endsBefore = $w['sitting']->fresh()->ends_at;
    $pinBefore = $cand['registration']->fresh()->pin_expires_at;

    $this->actingAs($officer)->post(route('invigilator.sittings.resume', $w['sitting']))->assertSessionHas('status', fn ($s) => str_contains($s, 'paused for 10 minutes'));

    $sitting = $w['sitting']->fresh();
    expect($sitting->isPaused())->toBeFalse()->and($sitting->paused_seconds)->toBe(600)
        ->and($sitting->ends_at->getTimestamp())->toBe($endsBefore->copy()->addSeconds(600)->getTimestamp())
        ->and($cand['registration']->fresh()->pin_expires_at->getTimestamp())->toBe($pinBefore->copy()->addSeconds(600)->getTimestamp());

    // Q1 had 30 seconds left when it was paused, and has 30 seconds left now
    expect($cand['aqs'][0]->fresh()->deadline_at->diffInSeconds(now(), true))->toBeBetween(29, 31);
    tgReconnect($cand)->assertOk()->assertSee('Question 1')->assertDontSee('The exam is paused');
    expect($cand['aqs'][0]->fresh()->status)->toBe('pending');

    expect(AttemptEvent::where('event_type', 'sitting_paused')->count())->toBe(1)->and(AttemptEvent::where('event_type', 'sitting_resumed')->first()->meta['paused_seconds'])->toBe(600);
    expect(AuditLog::where('action', 'reg.sitting_paused')->first()->isSensitive())->toBeTrue()->and(AuditLog::where('action', 'reg.sitting_resumed')->exists())->toBeTrue();
});

it('does not time anything out inside the service while a sitting is paused', function () {
    // A second line of defence: even if a page reached the timer logic, a paused sitting must not close questions
    $w = tgSitting(4);
    $cand = tgCandidate($w);
    $this->actingAs(tgUser())->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Network switch down']);
    $this->travel(10)->minutes();

    $current = app(AttemptService::class)->current($cand['attempt']->fresh());

    expect($current->position)->toBe(1)->and($cand['aqs'][0]->fresh()->status)->toBe('pending');
});

it('does not bring back a question that had already run out before the pause', function () {
    $w = tgSitting(4);
    $cand = tgCandidate($w);

    $this->travel(2)->minutes();   // Q1 ran out a minute ago while the candidate was offline
    $this->actingAs(tgUser())->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Fire alarm in the building']);
    $this->travel(5)->minutes();
    $this->actingAs(tgUser())->post(route('invigilator.sittings.resume', $w['sitting']));

    tgReconnect($cand);
    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out');
});

it('refuses pausing and resuming at the wrong moment', function () {
    $w = tgSitting();
    $officer = tgUser();
    $pause = fn (array $d = ['reason' => 'Network down']) => $this->actingAs($officer)->post(route('invigilator.sittings.pause', $w['sitting']), $d);

    $this->actingAs($officer)->post(route('invigilator.sittings.resume', $w['sitting']))->assertSessionHas('error', fn ($e) => str_contains($e, 'not paused'));
    $pause(['reason' => ''])->assertSessionHasErrors('reason');
    $pause()->assertSessionHas('status');
    $pause()->assertSessionHas('error', fn ($e) => str_contains($e, 'already paused'));

    $w['sitting']->update(['paused_at' => null, 'status' => 'closed']);
    $pause()->assertSessionHas('error', fn ($e) => str_contains($e, 'closed'));
});

it('does not allow time to be given back while the sitting is paused', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    tgOutage($cand);
    $this->actingAs(tgUser())->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Network down']);

    tgGrant($cand)->assertSessionHas('error', fn ($e) => str_contains($e, 'paused'));
    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out');
});

// ---------------------------------------------------------------------------------------------------------------
// Everyone at once
// ---------------------------------------------------------------------------------------------------------------

it('gives time back only to the candidates who were cut off, and does not use up anyone\'s limit', function () {
    $w = tgSitting(4);
    $cut = tgCandidate($w);        // lost connection for five minutes
    $slow = tgCandidate($w);       // simply ran out of time, online
    $fine = tgCandidate($w);       // running normally

    // Everyone is offline for five minutes, except that a candidate who is online reloads the moment their time is up
    $this->travel(5)->minutes();
    $slow['aqs'][0]->update(['served_at' => now()->subSeconds(61), 'deadline_at' => now()->subSecond()]);
    tgReconnect($slow);      // closed one second after its deadline: an ordinary timeout
    tgReconnect($cut);       // closed five minutes after its deadline: a lost connection
    $fine['aqs'][0]->update(['deadline_at' => now()->addSeconds(40)]);   // still has 40 seconds
    $fineDeadline = $fine['aqs'][0]->fresh()->deadline_at->getTimestamp();

    $this->actingAs(tgUser('invigilator'))->post(route('invigilator.sittings.give-back', $w['sitting']), ['seconds' => 60, 'reason' => 'Power cut in the lab'])
        ->assertSessionHas('status', fn ($s) => str_contains($s, '1 candidate(s) were given time back') && str_contains($s, '2 were left alone'));

    expect($cut['aqs'][0]->fresh()->status)->toBe('pending')
        ->and($slow['aqs'][0]->fresh()->status)->toBe('timed_out')
        ->and($fine['aqs'][0]->fresh()->deadline_at->getTimestamp())->toBe($fineDeadline);

    expect(AttemptEvent::where('event_type', 'time_granted_bulk')->count())->toBe(1)->and(AttemptEvent::where('event_type', 'time_granted')->count())->toBe(0)
        ->and(app(TimeGrantService::class)->used($cut['attempt']))->toBe(0)
        ->and(AuditLog::where('action', 'reg.time_given_all')->first()->isSensitive())->toBeTrue();
});

it('says so when nobody needed time back', function () {
    $w = tgSitting();
    tgCandidate($w);

    $this->actingAs(tgUser())->post(route('invigilator.sittings.give-back', $w['sitting']), ['seconds' => 60, 'reason' => 'Thought there was a fault'])
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'Nobody needed time back'));
});

// ---------------------------------------------------------------------------------------------------------------
// Who can do it
// ---------------------------------------------------------------------------------------------------------------

it('lets invigilators, exam officers and the super admin act, and keeps everyone else out', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);

    foreach (['invigilator', 'exam_officer', 'super_admin'] as $role) {
        $user = tgUser($role);
        $this->actingAs($user)->get(route('invigilator.time.create', $cand['registration']))->assertOk();
        $this->actingAs($user)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Testing'.$role])->assertSessionHas('status');
        $this->actingAs($user)->post(route('invigilator.sittings.resume', $w['sitting']))->assertSessionHas('status');
    }

    foreach (['question_author', 'reviewer', 'committee'] as $role) {
        $user = tgUser($role);
        $this->actingAs($user)->get(route('invigilator.time.create', $cand['registration']))->assertForbidden();
        $this->actingAs($user)->post(route('invigilator.time.store', $cand['registration']), ['seconds' => 60, 'reason' => 'Should not work'])->assertForbidden();
        $this->actingAs($user)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Should not work'])->assertForbidden();
        $this->actingAs($user)->post(route('invigilator.sittings.give-back', $w['sitting']), ['seconds' => 60, 'reason' => 'Should not work'])->assertForbidden();
    }

    Auth::logout();
    $this->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Anonymous'])->assertRedirect(route('login'));
    expect($w['sitting']->fresh()->isPaused())->toBeFalse();
});

it('stops someone who is a candidate in the exam from changing its clocks', function () {
    $w = tgSitting();
    $cand = tgCandidate($w, ['file' => 'FN/777']);
    $self = tgUser('exam_officer', 'FN/777');
    tgOutage($cand);

    $this->actingAs($self)->get(route('invigilator.time.create', $cand['registration']))->assertForbidden();
    $this->actingAs($self)->post(route('invigilator.time.store', $cand['registration']), ['seconds' => 60, 'reason' => 'Giving myself time'])->assertForbidden();
    $this->actingAs($self)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Pausing my own exam'])->assertForbidden();
    $this->actingAs($self)->post(route('invigilator.sittings.give-back', $w['sitting']), ['seconds' => 60, 'reason' => 'Giving everyone time'])->assertForbidden();

    expect($cand['aqs'][0]->fresh()->status)->toBe('timed_out')->and($w['sitting']->fresh()->isPaused())->toBeFalse();
});

it('has nothing to give back for a candidate who has not started', function () {
    $w = tgSitting();
    $c = StaffCandidate::create(['file_number' => 'FN/1', 'surname' => 'Eze', 'first_name' => 'Ngozi', 'email' => 'n@example.com']);
    $reg = ExamRegistration::create(['exam_id' => $w['exam']->id, 'exam_session_id' => $w['sitting']->id, 'candidate_type' => 'staff', 'candidate_id' => $c->id, 'status' => 'admitted']);

    $this->actingAs(tgUser())->get(route('invigilator.time.create', $reg))->assertRedirect(route('invigilator.sittings.show', $w['sitting']))->assertSessionHas('error');
});

// ---------------------------------------------------------------------------------------------------------------
// The screens
// ---------------------------------------------------------------------------------------------------------------

it('offers the controls on the sitting screen, and a Resume button while paused', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $officer = tgUser();

    $this->actingAs($officer)->get(route('invigilator.sittings.show', $w['sitting']))->assertOk()
        ->assertSee('Something went wrong?')->assertSee('Pause the sitting')->assertSee('Give everyone time back')
        ->assertSee(route('invigilator.time.create', $cand['registration']), false)->assertDontSee('This sitting is paused');

    $this->actingAs($officer)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Network down']);
    $this->actingAs($officer)->get(route('invigilator.sittings.show', $w['sitting']))->assertOk()->assertSee('This sitting is paused')->assertSee('Resume the sitting')->assertDontSee('Something went wrong?');
});

it('shows what was given back on a remark request', function () {
    $w = tgSitting(1);
    $cand = tgCandidate($w);
    tgOutage($cand);
    tgGrant($cand, 60);
    $this->withSession(tgSession($cand['registration']))->post(route('candidate.exam.next'), ['question' => $cand['aqs'][0]->id, 'selected' => []]);
    tgReconnect($cand);   // finishes the exam again, so there is a result

    $appeal = Appeal::create(['exam_id' => $w['exam']->id, 'exam_registration_id' => $cand['registration']->id, 'category' => 'time_lost', 'details' => 'I lost time', 'status' => 'open', 'submitted_at' => now(), 'reference' => 'RM-2026-0001']);

    $response = $this->actingAs(tgUser())->get(route('appeals.show', $appeal))->assertOk()->assertSee('Time given back on the day');
    expect($response->viewData('evidence')['time_given_back'])->toBe(1);
});

it('shows each message once, not twice', function () {
    $w = tgSitting();
    $cand = tgCandidate($w);
    $officer = tgUser();

    $this->actingAs($officer)->post(route('invigilator.sittings.pause', $w['sitting']), ['reason' => 'Network switch down']);
    $html = $this->actingAs($officer)->get(route('invigilator.sittings.show', $w['sitting']))->getContent();
    expect(substr_count($html, 'The sitting is paused. Every clock is stopped'))->toBe(1);   // the flash message, once

    $response = $this->actingAs($officer)->followingRedirects()->post(route('invigilator.sittings.resume', $w['sitting']));
    expect(substr_count($response->getContent(), 'The sitting has resumed.'))->toBe(1);

    $this->actingAs($officer)->post(route('invigilator.time.store', $cand['registration']), ['seconds' => 60, 'reason' => 'x']);   // refused: reason too short
    $page = $this->actingAs($officer)->followingRedirects()->post(route('invigilator.time.store', $cand['registration']), ['seconds' => 60, 'reason' => 'Fault']);
    expect(substr_count($page->getContent(), 'now has 60 seconds'))->toBe(1);
});
