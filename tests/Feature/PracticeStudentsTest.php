<?php

use App\Mail\PrepPasswordResetMail;
use App\Models\PrepAttempt;
use App\Models\PrepCodeBatch;
use App\Models\PrepStudent;
use App\Models\PrepTest;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

/* Students of practice tests: joining with a code, taking tests, scores, and the staff view. A single-organisation install has every add-on. */

/** A published test drawing $count questions from a topic with $count approved practice questions, each with an explanation. */
function practiceTestWith(int $count, string $mode = 'study', ?int $minutes = null): PrepTest
{
    $topic = Topic::create(['name' => 'Algebra '.uniqid()]);
    foreach (range(1, $count) as $n) {
        $question = Question::create(['bank' => 'practice', 'topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "What is {$n} + {$n}?", 'explanation' => "Add {$n} to itself.", 'status' => 'approved']);
        $question->options()->createMany([
            ['body' => (string) ($n * 2), 'is_correct' => true, 'position' => 1],
            ['body' => (string) ($n * 2 + 1), 'is_correct' => false, 'position' => 2],
        ]);
    }
    $test = PrepTest::factory()->create(['title' => 'Maths '.$mode, 'mode' => $mode, 'minutes' => $minutes]);
    $test->topics()->attach($topic->id, ['question_count' => $count]);

    return $test;
}

/** A student holding a used code from a batch for the given tests (or every test). */
function practiceStudent(array $tests = [], int $days = 30): PrepStudent
{
    $batch = PrepCodeBatch::factory()->create(['days' => $days, 'all_tests' => $tests === []]);
    $batch->tests()->sync(collect($tests)->pluck('id'));
    $batch->makeCodes(1);
    $student = PrepStudent::factory()->create();
    $batch->codes()->first()->update(['prep_student_id' => $student->id, 'used_at' => now(), 'access_ends_at' => now()->addDays($days)]);

    return $student;
}

function practiceCode(int $days = 30): string
{
    $batch = PrepCodeBatch::factory()->create(['days' => $days]);
    $batch->makeCodes(1);

    return $batch->codes()->value('code');
}

it('lets a student join once with a code, however they type it', function () {
    $code = practiceCode(30);
    $form = ['code' => strtolower(str_replace('-', ' ', $code)), 'name' => 'Tola Ade', 'email' => 'Tola@Example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123'];

    $this->post(route('prep.join.store'), [...$form, 'code' => 'AAAA-BBBB-CCCC'])->assertSessionHasErrors('code');
    expect(PrepStudent::count())->toBe(0);

    $this->post(route('prep.join.store'), $form)->assertRedirect(route('prep.home'));
    $student = PrepStudent::sole();
    expect($student->email)->toBe('tola@example.test')
        ->and($student->accessEndsAt()->isSameDay(now()->addDays(30)))->toBeTrue()
        ->and($this->isAuthenticated('prep'))->toBeTrue();

    $this->post(route('prep.logout'));
    $this->post(route('prep.join.store'), [...$form, 'email' => 'someone@example.test'])->assertSessionHasErrors(['code' => 'That access code has already been used.']);
    $this->post(route('prep.join.store'), [...$form, 'code' => practiceCode()])->assertSessionHasErrors('email');

    // A second code adds its days, from today
    $this->post(route('prep.login.store'), ['email' => 'tola@example.test', 'password' => 'secret123'])->assertRedirect(route('prep.home'));
    $this->post(route('prep.codes.redeem'), ['code' => practiceCode(90)])->assertSessionHasNoErrors();
    expect($student->fresh()->accessEndsAt()->isSameDay(now()->addDays(90)))->toBeTrue();
});

it('shows a student only the published tests their codes open, while their access lasts', function () {
    $opened = practiceTestWith(2);
    $other = practiceTestWith(2, 'mock');
    $hidden = practiceTestWith(2);
    $hidden->update(['is_published' => false, 'title' => 'Not ready']);
    $student = practiceStudent([$opened, $hidden], days: 10);

    $this->actingAs($student, 'prep')->get(route('prep.home'))->assertOk()
        ->assertSee('Maths study')->assertDontSee('Maths mock')->assertDontSee('Not ready');
    $this->actingAs($student, 'prep')->post(route('prep.tests.start', $other))->assertForbidden();

    $this->travel(11)->days();
    $this->actingAs($student, 'prep')->get(route('prep.home'))->assertOk()->assertSee('Your access has ended')->assertDontSee('Maths study');
    $this->actingAs($student, 'prep')->post(route('prep.tests.start', $opened))->assertForbidden();
});

it('shows the answer after each question in study mode, then the score', function () {
    $test = practiceTestWith(3);
    $student = practiceStudent();

    $this->actingAs($student, 'prep')->post(route('prep.tests.start', $test))->assertRedirect();
    $attempt = PrepAttempt::sole();
    expect($attempt->questions()->count())->toBe(3);

    // Starting again carries on with the same go
    $this->actingAs($student, 'prep')->post(route('prep.tests.start', $test));
    expect(PrepAttempt::count())->toBe(1);

    [$first, $second] = $attempt->questions()->with('question.options')->get();
    $wrong = $first->question->options->firstWhere('is_correct', false);
    $right = $first->question->options->firstWhere('is_correct', true);

    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 1, 'options' => [$wrong->id]])
        ->assertRedirect(route('prep.attempts.show', [$attempt, 'q' => 1]));
    $this->actingAs($student, 'prep')->get(route('prep.attempts.show', [$attempt, 'q' => 1]))->assertOk()
        ->assertSee('Not quite.')->assertSee($first->question->explanation);

    // The answer is final once shown
    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 1, 'options' => [$right->id]]);
    expect($first->fresh()->is_correct)->toBeFalse();

    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 2, 'options' => [$second->question->options->firstWhere('is_correct', true)->id]]);
    $this->actingAs($student, 'prep')->post(route('prep.attempts.finish', $attempt))->assertRedirect(route('prep.attempts.result', $attempt));

    expect($attempt->fresh()->correct_count)->toBe(1)->and($attempt->fresh()->percentage())->toBe(33);
    $this->actingAs($student, 'prep')->get(route('prep.attempts.result', $attempt))->assertOk()
        ->assertSee('33%')->assertSee('Not answered')->assertSee($first->question->explanation);
    $this->actingAs($student, 'prep')->get(route('prep.home'))->assertOk()->assertSee('Best score')->assertSee('(1 of 3)');

    // Someone else's go is not theirs to see
    $this->actingAs(practiceStudent(), 'prep')->get(route('prep.attempts.result', $attempt))->assertNotFound();
});

it('keeps answers open to change in mock mode and finishes when time runs out', function () {
    $test = practiceTestWith(2, 'mock', minutes: 10);
    $student = practiceStudent();

    $this->actingAs($student, 'prep')->post(route('prep.tests.start', $test));
    $attempt = PrepAttempt::sole();
    $first = $attempt->questions()->with('question.options')->first();
    [$right, $wrong] = [$first->question->options->firstWhere('is_correct', true), $first->question->options->firstWhere('is_correct', false)];

    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 1, 'options' => [$wrong->id]])
        ->assertRedirect(route('prep.attempts.show', [$attempt, 'q' => 2]));
    $this->actingAs($student, 'prep')->get(route('prep.attempts.show', [$attempt, 'q' => 1]))->assertOk()->assertSee('data-prep-timer', false)->assertDontSee('Not quite.');
    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 1, 'options' => [$right->id]]);
    $this->actingAs($student, 'prep')->post(route('prep.attempts.answer', $attempt), ['position' => 2, 'options' => [$right->id]])->assertSessionHasErrors('options');

    $this->travel(11)->minutes();
    $this->actingAs($student, 'prep')->get(route('prep.attempts.show', $attempt))->assertRedirect(route('prep.attempts.result', $attempt));

    expect($attempt->fresh()->correct_count)->toBe(1)
        ->and($attempt->fresh()->finished_at->equalTo($attempt->deadline_at))->toBeTrue();
});

it('lets staff see students, set a new password and turn access off', function () {
    $student = practiceStudent();
    $student->update(['name' => 'Bisi Lawal', 'email' => 'bisi@example.test']);
    $officer = User::factory()->create();
    $officer->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    $this->actingAs($officer)->get(route('officer.prep.students.index', ['search' => 'bisi']))->assertOk()->assertSee('Bisi Lawal');
    $this->actingAs($officer)->get(route('officer.prep.students.show', $student))->assertOk()->assertSee('bisi@example.test');

    $this->actingAs($officer)->post(route('officer.prep.students.password', $student), ['password' => 'fresh-start9'])->assertSessionHas('status');
    $this->post(route('prep.login.store'), ['email' => 'bisi@example.test', 'password' => 'fresh-start9'])->assertRedirect(route('prep.home'));

    $this->actingAs($officer)->post(route('officer.prep.students.access', $student), ['is_active' => 0]);
    $this->actingAs($student->fresh(), 'prep')->get(route('prep.home'))->assertRedirect(route('prep.login'));
    $this->post(route('prep.login.store'), ['email' => 'bisi@example.test', 'password' => 'fresh-start9'])->assertSessionHasErrors('email');
});

it('emails a student a link to choose a new password, while email is on', function () {
    Mail::fake();
    $student = PrepStudent::factory()->create(['name' => 'Kemi Bello', 'email' => 'kemi@example.test']);

    // With email off there is no link, and the student is told who can help
    $this->get(route('prep.login'))->assertOk()->assertDontSee(route('prep.password.request'));
    $this->get(route('prep.password.request'))->assertRedirect(route('prep.login'));

    mailEnabled();
    $this->get(route('prep.login'))->assertOk()->assertSee(route('prep.password.request'));

    // The same answer for an address with no account, and nothing sent
    $this->post(route('prep.password.email'), ['email' => 'nobody@example.test'])->assertSessionHas('status');
    Mail::assertNothingSent();

    $this->post(route('prep.password.email'), ['email' => 'Kemi@Example.test'])->assertSessionHas('status');
    $url = null;
    Mail::assertSent(PrepPasswordResetMail::class, function (PrepPasswordResetMail $mail) use (&$url) {
        $url = $mail->url;

        return $mail->hasTo('kemi@example.test');
    });

    $this->get($url)->assertOk()->assertSee('Choose a new password');
    preg_match('#reset-password/([^?]+)#', $url, $match);
    $form = ['token' => $match[1], 'email' => 'kemi@example.test', 'password' => 'brand-new7', 'password_confirmation' => 'brand-new7'];

    $this->post(route('prep.password.update'), [...$form, 'token' => 'wrong'])->assertSessionHasErrors('email');
    $this->post(route('prep.password.update'), $form)->assertRedirect(route('prep.login'));
    $this->post(route('prep.login.store'), ['email' => 'kemi@example.test', 'password' => 'brand-new7'])->assertRedirect(route('prep.home'));

    // A link works once
    $this->post(route('prep.logout'));
    $this->post(route('prep.password.update'), [...$form, 'password' => 'another-one8', 'password_confirmation' => 'another-one8'])->assertSessionHasErrors('email');
});
