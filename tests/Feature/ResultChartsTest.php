<?php

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Result;
use App\Models\SectionResult;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\ResultCharts;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A two-section exam (10 marks each, pass mark 50%) with candidates marked on the given
 * [section A, section B] marks in two sittings, plus one absent and one still to start.
 */
function chartedExam(array $marks = [[9, 8], [6, 5], [3, 1]]): Exam
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown']);
    $sections = collect(['Theory', 'Practice'])->map(fn ($title, $i) => ExamSection::create(['exam_id' => $exam->id, 'position' => $i + 1, 'title' => $title, 'question_count' => 10, 'seconds_per_question' => 60, 'marks_per_question' => 1]));
    $sittings = collect(['Morning', 'Afternoon'])->map(fn ($name) => ExamSession::create(['exam_id' => $exam->id, 'name' => $name, 'capacity' => 10, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(2)]));

    $register = function (int $n, string $status, ExamSession $sitting) use ($exam) {
        $candidate = StaffCandidate::create(['file_number' => "F/{$n}", 'surname' => 'Okoro', 'first_name' => "Ada {$n}", 'cadre' => 'N', 'level' => 'I']);

        return ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) $n, 'status' => $status]);
    };

    foreach ($marks as $n => [$a, $b]) {
        $sitting = $sittings[$n === 0 ? 0 : 1];
        $paper = ExamPaper::firstOrCreate(['exam_session_id' => $sitting->id], ['generated_at' => now()->subDays(3), 'frozen_at' => now()->subDays(3)]);
        $registration = $register($n + 1, 'completed', $sitting);
        $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => now()->subDays(2)]);
        $result = Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $registration->id, 'exam_id' => $exam->id, 'total_marks' => $a + $b, 'max_marks' => 20, 'percentage' => ($a + $b) * 5, 'passed' => $a + $b >= 10]);
        SectionResult::create(['result_id' => $result->id, 'exam_section_id' => $sections[0]->id, 'marks' => $a, 'max_marks' => 10]);
        SectionResult::create(['result_id' => $result->id, 'exam_section_id' => $sections[1]->id, 'marks' => $b, 'max_marks' => 10]);
    }

    $register(90, 'absent', $sittings[1]);
    $register(91, 'assigned', $sittings[1]);

    return $exam;
}

function chartsOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('charts the whole exam on the results page, whatever the list is filtered to', function () {
    $exam = chartedExam();

    $this->actingAs(chartsOfficer())
        ->get(route('results.exams.show', [$exam, 'outcome' => 'pass']))
        ->assertOk()
        ->assertSee(['data-chart-card="candidates"', 'data-chart-card="scores"', 'data-chart-card="sections"', 'data-chart-card="sittings"'], false)
        ->assertViewHas('charts', function (array $charts) {
            // 85%, 55% passed; 20% failed
            expect($charts['scores']['series'][0]['data'])->toBe([0, 0, 0, 0, 0, 1, 0, 0, 1, 0])
                ->and($charts['scores']['series'][1]['data'])->toBe([0, 0, 1, 0, 0, 0, 0, 0, 0, 0])
                ->and($charts['candidates']['labels'])->toBe(['Finished', 'Writing', 'Not started', 'Absent'])
                ->and($charts['candidates']['series'][0]['data'])->toBe([3, 0, 1, 1])
                ->and($charts['sections']['labels'])->toBe(['Theory', 'Practice'])
                ->and($charts['sections']['series'][0]['data'])->toBe([60.0, 46.7])
                ->and($charts['sittings']['labels'])->toBe(['Afternoon (2)', 'Morning (1)'])
                ->and($charts['sittings']['series'][0]['data'])->toBe([37.5, 85.0]);

            return true;
        });
});

it('leaves out the sitting chart when there is one sitting, and shows empty charts before marking', function () {
    $exam = chartedExam([[9, 8]]);

    $this->actingAs(chartsOfficer())->get(route('results.exams.show', $exam))
        ->assertOk()
        ->assertDontSee('data-chart-card="sittings"', false);

    expect(ResultCharts::sectionsChart($exam->load('sections'), collect())['series'][0]['data'])->toBe([]);
});

it('counts hard, easy and timed-out questions and charts the answers by section', function () {
    $exam = chartedExam([]);
    [$theory, $practice] = $exam->sections->all();
    $row = fn ($section, int $total, int $correct, int $unanswered, int $timedOut) => [
        'section' => $section, 'total' => $total, 'correct' => $correct, 'unanswered' => $unanswered,
        'correctPct' => (int) round($correct / $total * 100), 'timedOutPct' => (int) round($timedOut / $total * 100),
    ];
    $rows = collect([
        $row($theory, 10, 2, 3, 3),   // 20% right, often timed out
        $row($theory, 10, 10, 0, 0),  // 100% right
        $row($practice, 10, 6, 2, 0), // 60% right
        $row($practice, 10, 4, 0, 0), // 40% right
    ]);

    expect(ResultCharts::analysisFigures($rows))->toBe(['questions' => 4, 'hard' => 1, 'easy' => 1, 'timed_out' => 1])
        ->and(ResultCharts::difficultyChart($rows)['series'][0]['data'])->toBe([1, 1, 1, 0, 1]);

    $answers = ResultCharts::answersChart($exam, $rows)['series'];
    expect(array_column($answers, 'label'))->toBe(['Right', 'Wrong', 'Left blank'])
        ->and($answers[0]['data'])->toBe([60.0, 50.0])
        ->and($answers[1]['data'])->toBe([25.0, 40.0])
        ->and($answers[2]['data'])->toBe([15.0, 10.0]);
});

it('hides the analysis figures and charts until attempts are in', function () {
    $exam = chartedExam([]);

    $this->actingAs(chartsOfficer())->get(route('results.exams.analysis', $exam))
        ->assertOk()
        ->assertSee('No submitted attempts yet.')
        ->assertDontSee('data-analysis-charts', false);
});
