<?php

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
use App\Models\StaffCandidate;
use App\Models\Topic;

/**
 * An admitted candidate (file number F/1) with a frozen 3-question paper, and their PIN.
 *
 * @return array{registration: ExamRegistration, pin: string}
 */
function browserExam(int $secondsEach = 60): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'shuffle_questions' => false, 'shuffle_options' => false]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => $secondsEach, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'registered', 'admitted_at' => now()->subMinutes(20)]);

    foreach (range(1, 3) as $i) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Stem of question {$i}", 'status' => 'approved']);
        QuestionOption::create(['question_id' => $q->id, 'body' => "Right {$i}", 'is_correct' => true, 'position' => 1]);
        QuestionOption::create(['question_id' => $q->id, 'body' => "Wrong {$i}", 'is_correct' => false, 'position' => 2]);
        ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => $secondsEach]);
    }

    return ['registration' => $registration, 'pin' => $registration->issuePin()];
}

/** Sign in, accept the rules and open the exam page at the section start. */
function openExamPage(array $w)
{
    $page = visit(route('candidate.login'))
        ->type('#exam_number', 'F/1')
        ->type('#pin', $w['pin'])
        ->press('Sign in')
        ->check('#agree')
        ->press('Start exam')
        ->assertSee('Begin section');

    // A marker that only survives if the page is never reloaded
    $page->script('window.__examPage = "same page"');

    return $page;
}

it('takes a whole exam on one page, saving answers as they are chosen', function () {
    $w = browserExam();
    $page = openExamPage($w);

    $page->press('Begin section')
        ->assertSee('Stem of question 1')
        ->click('Right 1')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('Stem of question 2')
        ->click('Wrong 2')->assertSee('Saved ✓')
        ->press('Next question')
        ->assertSee('Stem of question 3')
        ->assertSee('Finish exam');

    expect($page->script('window.__examPage'))->toBe('same page');

    // "Finish and submit the exam?" is a confirm box: say yes
    $page->script('window.confirm = () => true');
    $page->click('Right 3')->assertSee('Saved ✓')
        ->press('Finish exam')
        ->assertPathIs('/exam/finished')
        ->assertNoJavaScriptErrors();

    $aqs = AttemptQuestion::orderBy('position')->get();
    expect($aqs->pluck('status')->all())->toBe(['answered', 'answered', 'answered'])
        ->and($aqs->pluck('is_correct')->all())->toBe([true, false, true]);
});

it('stays in full screen from the section start through the following questions', function () {
    $w = browserExam();
    $page = openExamPage($w);

    $page->press('Begin section')->assertSee('Stem of question 1');
    expect($page->script('document.fullscreenElement !== null'))->toBeTrue();

    $page->click('Right 1')->assertSee('Saved ✓')->press('Next question')->assertSee('Stem of question 2');
    expect($page->script('document.fullscreenElement !== null'))->toBeTrue()
        ->and($page->script('window.__examPage'))->toBe('same page');
});

it('moves on by itself when the time runs out, without a reload', function () {
    $w = browserExam(secondsEach: 3);
    $page = openExamPage($w);

    $page->press('Begin section')
        ->assertSee('Stem of question 1')
        ->waitForText('Stem of question 2')
        ->assertSee('Stem of question 2')
        ->assertNoJavaScriptErrors();

    expect($page->script('window.__examPage'))->toBe('same page')
        ->and(AttemptQuestion::orderBy('position')->first()->status)->toBe('timed_out');
});
