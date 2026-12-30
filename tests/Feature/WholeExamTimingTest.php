<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
use App\Models\AttemptQuestion;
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
use App\Services\TimeGrantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

/*
 * One time limit for the whole exam: forward only, or moving freely with a navigator and flags.
 * The server holds the deadline and hands the exam in when it has passed.
 */

/**
 * A candidate who has started a 3-question exam with a 10-minute limit, and not yet pressed Start.
 *
 * @return array{exam: Exam, sitting: ExamSession, registration: ExamRegistration, attempt: Attempt, aqs: Collection<int, AttemptQuestion>}
 */
function wholeExam(bool $free = true): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set',
        'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'timing' => 'whole_exam', 'duration_minutes' => 10, 'forward_only' => ! $free]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $candidate = StaffCandidate::create(['file_number' => 'C/1', 'surname' => 'Okoro', 'first_name' => 'Ada']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now(),
        'current_position' => $free ? 1 : 0, 'session_token_hash' => hash('sha256', 'tok')]);

    $aqs = collect(range(1, 3))->map(function ($i) use ($topic, $paper, $section, $attempt) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Stem of question {$i}", 'status' => 'approved']);
        $right = QuestionOption::create(['question_id' => $q->id, 'body' => "Right {$i}", 'is_correct' => true, 'position' => 1]);
        $wrong = QuestionOption::create(['question_id' => $q->id, 'body' => "Wrong {$i}", 'is_correct' => false, 'position' => 2]);
        $pq = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);

        return AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $section->id,
            'position' => $i, 'option_order' => [$right->id, $wrong->id], 'seconds_allowed' => 60, 'status' => 'pending',
        ]);
    });

    return compact('exam', 'sitting', 'registration', 'attempt', 'aqs');
}

/** The exam page asking for its next screen, as its script does. */
function wholeScreen(array $w)
{
    return test()->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => 'tok'])
        ->withHeaders(['X-Exam-Screen' => '1', 'Accept' => 'application/json']);
}

function rightAnswer(AttemptQuestion $aq): int
{
    return $aq->fresh()->option_order[0];
}

function wholeStaff(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

// ---- Starting

it('shows one start screen for the whole exam, and starts its clock when the candidate begins', function () {
    $this->freezeSecond();
    $w = wholeExam();

    wholeScreen($w)->getJson(route('candidate.exam.take'))->assertOk()
        ->assertJson(['screen' => 'start'])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Start the exam') && str_contains($html, '10 minutes') && str_contains($html, 'flag questions'));

    wholeScreen($w)->post(route('candidate.exam.section-begin'))->assertOk()
        ->assertJson(['screen' => 'question', 'title' => 'Question 1'])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'id="navigator"') && str_contains($html, 'data-whole-exam="1"') && str_contains($html, 'data-remaining-ms="600000"'));

    expect($w['attempt']->fresh()->deadline_at->timestamp)->toBe(now()->addMinutes(10)->timestamp);
});

it('stretches the time limit by the candidate\'s extra-time allowance', function () {
    $this->freezeSecond();
    $w = wholeExam();
    $w['registration']->update(['extra_time_multiplier' => 1.5]);

    wholeScreen($w)->post(route('candidate.exam.section-begin'));

    expect($w['attempt']->fresh()->deadline_at->timestamp)->toBe(now()->addMinutes(15)->timestamp);
});

// ---- Moving freely

it('lets the candidate answer, go back and forth, and flag questions, saving the answer on screen as they move', function () {
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));
    [$q1, $q2, $q3] = $w['aqs']->all();

    // Straight to question 3 from the navigator, sending question 1's answer along
    wholeScreen($w)->post(route('candidate.exam.go'), ['to' => 3, 'question' => $q1->id, 'selected' => [rightAnswer($q1)]])
        ->assertJson(['title' => 'Question 3'])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Stem of question 3') && str_contains($html, 'Finish exam') && str_contains($html, 'data-answered="1"'));

    wholeScreen($w)->postJson(route('candidate.exam.flag'), ['question' => $q3->id, 'flagged' => true])->assertJson(['flagged' => true]);

    // Back to question 2, and its answer saved while there
    wholeScreen($w)->post(route('candidate.exam.go'), ['to' => 2, 'question' => $q3->id, 'selected' => []])->assertJson(['title' => 'Question 2']);
    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $q2->id, 'selected' => [rightAnswer($q2)]])->assertJson(['saved' => true]);

    // Nothing closes while moving: every question stays open to change
    expect($w['aqs']->map->fresh()->pluck('status')->unique()->all())->toBe(['pending'])
        ->and($q3->fresh()->flagged)->toBeTrue()
        ->and($w['attempt']->fresh()->current_position)->toBe(2);
});

it('hands the exam in when the candidate finishes, and marks every answer', function () {
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));
    [$q1, , $q3] = $w['aqs']->all();

    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $q3->id, 'selected' => [rightAnswer($q3)]]);
    wholeScreen($w)->post(route('candidate.exam.finish'), ['question' => $q1->id, 'selected' => [rightAnswer($q1)]])
        ->assertExactJson(['redirect' => route('candidate.exam.finished')]);

    $attempt = $w['attempt']->fresh();
    expect($attempt->status)->toBe('submitted')->and($attempt->submit_reason)->toBe('completed')
        ->and($w['aqs']->map->fresh()->pluck('status')->all())->toBe(['answered', 'unanswered', 'answered'])
        ->and((float) Result::sole()->total_marks)->toBe(2.0);
});

// ---- The server's clock

it('hands the exam in when the time is up, counting the answers saved, and turns later answers away', function () {
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));
    [$q1, $q2] = $w['aqs']->all();
    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $q1->id, 'selected' => [rightAnswer($q1)]]);

    $this->travel(11)->minutes();

    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $q2->id, 'selected' => [rightAnswer($q2)]])->assertStatus(409);
    wholeScreen($w)->getJson(route('candidate.exam.take'))->assertExactJson(['redirect' => route('candidate.exam.finished')]);

    $attempt = $w['attempt']->fresh();
    expect($attempt->submit_reason)->toBe('time_expired')
        ->and($w['aqs']->map->fresh()->pluck('status')->unique()->all())->toBe(['timed_out'])
        ->and((float) Result::sole()->total_marks)->toBe(1.0);
});

it('still accepts an answer that arrives within the allowance for a slow connection', function () {
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));

    $this->travel(10 * 60 + 1)->seconds();

    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $w['aqs'][0]->id, 'selected' => [rightAnswer($w['aqs'][0])]])->assertJson(['saved' => true]);
});

// ---- Forward only

it('keeps a forward-only exam moving one way, closing each question as the candidate moves on', function () {
    $w = wholeExam(free: false);
    wholeScreen($w)->post(route('candidate.exam.section-begin'))
        ->assertJsonPath('html', fn ($html) => ! str_contains($html, 'id="navigator"') && ! str_contains($html, 'Flag for review'));
    [$q1, $q2] = $w['aqs']->all();

    wholeScreen($w)->post(route('candidate.exam.next'), ['question' => $q1->id, 'selected' => [rightAnswer($q1)]])->assertJson(['title' => 'Question 2']);

    // No way back, and no flags
    wholeScreen($w)->post(route('candidate.exam.go'), ['to' => 1, 'question' => $q2->id])->assertJson(['title' => 'Question 2']);
    wholeScreen($w)->postJson(route('candidate.exam.flag'), ['question' => $q2->id, 'flagged' => true])->assertStatus(409);

    expect($q1->fresh()->status)->toBe('answered')->and($q2->fresh()->flagged)->toBeFalse();
});

// ---- Pausing and giving time back

it('moves the exam\'s deadline on by however long the sitting was paused', function () {
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));
    $deadline = $w['attempt']->fresh()->deadline_at;
    $officer = wholeStaff();

    app(TimeGrantService::class)->pause($w['sitting'], $officer, 'Power cut in the lab');
    $this->travel(7)->minutes();
    app(TimeGrantService::class)->resume($w['sitting']->fresh(), $officer);

    expect($w['attempt']->fresh()->deadline_at->timestamp)->toBe($deadline->copy()->addMinutes(7)->timestamp);
});

it('adds time to a running exam, and reopens one handed in because its time ran out', function () {
    $this->freezeSecond();
    $w = wholeExam();
    wholeScreen($w)->post(route('candidate.exam.section-begin'));
    $officer = wholeStaff();
    $grants = app(TimeGrantService::class);

    $grants->grant($w['attempt']->fresh(), $officer, 120, 'Network fault in the lab');
    expect($w['attempt']->fresh()->deadline_at->timestamp)->toBe(now()->addMinutes(12)->timestamp);

    wholeScreen($w)->postJson(route('candidate.exam.answer'), ['question' => $w['aqs'][0]->id, 'selected' => [rightAnswer($w['aqs'][0])]]);
    $this->travel(13)->minutes();
    wholeScreen($w)->getJson(route('candidate.exam.take'));
    expect($w['attempt']->fresh()->status)->toBe('submitted');

    $done = $grants->grant($w['attempt']->fresh(), $officer, 300, 'Power cut before the end');

    $attempt = $w['attempt']->fresh();
    expect($done['mode'])->toBe('reopen_exam')
        ->and($attempt->status)->toBe('in_progress')
        ->and($attempt->deadline_at->timestamp)->toBe(now()->addMinutes(5)->timestamp)
        ->and($w['aqs']->map->fresh()->pluck('status')->unique()->all())->toBe(['pending'])
        ->and($w['aqs'][0]->fresh()->selected_option_ids)->toBe([rightAnswer($w['aqs'][0])])
        ->and(Result::count())->toBe(0);
});

// ---- Setting it up

it('saves the timing an exam officer chooses on the exam form', function () {
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);
    $form = [
        'exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'paper_mode' => 'fixed_set', 'pass_mark_type' => 'percentage', 'pass_mark' => 50,
        'negative_mark_fraction' => 0, 'result_release' => 'hidden', 'shuffle_questions' => 1, 'movement' => 'whole_free',
        'sections' => [['title' => 'General Knowledge', 'question_count' => 20, 'marks_per_question' => 1]],
    ];
    $officer = wholeStaff();

    $this->actingAs($officer)->post(route('officer.exams.store'), $form)->assertSessionHasErrors('duration_minutes');

    $this->actingAs($officer)->post(route('officer.exams.store'), $form + ['duration_minutes' => 45])->assertSessionHasNoErrors();

    $exam = Exam::sole();
    expect($exam->timing)->toBe('whole_exam')->and($exam->forward_only)->toBeFalse()
        ->and($exam->duration_minutes)->toBe(45)->and($exam->totalSeconds())->toBe(2700)
        ->and($exam->shuffle_options)->toBeFalse();
});
