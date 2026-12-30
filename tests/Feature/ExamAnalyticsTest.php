<?php

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\ExamAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 0));
});

function analyticsExam(string $title): Exam
{
    $category = ExamCategory::firstOrCreate(['code' => 'GL08'], ['kind' => 'staff_cadre', 'name' => 'Grade Level 08']);

    return Exam::create(['exam_category_id' => $category->id, 'title' => $title, 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50]);
}

/**
 * A candidate booked into a sitting of $exam on $day. With $score, they sat it and were marked
 * (passing at 50); with 'unmarked' they sat it but are not marked yet.
 */
function bookedCandidate(Exam $exam, string $day, string $status = 'completed', float|string|null $score = null): void
{
    static $n = 0;
    $n++;
    $sitting = ExamSession::firstOrCreate(['exam_id' => $exam->id, 'starts_at' => "{$day} 09:00:00"], ['name' => 'Session '.$n, 'capacity' => 100, 'ends_at' => "{$day} 12:00:00"]);
    $paper = ExamPaper::firstOrCreate(['exam_session_id' => $sitting->id], ['generated_at' => now()->subYear(), 'frozen_at' => now()->subYear()]);
    $candidate = StaffCandidate::create(['file_number' => 'A/'.$n, 'surname' => 'Candidate', 'first_name' => (string) $n]);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) $n, 'status' => $status]);

    if ($score !== null) {
        $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => "{$day} 09:05:00"]);
        if ($score !== 'unmarked') {
            Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $registration->id, 'exam_id' => $exam->id, 'total_marks' => $score, 'max_marks' => 100, 'percentage' => $score, 'passed' => $score >= 50]);
        }
    }
}

it('counts the period and compares each figure with the period before', function () {
    $exam = analyticsExam('Promotion Exam');
    // This week
    bookedCandidate($exam, '2026-12-18', 'completed', 80);
    bookedCandidate($exam, '2026-12-18', 'completed', 60);
    bookedCandidate($exam, '2026-12-18', 'completed', 30);
    bookedCandidate($exam, '2026-12-19', 'completed', 'unmarked');
    bookedCandidate($exam, '2026-12-19', 'absent');
    // The week before
    bookedCandidate($exam, '2026-12-10', 'completed', 70);
    bookedCandidate($exam, '2026-12-10', 'completed', 20);

    $figures = collect((new ExamAnalytics('7d'))->figures())->keyBy('key');

    expect($figures['booked']['value'])->toBe('5')->and($figures['booked']['change'])->toBe(150.0)
        ->and($figures['sat']['value'])->toBe('4')->and($figures['sat']['change'])->toBe(100.0)
        ->and($figures['passed']['value'])->toBe('2')->and($figures['passed']['change'])->toBe(100.0)
        ->and($figures['failed']['value'])->toBe('1')->and($figures['failed']['change'])->toBe(0.0)
        ->and($figures['pass_rate']['value'])->toBe('66.7%')->and($figures['pass_rate']['change'])->toBe(16.7)
        ->and($figures['average']['value'])->toBe('56.7%')->and($figures['average']['change'])->toBe(11.7)
        ->and($figures['absent']['value'])->toBe('1')->and($figures['absent']['change'])->toBeNull()
        ->and($figures['failed']['better'])->toBe('down');

    $progress = (new ExamAnalytics('7d'))->progressChart();
    expect($progress['series'][0]['data'])->toBe([5, 4, 4, 4, 3, 2]);

    $status = (new ExamAnalytics('7d'))->statusChart();
    expect(array_combine($status['labels'], $status['series'][0]['data']))->toMatchArray(['Finished' => 4, 'Absent' => 1, 'Not arrived' => 0]);

    $scores = (new ExamAnalytics('7d'))->scoresChart()['series'][0]['data'];
    expect($scores[3])->toBe(1)->and($scores[6])->toBe(1)->and($scores[8])->toBe(1)->and(array_sum($scores))->toBe(3);
});

it('keeps to one exam when one is chosen, and puts the quieter exams together as Other', function () {
    $exams = collect(range(1, ExamAnalytics::MOST_EXAMS + 2))->map(fn (int $i) => analyticsExam("Exam {$i}"));
    $exams->each(function (Exam $exam, int $i) {
        foreach (range(0, 8 - $i) as $ignored) {
            bookedCandidate($exam, '2026-12-15', 'completed', 75);
        }
    });

    $byExam = (new ExamAnalytics('30d'))->byExamChart();
    expect($byExam['labels'])->toHaveCount(ExamAnalytics::MOST_EXAMS + 1)
        ->and(end($byExam['labels']))->toBe('Other')
        ->and($byExam['labels'][0])->toBe('Exam 1 2026')
        ->and(end($byExam['series'][0]['data']))->toBe(4 + 3)
        ->and(end($byExam['series'][0]['colour']))->toBe('muted');

    $one = collect((new ExamAnalytics('30d', $exams[1]->id))->figures())->keyBy('key');
    expect($one['sat']['value'])->toBe('8');
});

it('ignores a period or exam it does not know', function () {
    $analytics = ExamAnalytics::fromRequest(Request::create('/staff', 'GET', ['period' => 'forever', 'exam' => '999']));

    expect($analytics->period)->toBe(ExamAnalytics::DEFAULT_PERIOD)->and($analytics->examId)->toBeNull();
});

it('shows the chosen period and exam on the dashboard, with the change on the period before', function () {
    $exam = analyticsExam('Promotion Exam');
    bookedCandidate($exam, '2026-12-18', 'completed', 80);
    $officer = User::factory()->create();
    $officer->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    $this->actingAs($officer)->get(route('staff.dashboard', ['period' => '7d', 'exam' => $exam->id]))->assertOk()
        ->assertSee('<option value="7d" selected>', false)
        ->assertSee('<option value="'.$exam->id.'" selected>', false)
        ->assertSee('data-chart-card="status"', false)
        ->assertSee('data-chart-key', false)
        ->assertSee('Candidates booked');
});
