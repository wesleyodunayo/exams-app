<?php

use App\Models\EligibleList;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamSection;
use App\Models\ExamSectionQuestion;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* Super admins may choose to approve their own work. Everyone else still needs a second person. */

function selfStaff(string $role): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function selfQuestion(User $author): Question
{
    return Question::create(['topic_id' => Topic::firstOrCreate(['name' => 'Anatomy'])->id, 'type' => 'single_choice', 'stem' => 'Which one?', 'status' => 'in_review', 'created_by' => $author->id]);
}

/** An exam in review with one section that has its question chosen, so it is ready to approve. */
function selfExam(User $creator): Exam
{
    $category = ExamCategory::firstOrCreate(['name' => 'Promotion'], ['kind' => 'staff_cadre', 'code' => 'PRM']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'status' => 'in_review', 'created_by' => $creator->id]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General', 'question_count' => 1, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $question = Question::create(['topic_id' => Topic::firstOrCreate(['name' => 'Anatomy'])->id, 'type' => 'single_choice', 'stem' => 'Chosen', 'status' => 'approved']);
    ExamSectionQuestion::create(['exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => 1]);

    return $exam;
}

it('lets a super admin approve their own question, exam and candidate list', function () {
    $admin = selfStaff('super_admin');
    $question = selfQuestion($admin);
    $exam = selfExam($admin);
    $list = EligibleList::create(['exam_id' => $exam->id, 'original_filename' => 'list.csv', 'imported_by' => $admin->id]);

    $this->actingAs($admin)->get(route('bank.questions.show', $question))->assertOk()->assertSee('Approve it myself');
    $this->get(route('officer.exams.show', $exam))->assertOk()->assertSee('Approve it myself');
    $this->post(route('bank.questions.approve', $question))->assertRedirect();
    $this->post(route('officer.exams.approve', $exam))->assertSessionHas('status');
    $this->post(route('officer.exams.lists.approve', [$exam, $list]))->assertSessionHas('status');

    expect($question->fresh()->status)->toBe('approved')
        ->and($exam->fresh()->status)->toBe('approved')
        ->and($exam->fresh()->approved_by)->toBe($admin->id)
        ->and($list->fresh()->approved_by)->toBe($admin->id);
});

it('still stops an exam officer approving their own question, exam or candidate list', function () {
    $officer = selfStaff('exam_officer');
    $question = selfQuestion($officer);
    $exam = selfExam($officer);
    $list = EligibleList::create(['exam_id' => $exam->id, 'original_filename' => 'list.csv', 'imported_by' => $officer->id]);

    $this->actingAs($officer)->post(route('bank.questions.approve', $question))->assertForbidden();
    $this->post(route('officer.exams.approve', $exam))->assertSessionHas('error');
    $this->post(route('officer.exams.lists.approve', [$exam, $list]))->assertSessionHas('error');

    expect($question->fresh()->status)->toBe('in_review')
        ->and($exam->fresh()->status)->toBe('in_review')
        ->and($list->fresh()->approved_by)->toBeNull();
});
