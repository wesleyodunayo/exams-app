<?php

use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AuditLog;
use App\Models\ExamRegistration;
use App\Models\PracticeQuestion;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->freezeTime());

/** The exam page asking for its next screen, as its script does. */
function practicePage()
{
    return test()->withHeaders(['X-Exam-Screen' => '1', 'Accept' => 'application/json']);
}

function startPractice(): void
{
    test()->post(route('practice.start'))->assertRedirect(route('practice.take'));
}

it('is open to anyone and linked from the start page, the sign-in page and the invigilator checklist', function () {
    $this->get(route('practice.index'))->assertOk()->assertSee('Try a practice exam')->assertSee('Start the practice exam');
    $this->get(route('home'))->assertSee(route('practice.index'));
    $this->get(route('candidate.login'))->assertSee('Try a practice exam first');
});

it('runs on the real exam page, sending everything to the practice addresses', function () {
    startPractice();

    $this->get(route('practice.take'))->assertOk()
        ->assertSee('Practice exam. Nothing here is marked or saved')
        ->assertSee('Begin section')
        ->assertSee('data-take-url="'.route('practice.take').'"', false)
        ->assertSee('data-save-url="'.route('practice.answer').'"', false)
        ->assertSee('action="'.route('practice.begin').'"', false)
        ->assertDontSee(route('candidate.exam.take'));
});

it('goes through every question without a reload and shows what was right at the end', function () {
    startPractice();

    practicePage()->post(route('practice.begin'))->assertOk()->assertJsonPath('screen', 'question')
        ->assertJsonPath('title', 'Question 1');

    // Autosave, then a change of mind sent with Next
    practicePage()->postJson(route('practice.answer'), ['question' => 1, 'selected' => [1]])->assertOk()->assertJsonPath('saved', true);
    practicePage()->post(route('practice.next'), ['question' => 1, 'selected' => [2]])->assertJsonPath('title', 'Question 2');
    practicePage()->post(route('practice.next'), ['question' => 2, 'selected' => [1]])->assertJsonPath('title', 'Question 3');
    practicePage()->post(route('practice.next'), ['question' => 3, 'selected' => [1, 3, 4]])->assertJsonPath('title', 'Question 4');
    practicePage()->post(route('practice.next'), ['question' => 4, 'selected' => [1]])->assertJsonPath('title', 'Question 5');
    practicePage()->post(route('practice.next'), ['question' => 5, 'selected' => [2]])
        ->assertJsonPath('redirect', route('practice.finished'));

    $this->get(route('practice.finished'))->assertOk()
        ->assertSee('You got <b>4 of 5</b> right', false)
        ->assertSee('Which month comes after March?')->assertSee('The answer: April')
        ->assertSee('You stayed on the exam page the whole time');
});

it('keeps only one answer for a one-answer question, and none that are not its own', function () {
    startPractice();
    practicePage()->post(route('practice.begin'));

    practicePage()->post(route('practice.next'), ['question' => 1, 'selected' => [9, 2, 3]]);
    foreach (range(2, 5) as $n) {
        practicePage()->post(route('practice.next'), ['question' => $n]);
    }

    $this->get(route('practice.finished'))->assertSee('You chose: 12.', false)->assertSee('You got <b>1 of 5</b> right', false);
});

it('moves on by itself when a question runs out of time, keeping the saved answer', function () {
    startPractice();
    practicePage()->post(route('practice.begin'));
    practicePage()->postJson(route('practice.answer'), ['question' => 1, 'selected' => [2]])->assertOk();

    $this->travel(Settings::int('practice.seconds_per_question') + 1)->seconds();

    practicePage()->get(route('practice.take'))->assertJsonPath('title', 'Question 2');

    // Too late to change the old question
    $this->travel(Settings::int('practice.seconds_per_question') + 5)->seconds();
    practicePage()->postJson(route('practice.answer'), ['question' => 2, 'selected' => [1]])->assertStatus(409);
});

it('times a candidate leaving the page and reports it at the end', function () {
    startPractice();
    practicePage()->post(route('practice.begin'));

    $this->postJson(route('practice.event'), ['type' => 'tab_hidden'])->assertOk();
    $this->travel(7)->seconds();
    $this->postJson(route('practice.event'), ['type' => 'tab_visible'])->assertJsonPath('away_seconds', 7);
    $this->postJson(route('practice.event'), ['type' => 'fullscreen_exit'])->assertOk();

    foreach (range(1, 5) as $n) {
        practicePage()->post(route('practice.next'), ['question' => $n]);
    }

    $this->get(route('practice.finished'))
        ->assertSee('You left the exam page 1 time, for 7 seconds in all')
        ->assertSee('You left full screen 1 time');
});

it('never writes to the database', function () {
    startPractice();
    practicePage()->post(route('practice.begin'));
    $this->postJson(route('practice.event'), ['type' => 'tab_hidden']);
    foreach (range(1, 5) as $n) {
        practicePage()->post(route('practice.next'), ['question' => $n, 'selected' => [1]]);
    }

    expect(Attempt::count())->toBe(0)
        ->and(ExamRegistration::count())->toBe(0)
        ->and(AttemptEvent::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);
});

it('sends a visitor with no practice running back to the start', function () {
    $this->get(route('practice.take'))->assertRedirect(route('practice.index'));
    $this->get(route('practice.finished'))->assertRedirect(route('practice.index'));
    practicePage()->get(route('practice.take'))->assertJsonPath('redirect', route('practice.index'));
});

function practiceOfficer(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('uses the questions the exam office sets, in their order, and only those in use', function () {
    PracticeQuestion::query()->delete();
    PracticeQuestion::factory()->create(['position' => 2, 'stem' => 'Second one?']);
    PracticeQuestion::factory()->create(['position' => 1, 'stem' => 'First one?']);
    PracticeQuestion::factory()->inactive()->create(['position' => 0, 'stem' => 'Switched off?']);
    app(Settings::class)->save(['practice.seconds_per_question' => 25], null);

    $this->get(route('practice.index'))->assertSee('with 2 easy questions')->assertSee('here 25 seconds');
    startPractice();
    practicePage()->post(route('practice.begin'))->assertJsonPath('title', 'Question 1')
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'First one?') && str_contains($html, 'data-total-ms="25000"'));
    practicePage()->post(route('practice.next'), ['question' => 1])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Second one?') && str_contains($html, 'of 2'));
});

it('keeps a run under way unchanged when a question is edited', function () {
    startPractice();
    practicePage()->post(route('practice.begin'));
    PracticeQuestion::query()->update(['stem' => 'Edited meanwhile?']);

    practicePage()->post(route('practice.next'), ['question' => 1])
        ->assertJsonPath('html', fn ($html) => str_contains($html, 'Lagos is a city in Nigeria.'));
});

it('is switched off when no question is in use', function () {
    PracticeQuestion::query()->update(['is_active' => false]);

    $this->get(route('practice.index'))->assertSee('not available right now')->assertDontSee('Start the practice exam');
    $this->post(route('practice.start'))->assertRedirect(route('practice.index'));
});

it('lets an exam officer add, edit and delete practice questions, and audits it', function () {
    $officer = practiceOfficer();

    $this->actingAs($officer)->get(route('officer.practice.index'))->assertOk()
        ->assertSee('What is 7 + 5?')->assertSee('Correct: 12')->assertSee('5 of 5 questions in use, 40 seconds each');

    // Blank boxes are dropped, and the tick stays on the right answer
    $this->actingAs($officer)->post(route('officer.practice.store'), [
        'stem' => 'Which is a fruit?', 'type' => 'single_choice', 'options' => ['Chair', '', 'Mango', 'Car', '', ''],
        'correct' => [3], 'position' => 6, 'is_active' => '1',
    ])->assertRedirect(route('officer.practice.index'));

    $q = PracticeQuestion::where('stem', 'Which is a fruit?')->sole();
    $this->actingAs($officer)->get(route('officer.practice.create'))->assertOk()->assertSee('Add a practice question');
    $this->actingAs($officer)->get(route('officer.practice.edit', $q))->assertOk()->assertSee('value="Mango"', false);
    expect($q->options)->toBe(['Chair', 'Mango', 'Car'])->and($q->correct)->toBe([2])->and($q->correctText())->toBe('Mango');

    $this->actingAs($officer)->put(route('officer.practice.update', $q), [
        'stem' => 'The sun rises in the east.', 'type' => 'true_false', 'correct' => [1], 'position' => 6, 'is_active' => '0',
    ])->assertRedirect(route('officer.practice.index'));
    expect($q->fresh())->options->toBe(['True', 'False'])->correct->toBe([1])->is_active->toBeFalse();

    $this->actingAs($officer)->delete(route('officer.practice.destroy', $q))->assertRedirect(route('officer.practice.index'));
    expect(PracticeQuestion::find($q->id))->toBeNull()
        ->and(AuditLog::where('action', 'officer.practice.store')->exists())->toBeTrue();
});

it('refuses a practice question without a correct answer, with too few answers, or with two for a one-answer question', function () {
    $officer = practiceOfficer();
    $base = ['stem' => 'Q?', 'type' => 'single_choice', 'position' => 1, 'is_active' => '1'];

    $this->actingAs($officer)->post(route('officer.practice.store'), $base + ['options' => ['A', 'B']])->assertSessionHasErrors('correct');
    $this->actingAs($officer)->post(route('officer.practice.store'), $base + ['options' => ['A', ''], 'correct' => [1]])->assertSessionHasErrors('options');
    $this->actingAs($officer)->post(route('officer.practice.store'), $base + ['options' => ['A', 'B'], 'correct' => [1, 2]])->assertSessionHasErrors('correct');
    $this->actingAs($officer)->post(route('officer.practice.store'), array_merge($base, ['type' => 'multi_select']) + ['options' => ['A', 'B'], 'correct' => [1, 2]])->assertSessionHasNoErrors();
});

it('keeps practice questions to exam officers and the super admin', function () {
    $this->actingAs(practiceOfficer('invigilator'))->get(route('officer.practice.index'))->assertForbidden();
    $this->actingAs(practiceOfficer('super_admin'))->get(route('officer.practice.index'))->assertOk();
});
