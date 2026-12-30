<?php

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
use App\Support\QuestionAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * One question with options A (right), B, C and D, answered by candidates with the given
 * [percentage, option letter] pairs. Single-organisation installs have every add-on.
 *
 * @param  list<array{0: int, 1: string}>  $answers
 * @return array{exam: Exam, question: Question}
 */
function itemAnalysisExam(array $answers): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage']);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'Theory', 'question_count' => 1, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Morning', 'capacity' => 50, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subDays(3), 'frozen_at' => now()->subDays(3)]);
    $question = Question::create(['topic_id' => Topic::create(['name' => 'General'])->id, 'type' => 'single_choice', 'stem' => 'Which is right?', 'status' => 'approved']);
    $options = collect(['A', 'B', 'C', 'D'])->mapWithKeys(fn ($letter, $i) => [$letter => QuestionOption::create(['question_id' => $question->id, 'body' => "Option {$letter}", 'is_correct' => $letter === 'A', 'position' => $i + 1])]);
    $paperQuestion = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => 1, 'marks' => 1, 'seconds_allowed' => 60]);

    foreach ($answers as $n => [$percentage, $letter]) {
        $candidate = StaffCandidate::create(['file_number' => "F/{$n}", 'surname' => 'Okoro', 'first_name' => "Ada {$n}"]);
        $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) ($n + 1), 'status' => 'completed']);
        $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => now()->subDays(2)]);
        AttemptQuestion::create(['attempt_id' => $attempt->id, 'exam_paper_question_id' => $paperQuestion->id, 'exam_section_id' => $section->id, 'position' => 1, 'option_order' => [], 'seconds_allowed' => 60,
            'status' => 'answered', 'selected_option_ids' => [$options[$letter]->id], 'is_correct' => $letter === 'A']);
        Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $registration->id, 'exam_id' => $exam->id, 'total_marks' => $percentage, 'max_marks' => 100, 'percentage' => $percentage, 'passed' => $percentage >= 50]);
    }

    return ['exam' => $exam, 'question' => $question];
}

it('compares the top and bottom groups on each question and each answer', function () {
    // The top 3 of 10 all chose A; of the bottom 3, one chose A, two chose B. Nobody chose D.
    ['exam' => $exam, 'question' => $question] = itemAnalysisExam([
        [95, 'A'], [90, 'A'], [85, 'A'], [70, 'C'], [65, 'A'], [60, 'B'], [55, 'A'],
        [30, 'B'], [25, 'A'], [20, 'B'],
    ]);

    $analytics = QuestionAnalytics::forExam($exam);
    $item = $analytics['questions'][$question->id];

    expect($analytics)->candidates->toBe(10)->grouped->toBeTrue()
        ->and($item['discrimination'])->toBe(0.67)
        ->and(QuestionAnalytics::verdict($item['discrimination']))->toBe('Good')
        ->and(collect($item['options'])->map(fn ($o) => [$o['chosenPct'], $o['upperPct'], $o['lowerPct']])->all())
        ->toBe([[60, 100, 33], [30, 0, 67], [10, 0, 0], [0, 0, 0]])
        ->and($item['options'][3]['note'])->toStartWith('Nobody chose it')
        ->and($item['options'][1]['note'])->toBeNull();
});

it('flags a question the weaker candidates got right more often', function () {
    // The top group chose B, the bottom group A, the key: the key is probably wrong
    ['exam' => $exam, 'question' => $question] = itemAnalysisExam([
        [95, 'B'], [90, 'B'], [85, 'B'], [70, 'A'], [65, 'C'], [60, 'D'], [55, 'A'],
        [30, 'A'], [25, 'A'], [20, 'A'],
    ]);

    $item = QuestionAnalytics::forExam($exam)['questions'][$question->id];

    expect($item['discrimination'])->toBe(-1.0)
        ->and(QuestionAnalytics::verdict($item['discrimination']))->toBe('Check the key')
        ->and($item['options'][1]['note'])->toStartWith('Stronger candidates chose it more');

    $officer = User::factory()->create();
    $officer->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    $this->actingAs($officer)->get(route('results.exams.analysis', $exam))->assertOk()
        ->assertSee('data-tells-apart', false)->assertSee('Check the key')->assertSee('Answer choices')
        ->assertDontSee('data-analytics-offer', false);
});

it('leaves out the top and bottom comparison with too few candidates', function () {
    ['exam' => $exam, 'question' => $question] = itemAnalysisExam([[90, 'A'], [60, 'B'], [30, 'B']]);

    $analytics = QuestionAnalytics::forExam($exam);

    expect($analytics['grouped'])->toBeFalse()
        ->and($analytics['questions'][$question->id]['discrimination'])->toBeNull()
        ->and($analytics['questions'][$question->id]['options'][0])->chosenPct->toBe(33)->upperPct->toBeNull();
});
