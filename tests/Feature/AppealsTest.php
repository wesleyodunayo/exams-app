<?php

use App\Mail\AppealDecidedMail;
use App\Mail\ResultCorrectedMail;
use App\Models\AnswerKeyCorrection;
use App\Models\Appeal;
use App\Models\Applicant;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptQuestion;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Intake;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Result;
use App\Models\Setting;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Services\AppealService;
use App\Services\AttemptService;
use App\Services\KeyCorrectionService;
use App\Services\RankingService;
use App\Support\MailBudget;
use App\Support\Settings;
use App\Support\SingleDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(fn () => mailEnabled()); // decisions and corrections are emailed; MailSwitchTest covers it switched off

/*
 * The fixtures here mark real attempts through AttemptService, so rescoring and key corrections are tested
 * against the real scoring rules. Four single-choice questions, one mark each, pass mark 50%.
 * Every question's key in the bank is its first option.
 */

/** A staff member with a role. (Helper names are global across test files, hence the prefix.) */
function rmkStaff(string $role): User
{
    $user = User::factory()->create(['name' => ucfirst(str_replace('_', ' ', $role)).' '.uniqid()]);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/**
 * An exam that has been sat and released, with candidates who answered as described.
 * $o['answers'] is a list, one entry per candidate, of the option index chosen for each of the four questions.
 *
 * @return array{exam: Exam, section: ExamSection, questions: Collection, sitting: ExamSession, paper: ExamPaper, registrations: array, results: array}
 */
function rmkWorld(array $o = []): array
{
    $tag = uniqid();

    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => "Cadre {$tag}", 'code' => "R{$tag}"]);
    $exam = Exam::create([
        'exam_category_id' => $category->id, 'title' => $o['title'] ?? "Remark Exam {$tag}", 'cycle_year' => 2026, 'paper_mode' => 'fixed_set',
        'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => $o['mode'] ?? 'full_breakdown',
        'results_released_at' => array_key_exists('released', $o) ? $o['released'] : now()->subDay(),
    ]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 4, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $topic = Topic::create(['name' => "Topic {$tag}"]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subDays(3), 'frozen_at' => now()->subDays(3)]);

    $questions = collect(range(1, 4))->map(function ($i) use ($topic, $paper, $section) {
        $q = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}: which one is right?", 'status' => 'approved']);
        foreach (['A', 'B', 'C', 'D'] as $k => $letter) {
            QuestionOption::create(['question_id' => $q->id, 'body' => "Option {$letter} of {$i}", 'is_correct' => $k === 0, 'position' => $k + 1]);
        }
        ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $q->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);

        return $q->load('options');
    });

    $world = compact('exam', 'section', 'questions', 'sitting', 'paper') + ['registrations' => [], 'results' => []];

    // Candidate 0 gets everything right. Candidate 1 got the first question "wrong" the way a bad key would score it.
    foreach ($o['answers'] ?? [[0, 0, 0, 0]] as $i => $answers) {
        [$registration, $result] = rmkSit($world, $answers, $i);
        $world['registrations'][$i] = $registration;
        $world['results'][$i] = $result;
    }

    app(RankingService::class)->persist($exam);

    return $world;
}

/** Sit the exam as one more staff candidate and return [registration, result]. */
function rmkSit(array $world, array $answers, int $n = 0, array $o = []): array
{
    $tag = uniqid();

    $candidate = StaffCandidate::create([
        'file_number' => $o['file'] ?? "F/{$tag}", 'surname' => 'Okoro', 'first_name' => $o['first'] ?? "Ada{$n}",
        'cadre' => 'Nurse', 'level' => 'I', 'email' => array_key_exists('email', $o) ? $o['email'] : "ada{$tag}@example.com",
    ]);
    $registration = ExamRegistration::create(['exam_id' => $world['exam']->id, 'exam_session_id' => $world['sitting']->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => (string) ($n + 1), 'status' => 'completed']);

    return rmkMark($world, $registration, $answers);
}

/** Give a registration an attempt answered as described, and score it with the real service. */
function rmkMark(array $world, ExamRegistration $registration, array $answers): array
{
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $world['paper']->id, 'status' => 'submitted', 'started_at' => now()->subDays(2), 'submitted_at' => now()->subDays(2)->addHour(), 'submit_reason' => 'completed']);

    foreach ($world['questions'] as $i => $q) {
        $pq = ExamPaperQuestion::where('exam_paper_id', $world['paper']->id)->where('question_id', $q->id)->first();
        $options = $q->options->sortBy('position')->values();

        AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $world['section']->id,
            'position' => $i + 1, 'option_order' => $options->pluck('id')->all(), 'seconds_allowed' => 60,
            'selected_option_ids' => [$options[$answers[$i]]->id], 'status' => 'answered',
        ]);
    }

    $result = app(AttemptService::class)->rescore($attempt);
    $result->update(['released_at' => $world['exam']->results_released_at]);

    return [$registration, $result->fresh()];
}

/** A reading session, as MyResultsController opens one after a correct number and PIN. */
function rmkReading(ExamRegistration ...$registrations): array
{
    $token = 'test-device-token';
    $registrationIds = collect($registrations)->pluck('id')->all();

    foreach ($registrations as $registration) {
        $registration->forceFill(['active_session_token_hash' => SingleDeviceSession::hashToken($token)])->save();
    }

    return [
        'my_results' => ['ids' => $registrationIds, 'via' => 'pin', 'until' => now()->addMinutes(30)->getTimestamp()],
        SingleDeviceSession::SESSION_KEY => $token,
    ];
}

function rmkAskFor(array $world, int $who = 0, array $o = []): Appeal
{
    return app(AppealService::class)->open($world['registrations'][$who], $o['category'] ?? 'answer_key', $o['details'] ?? 'Question 1 has the wrong answer marked.', 'candidate');
}

// ---------------------------------------------------------------------------------------------------------------
// The answer key
// ---------------------------------------------------------------------------------------------------------------

it('scores from the bank until an answer key is corrected, then from the correction', function () {
    $w = rmkWorld();
    $q = $w['questions'][0];
    $a = $q->options->sortBy('position')->values();

    expect(AnswerKeyCorrection::correctOptionIds($w['exam']->id, $q->id))->toBe([$a[0]->id]);

    AnswerKeyCorrection::create(['exam_id' => $w['exam']->id, 'question_id' => $q->id, 'old_option_ids' => [$a[0]->id], 'new_option_ids' => [$a[1]->id], 'reason' => 'Bank key was wrong']);

    expect(AnswerKeyCorrection::correctOptionIds($w['exam']->id, $q->id))->toBe([$a[1]->id]);

    // Another exam using the same question is not affected, and the bank option is untouched
    expect(AnswerKeyCorrection::correctOptionIds($w['exam']->id + 99, $q->id))->toBe([$a[0]->id])
        ->and($a[0]->fresh()->is_correct)->toBeTrue();
});

it('uses the newest correction when a key has been corrected twice', function () {
    $w = rmkWorld();
    $q = $w['questions'][0];
    $a = $q->options->sortBy('position')->values();

    foreach ([1, 2] as $k) {
        AnswerKeyCorrection::create(['exam_id' => $w['exam']->id, 'question_id' => $q->id, 'old_option_ids' => [$a[0]->id], 'new_option_ids' => [$a[$k]->id], 'reason' => 'Corrected again']);
    }

    expect(AnswerKeyCorrection::correctOptionIds($w['exam']->id, $q->id))->toBe([$a[2]->id]);
});

it('previews a correction exactly and keeps none of it', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);   // the second candidate chose B on question 1 and fails
    $q = $w['questions'][0];
    $b = $q->options->sortBy('position')->values()[1];

    expect($w['results'][1]->passed)->toBeFalse()->and((float) $w['results'][1]->total_marks)->toBe(1.0);

    $preview = app(KeyCorrectionService::class)->preview($w['exam'], $q, [$b->id]);

    expect($preview['attempts'])->toBe(2)
        ->and($preview['changed'])->toHaveCount(2)               // both totals move: 4 → 3 and 1 → 2
        ->and($preview['failed_to_passed'])->toBe(1)
        ->and($preview['passed_to_failed'])->toBe(0);

    // Nothing was kept
    expect(AnswerKeyCorrection::count())->toBe(0)
        ->and((float) $w['results'][1]->fresh()->total_marks)->toBe(1.0)
        ->and($w['results'][1]->fresh()->passed)->toBeFalse()
        ->and($w['results'][1]->fresh()->rank_position)->toBe(2);
});

it('applies a correction: marks everyone again, updates ranks, and writes a sensitive audit line', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $q = $w['questions'][0];
    $b = $q->options->sortBy('position')->values()[1];
    $officer = rmkStaff('exam_officer');

    $done = app(KeyCorrectionService::class)->apply($w['exam'], $q, [$b->id], 'The bank key for question 1 was wrong.', null, $officer);

    expect($done['correction']->attempts_rescored)->toBe(2)->and($done['correction']->results_changed)->toBe(2);

    $first = $w['results'][0]->fresh();
    $second = $w['results'][1]->fresh();

    expect((float) $first->total_marks)->toBe(3.0)->and($first->passed)->toBeTrue()
        ->and((float) $second->total_marks)->toBe(2.0)->and($second->passed)->toBeTrue()
        ->and($first->rank_position)->toBe(1)->and($second->rank_position)->toBe(2);

    // What candidates chose is untouched
    expect(AttemptQuestion::where('attempt_id', $second->attempt_id)->orderBy('position')->first()->selected_option_ids)->toBe([$b->id]);

    $log = AuditLog::where('action', 'appeal.key_corrected')->first();
    expect($log)->not->toBeNull()->and($log->isSensitive())->toBeTrue()->and($log->actor_id)->toBe($officer->id)
        ->and($log->reason)->toBe('The bank key for question 1 was wrong.')->and($log->exam_id)->toBe($w['exam']->id);
});

it('refuses a correction that makes no sense', function (string $case) {
    $w = rmkWorld();
    $q = $w['questions'][0];
    $other = $w['questions'][1];
    $opts = $q->options->sortBy('position')->values();
    $service = app(KeyCorrectionService::class);

    $try = match ($case) {
        'already the key' => fn () => $service->validate($w['exam'], $q, [$opts[0]->id]),
        'another question\'s option' => fn () => $service->validate($w['exam'], $q, [$other->options->first()->id]),
        'two answers on a single choice' => fn () => $service->validate($w['exam'], $q, [$opts[1]->id, $opts[2]->id]),
        'nothing chosen' => fn () => $service->validate($w['exam'], $q, []),
        'not asked in this exam' => function () use ($service, $w) {
            $stray = Question::create(['topic_id' => $w['questions'][0]->topic_id, 'type' => 'single_choice', 'stem' => 'Never on a paper', 'status' => 'approved']);
            $x = QuestionOption::create(['question_id' => $stray->id, 'body' => 'X', 'is_correct' => true, 'position' => 1]);
            $y = QuestionOption::create(['question_id' => $stray->id, 'body' => 'Y', 'is_correct' => false, 'position' => 2]);

            return $service->validate($w['exam'], $stray->load('options'), [$y->id]);
        },
    };

    expect($try)->toThrow(DomainException::class);
})->with(['already the key', 'another question\'s option', 'two answers on a single choice', 'nothing chosen', 'not asked in this exam']);

it('emails only the people whose result changed, and never the result', function () {
    Mail::fake();
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $q = $w['questions'][0];
    $b = $q->options->sortBy('position')->values()[1];

    app(KeyCorrectionService::class)->apply($w['exam'], $q, [$b->id], 'The bank key for question 1 was wrong.', null, rmkStaff('exam_officer'), true);

    Mail::assertSent(ResultCorrectedMail::class, 2);
    Mail::assertSent(ResultCorrectedMail::class, function ($m) {
        $html = $m->render();

        return str_contains($html, config('app.name')) && ! str_contains($html, '75%') && ! str_contains($html, '/ 4');
    });
});

it('does not email anyone unless asked, or while results are not released', function () {
    Mail::fake();
    $w = rmkWorld(['released' => null, 'answers' => [[0, 0, 0, 0]]]);
    $q = $w['questions'][0];
    $b = $q->options->sortBy('position')->values()[1];

    app(KeyCorrectionService::class)->apply($w['exam'], $q, [$b->id], 'The bank key for question 1 was wrong.', null, rmkStaff('exam_officer'), true);

    Mail::assertNothingSent();
});

// ---------------------------------------------------------------------------------------------------------------
// Asking for a remark
// ---------------------------------------------------------------------------------------------------------------

it('lets a candidate who has opened their result ask for a remark', function () {
    $w = rmkWorld();
    [$registration, $result] = [$w['registrations'][0], $w['results'][0]];

    $this->withSession(rmkReading($registration))->get(route('myresults.remark', $result))->assertOk()->assertSee('Ask for a remark')->assertSee('wrong answer key');

    $this->withSession(rmkReading($registration))->post(route('myresults.remark.store', $result), [
        'category' => 'answer_key', 'details' => 'Question 2 looks like it has the wrong answer marked.',
    ])->assertRedirect(route('myresults.show'))->assertSessionHas('status');

    $appeal = Appeal::first();
    expect($appeal->reference)->toBe(sprintf('RM-%s-%04d', now()->format('Y'), $appeal->id))
        ->and($appeal->status)->toBe('open')->and($appeal->raised_via)->toBe('candidate')
        ->and($appeal->exam_registration_id)->toBe($registration->id)->and($appeal->exam_id)->toBe($w['exam']->id);

    $log = AuditLog::where('action', 'appeal.opened')->first();
    expect($log->actor_id)->toBeNull()->and($log->subject_id)->toBe($registration->id)->and($log->category)->toBe('results');
});

it('shows the candidate the status of their request on the result card', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);

    $this->withSession(rmkReading($w['registrations'][0]))->get(route('myresults.show'))
        ->assertOk()->assertSee($appeal->reference)->assertSee('exam office is checking it')->assertDontSee('Ask for a remark');
});

it('keeps a candidate out of a result they did not open', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $payload = ['category' => 'other', 'details' => 'This is somebody else\'s result.'];

    // Opened only the first one, tries the second
    $this->withSession(rmkReading($w['registrations'][0]))->get(route('myresults.remark', $w['results'][1]))->assertForbidden();
    $this->withSession(rmkReading($w['registrations'][0]))->post(route('myresults.remark.store', $w['results'][1]), $payload)->assertForbidden();

    // No reading session at all (a test's session lasts between requests, so clear it first)
    $this->flushSession();
    $this->get(route('myresults.remark', $w['results'][0]))->assertForbidden();

    // An expired reading session
    $expired = ['my_results' => ['ids' => [$w['registrations'][0]->id], 'via' => 'pin', 'until' => now()->subMinute()->getTimestamp()]];
    $this->withSession($expired)->post(route('myresults.remark.store', $w['results'][0]), $payload)->assertForbidden();

    expect(Appeal::count())->toBe(0);
});

it('validates the request form', function () {
    $w = rmkWorld();
    $session = rmkReading($w['registrations'][0]);

    $this->withSession($session)->post(route('myresults.remark.store', $w['results'][0]), ['category' => 'nonsense', 'details' => 'Long enough details here.'])->assertSessionHasErrors('category');
    $this->withSession($session)->post(route('myresults.remark.store', $w['results'][0]), ['category' => 'other', 'details' => 'short'])->assertSessionHasErrors('details');

    expect(Appeal::count())->toBe(0);
});

it('refuses once the period has ended', function () {
    $w = rmkWorld();
    $this->travel(8)->days();

    expect(Appeal::blockedReason($w['results'][0]))->toContain('7-day period');
    $this->withSession(rmkReading($w['registrations'][0]))->post(route('myresults.remark.store', $w['results'][0]), ['category' => 'other', 'details' => 'Asking far too late.'])
        ->assertRedirect(route('myresults.show'))->assertSessionHas('error');
    expect(Appeal::count())->toBe(0);
});

it('refuses when online requests are switched off', function () {
    $w = rmkWorld();
    app(Settings::class)->save(['appeals.window_days' => 0], null);

    expect(Appeal::blockedReason($w['results'][0]))->toContain('switched off');
    $this->withSession(rmkReading($w['registrations'][0]))->get(route('myresults.remark', $w['results'][0]))->assertRedirect(route('myresults.show'))->assertSessionHas('error');
    $this->withSession(rmkReading($w['registrations'][0]))->get(route('myresults.show'))->assertOk()->assertDontSee('Ask for a remark');
});

it('refuses before results are released, or when the exam shows candidates nothing', function () {
    $unreleased = rmkWorld(['released' => null]);
    $hidden = rmkWorld(['mode' => 'hidden']);

    expect(Appeal::blockedReason($unreleased['results'][0]))->toContain('not open to candidates')
        ->and(Appeal::blockedReason($hidden['results'][0]))->toContain('not open to candidates');
});

it('allows one request at a time and no more than the maximum', function () {
    $w = rmkWorld();
    $first = rmkAskFor($w);

    // One is open
    expect(Appeal::blockedReason($w['results'][0]))->toContain('already being dealt with');
    expect(fn () => rmkAskFor($w))->toThrow(DomainException::class, 'already being dealt with');

    // Decided, but the standard maximum is one
    $officer = rmkStaff('exam_officer');
    app(AppealService::class)->decide($first, $officer, 'result_stands', 'Checked the key and the saved answers. All correct.');
    expect(Appeal::blockedReason($w['results'][0]))->toContain('already used');

    // Raise the maximum and a second one is allowed
    app(Settings::class)->save(['appeals.max_per_exam' => 2], null);
    expect(Appeal::blockedReason($w['results'][0]))->toBeNull();
});

it('lets the exam office log a request after the period, but not while one is open', function () {
    $w = rmkWorld();
    $officer = rmkStaff('exam_officer');
    $this->travel(30)->days();

    $this->actingAs($officer)->get(route('appeals.create', $w['registrations'][0]))->assertOk()->assertSee('Log a request');
    $this->actingAs($officer)->post(route('appeals.store', $w['registrations'][0]), ['category' => 'time_lost', 'details' => 'Came to the office: power cut in the lab.'])
        ->assertRedirect();

    $appeal = Appeal::first();
    expect($appeal->raised_via)->toBe('office')->and($appeal->raised_by)->toBe($officer->id);

    // Open now, so the office is stopped too
    $this->actingAs($officer)->get(route('appeals.create', $w['registrations'][0]))->assertRedirect(route('appeals.index'))->assertSessionHas('error');
});

// ---------------------------------------------------------------------------------------------------------------
// Checking and deciding
// ---------------------------------------------------------------------------------------------------------------

it('keeps the result as it stood when checking starts', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);
    $officer = rmkStaff('exam_officer');

    $this->actingAs($officer)->post(route('appeals.start', $appeal))->assertRedirect(route('appeals.show', $appeal))->assertSessionHas('status');

    $appeal->refresh();
    expect($appeal->status)->toBe('in_review')->and($appeal->reviewer_id)->toBe($officer->id)
        ->and($appeal->result_before)->toMatchArray(['total' => 4.0, 'max' => 4.0, 'passed' => true])
        ->and(AuditLog::where('action', 'appeal.review_started')->exists())->toBeTrue();
});

it('marks the attempt again from the saved answers without touching them', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w, 0, ['category' => 'answers_wrong']);
    $officer = rmkStaff('exam_officer');
    $attemptId = $w['results'][0]->attempt_id;

    // Something has drifted: a stored mark no longer agrees with the saved answer
    $drifted = AttemptQuestion::where('attempt_id', $attemptId)->orderBy('position')->first();
    $drifted->update(['is_correct' => false, 'marks_awarded' => 0]);
    $w['results'][0]->update(['total_marks' => 3, 'percentage' => 75]);
    $before = AttemptQuestion::where('attempt_id', $attemptId)->orderBy('position')->pluck('selected_option_ids')->all();

    $this->actingAs($officer)->post(route('appeals.rescore', $appeal))->assertRedirect(route('appeals.show', $appeal))->assertSessionHas('status', fn ($s) => str_contains($s, 'result changed'));

    expect((float) $w['results'][0]->fresh()->total_marks)->toBe(4.0)
        ->and($drifted->fresh()->is_correct)->toBeTrue()
        ->and(AttemptQuestion::where('attempt_id', $attemptId)->orderBy('position')->pluck('selected_option_ids')->all())->toBe($before);

    $log = AuditLog::where('action', 'appeal.rescored')->first();
    expect($log->isSensitive())->toBeTrue()->and($log->meta['before']['total'])->toEqual(3)->and($log->meta['after']['total'])->toEqual(4);
});

it('says so when marking again changes nothing', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);

    $this->actingAs(rmkStaff('exam_officer'))->post(route('appeals.rescore', $appeal))->assertSessionHas('status', fn ($s) => str_contains($s, 'unchanged'));
});

it('refuses to call a result corrected when it has not changed', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);
    $officer = rmkStaff('exam_officer');
    app(AppealService::class)->startReview($appeal, $officer);

    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_corrected', 'decision_note' => 'We changed it, honestly we did.'])
        ->assertRedirect(route('appeals.show', $appeal))->assertSessionHas('error', fn ($e) => str_contains($e, 'has not changed'));

    expect($appeal->fresh()->status)->toBe('in_review');
});

it('records a correction once the result really changed, and emails the candidate without the score or the note', function () {
    Mail::fake();
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $appeal = rmkAskFor($w, 1);
    $officer = rmkStaff('exam_officer');
    $service = app(AppealService::class);
    $b = $w['questions'][0]->options->sortBy('position')->values()[1];

    $service->startReview($appeal, $officer);
    app(KeyCorrectionService::class)->apply($w['exam'], $w['questions'][0], [$b->id], 'The bank key for question 1 was wrong.', $appeal, $officer);

    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_corrected', 'decision_note' => 'Question 1 had the wrong key. We corrected it and marked you again.'])
        ->assertRedirect(route('appeals.show', $appeal))->assertSessionHas('status');

    $appeal->refresh();
    expect($appeal->status)->toBe('decided')->and($appeal->outcome)->toBe('result_corrected')
        ->and($appeal->decided_by)->toBe($officer->id)->and($appeal->decided_at)->not->toBeNull()
        ->and($appeal->result_before['passed'])->toBeFalse()->and($appeal->result_after['passed'])->toBeTrue();

    Mail::assertSent(AppealDecidedMail::class, function ($m) use ($appeal) {
        $html = $m->render();

        return $m->hasTo(StaffCandidate::find($appeal->registration->candidate_id)->email)
            && str_contains($html, $appeal->reference)
            && ! str_contains($html, 'wrong key') && ! str_contains($html, '50%') && ! str_contains($html, '2 /');
    });

    // The candidate reads the decision on their result card
    $this->withSession(rmkReading($w['registrations'][1]))->get(route('myresults.show'))
        ->assertOk()->assertSee('Result corrected')->assertSee('Question 1 had the wrong key.');
});

it('refuses a decision without an outcome or a proper note, and a second decision', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);
    $officer = rmkStaff('exam_officer');

    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_stands', 'decision_note' => 'too short'])->assertSessionHasErrors('decision_note');
    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'banana', 'decision_note' => 'A perfectly long enough note.'])->assertSessionHasErrors('outcome');
    expect($appeal->fresh()->status)->toBe('open');

    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_stands', 'decision_note' => 'Checked everything. The result stands.'])->assertSessionHas('status');
    expect($appeal->fresh()->status)->toBe('decided');

    // Cannot be decided twice, started again, or marked again
    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_stands', 'decision_note' => 'Trying to decide it again.'])->assertSessionHas('error');
    $this->actingAs($officer)->post(route('appeals.start', $appeal))->assertSessionHas('error');
    $this->actingAs($officer)->post(route('appeals.rescore', $appeal))->assertSessionHas('error');
    expect(AuditLog::where('action', 'appeal.decided')->count())->toBe(1);
});

it('deciding straight from the queue starts the check first', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);

    app(AppealService::class)->decide($appeal, rmkStaff('exam_officer'), 'other_action', 'Spoke to the candidate; nothing to change.');

    $appeal->refresh();
    expect($appeal->status)->toBe('decided')->and($appeal->review_started_at)->not->toBeNull()->and($appeal->result_before)->not->toBeNull();
});

it('does not fail the decision when the candidate has no email address', function () {
    Mail::fake();
    $w = rmkWorld(['answers' => []]);
    [$registration] = rmkSit($w, [0, 0, 0, 0], 5, ['email' => null]);
    $appeal = app(AppealService::class)->open($registration, 'other', 'No email on record for me.', 'candidate');

    app(AppealService::class)->decide($appeal, rmkStaff('exam_officer'), 'result_stands', 'Checked. The result stands as it was.');

    expect($appeal->fresh()->status)->toBe('decided');
    Mail::assertNothingSent();
});

// ---------------------------------------------------------------------------------------------------------------
// Who can see and do what
// ---------------------------------------------------------------------------------------------------------------

it('lets the committee read remarks but not act on them', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);
    $committee = rmkStaff('committee');

    $this->actingAs($committee)->get(route('appeals.index'))->assertOk()->assertSee($appeal->reference);
    $this->actingAs($committee)->get(route('appeals.show', $appeal))->assertOk()->assertSee('Exam officers decide it')->assertDontSee('Start checking');

    $this->actingAs($committee)->post(route('appeals.start', $appeal))->assertForbidden();
    $this->actingAs($committee)->post(route('appeals.rescore', $appeal))->assertForbidden();
    $this->actingAs($committee)->post(route('appeals.decide', $appeal), ['outcome' => 'result_stands', 'decision_note' => 'I should not be able to do this.'])->assertForbidden();
    $this->actingAs($committee)->get(route('appeals.create', $w['registrations'][0]))->assertForbidden();
    $this->actingAs($committee)->get(route('results.exams.keycorrection', $w['exam']))->assertForbidden();
    expect($appeal->fresh()->status)->toBe('open');
});

it('keeps other staff roles and signed-out visitors away from remarks', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w);

    foreach (['question_author', 'reviewer', 'invigilator'] as $role) {
        $this->actingAs(rmkStaff($role))->get(route('appeals.index'))->assertForbidden();
        $this->actingAs(rmkStaff($role))->get(route('appeals.show', $appeal))->assertForbidden();
    }

    Auth::logout();
    $this->get(route('appeals.index'))->assertRedirect(route('login'));
    $this->post(route('appeals.decide', $appeal), [])->assertRedirect(route('login'));
});

it('shows a waiting badge in the menu for exam officers', function () {
    $w = rmkWorld();
    $officer = rmkStaff('exam_officer');

    $this->actingAs($officer)->get(route('staff.dashboard'))->assertOk()->assertSee('Remarks')->assertDontSee('1 waiting');

    rmkAskFor($w);
    $this->actingAs($officer)->get(route('staff.dashboard'))->assertOk()->assertSee('1 waiting');
});

// ---------------------------------------------------------------------------------------------------------------
// The screens
// ---------------------------------------------------------------------------------------------------------------

it('lists requests by tab, exam and reference', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $other = rmkWorld();
    $officer = rmkStaff('exam_officer');

    $todo = rmkAskFor($w, 0);
    $decided = rmkAskFor($w, 1);
    app(AppealService::class)->decide($decided, $officer, 'result_stands', 'Checked the answers. The result stands.');
    $elsewhere = rmkAskFor($other, 0);

    $index = fn (array $q = []) => $this->actingAs($officer)->get(route('appeals.index', $q));

    $index()->assertOk()->assertSee($todo->reference)->assertSee($elsewhere->reference)->assertDontSee($decided->reference);
    $index(['tab' => 'decided'])->assertOk()->assertSee($decided->reference)->assertDontSee($todo->reference);
    $index(['tab' => 'all'])->assertOk()->assertSee($todo->reference)->assertSee($decided->reference)->assertSee($elsewhere->reference);
    $index(['tab' => 'all', 'exam' => $w['exam']->id])->assertOk()->assertSee($todo->reference)->assertDontSee($elsewhere->reference);
    $index(['tab' => 'all', 'q' => $decided->reference])->assertOk()->assertSee($decided->reference)->assertDontSee($todo->reference);
});

it('shows the evidence from the exam log on a request', function () {
    $w = rmkWorld();
    $appeal = rmkAskFor($w, 0, ['category' => 'flag']);
    $attemptId = $w['results'][0]->attempt_id;

    // Two absences of 12 and 30 seconds, as the exam page records them: a departure, then a timed return
    $at = now()->subDays(2)->addMinutes(5);
    foreach ([12, 30] as $seconds) {
        AttemptEvent::create(['attempt_id' => $attemptId, 'event_type' => 'tab_hidden', 'created_at' => $at]);
        AttemptEvent::create(['attempt_id' => $attemptId, 'event_type' => 'tab_visible', 'meta' => ['away_seconds' => $seconds], 'created_at' => $at->copy()->addSeconds($seconds)]);
        $at = $at->copy()->addMinutes(2);
    }
    AttemptEvent::create(['attempt_id' => $attemptId, 'event_type' => 'question_timed_out', 'meta' => ['position' => 3]]);
    AttemptEvent::create(['attempt_id' => $attemptId, 'event_type' => 'resumed']);

    $response = $this->actingAs(rmkStaff('exam_officer'))->get(route('appeals.show', $appeal))->assertOk();

    $response->assertSee('Times left the tab')->assertSee(route('results.attempts.show', $attemptId), false)->assertSee(route('registrations.history', $w['registrations'][0]), false);
    expect($response->viewData('evidence'))->toBe(['tab_leaves' => 2, 'seconds_away' => 42, 'timeouts' => 1, 'resumes' => 1, 'time_given_back' => 0]);
});

it('walks through choosing, previewing and confirming a key correction on screen', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $officer = rmkStaff('exam_officer');
    $q = $w['questions'][0];
    $b = $q->options->sortBy('position')->values()[1];

    $this->actingAs($officer)->get(route('results.exams.keycorrection', $w['exam']))->assertOk()->assertSee('Choose the question');
    $this->actingAs($officer)->get(route('results.exams.keycorrection', ['exam' => $w['exam'], 'question' => $q->id]))->assertOk()->assertSee('current key')->assertSee('Option B of 1');

    $payload = ['question_id' => $q->id, 'correct' => [$b->id], 'reason' => 'The bank key for question 1 was wrong.'];

    $this->actingAs($officer)->post(route('results.exams.keycorrection.preview', $w['exam']), $payload)
        ->assertOk()->assertSee('Check, then confirm')->assertSee('Nothing has been saved yet')->assertSee('Confirm and mark everyone again');
    expect(AnswerKeyCorrection::count())->toBe(0);

    $this->actingAs($officer)->post(route('results.exams.keycorrection.apply', $w['exam']), $payload)
        ->assertRedirect(route('results.exams.show', $w['exam']))->assertSessionHas('status', fn ($s) => str_contains($s, '2 attempt(s)') && str_contains($s, '2 result(s)'));
    expect(AnswerKeyCorrection::count())->toBe(1);

    // The attempt review now shows the corrected key
    $this->actingAs($officer)->get(route('results.attempts.show', $w['results'][1]->attempt_id))->assertOk()->assertSee('key corrected');
});

it('stops correction emails at the daily limit and tells the officer how many were not emailed', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $officer = rmkStaff('exam_officer');
    $b = $w['questions'][0]->options->sortBy('position')->values()[1];
    app(Settings::class)->save(['mail.notice_daily_limit' => 80], null);
    DB::table('mail_daily_counts')->insert(['day' => MailBudget::today(), 'sent' => 79, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($officer)->post(route('results.exams.keycorrection.apply', $w['exam']), [
        'question_id' => $w['questions'][0]->id, 'correct' => [$b->id], 'reason' => 'The bank key for question 1 was wrong.', 'notify' => 1,
    ])->assertSessionHas('status', fn ($s) => str_contains($s, '2 result(s) changed') && str_contains($s, '1 candidate(s) were not emailed'));

    expect(MailBudget::sentToday())->toBe(80);
});

it('sends a key correction made for a request back to that request', function () {
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $officer = rmkStaff('exam_officer');
    $appeal = rmkAskFor($w, 1);
    app(AppealService::class)->startReview($appeal, $officer);
    $b = $w['questions'][0]->options->sortBy('position')->values()[1];

    $this->actingAs($officer)->post(route('results.exams.keycorrection.apply', $w['exam']), [
        'question_id' => $w['questions'][0]->id, 'correct' => [$b->id], 'reason' => 'The bank key for question 1 was wrong.', 'appeal_id' => $appeal->id,
    ])->assertRedirect(route('appeals.show', $appeal));

    $this->actingAs($officer)->get(route('appeals.show', $appeal))->assertOk()->assertSee('Answer keys corrected for this request');
    expect(AnswerKeyCorrection::first()->appeal_id)->toBe($appeal->id);
});

it('shows a refused correction as a message, not an error page', function () {
    $w = rmkWorld();
    $q = $w['questions'][0];
    $current = $q->options->sortBy('position')->values()[0];

    $this->actingAs(rmkStaff('exam_officer'))
        ->post(route('results.exams.keycorrection.preview', $w['exam']), ['question_id' => $q->id, 'correct' => [$current->id], 'reason' => 'Trying the same key again.'])
        ->assertOk()->assertSee('already the answer key');
});

it('puts a candidate\'s request in their history timeline under their own name', function () {
    $w = rmkWorld();
    rmkAskFor($w);

    $candidate = $w['registrations'][0]->candidate;
    $this->actingAs(rmkStaff('exam_officer'))->get(route('registrations.history', $w['registrations'][0]))
        ->assertOk()->assertSee('Asked for a remark')->assertSee($candidate->full_name);
});

it('offers the settings to the super admin and keeps them inside their ranges', function () {
    $admin = rmkStaff('super_admin');

    $this->actingAs($admin)->get(route('admin.settings.edit'))->assertOk()->assertSee('Asking for a remark')->assertSee('Candidates can ask for a remark for');

    expect(Settings::int('appeals.window_days'))->toBe(7)->and(Settings::int('appeals.max_per_exam'))->toBe(1);

    app(Settings::class)->save(['appeals.window_days' => 14], $admin);
    expect(Settings::int('appeals.window_days'))->toBe(14);

    // A value outside the range is ignored in favour of the standard
    Setting::updateOrCreate(['key' => 'appeals.max_per_exam'], ['value' => '9']);
    app()->forgetInstance(Settings::class);
    expect(Settings::int('appeals.max_per_exam'))->toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------
// Interns
// ---------------------------------------------------------------------------------------------------------------

/** A released result for an approved intern applicant, set up like a staff one. */
function rmkIntern(array $world, string $email = 'intern@example.com'): array
{
    static $n = 0;
    $n++;

    $intake = Intake::create(['name' => "Intake {$n}", 'year' => 2027, 'opens_at' => now()->subWeek(), 'closes_at' => now()->subDay()]);
    $applicant = Applicant::create([
        'intake_id' => $intake->id, 'application_number' => Applicant::nextApplicationNumber($intake), 'surname' => 'Okafor', 'first_name' => 'Chidi'.$n,
        'email' => $email, 'phone' => '0802000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'password' => 'Password123', 'status' => 'approved',
        'email_verified_at' => now(), 'exam_category_id' => $world['exam']->exam_category_id,
    ]);
    $registration = ExamRegistration::create(['exam_id' => $world['exam']->id, 'exam_session_id' => $world['sitting']->id, 'candidate_type' => 'applicant', 'candidate_id' => $applicant->id, 'seat_number' => '9', 'status' => 'completed']);
    [, $result] = rmkMark($world, $registration, [0, 0, 0, 0]);

    return [$applicant, $registration, $result];
}

it('lets an intern ask for a remark on their own result from their dashboard', function () {
    $w = rmkWorld();
    [$applicant, $registration, $result] = rmkIntern($w);

    $this->actingAs($applicant, 'applicant')->get(route('intern.dashboard'))->assertOk()->assertSee('Ask for a remark')->assertSee(route('intern.remark', $result), false);
    $this->actingAs($applicant, 'applicant')->get(route('intern.remark', $result))->assertOk()->assertSee('wrong answer key');

    $this->actingAs($applicant, 'applicant')->post(route('intern.remark.store', $result), ['category' => 'time_lost', 'details' => 'The network dropped for several minutes.'])
        ->assertRedirect(route('intern.dashboard'))->assertSessionHas('status');

    expect(Appeal::first()->exam_registration_id)->toBe($registration->id);
    $this->actingAs($applicant, 'applicant')->get(route('intern.dashboard'))->assertOk()->assertSee(Appeal::first()->reference)->assertDontSee('Ask for a remark');
});

it('keeps an intern out of someone else\'s result', function () {
    $w = rmkWorld();
    [$mine] = rmkIntern($w, 'mine@example.com');
    [, , $theirs] = rmkIntern($w, 'theirs@example.com');
    $staffResult = $w['results'][0];

    $payload = ['category' => 'other', 'details' => 'This result is not mine to question.'];

    $this->actingAs($mine, 'applicant')->get(route('intern.remark', $theirs))->assertForbidden();
    $this->actingAs($mine, 'applicant')->post(route('intern.remark.store', $theirs), $payload)->assertForbidden();
    $this->actingAs($mine, 'applicant')->get(route('intern.remark', $staffResult))->assertForbidden();
    expect(Appeal::count())->toBe(0);
});

it('emails an intern the decision with a link to sign in, not the result', function () {
    Mail::fake();
    $w = rmkWorld();
    [, $registration] = rmkIntern($w, 'chidi@example.com');
    $appeal = app(AppealService::class)->open($registration, 'other', 'Please check my result again.', 'candidate');

    app(AppealService::class)->decide($appeal, rmkStaff('exam_officer'), 'result_stands', 'Checked everything. The result stands.');

    Mail::assertSent(AppealDecidedMail::class, fn ($m) => $m->hasTo('chidi@example.com') && str_contains($m->render(), route('intern.login')));
});

it('saves a correction and a decision without emailing anyone while email is off', function () {
    Mail::fake();
    mailEnabled(false);
    $w = rmkWorld(['answers' => [[0, 0, 0, 0], [1, 0, 2, 2]]]);
    $appeal = rmkAskFor($w, 1);
    $officer = rmkStaff('exam_officer');
    $b = $w['questions'][0]->options->sortBy('position')->values()[1];

    app(AppealService::class)->startReview($appeal, $officer);
    app(KeyCorrectionService::class)->apply($w['exam'], $w['questions'][0], [$b->id], 'The bank key for question 1 was wrong.', $appeal, $officer, true);

    $this->actingAs($officer)->post(route('appeals.decide', $appeal), ['outcome' => 'result_corrected', 'decision_note' => 'Question 1 had the wrong key. We corrected it and marked you again.'])
        ->assertSessionHas('status');

    expect($appeal->fresh()->status)->toBe('decided');
    Mail::assertNothingSent();
});
