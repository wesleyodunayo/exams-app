<?php

use App\Models\Attempt;
use App\Models\AttemptEvent;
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
use App\Services\LiveSitting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* The invigilator's live view: who is in touch, how far they have got and how much time is left. */

/** A sitting of a 3-question exam, 60 seconds a question unless the exam has one time limit. */
function liveSitting(array $exam = []): ExamSession
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50] + $exam);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'General']);

    foreach (range(1, 3) as $i) {
        $question = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}", 'status' => 'approved']);
        ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);
    }

    return $sitting;
}

/** A candidate in the sitting; with $attempt, one who has started (question states: answered, serving, pending). */
function liveCandidate(ExamSession $sitting, int $seat, string $surname, ?array $attempt = null): ExamRegistration
{
    $candidate = StaffCandidate::create(['file_number' => "C/{$seat}", 'surname' => $surname, 'first_name' => 'Ada']);
    $registration = ExamRegistration::create(['exam_id' => $sitting->exam_id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id,
        'seat_number' => (string) $seat, 'status' => $attempt ? 'in_progress' : 'admitted', 'admitted_at' => now()->subMinutes(20)]);

    if ($attempt === null) {
        return $registration;
    }

    $paper = ExamPaper::where('exam_session_id', $sitting->id)->sole();
    $record = Attempt::create(($attempt['attempt'] ?? []) + ['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now()->subMinutes(5),
        'last_heartbeat_at' => now()->subSeconds(5)]);

    foreach (ExamPaperQuestion::where('exam_paper_id', $paper->id)->orderBy('position')->get() as $i => $pq) {
        AttemptQuestion::create(($attempt['questions'][$i] ?? []) + ['attempt_id' => $record->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $pq->exam_section_id, 'position' => $i + 1,
            'option_order' => [], 'seconds_allowed' => 60, 'status' => 'pending']);
    }

    foreach ($attempt['events'] ?? [] as $type) {
        AttemptEvent::forceCreate(['attempt_id' => $record->id, 'event_type' => $type, 'created_at' => now()->subMinute()]);
    }

    return $registration;
}

function liveStaff(string $role = 'invigilator', ?string $fileNumber = null): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false, 'file_number' => $fileNumber])->save();

    return $user;
}

/** First answered, second on screen with 40 seconds left, third still to come. */
function halfwayThrough(): array
{
    return [
        ['status' => 'answered', 'answered_at' => now()->subMinutes(2), 'selected_option_ids' => [1], 'served_at' => now()->subMinutes(3), 'deadline_at' => now()->subMinutes(2)],
        ['served_at' => now()->subSeconds(20), 'deadline_at' => now()->addSeconds(40)],
    ];
}

it('shows who is writing, who has lost touch and who has left the exam page', function () {
    $this->freezeSecond();
    $sitting = liveSitting();
    liveCandidate($sitting, 1, 'Writing', ['questions' => halfwayThrough()]);
    liveCandidate($sitting, 2, 'Silent', ['attempt' => ['last_heartbeat_at' => now()->subMinutes(2), 'last_seen_at' => now()->subMinutes(2)]]);
    liveCandidate($sitting, 3, 'Wandered', ['events' => ['tab_hidden', 'tab_visible', 'tab_hidden']]);
    liveCandidate($sitting, 4, 'Returned', ['events' => ['tab_hidden', 'tab_visible']]);
    liveCandidate($sitting, 5, 'Waiting');
    liveCandidate($sitting, 6, 'Done', ['attempt' => ['status' => 'submitted', 'submitted_at' => now()->subMinute(), 'submit_reason' => 'completed']]);

    $rows = app(LiveSitting::class)->rows($sitting)->keyBy(fn ($row) => $row['candidate']->surname);

    expect($rows->map(fn ($row) => $row['state'])->all())->toBe([
        'Writing' => 'online', 'Silent' => 'quiet', 'Wandered' => 'away', 'Returned' => 'online', 'Waiting' => 'waiting', 'Done' => 'finished',
    ])
        // 40 seconds on the question on screen, and the full minute of the one still to come
        ->and($rows['Writing'])->toMatchArray(['answered' => 1, 'total' => 3, 'seconds_left' => 100])
        ->and($rows['Silent']['seconds_left'])->toBe(180)
        ->and($rows['Wandered']['times_away'])->toBe(2)
        ->and($rows['Waiting']['seconds_left'])->toBeNull()
        ->and($rows['Done']['seconds_left'])->toBeNull();

    $this->actingAs(liveStaff())->get(route('invigilator.sittings.live', $sitting))
        ->assertOk()
        ->assertSeeInOrder(['Silent', 'Last heard from 2 minutes ago', 'Wandered', 'Left the page 2 times'])
        ->assertSee('1:40')
        ->assertSee(route('invigilator.sittings.live.board', $sitting));
});

it('charts the sitting: everyone by state, and how far along and how much time is left for those writing', function () {
    $this->freezeSecond();
    $sitting = liveSitting(['timing' => 'whole_exam', 'duration_minutes' => 60]);
    liveCandidate($sitting, 1, 'Started', ['attempt' => ['deadline_at' => now()->addMinutes(3)], 'questions' => [['status' => 'answered', 'answered_at' => now()]]]);
    liveCandidate($sitting, 2, 'Further', ['attempt' => ['deadline_at' => now()->addMinutes(20)], 'questions' => [['status' => 'answered', 'answered_at' => now()], ['status' => 'answered', 'answered_at' => now()]]]);
    liveCandidate($sitting, 3, 'Silent', ['attempt' => ['deadline_at' => now()->addMinutes(45), 'last_heartbeat_at' => now()->subMinutes(2)]]);
    liveCandidate($sitting, 4, 'Waiting');
    liveCandidate($sitting, 5, 'Done', ['attempt' => ['status' => 'submitted', 'submitted_at' => now()->subMinute(), 'submit_reason' => 'completed']]);

    $live = app(LiveSitting::class);
    $rows = $live->rows($sitting);
    $charts = $live->charts($rows, $live->summary($rows));

    expect($charts['states']['labels'])->toBe(array_values(LiveSitting::STATES))
        ->and($charts['states']['series'][0]['data'])->toBe([1, 0, 2, 0, 1, 1])
        // Those finished or not started are left out of how far along and time left
        ->and($charts['progress']['series'][0]['data'])->toBe([1, 1, 1, 0, 0])
        ->and($charts['time']['series'][0]['data'])->toBe([1, 0, 1, 1, 0]);

    $this->actingAs(liveStaff())->get(route('invigilator.sittings.live.board', $sitting))
        ->assertOk()
        ->assertSee(['data-chart-card="states"', 'data-chart-card="progress"', 'data-chart-card="time"'], false);
});

it('counts the whole exam\'s time down from its deadline, and stops while the sitting is paused', function () {
    $this->freezeSecond();
    $sitting = liveSitting(['timing' => 'whole_exam', 'duration_minutes' => 10]);
    liveCandidate($sitting, 1, 'Started', ['attempt' => ['deadline_at' => now()->addMinutes(7)]]);
    liveCandidate($sitting, 2, 'Reading', []); // still on the start screen

    $live = app(LiveSitting::class);
    expect($live->rows($sitting)->pluck('seconds_left')->all())->toBe([420, 600]);

    $sitting->update(['paused_at' => now()->subMinutes(2)]);
    $this->travel(5)->minutes();

    $rows = $live->rows($sitting->fresh());
    expect($rows->pluck('seconds_left')->all())->toBe([540, 600])
        ->and($rows->pluck('state')->all())->toBe(['paused', 'paused'])
        ->and($live->summary($rows))->toMatchArray(['paused' => 2, 'online' => 0]);
});

it('sends only the part of the page that refreshes', function () {
    $sitting = liveSitting();
    liveCandidate($sitting, 1, 'Writing', ['questions' => halfwayThrough()]);

    $this->actingAs(liveStaff('exam_officer'))->get(route('invigilator.sittings.live.board', $sitting))
        ->assertOk()
        ->assertSee('Writing')
        ->assertDontSee('<html', false)
        ->assertDontSee('Only those who need attention');
});

it('keeps the live view from staff who may not invigilate the sitting', function () {
    $sitting = liveSitting();
    liveCandidate($sitting, 1, 'Okoro');

    $this->actingAs(liveStaff('question_author'))->get(route('invigilator.sittings.live', $sitting))->assertForbidden();
    // An invigilator who is a candidate in the same exam
    $this->actingAs(liveStaff('invigilator', 'C/1'))->get(route('invigilator.sittings.live.board', $sitting))->assertForbidden();
});
