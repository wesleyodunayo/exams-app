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
