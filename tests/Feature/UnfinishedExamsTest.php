<?php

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
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Services\AttemptService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A candidate who answered the first of 3 one-minute questions, then walked away.
 * The sitting ends in 2 hours, so the exam counts as abandoned from 2 h 13 min from now.
 *
 * @return array{exam: Exam, sitting: ExamSession, registration: ExamRegistration, attempt: Attempt}
 */
function walkedAway(string $fileNumber = 'F/1', ?Exam $exam = null, ?ExamSession $sitting = null): array
{
    $exam ??= Exam::create(['exam_category_id' => ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1'])->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage']);
    $section = $exam->sections()->first() ?? ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting ??= ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::firstOrCreate(['exam_session_id' => $sitting->id], ['generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $candidate = StaffCandidate::create(['file_number' => $fileNumber, 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => $fileNumber, 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now(), 'session_token_hash' => hash('sha256', 'tok')]);
    $topic = Topic::firstOrCreate(['name' => 'General']);

    foreach (range(1, 3) as $i) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Q{$i} {$fileNumber}", 'status' => 'approved']);
        $right = QuestionOption::create(['question_id' => $q->id, 'body' => 'Right', 'is_correct' => true, 'position' => 1]);
        $wrong = QuestionOption::create(['question_id' => $q->id, 'body' => 'Wrong', 'is_correct' => false, 'position' => 2]);
        $pq = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);
        AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $section->id,
            'position' => $i, 'option_order' => [$right->id, $wrong->id], 'seconds_allowed' => 60,
            // The first was answered correctly before the candidate left
            'status' => $i === 1 ? 'answered' : 'pending', 'selected_option_ids' => $i === 1 ? [$right->id] : null,
            'served_at' => $i === 1 ? now() : null, 'answered_at' => $i === 1 ? now() : null,
            'is_correct' => $i === 1 ? true : null, 'marks_awarded' => $i === 1 ? 1 : null,
        ]);
    }

    return compact('exam', 'sitting', 'registration', 'attempt');
}

function resultsOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('does not offer to submit an exam the candidate could still be writing', function () {
    $w = walkedAway();
    $this->travel(2)->hours(); // the sitting has just ended, but the exam's own time has not

    $this->actingAs(resultsOfficer())->get(route('results.exams.show', $w['exam']))->assertOk()
        ->assertSee('1 candidate is still writing, or could be')
        ->assertDontSee('Submit 1 unfinished exam');

    $this->actingAs(resultsOfficer())->post(route('results.exams.finish-unfinished', $w['exam']))
        ->assertSessionHas('error');
    expect($w['attempt']->fresh()->status)->toBe('in_progress');
});

it('lets an officer submit an abandoned exam with the answers saved so far, and audits it', function () {
    $w = walkedAway();
    $this->travel(2)->hours();
    $this->travel(14)->minutes();

    $this->actingAs(resultsOfficer())->get(route('results.exams.show', $w['exam']))->assertOk()
        ->assertSee('1 exam was left unfinished')->assertSee('Submit 1 unfinished exam');

    $this->actingAs(resultsOfficer())->post(route('results.exams.finish-unfinished', $w['exam']))
        ->assertRedirect(route('results.exams.show', $w['exam']))
        ->assertSessionHas('status', fn ($m) => str_contains($m, '1 unfinished exam submitted'));

    expect($w['attempt']->fresh())->status->toBe('submitted')->submit_reason->toBe('time_expired')
        ->and($w['registration']->fresh()->status)->toBe('completed')
        ->and((float) Result::where('attempt_id', $w['attempt']->id)->value('raw_marks'))->toBe(1.0)
        ->and(AuditLog::where('action', 'results.unfinished_submitted')->exists())->toBeTrue();
});

it('submits abandoned exams by itself when results are released, instead of blocking for ever', function () {
    $finished = walkedAway('F/1');
    $w = walkedAway('F/2', $finished['exam'], $finished['sitting']);
    app(AttemptService::class)->finish($finished['attempt'], 'completed');
    $this->travel(3)->hours();

    $this->actingAs(resultsOfficer())->post(route('results.exams.release', $w['exam']))->assertSessionHasNoErrors();

    expect($w['attempt']->fresh()->status)->toBe('submitted')
        ->and($w['exam']->fresh()->results_released_at)->not->toBeNull();
});

it('still holds the release while someone could be writing, and says when that ends', function () {
    $finished = walkedAway('F/1');
    $w = walkedAway('F/2', $finished['exam'], $finished['sitting']);
    app(AttemptService::class)->finish($finished['attempt'], 'completed');

    $this->actingAs(resultsOfficer())->post(route('results.exams.release', $w['exam']))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'still writing') && str_contains($m, 'can be submitted from') && ! str_contains($m, 'php artisan'));

    expect($w['exam']->fresh()->results_released_at)->toBeNull();
});

it('never submits the exams of a paused sitting', function () {
    $w = walkedAway();
    $w['sitting']->update(['paused_at' => now()]);
    $this->travel(5)->hours();

    $this->actingAs(resultsOfficer())->post(route('results.exams.finish-unfinished', $w['exam']))->assertSessionHas('error');
    expect($w['attempt']->fresh()->status)->toBe('in_progress');
});

it('submits abandoned exams when the sitting is closed', function () {
    $w = walkedAway();
    $this->travel(3)->hours();

    $this->actingAs(resultsOfficer())->post(route('officer.exams.sittings.close', [$w['exam'], $w['sitting']]))
        ->assertSessionHas('status', fn ($m) => str_contains($m, '1 unfinished exam left by candidates who did not come back was submitted'));

    expect($w['attempt']->fresh()->status)->toBe('submitted');
});

it('still works from the command line', function () {
    $w = walkedAway();
    $this->travel(3)->hours();

    $this->artisan('exams:finalize-attempts')->expectsOutputToContain('1 unfinished attempt(s) submitted.')->assertSuccessful();
    expect($w['attempt']->fresh()->status)->toBe('submitted');
});
