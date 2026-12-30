<?php

use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\Question;
use App\Models\StaffCandidate;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('admits the requested candidates, who can all sign in with the shared PIN and start the exam', function () {
    $this->artisan('exams:load-test', ['--candidates' => 3, '--questions' => 4, '--pin' => '123456'])
        ->expectsOutputToContain('LT0001 to LT0003, all with PIN 123456')
        ->assertSuccessful();

    expect(ExamRegistration::whereNotNull('admitted_at')->count())->toBe(3)
        ->and(Question::count())->toBe(4);

    $this->post(route('candidate.login.store'), ['exam_number' => 'LT0003', 'pin' => '123456'])->assertRedirect(route('candidate.dashboard'));
    $this->post(route('candidate.begin'), ['agree' => 1])->assertRedirect(route('candidate.exam.take'));
    $this->get(route('candidate.exam.take'))->assertOk()->assertSee('Begin section');
});

it('takes the requests the k6 script sends, through to the end, for each way of moving', function (string $movement) {
    $this->artisan('exams:load-test', ['--candidates' => 1, '--questions' => 3, '--pin' => '123456', '--movement' => $movement])
        ->expectsOutputToContain('k6 run -e URL=')
        ->assertSuccessful();

    $this->post(route('candidate.login.store'), ['exam_number' => 'LT0001', 'pin' => '123456'])->assertRedirect(route('candidate.dashboard'));
    $this->post(route('candidate.begin'), ['agree' => 1])->assertRedirect(route('candidate.exam.take'));
    $this->get(route('candidate.exam.take'))->assertOk()->assertSee('data-csrf=', false);

    $screen = ['X-Exam-Screen' => '1'];
    $response = $this->withHeaders($screen)->getJson('/exam/take');
    $answered = 0;

    // The same markers and steps as tests/Load/exam-load-test.k6.js
    while (! $response->json('redirect')) {
        $response->assertOk();

        if (in_array($response->json('screen'), ['intro', 'start'], true)) {
            $response = $this->withHeaders($screen)->post('/exam/take/section');

            continue;
        }

        $html = $response->json('html');
        preg_match('/data-question="(\d+)"/', $html, $question);
        preg_match_all('/name="selected\[\]" value="(\d+)"/', $html, $options);
        $choice = (int) $options[1][0];

        $this->postJson('/exam/take/answer', ['question' => (int) $question[1], 'selected' => [$choice]])->assertOk()->assertJson(['saved' => true]);
        $this->getJson('/exam/take/state?visible=1')->assertOk();
        $answered++;

        $last = str_contains($html, 'data-free="1"') && str_contains($html, 'data-is-last="1"');
        $response = $this->withHeaders($screen)->post($last ? '/exam/take/finish' : '/exam/take/next', ['question' => (int) $question[1], 'selected' => [$choice]]);
    }

    expect($response->json('redirect'))->toEndWith('/exam/finished')
        ->and($answered)->toBe(3)
        ->and(Exam::first()->timing)->toBe(Exam::MOVEMENT[$movement][0]);
    $this->get('/exam/finished')->assertOk();
})->with(['per_question', 'whole_forward', 'whole_free']);

it('rejects a way of moving it does not know', function () {
    $this->artisan('exams:load-test', ['--movement' => 'sideways'])->expectsOutputToContain('per_question, whole_forward, whole_free')->assertFailed();
    expect(Exam::count())->toBe(0);
});

it('removes everything it created and nothing else', function () {
    $other = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $realExam = Exam::create(['exam_category_id' => $other->id, 'title' => 'Promotion Exam', 'paper_mode' => 'fixed_set', 'pass_mark' => 50]);
    $realCandidate = StaffCandidate::create(['file_number' => 'LTX/9', 'surname' => 'Okoro', 'first_name' => 'Ada']);

    $this->artisan('exams:load-test', ['--candidates' => 2, '--questions' => 2, '--pin' => '123456'])->assertSuccessful();

    // A candidate who started, so the cleanup has to get past attempts and results too
    $this->post(route('candidate.login.store'), ['exam_number' => 'LT0001', 'pin' => '123456']);
    $this->post(route('candidate.begin'), ['agree' => 1]);
    $this->flushSession();

    $this->artisan('exams:load-test', ['--cleanup' => true])->assertSuccessful();

    expect(Exam::withTrashed()->pluck('title')->all())->toBe(['Promotion Exam'])
        ->and(StaffCandidate::pluck('file_number')->all())->toBe(['LTX/9'])
        ->and(ExamCategory::pluck('code')->all())->toBe(['N1'])
        ->and(Question::withTrashed()->count())->toBe(0)
        ->and(StaffCandidate::withTrashed()->count())->toBe(1)
        ->and($realExam->fresh())->not->toBeNull()
        ->and($realCandidate->fresh())->not->toBeNull();
});

it('refuses to run twice, and refuses a production site unless forced', function () {
    $this->artisan('exams:load-test', ['--candidates' => 1, '--questions' => 1, '--pin' => '123456'])->assertSuccessful();
    $this->artisan('exams:load-test', ['--candidates' => 1])->expectsOutputToContain('already exists')->assertFailed();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('exams:load-test', ['--cleanup' => true])->expectsOutputToContain('production environment')->assertFailed();
    expect(Exam::where('title', 'LOAD TEST')->exists())->toBeTrue();

    $this->artisan('exams:load-test', ['--cleanup' => true, '--force' => true])->assertSuccessful();
    expect(Exam::where('title', 'LOAD TEST')->exists())->toBeFalse();
});

it('rejects a PIN that is not 6 digits', function () {
    $this->artisan('exams:load-test', ['--pin' => '12ab'])->expectsOutputToContain('exactly 6 digits')->assertFailed();
    expect(Exam::count())->toBe(0);
});

it('does nothing at start-up unless LOAD_TEST asks for it', function () {
    $this->artisan('exams:load-test', ['--boot' => true])->assertSuccessful();

    expect(Exam::count())->toBe(0);
});

it('sets up and cleans up at start-up on a production site, once, when LOAD_TEST asks', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['load_test.action' => 'setup', 'load_test.candidates' => 2, 'load_test.pin' => '482915']);

    $this->artisan('exams:load-test', ['--boot' => true])->expectsOutputToContain('LT0001 to LT0002')->assertSuccessful();
    // A restart with the setting still on leaves the sitting as it is
    $this->artisan('exams:load-test', ['--boot' => true])->expectsOutputToContain('already there')->assertSuccessful();

    expect(Exam::where('title', 'LOAD TEST')->count())->toBe(1)
        ->and(ExamRegistration::count())->toBe(2)
        ->and(ExamRegistration::first()->pinIsValid('482915'))->toBeTrue();

    config(['load_test.action' => 'cleanup']);
    $this->artisan('exams:load-test', ['--boot' => true])->assertSuccessful();

    expect(Exam::withTrashed()->count())->toBe(0)
        ->and(StaffCandidate::withTrashed()->count())->toBe(0);
});

it('never stops the server starting when the load test settings are wrong', function () {
    config(['load_test.action' => 'setup', 'load_test.pin' => '12']);
    $this->artisan('exams:load-test', ['--boot' => true])->expectsOutputToContain('exactly 6 digits')->assertSuccessful();

    config(['load_test.action' => 'yes']);
    $this->artisan('exams:load-test', ['--boot' => true])->expectsOutputToContain('setup or cleanup')->assertSuccessful();

    expect(Exam::count())->toBe(0);
});

it('hashes PINs at the lighter PIN cost, so a whole hall can sign in at once', function () {
    $this->artisan('exams:load-test', ['--candidates' => 1, '--questions' => 1, '--pin' => '123456'])->assertSuccessful();
    $registration = ExamRegistration::first();

    expect(password_get_info($registration->pin_hash)['options']['cost'])->toBe(ExamRegistration::PIN_HASH_ROUNDS);

    $pin = $registration->issuePin();

    expect(password_get_info($registration->fresh()->pin_hash)['options']['cost'])->toBe(ExamRegistration::PIN_HASH_ROUNDS)
        ->and($registration->fresh()->pinIsValid($pin))->toBeTrue();
});
