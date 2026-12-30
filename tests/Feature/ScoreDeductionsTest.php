<?php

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
use App\Models\ResultDeduction;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Services\AttemptService;
use App\Services\ScoreDeductions;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* Marks staff take off a result. */

function deductionStaff(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/** A submitted attempt with every answer right: 10 questions of 1 mark each, after 200 seconds away from the tab. */
function satExam(?StaffCandidate $candidate = null, string $release = 'full_breakdown'): Result
{
    $candidate ??= StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada']);
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Group 1', 'code' => 'G1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Main Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => $release]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General', 'question_count' => 10, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now()->subMinutes(10)]);

    foreach (range(1, 10) as $i) {
        $question = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}", 'status' => 'approved']);
        $right = QuestionOption::create(['question_id' => $question->id, 'body' => 'Right', 'is_correct' => true, 'position' => 1]);
        $paperQuestion = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);
        AttemptQuestion::create(['attempt_id' => $attempt->id, 'exam_paper_question_id' => $paperQuestion->id, 'exam_section_id' => $section->id, 'position' => $i, 'option_order' => [$right->id], 'seconds_allowed' => 60, 'selected_option_ids' => [$right->id], 'status' => 'pending']);
    }

    AttemptEvent::create(['attempt_id' => $attempt->id, 'event_type' => 'tab_hidden', 'created_at' => now()->subMinutes(9)]);
    AttemptEvent::create(['attempt_id' => $attempt->id, 'event_type' => 'tab_visible', 'meta' => ['away_seconds' => 200], 'created_at' => now()->subMinutes(9)->addSeconds(200)]);
    app(AttemptService::class)->finish($attempt, 'candidate');

    return Result::sole();
}

it('takes marks off with a reason, keeps them off when marked again, and gives them back', function () {
    $result = satExam();
    $result->exam->update(['results_released_at' => now()]);
    $officer = deductionStaff();

    $this->actingAs($officer)->post(route('results.deductions.store', $result), ['marks' => '6', 'deduction_reason' => 'Away from the tab for over three minutes'])
        ->assertSessionHasNoErrors()->assertSessionHas('status');

    $result->refresh();
    expect((float) $result->total_marks)->toBe(4.0)
        ->and($result->rawMarks())->toBe(10.0)
        ->and($result->penaltyApplied())->toBe(0.0)
        ->and($result->deductionApplied())->toBe(6.0)
        ->and((float) $result->percentage)->toBe(40.0)
        ->and($result->passed)->toBeFalse();
    expect((float) app(AttemptService::class)->rescore($result->attempt)->total_marks)->toBe(4.0);

    $log = AuditLog::where('action', 'results.marks_deducted')->sole();
    expect($log->reason)->toBe('Away from the tab for over three minutes')->and($log->actor_id)->toBe($officer->id)->and($log->meta['total_after'])->toEqual(4);

    $this->get(route('results.attempts.show', $result->attempt_id))->assertOk()->assertSee('Away 1 time, 3 min 20s in all.')->assertSee('Taken off by staff');
    $this->view('candidate.partials.result-card', ['result' => $result->fresh()])
        ->assertSee('Marks were taken off your score')->assertSee('Away from the tab for over three minutes');

    $deduction = ResultDeduction::sole();
    $this->post(route('results.deductions.cancel', $deduction), ['cancel_reason' => ''])->assertSessionHasErrors('cancel_reason');
    $this->post(route('results.deductions.cancel', $deduction), ['cancel_reason' => 'The network was down'])->assertSessionHas('status');
    $this->post(route('results.deductions.cancel', $deduction), ['cancel_reason' => 'Again'])->assertSessionHas('error');
    expect((float) $result->refresh()->total_marks)->toBe(10.0)->and($result->passed)->toBeTrue()
        ->and(AuditLog::where('action', 'results.deduction_cancelled')->count())->toBe(1);
});

it('refuses a deduction without a proper reason or beyond the score', function (array $input, string $field) {
    $result = satExam();

    $this->actingAs(deductionStaff())->post(route('results.deductions.store', $result), $input + ['marks' => '1', 'deduction_reason' => 'Away from the tab too long'])
        ->assertSessionHasErrors($field);
    expect(ResultDeduction::count())->toBe(0);
})->with([
    'no marks' => [['marks' => '0'], 'marks'],
    'negative marks' => [['marks' => '-2'], 'marks'],
    'more than the score' => [['marks' => '10.5'], 'marks'],
    'a short reason' => [['deduction_reason' => 'Away'], 'deduction_reason'],
]);

it('does not let other roles take marks off', function (string $role) {
    $result = satExam();

    $this->actingAs(deductionStaff($role))->post(route('results.deductions.store', $result), ['marks' => '1', 'deduction_reason' => 'Away from the tab too long'])->assertForbidden();
    expect(ResultDeduction::count())->toBe(0);
})->with(['invigilator', 'reviewer', 'committee', 'question_author']);

it('lets anyone given the right take marks off, and give back only their own', function () {
    $result = satExam();
    $member = deductionStaff('invigilator');
    $member->forceFill(['given_rights' => ['results.deduct']])->save();
    $byOfficer = app(ScoreDeductions::class)->deduct($result, deductionStaff(), 1, 'Talking during the exam');

    $this->actingAs($member)->get(route('results.exams.show', $result->exam))->assertOk()->assertSee(route('results.attempts.show', $result->attempt_id))->assertDontSee('Release results');
    $this->get(route('results.attempts.show', $result->attempt_id))->assertOk()->assertSee('data-score-deductions', false)->assertDontSee('Log a remark request');
    $this->post(route('results.deductions.store', $result), ['marks' => '2', 'deduction_reason' => 'Away from the tab for too long'])->assertSessionHasNoErrors()->assertSessionHas('status');

    expect((float) $result->fresh()->total_marks)->toBe(7.0)
        ->and(ResultDeduction::latest('id')->first()->made_as)->toBe('staff');

    $this->post(route('results.deductions.cancel', $byOfficer), ['cancel_reason' => 'Not needed'])->assertSessionHas('error');
    $this->post(route('results.exams.release', $result->exam))->assertForbidden();
});

it('stops an exam officer whose right was taken away', function () {
    $result = satExam();
    $officer = deductionStaff();
    $officer->forceFill(['taken_rights' => ['results.deduct']])->save();

    $this->actingAs($officer)->post(route('results.deductions.store', $result), ['marks' => '1', 'deduction_reason' => 'Away from the tab for too long'])->assertForbidden();

    expect(ResultDeduction::count())->toBe(0);
});
