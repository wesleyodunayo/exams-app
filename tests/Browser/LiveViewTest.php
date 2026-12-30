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
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;

/** Two candidates writing a 3-question exam in one sitting. @return array{sitting: ExamSession, attempts: list<Attempt>} */
function liveViewSitting(): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'timing' => 'whole_exam', 'duration_minutes' => 10]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);
    $pqs = collect(range(1, 3))->map(fn ($i) => ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'marks' => 1, 'seconds_allowed' => 60, 'position' => $i,
        'question_id' => Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}", 'status' => 'approved'])->id]));

    $attempts = [];
    foreach (['Okoro', 'Bello'] as $seat => $surname) {
        $candidate = StaffCandidate::create(['file_number' => 'F/'.($seat + 1), 'surname' => $surname, 'first_name' => 'Ada']);
        $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) ($seat + 1), 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
        $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now(), 'deadline_at' => now()->addMinutes(8), 'last_heartbeat_at' => now()]);
        foreach ($pqs as $i => $pq) {
            AttemptQuestion::create(['attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $section->id, 'position' => $i + 1, 'option_order' => [], 'seconds_allowed' => 60, 'status' => 'pending']);
        }
        $attempts[] = $attempt;
    }

    return ['sitting' => $sitting, 'attempts' => $attempts];
}

it('updates the live view by itself, counts the clocks down and can show only those who need attention', function () {
    ['sitting' => $sitting, 'attempts' => [$okoro, $bello]] = liveViewSitting();
    $invigilator = User::factory()->create();
    $invigilator->forceFill(['role' => 'invigilator', 'is_active' => true, 'must_change_password' => false])->save();
    $this->actingAs($invigilator);

    $page = visit(route('invigilator.sittings.live', $sitting))
        ->assertSee('Okoro')->assertSee('Bello')->assertSee('Writing')
        ->assertDontSee('Last heard from');

    // The clocks run between updates
    $first = $page->script('document.querySelector("[data-seconds]").dataset.seconds');
    $page->wait(2);
    expect((int) $page->script('document.querySelector("[data-seconds]").dataset.seconds'))->toBeLessThan((int) $first);

    // Bello's computer goes quiet; the page picks it up on its next update without being reloaded
    $page->script('window.__livePage = "same page"');
    $bello->forceFill(['last_heartbeat_at' => now()->subMinutes(3), 'last_seen_at' => now()->subMinutes(3)])->save();
    $page->script('document.dispatchEvent(new Event("visibilitychange"))');
    $page->waitForText('Last heard from 3 minutes ago')->assertNoJavaScriptErrors();
    expect($page->script('window.__livePage'))->toBe('same page');

    // The charts in the swapped-in part are drawn again
    $page->wait(1);
    expect($page->script('[...document.querySelectorAll("#live-board canvas[data-chart]")].filter(c => c.width > 0).length'))->toBe(3);

    $page->check('#live-attention');
    expect($page->script('[...document.querySelectorAll("[data-state]")].filter(r => !r.hidden).map(r => r.dataset.state)'))->toBe(['quiet']);
});
