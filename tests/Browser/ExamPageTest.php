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
function browserExam(int $secondsEach = 60, array $exam = []): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create($exam + ['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'shuffle_questions' => false, 'shuffle_options' => false]);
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

/** Sign in, accept the rules and open the exam page at the section start (or, with one time limit, the exam's start). */
function openExamPage(array $w, string $startButton = 'Begin section')
{
    $page = visit(route('candidate.login'))
        ->type('#exam_number', 'F/1')
        ->type('#pin', $w['pin'])
        ->press('Sign in')
        ->check('#agree')
        ->press('Start exam')
        ->assertSee($startButton);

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

    // "Finish and submit the exam?" asks in the app's own box: say yes
    $page->click('Right 3')->assertSee('Saved ✓')
        ->press('Finish exam')
        ->assertSee('Finish and submit the exam?')
        ->press('Submit')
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

// ---- One time limit for the whole exam, moving freely

it('moves freely between questions with the navigator, Back and flags, then finishes on the same page', function () {
    $w = browserExam(exam: ['timing' => 'whole_exam', 'duration_minutes' => 10, 'forward_only' => false]);
    $page = openExamPage($w, 'Start the exam');

    $page->press('Start the exam')
        ->assertSee('Stem of question 1')->assertSee('left for the exam')->assertSee('0 of 3 answered')
        ->click('Right 1')->assertSee('Saved ✓')->assertSee('1 of 3 answered')
        ->click('[data-to="3"]')
        ->assertSee('Stem of question 3')
        ->press('Flag for review')->assertSee('Flagged ⚑')->assertSee('1 flagged')
        ->press('Back')
        ->assertSee('Stem of question 2')
        ->click('Wrong 2')->assertSee('Saved ✓');

    expect($page->script('window.__examPage'))->toBe('same page');

    $page->press('Finish exam')
        ->assertSee('Finish and hand in the exam?')
        ->press('Hand in')
        ->assertPathIs('/exam/finished')
        ->assertNoJavaScriptErrors();

    $aqs = AttemptQuestion::orderBy('position')->get();
    expect($aqs->pluck('status')->all())->toBe(['answered', 'answered', 'unanswered'])
        ->and($aqs->pluck('flagged')->all())->toBe([false, false, true]);
});

it('keeps an answer the server never got in the browser, and sends it once the connection is back', function () {
    $w = browserExam(exam: ['timing' => 'whole_exam', 'duration_minutes' => 10, 'forward_only' => false]);
    $page = openExamPage($w, 'Start the exam');
    $page->press('Start the exam')->assertSee('Stem of question 1');

    // The network drops: saves fail as they would offline
    $page->script('window.__offline = true; const realFetch = window.fetch; window.fetch = (u, o) => window.__offline && String(u).includes("/take/answer") ? Promise.reject(new TypeError("offline")) : realFetch(u, o)');
    $page->click('Right 1')->assertSee('Not saved yet');

    expect(AttemptQuestion::orderBy('position')->first()->selected_option_ids)->toBeNull()
        ->and($page->script('Object.keys(JSON.parse(localStorage.getItem("ems-answers-'.$w['registration']->id.'") || "{}")).length'))->toBe(1);

    // Back online
    $page->script('window.__offline = false; window.dispatchEvent(new Event("online"))');
    $page->assertSee('Saved ✓');

    expect(AttemptQuestion::orderBy('position')->first()->selected_option_ids)->not->toBeEmpty()
        ->and($page->script('localStorage.getItem("ems-answers-'.$w['registration']->id.'")'))->toBeNull();
});

it('sends an unsaved answer after the page is opened again, as after a power cut', function () {
    $w = browserExam(exam: ['timing' => 'whole_exam', 'duration_minutes' => 10, 'forward_only' => false]);
    $page = openExamPage($w, 'Start the exam');
    $page->press('Start the exam')->assertSee('Stem of question 1');

    $page->script('const realFetch = window.fetch; window.fetch = (u, o) => String(u).includes("/take/answer") ? Promise.reject(new TypeError("offline")) : realFetch(u, o)');
    $page->click('Right 1')->assertSee('Not saved yet');

    $page->script('location.reload()');
    $page->assertSee('Stem of question 1')->assertSee('Saved ✓')->assertNoJavaScriptErrors();

    expect(AttemptQuestion::orderBy('position')->first()->selected_option_ids)->not->toBeEmpty();
});
