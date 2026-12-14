<?php

use App\Models\Applicant;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamSession;
use App\Models\Intake;
use App\Models\PracticeQuestion;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function dashboardUser(string $role): User
{
    $user = User::factory()->create(['name' => 'Ngozi Bello']);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function sittingSoon(bool $frozen, int $hoursAhead = 3): ExamSession
{
    $category = ExamCategory::firstOrCreate(['code' => 'NO1'], ['kind' => 'staff_cadre', 'name' => 'Nursing Officer I']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'status' => 'scheduled']);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'venue' => 'ICT Lab', 'capacity' => 20, 'starts_at' => now()->addHours($hoursAhead), 'ends_at' => now()->addHours($hoursAhead + 3)]);

    if ($frozen) {
        ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now(), 'frozen_at' => now()]);
    }

    return $sitting;
}

it('greets by first name and says when all is clear', function () {
    $this->travelTo(now()->setTime(9, 0));

    $this->actingAs(dashboardUser('exam_officer'))->get(route('staff.dashboard'))->assertOk()
        ->assertSee('Good morning, Ngozi')->assertSee('Exam officer')
        ->assertSee('Nothing needs your attention right now')->assertSee('All clear');
});

it('shows an officer what needs doing, most urgent first, with links', function () {
    $this->travelTo(now()->setTime(8, 0));
    $sitting = sittingSoon(frozen: false);
    $intake = Intake::create(['name' => 'Intake 2027', 'year' => 2027, 'opens_at' => now()->subDay(), 'closes_at' => now()->addMonth()]);
    Applicant::create(['intake_id' => $intake->id, 'application_number' => 'INT/2027/0001', 'surname' => 'Eze', 'first_name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '08010000001', 'password' => 'Password123', 'status' => 'submitted']);

    $response = $this->actingAs(dashboardUser('exam_officer'))->get(route('staff.dashboard'))->assertOk()
        ->assertSee('2 things need your attention')
        ->assertSeeInOrder(['1 sitting in the next week has no frozen paper', '1 intern application waiting for review'])
        ->assertSee(route('officer.exams.sittings.index', $sitting->exam), false)
        ->assertSee('The week ahead')->assertSee('No paper')
        ->assertSee('Intern applications to review');

    expect($response->content())->toContain('Next sitting');
});

it('marks a paper as ready once it is frozen', function () {
    sittingSoon(frozen: true);

    $this->actingAs(dashboardUser('invigilator'))->get(route('staff.dashboard'))->assertOk()
        ->assertSee('Paper ready')->assertDontSee('no frozen paper')
        ->assertSee('Sittings today');
});

it('tells an author when questions come back from review, and shows only their own figures', function () {
    $author = dashboardUser('question_author');
    $topic = Topic::create(['name' => 'General']);
    Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Q', 'status' => 'draft', 'created_by' => $author->id, 'review_note' => 'Fix the stem']);

    $this->actingAs($author)->get(route('staff.dashboard'))->assertOk()
        ->assertSee('1 of your questions came back from review')
        ->assertSee('My drafts')
        ->assertDontSee('The week ahead')->assertDontSee('Intern applications to review');
});

it('warns the super admin about backups and a switched-off practice exam', function () {
    config(['backup.password' => null]);
    PracticeQuestion::query()->update(['is_active' => false]);

    $this->actingAs(dashboardUser('super_admin'))->get(route('staff.dashboard'))->assertOk()
        ->assertSee('Backups are not set up')
        ->assertSee('The practice exam is switched off');
});

it('gives every role a working dashboard', function (string $role) {
    sittingSoon(frozen: false);

    $this->actingAs(dashboardUser($role))->get(route('staff.dashboard'))->assertOk();
})->with(['super_admin', 'exam_officer', 'question_author', 'reviewer', 'invigilator', 'committee']);
