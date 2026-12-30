<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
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
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Services\TabAwayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

/**
 * A candidate who has started a 3-question exam and not yet begun its only section.
 *
 * @return array{sitting: ExamSession, registration: ExamRegistration, attempt: Attempt, aqs: Collection<int, AttemptQuestion>}
 */
function screenExam(): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage']);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now(), 'session_token_hash' => hash('sha256', 'tok')]);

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

    return compact('sitting', 'registration', 'attempt', 'aqs');
}

/** The exam page asking for its next screen, as its script does. */
function examScreen(array $w, string $token = 'tok')
{
    return test()->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => $token])
        ->withHeaders(['X-Exam-Screen' => '1', 'Accept' => 'application/json']);
}

function rightOption(AttemptQuestion $aq): int
{
    return $aq->fresh()->option_order[0];
}

it('opens the exam page with the section start inside it', function () {
    $w = screenExam();

    $this->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => 'tok'])
        ->get(route('candidate.exam.take'))->assertOk()
        ->assertSee('id="exam-screen"', false)->assertSee('data-screen="intro"', false)
        ->assertSee('General Knowledge')->assertSee('Begin section')
        ->assertSee('setInterval(heartbeat, '.(TabAwayService::HEARTBEAT_SECONDS * 1000).')', false);
});

it('gives the exam page only the next screen, and starts the clock when the section begins', function () {
    $w = screenExam();

    examScreen($w)->getJson(route('candidate.exam.take'))->assertOk()
        ->assertJson(['screen' => 'intro', 'title' => 'General Knowledge'])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Begin section') && ! str_contains($html, '<html'));

    $response = examScreen($w)->post(route('candidate.exam.section-begin'))->assertOk()
        ->assertJson(['screen' => 'question', 'title' => 'Question 1']);

    expect($response->json('html'))->toContain('Stem of question 1')->toContain('data-remaining-ms=')->not->toContain('<html')
        ->and($w['aqs'][0]->fresh()->served_at)->not->toBeNull();
});

it('moves through every question without leaving the page, then sends the candidate to the end', function () {
    $w = screenExam();
    examScreen($w)->post(route('candidate.exam.section-begin'))->assertJson(['title' => 'Question 1']);

    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id, 'selected' => [rightOption($w['aqs'][0])]])
        ->assertOk()->assertJson(['screen' => 'question', 'title' => 'Question 2'])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Stem of question 2') && str_contains($html, 'Next question'));

    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][1]->id, 'selected' => []])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Stem of question 3') && str_contains($html, 'Finish exam'));

    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][2]->id, 'selected' => [rightOption($w['aqs'][2])]])
        ->assertOk()->assertExactJson(['redirect' => route('candidate.exam.finished')]);

    $aqs = $w['aqs']->map->fresh();
    expect($aqs->pluck('status')->all())->toBe(['answered', 'unanswered', 'answered'])
        ->and($aqs->pluck('is_correct')->all())->toBe([true, null, true])
        ->and($w['attempt']->fresh()->status)->toBe('submitted');
});

it('moves on by itself when the time runs out, closing the question on the server', function () {
    $w = screenExam();
    examScreen($w)->post(route('candidate.exam.section-begin'));

    $this->travel(70)->seconds();

    examScreen($w)->getJson(route('candidate.exam.take'))->assertJson(['screen' => 'question', 'title' => 'Question 2']);
    expect($w['aqs'][0]->fresh()->status)->toBe('timed_out');
});

it('ignores an answer for a question that is no longer on screen', function () {
    $w = screenExam();
    examScreen($w)->post(route('candidate.exam.section-begin'));
    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id, 'selected' => []]);

    // A late or repeated "next" for question 1 must not close question 2
    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id, 'selected' => [rightOption($w['aqs'][0])]])
        ->assertJson(['title' => 'Question 2']);
    expect($w['aqs'][1]->fresh()->status)->toBe('pending');
});

it('sends the exam page to the pause screen as a real page', function () {
    $w = screenExam();
    examScreen($w)->post(route('candidate.exam.section-begin'));
    $w['sitting']->update(['paused_at' => now()]);

    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id, 'selected' => []])
        ->assertExactJson(['redirect' => route('candidate.exam.take')]);
    expect($w['aqs'][0]->fresh()->status)->toBe('pending');

    $this->flushHeaders()->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => 'tok'])
        ->get(route('candidate.exam.take'))->assertOk()->assertSee('The exam is paused');
});

it('signs out a page whose candidate signed in on another computer, keeping the message', function () {
    $w = screenExam();

    examScreen($w, 'another-device')->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id])
        ->assertExactJson(['redirect' => route('candidate.login')])
        ->assertSessionHasErrors('exam_number');
});

it('keeps a normal form post working, for a page without its script', function () {
    $w = screenExam();

    $this->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => 'tok'])
        ->post(route('candidate.exam.section-begin'))->assertRedirect(route('candidate.exam.take'));
});

it('never reloads the page between questions', function () {
    $page = file_get_contents(resource_path('views/candidate/exam/question.blade.php'));

    expect($page)->not->toContain('location.reload')
        ->and($page)->toContain("'X-Exam-Screen': '1'")
        ->and($page)->toContain('screenBox.innerHTML = data.html');
});

it('shows the score as soon as the candidate submits, only when the exam says so', function (bool $showScore) {
    $w = screenExam();
    $w['registration']->exam->update(['show_score_on_submit' => $showScore]);
    examScreen($w)->post(route('candidate.exam.section-begin'));
    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][0]->id, 'selected' => [rightOption($w['aqs'][0])]]);
    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][1]->id, 'selected' => []]);
    examScreen($w)->post(route('candidate.exam.next'), ['question' => $w['aqs'][2]->id, 'selected' => [rightOption($w['aqs'][2])]]);

    $page = $this->withSession([CandidateAuth::SESSION_KEY => $w['registration']->id, 'attempt_token' => 'tok'])->get(route('candidate.exam.finished'))->assertOk();

    if ($showScore) {
        $page->assertSee('data-instant-score', false)->assertSeeInOrder(['Your score', '2', 'out of 3', '66.67%', 'Passed']);
    } else {
        $page->assertDontSee('data-instant-score', false)->assertSee('The exam office will release the results.');
    }
})->with(['on' => true, 'off' => false]);

it('lets an exam officer change what candidates see at any time, even once the exam is approved', function () {
    $w = screenExam();
    $exam = $w['registration']->exam;
    $exam->update(['status' => 'approved', 'result_release' => 'hidden']);
    $officer = User::factory()->create();
    $officer->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    $this->actingAs($officer)->get(route('officer.exams.show', $exam))->assertOk()->assertSee('data-visibility-form', false);
    $this->put(route('officer.exams.visibility', $exam), ['result_release' => 'full_breakdown', 'show_score_on_submit' => '1'])->assertSessionHas('status');

    expect($exam->fresh()->only('result_release', 'show_score_on_submit'))->toBe(['result_release' => 'full_breakdown', 'show_score_on_submit' => true])
        ->and(AuditLog::where('action', 'officer.exams.visibility')->exists())->toBeTrue();
});
