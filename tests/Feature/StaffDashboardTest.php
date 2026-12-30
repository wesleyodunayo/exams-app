<?php

use App\Models\Applicant;
use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\Intake;
use App\Models\PracticeQuestion;
use App\Models\Question;
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Support\StaffDashboard;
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
        ->assertSee('Candidates booked');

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

/** A candidate who sat the exam at the given time, with a result unless $passed is null (not marked yet). */
function examTaken(Exam $exam, string $when, ?bool $passed): void
{
    static $n = 0;
    $n++;
    $sitting = ExamSession::firstOrCreate(['exam_id' => $exam->id, 'name' => 'Session 1'], ['capacity' => 50, 'starts_at' => now()->subYear(), 'ends_at' => now()->addDay()]);
    $paper = ExamPaper::firstOrCreate(['exam_session_id' => $sitting->id], ['generated_at' => now()->subYear(), 'frozen_at' => now()->subYear()]);
    $candidate = StaffCandidate::create(['file_number' => 'C/'.$n, 'surname' => 'Candidate', 'first_name' => (string) $n]);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) $n, 'status' => 'completed']);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => $when, 'submitted_at' => $when]);

    if ($passed !== null) {
        Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $registration->id, 'exam_id' => $exam->id, 'total_marks' => $passed ? 8 : 3, 'max_marks' => 10, 'percentage' => $passed ? 80 : 30, 'passed' => $passed]);
    }
}

it('charts the exams taken each month and the pass rate for those who manage exams', function () {
    $this->travelTo(now()->setDate(2026, 12, 15));
    $exam = sittingSoon(frozen: true)->exam;
    examTaken($exam, '2026-12-02 09:00', true);
    examTaken($exam, '2026-12-02 09:00', false);
    examTaken($exam, '2026-11-20 09:00', null);
    examTaken($exam, '2025-11-20 09:00', true); // more than a year ago: not shown

    $charts = collect((new StaffDashboard(dashboardUser('exam_officer')))->charts())->keyBy('key');
    $taken = collect($charts['exams-taken']['chart']['series'])->keyBy('label');

    expect($charts->keys()->all())->toBe(['progress', 'status', 'by-exam', 'exams-taken', 'scores', 'pass-rate', 'week-ahead', 'bank'])
        ->and($charts['exams-taken']['chart']['labels'])->toHaveCount(12)
        ->and($charts['exams-taken']['chart']['labels'][0])->toBe('Jan 2026')
        ->and(array_slice($taken['Passed']['data'], -2))->toBe([0, 1])
        ->and(array_slice($taken['Failed']['data'], -2))->toBe([0, 1])
        ->and(array_slice($taken['Not marked yet']['data'], -2))->toBe([1, 0])
        ->and(array_sum($taken['Passed']['data']))->toBe(1)
        ->and($charts['pass-rate']['chart']['series'][0]['data'])->toBe([66.7]);

    $this->actingAs(dashboardUser('exam_officer'))->get(route('staff.dashboard'))->assertOk()
        ->assertSee('data-chart-card="exams-taken"', false)->assertSee('Show as a table');
});

it('shows each role only the charts for its own work', function () {
    $author = dashboardUser('question_author');
    $topic = Topic::create(['name' => 'General']);
    Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Mine', 'status' => 'draft', 'created_by' => $author->id]);
    Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Theirs', 'status' => 'approved', 'created_by' => dashboardUser('exam_officer')->id]);

    $authorCharts = collect((new StaffDashboard($author))->charts())->keyBy('key');
    expect($authorCharts->keys()->all())->toBe(['bank'])
        ->and($authorCharts['bank']['title'])->toBe('My questions')
        ->and($authorCharts['bank']['chart']['series'][0]['data'])->toBe([1, 0, 0, 0]);

    $sitting = sittingSoon(frozen: true, hoursAhead: 26);
    ExamRegistration::create(['exam_id' => $sitting->exam_id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => StaffCandidate::create(['file_number' => 'W/1', 'surname' => 'Eze', 'first_name' => 'Ada'])->id, 'seat_number' => '1', 'status' => 'assigned']);
    $invigilatorCharts = collect((new StaffDashboard(dashboardUser('invigilator')))->charts())->keyBy('key');
    $day = $sitting->starts_at->startOfDay()->diffInDays(today());

    expect($invigilatorCharts->keys()->all())->toBe(['week-ahead'])
        ->and(array_sum($invigilatorCharts['week-ahead']['chart']['series'][0]['data']))->toBe(1)
        ->and($invigilatorCharts['week-ahead']['chart']['series'][0]['data'][(int) abs($day)])->toBe(1)
        ->and(collect((new StaffDashboard(dashboardUser('committee')))->charts())->pluck('key')->all())->toBe(['progress', 'status', 'by-exam', 'exams-taken', 'scores', 'pass-rate']);
});
