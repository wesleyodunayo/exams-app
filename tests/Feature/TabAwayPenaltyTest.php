<?php

use App\Http\Middleware\CandidateAuth;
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
use App\Services\TabAwayService;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A candidate part-way through a 4-question exam worth 2 marks a question, with the given
 * number of answers chosen correctly and the rest wrong. No negative marking.
 *
 * @return array{exam: Exam, registration: ExamRegistration, attempt: Attempt}
 */
function tabExam(int $correct = 4): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown']);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General', 'question_count' => 4, 'seconds_per_question' => 60, 'marks_per_question' => 2]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I', 'email' => 'ada@example.com']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now()->subMinutes(10)]);

    foreach (range(1, 4) as $i) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}", 'status' => 'approved']);
        $right = QuestionOption::create(['question_id' => $q->id, 'body' => 'Right', 'is_correct' => true, 'position' => 1]);
        $wrong = QuestionOption::create(['question_id' => $q->id, 'body' => 'Wrong', 'is_correct' => false, 'position' => 2]);
        $pq = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 2, 'seconds_allowed' => 60]);

        AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $section->id,
            'position' => $i, 'option_order' => [$right->id, $wrong->id], 'seconds_allowed' => 60,
            'selected_option_ids' => [$i <= $correct ? $right->id : $wrong->id], 'status' => 'pending',
        ]);
    }

    return compact('exam', 'registration', 'attempt');
}

/** Absences of these lengths, one after another, timed by the server's clock. */
function awayFor(Attempt $attempt, array $seconds): void
{
    $at = now()->subMinutes(9);

    foreach ($seconds as $s) {
        AttemptEvent::create(['attempt_id' => $attempt->id, 'event_type' => 'tab_hidden', 'created_at' => $at]);
        AttemptEvent::create(['attempt_id' => $attempt->id, 'event_type' => 'tab_visible', 'meta' => ['away_seconds' => $s], 'created_at' => $at->copy()->addSeconds($s)]);
        $at = $at->copy()->addSeconds($s + 20);
    }
}

function tabRule(array $values = []): void
{
    app(Settings::class)->save($values + [
        'exam.tab_penalty_enabled' => 1, 'exam.tab_allowed_seconds' => 10, 'exam.tab_free_absences' => 2,
        'exam.tab_penalty_marks' => 1, 'exam.tab_penalty_cap' => 5,
    ], null);
}

function submitExam(array $w): Result
{
    app(AttemptService::class)->finish($w['attempt']->fresh(), 'manual');

    return Result::where('attempt_id', $w['attempt']->id)->firstOrFail();
}

function tabStaff(string $role = 'exam_officer'): User
{
    $user = User::factory()->create(['name' => 'Bola Officer']);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function asCandidate(array $w)
{
    return test()->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id]);
}

// ---- Measuring absences on the server

it('times an absence by the server clock and ignores any duration the browser sends', function () {
    $w = tabExam();

    asCandidate($w)->postJson(route('candidate.exam.event'), ['type' => 'tab_hidden'])->assertOk();
    $this->travel(14)->seconds();
    asCandidate($w)->postJson(route('candidate.exam.event'), ['type' => 'tab_visible', 'away_seconds' => 1])
        ->assertOk()->assertJson(['away_seconds' => 14]);

    $absences = app(TabAwayService::class)->absences($w['attempt']);
    expect($absences)->toHaveCount(1)->and($absences[0]['seconds'])->toBe(14)
        ->and(AttemptEvent::where('event_type', 'tab_visible')->sole()->meta)->toBe(['away_seconds' => 14]);
});

it('pairs each departure with the next return, and ignores repeats and stray returns', function () {
    $w = tabExam();
    $send = fn (string $type) => asCandidate($w)->postJson(route('candidate.exam.event'), ['type' => $type])->assertOk();

    $send('tab_visible');                       // a return with no departure: nothing to close
    $send('tab_hidden');
    $this->travel(5)->seconds();
    $send('tab_hidden');                        // reported twice: still one absence, from the first
    $this->travel(7)->seconds();
    $send('tab_visible');
    $this->travel(30)->seconds();
    $send('tab_hidden');
    $this->travel(3)->seconds();
    $send('tab_visible');

    expect(array_column(app(TabAwayService::class)->absences($w['attempt']), 'seconds'))->toBe([12, 3])
        ->and(AttemptEvent::where('attempt_id', $w['attempt']->id)->orderBy('id')->pluck('event_type')->all())
        ->toBe(['tab_hidden', 'tab_visible', 'tab_hidden', 'tab_visible']);
});

it('lets the heartbeat close an absence whose return was lost, and open one whose departure was lost', function () {
    $w = tabExam();
    $beat = fn (int $visible) => asCandidate($w)->getJson(route('candidate.exam.state', ['visible' => $visible]))->assertOk();

    $beat(1);
    $this->travel(5)->seconds();
    $beat(0);                                    // the page says it is hidden, though no departure arrived
    $this->travel(20)->seconds();
    $beat(1);                                    // and visible again, though no return arrived

    expect(array_column(app(TabAwayService::class)->absences($w['attempt']), 'seconds'))->toBe([20])
        ->and(AttemptEvent::where('event_type', 'tab_hidden')->sole()->meta)->toBe(['source' => 'heartbeat']);
});

it('flags a long silence from the page for review but never charges for it', function () {
    tabRule();
    $w = tabExam();

    asCandidate($w)->getJson(route('candidate.exam.state', ['visible' => 1]))->assertOk();
    $this->travel(2)->minutes();
    asCandidate($w)->getJson(route('candidate.exam.state', ['visible' => 1]))->assertOk();

    expect(AttemptEvent::where('event_type', 'heartbeat_gap')->sole()->meta['gap_seconds'])->toBeGreaterThanOrEqual(120)
        ->and(app(TabAwayService::class)->absences($w['attempt']))->toBe([]);

    expect((float) submitExam($w)->penalty_marks)->toBe(0.0);
});

it('lets the page miss a heartbeat without flagging it', function () {
    $w = tabExam();

    asCandidate($w)->getJson(route('candidate.exam.state', ['visible' => 1]))->assertOk();
    $this->travel(2 * TabAwayService::HEARTBEAT_SECONDS)->seconds();   // one heartbeat lost on the way
    asCandidate($w)->getJson(route('candidate.exam.state', ['visible' => 1]))->assertOk();

    expect(AttemptEvent::where('event_type', 'heartbeat_gap')->exists())->toBeFalse();
});

it('records moving to another window for review only', function () {
    tabRule();
    $w = tabExam();

    asCandidate($w)->postJson(route('candidate.exam.event'), ['type' => 'window_blur'])->assertOk();
    $this->travel(2)->minutes();
    asCandidate($w)->postJson(route('candidate.exam.event'), ['type' => 'window_focus'])->assertOk();

    expect(AttemptEvent::pluck('event_type')->all())->toBe(['window_blur', 'window_focus'])
        ->and((float) submitExam($w)->penalty_marks)->toBe(0.0);
});

// ---- The penalty

it('takes nothing off while the penalty is switched off, which is the standard', function () {
    expect(Settings::int('exam.tab_penalty_enabled'))->toBe(0);
    $w = tabExam();
    awayFor($w['attempt'], [60, 60, 60, 60, 60, 60]);

    $result = submitExam($w);

    expect((float) $result->total_marks)->toBe(8.0)
        ->and((float) $result->penalty_marks)->toBe(0.0)
        ->and($result->penalty_rule)->toBeNull();
});

it('charges only absences longer than allowed, after the free ones', function () {
    tabRule();
    $w = tabExam();
    awayFor($w['attempt'], [5, 11, 10, 30, 12]);   // three are longer than 10 seconds; two of those are free

    $result = submitExam($w);

    expect($result->penalty_absences)->toBe(3)
        ->and((float) $result->penalty_marks)->toBe(1.0)
        ->and((float) $result->raw_marks)->toBe(8.0)
        ->and((float) $result->total_marks)->toBe(7.0)
        ->and((float) $result->percentage)->toBe(87.5)
        ->and($result->penalty_rule)->toBe(['allowed_seconds' => 10, 'free_absences' => 2, 'marks_each' => 1, 'cap' => 5]);
});

it('counts an absence still open when the exam ended, up to submission', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    AttemptEvent::create(['attempt_id' => $w['attempt']->id, 'event_type' => 'tab_hidden', 'created_at' => now()->subMinute()]);

    expect((float) submitExam($w)->penalty_marks)->toBe(1.0);
});

it('never takes more than the cap', function () {
    tabRule(['exam.tab_free_absences' => 0, 'exam.tab_penalty_marks' => 2, 'exam.tab_penalty_cap' => 3]);
    $w = tabExam();
    awayFor($w['attempt'], array_fill(0, 8, 30));

    $result = submitExam($w);

    expect($result->penalty_absences)->toBe(8)
        ->and((float) $result->penalty_marks)->toBe(3.0)
        ->and((float) $result->total_marks)->toBe(5.0);
});

it('never takes a total below zero', function () {
    tabRule(['exam.tab_free_absences' => 0, 'exam.tab_penalty_marks' => 5, 'exam.tab_penalty_cap' => 50]);
    $w = tabExam(correct: 1);                     // 2 marks from the answers
    awayFor($w['attempt'], [30, 30]);

    $result = submitExam($w);

    expect((float) $result->raw_marks)->toBe(2.0)
        ->and((float) $result->penalty_marks)->toBe(10.0)
        ->and((float) $result->total_marks)->toBe(0.0)
        ->and((float) $result->percentage)->toBe(0.0)
        ->and($result->passed)->toBeFalse();
});

it('never changes the score from the answers or the sections', function () {
    $w = tabExam(correct: 3);
    $off = submitExam($w);
    $sectionsOff = $off->sections()->get(['marks', 'correct_count', 'wrong_count'])->toArray();
    $answersOff = AttemptQuestion::where('attempt_id', $w['attempt']->id)->orderBy('position')->pluck('marks_awarded')->all();

    tabRule(['exam.tab_free_absences' => 0]);
    Result::query()->delete();                    // work it out again as a fresh submission with the penalty on
    awayFor($w['attempt'], [30, 30]);
    app(AttemptService::class)->rescore($w['attempt']->fresh());
    $on = Result::where('attempt_id', $w['attempt']->id)->sole();

    expect((float) $on->raw_marks)->toBe((float) $off->total_marks)->toBe(6.0)
        ->and((float) $on->total_marks)->toBe(4.0)
        ->and($on->sections()->get(['marks', 'correct_count', 'wrong_count'])->toArray())->toBe($sectionsOff)
        ->and(AttemptQuestion::where('attempt_id', $w['attempt']->id)->orderBy('position')->pluck('marks_awarded')->all())->toBe($answersOff);
});

it('keeps the rule from submission when the settings change later, and stops at once when switched off', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30, 30]);
    expect((float) submitExam($w)->penalty_marks)->toBe(2.0);

    tabRule(['exam.tab_free_absences' => 0, 'exam.tab_penalty_marks' => 5, 'exam.tab_penalty_cap' => 50]);
    app(AttemptService::class)->rescore($w['attempt']->fresh());
    expect((float) Result::sole()->penalty_marks)->toBe(2.0);

    tabRule(['exam.tab_penalty_enabled' => 0]);
    app(AttemptService::class)->rescore($w['attempt']->fresh());
    expect((float) Result::sole()->penalty_marks)->toBe(0.0)->and((float) Result::sole()->total_marks)->toBe(8.0);
});

it('does not charge a result submitted while the penalty was off, even after it is switched on', function () {
    $w = tabExam();
    awayFor($w['attempt'], [30, 30, 30, 30]);
    submitExam($w);

    tabRule(['exam.tab_free_absences' => 0]);
    app(AttemptService::class)->rescore($w['attempt']->fresh());

    expect((float) Result::sole()->penalty_marks)->toBe(0.0)->and((float) Result::sole()->total_marks)->toBe(8.0);
});

// ---- Waiving a penalty

it('lets an exam officer waive a penalty with a reason, and records it', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30, 30]);
    $result = submitExam($w);
    $officer = tabStaff();

    $this->actingAs($officer)->post(route('results.penalty.waive', $result), ['reason' => ''])->assertSessionHasErrors('reason');
    expect((float) $result->fresh()->total_marks)->toBe(6.0);

    $this->actingAs($officer)->post(route('results.penalty.waive', $result), ['reason' => 'Power cut in hall B, confirmed by the invigilator'])
        ->assertRedirect(route('results.attempts.show', $result->attempt_id))->assertSessionHas('status');

    $result->refresh();
    expect($result->penalty_waived)->toBeTrue()
        ->and((float) $result->total_marks)->toBe(8.0)
        ->and((float) $result->penalty_marks)->toBe(2.0)    // kept, so everyone can see what was waived
        ->and($result->penalty_waived_by)->toBe($officer->id);

    $log = AuditLog::where('action', 'results.penalty_waived')->sole();
    expect($log->reason)->toBe('Power cut in hall B, confirmed by the invigilator')
        ->and($log->actor_id)->toBe($officer->id)
        ->and($log->meta['total_before'])->toEqual(6)->and($log->meta['total_after'])->toEqual(8);

    // A later recalculation keeps the waiver
    app(AttemptService::class)->rescore($w['attempt']->fresh());
    expect((float) $result->fresh()->total_marks)->toBe(8.0);
});

it('lets the super admin waive, but not the committee', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30]);
    $result = submitExam($w);

    $this->actingAs(tabStaff('committee'))->post(route('results.penalty.waive', $result), ['reason' => 'Looks fine'])->assertForbidden();
    expect($result->fresh()->penalty_waived)->toBeFalse();

    $this->actingAs(tabStaff('super_admin'))->post(route('results.penalty.waive', $result), ['reason' => 'Fire drill'])->assertSessionHas('status');
    expect($result->fresh()->penalty_waived)->toBeTrue();
});

// ---- What people see

it('shows staff the score from the answers, the penalty and the final score', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30]);
    $result = submitExam($w);

    $this->actingAs(tabStaff())->get(route('results.attempts.show', $result->attempt_id))->assertOk()
        ->assertSee('Score from the answers')->assertSee('Waive the penalty')->assertSee('30s')
        ->assertSee('longer than 10 seconds 1 time');
});

it('explains the penalty to the candidate on their result', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30]);
    $result = submitExam($w);
    $result->load('exam.sections', 'attempt', 'sections');
    $w['exam']->update(['results_released_at' => now()]);
    $result->exam->refresh();

    $html = view('candidate.partials.result-card', ['result' => $result])->render();

    expect($html)->toContain('Score from your answers')->toContain('Taken off for leaving the exam tab')
        ->toContain('You were away from the exam tab for longer than 10 seconds 1 time');
});

it('explains the rule before the exam only while it is switched on', function () {
    $w = tabExam();

    asCandidate($w)->get(route('candidate.dashboard'))->assertOk()
        ->assertSee('Leaving the exam tab is recorded and flagged for review.')->assertDontSee('Stay on the exam tab.');

    tabRule();
    asCandidate($w)->get(route('candidate.dashboard'))->assertOk()
        ->assertSee('Stay on the exam tab.')->assertSee('more than <b>10 seconds</b>', false)
        ->assertSee('The first 2 times are forgiven')->assertSee('up to 5 marks in total');
});

it('shows the penalty on the results list, the printed list, the slips and the export', function () {
    tabRule(['exam.tab_free_absences' => 0]);
    $w = tabExam();
    awayFor($w['attempt'], [30]);
    $result = submitExam($w);
    $w['exam']->update(['results_released_at' => now()]);
    $result->update(['released_at' => now()]);
    $officer = tabStaff();

    $this->actingAs($officer)->get(route('results.exams.show', $w['exam']))->assertOk()->assertSee('8 −1 tab');
    $this->actingAs($officer)->get(route('results.exams.print', $w['exam']))->assertOk()->assertSee('8 −1 tab*')->assertSee('less a penalty');
    $this->actingAs($officer)->get(route('results.exams.slips', $w['exam']))->assertOk()
        ->assertSee('Score from the answers')->assertSee('Penalty for leaving the exam tab')->assertSee('−1');

    $csv = $this->actingAs($officer)->get(route('results.exams.export', $w['exam']))->assertOk()->streamedContent();
    $rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF")))));
    $line = array_combine($rows[0], $rows[1]);
    expect($line['Score from answers'])->toBe('8')->and($line['Tab-away penalty'])->toBe('1')->and($line['Total marks'])->toBe('7');
});
