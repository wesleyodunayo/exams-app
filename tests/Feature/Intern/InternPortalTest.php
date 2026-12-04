<?php

use App\Http\Middleware\CandidateAuth;
use App\Mail\ApplicantOtpMail;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\Intake;
use App\Models\User;
use App\Support\Settings;
use App\Support\SingleDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;

uses(RefreshDatabase::class);

beforeEach(fn () => mailEnabled()); // the email code flow; MailSwitchTest covers it switched off

function openIntake(array $overrides = []): Intake
{
    return Intake::create($overrides + [
        'name' => 'Internship Intake 2027', 'year' => 2027,
        'opens_at' => now()->subDay(), 'closes_at' => now()->addWeek(),
    ]);
}

function discipline(string $name = 'Pharmacy', string $code = 'PHARM'): ExamCategory
{
    return ExamCategory::create(['kind' => 'intern_discipline', 'name' => $name, 'code' => $code]);
}

function internExam(ExamCategory $category, int $year = 2027): Exam
{
    return Exam::create([
        'exam_category_id' => $category->id, 'title' => $category->name.' Entrance Exam',
        'cycle_year' => $year, 'paper_mode' => 'pool_draw', 'pass_mark' => 50,
    ]);
}

function applicant(Intake $intake, array $overrides = []): Applicant
{
    static $n = 0;
    $n++;

    return Applicant::create($overrides + [
        'intake_id' => $intake->id,
        'application_number' => Applicant::nextApplicationNumber($intake),
        'surname' => 'Okafor', 'first_name' => 'Ada'.$n,
        'email' => "ada{$n}@example.com", 'phone' => '0801000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
        'password' => 'Password123', 'status' => 'draft', 'email_verified_at' => now(),
    ]);
}

/** A real 1x1 PNG, so the tests do not need the GD extension. */
function pngFile(string $name = 'me.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
    ));
}

function officer(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function submittedApplicant(Intake $intake, ExamCategory $category): Applicant
{
    $a = applicant($intake, [
        'exam_category_id' => $category->id, 'status' => 'submitted', 'submitted_at' => now(),
        'passport_path' => 'applicants/x/passport.jpg',
    ]);
    foreach (['Degree certificate', 'Statement of result'] as $i => $label) {
        ApplicantDocument::create(['applicant_id' => $a->id, 'label' => $label, 'original_name' => "doc{$i}.pdf", 'path' => "applicants/x/doc{$i}.pdf"]);
    }

    return $a;
}

// ---- Registration and email code ----

it('does not let anyone register when no window is open', function () {
    openIntake(['opens_at' => now()->addDay(), 'closes_at' => now()->addWeek()]);

    $this->post(route('intern.register.store'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '08012345678',
        'password' => 'Password123', 'password_confirmation' => 'Password123',
    ])->assertSessionHasErrors('email');

    expect(Applicant::count())->toBe(0);
});

it('registers an applicant, issues an application number and emails a code', function () {
    Mail::fake();
    openIntake();

    $this->post(route('intern.register.store'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'email' => 'ADA@Example.com', 'phone' => '0801 234 5678',
        'password' => 'Password123', 'password_confirmation' => 'Password123',
    ])->assertRedirect(route('intern.verify'));

    $applicant = Applicant::firstOrFail();
    expect($applicant->application_number)->toBe('INT/2027/0001')
        ->and($applicant->email)->toBe('ada@example.com')
        ->and($applicant->phone)->toBe('08012345678')
        ->and($applicant->status)->toBe('draft')
        ->and($applicant->hasVerifiedEmail())->toBeFalse();

    Mail::assertSent(ApplicantOtpMail::class, fn ($m) => $m->hasTo('ada@example.com'));
    $this->assertAuthenticatedAs($applicant, 'applicant');
    expect($applicant->fresh()->active_session_token_hash)->not->toBeNull();
});

it('blocks duplicate email and phone at registration', function () {
    $intake = openIntake();
    applicant($intake, ['email' => 'ada@example.com', 'phone' => '08012345678']);

    $this->post(route('intern.register.store'), [
        'surname' => 'Other', 'first_name' => 'Person', 'email' => 'ada@example.com', 'phone' => '08099999999',
        'password' => 'Password123', 'password_confirmation' => 'Password123',
    ])->assertSessionHasErrors('email');

    $this->post(route('intern.register.store'), [
        'surname' => 'Other', 'first_name' => 'Person', 'email' => 'new@example.com', 'phone' => '0801-234-5678',
        'password' => 'Password123', 'password_confirmation' => 'Password123',
    ])->assertSessionHasErrors('phone');

    expect(Applicant::count())->toBe(1);
});

it('keeps unverified applicants on the verification page', function () {
    $intake = openIntake();
    $a = applicant($intake, ['email_verified_at' => null]);

    $this->actingAs($a, 'applicant')->get(route('intern.dashboard'))->assertRedirect(route('intern.verify'));
    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertRedirect(route('intern.verify'));
});

it('verifies the email with the right code', function () {
    Mail::fake();
    $a = applicant(openIntake(), ['email_verified_at' => null]);
    $a->sendEmailOtp();
    $code = Mail::sent(ApplicantOtpMail::class)->first()->code;

    $this->actingAs($a, 'applicant')->post(route('intern.verify.store'), ['code' => $code])
        ->assertRedirect(route('intern.dashboard'));

    expect($a->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('rejects a wrong code and locks the code after five wrong tries', function () {
    Mail::fake();
    $a = applicant(openIntake(), ['email_verified_at' => null]);
    $a->sendEmailOtp();
    $code = Mail::sent(ApplicantOtpMail::class)->first()->code;
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $ignored) {
        $this->actingAs($a, 'applicant')->post(route('intern.verify.store'), ['code' => $wrong])->assertSessionHasErrors('code');
    }

    // Even the right code no longer works until a new one is requested
    $this->actingAs($a, 'applicant')->post(route('intern.verify.store'), ['code' => $code])->assertSessionHasErrors('code');
    expect($a->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('rejects an expired code', function () {
    Mail::fake();
    $a = applicant(openIntake(), ['email_verified_at' => null]);
    $a->sendEmailOtp();
    $code = Mail::sent(ApplicantOtpMail::class)->first()->code;

    $this->travel(Applicant::otpMinutes() + 1)->minutes();

    $this->actingAs($a, 'applicant')->post(route('intern.verify.store'), ['code' => $code])->assertSessionHasErrors('code');
});

it('limits how often a new code can be requested', function () {
    Mail::fake();
    $a = applicant(openIntake(), ['email_verified_at' => null]);
    $a->sendEmailOtp();

    $this->actingAs($a, 'applicant')->post(route('intern.verify.resend'))->assertSessionHas('error');
    Mail::assertSentCount(1);

    $this->travel(61)->seconds();
    $this->actingAs($a, 'applicant')->post(route('intern.verify.resend'))->assertSessionHas('status');
    Mail::assertSentCount(2);
});

// ---- Sign-in ----

it('signs in with email and password and rejects a wrong password', function () {
    $a = applicant(openIntake(), ['email' => 'ada@example.com']);

    $this->post(route('intern.login.store'), ['email' => 'ada@example.com', 'password' => 'nope'])->assertSessionHasErrors('email');
    $this->assertGuest('applicant');

    $firstDeviceToken = 'intern-first-device';
    $secondDeviceToken = 'intern-second-device';

    $this->withSession([SingleDeviceSession::SESSION_KEY => $firstDeviceToken])
        ->post(route('intern.login.store'), ['email' => 'ADA@example.com', 'password' => 'Password123'])
        ->assertRedirect(route('intern.dashboard'));
    $this->assertAuthenticatedAs($a, 'applicant');
    expect($a->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($firstDeviceToken));

    $this->withSession([SingleDeviceSession::SESSION_KEY => $secondDeviceToken])
        ->post(route('intern.login.store'), ['email' => 'ADA@example.com', 'password' => 'Password123'])
        ->assertRedirect(route('intern.dashboard'));
    expect($a->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($secondDeviceToken));
});

it('ends an older intern session when another device becomes active', function () {
    $a = applicant(openIntake());
    $a->forceFill(['active_session_token_hash' => SingleDeviceSession::hashToken('another-device-session')])->save();

    $this->actingAs($a, 'applicant')
        ->get(route('intern.dashboard'))
        ->assertRedirect(route('intern.login'));

    $this->assertGuest('applicant');
});

it('sends signed-out visitors to the right sign-in page', function () {
    $this->get(route('intern.dashboard'))->assertRedirect(route('intern.login'));
    $this->get(route('officer.intakes.index'))->assertRedirect(route('login'));
});

it('does not let applicants into staff pages', function () {
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->get(route('officer.applicants.index'))->assertRedirect(route('login'));
});

// ---- Profile and submission ----

it('saves the profile and stores documents privately', function () {
    Storage::fake('local');
    $intake = openIntake();
    $category = discipline();
    $a = applicant($intake);

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => $a->phone, 'exam_category_id' => $category->id,
        'professional_reg_no' => ' ph/123 ',
        'passport' => pngFile('me.png'),
        'documents' => [
            ['label' => 'Degree certificate', 'file' => UploadedFile::fake()->create('degree.pdf', 200, 'application/pdf')],
            ['label' => '', 'file' => UploadedFile::fake()->create('result.pdf', 100, 'application/pdf')],
        ],
    ])->assertRedirect(route('intern.profile.edit'));

    $a->refresh();
    expect($a->exam_category_id)->toBe($category->id)
        ->and($a->professional_reg_no)->toBe('PH/123')
        ->and($a->profileIsComplete())->toBeTrue();
    Storage::disk('local')->assertExists($a->passport_path);
    Storage::disk('local')->assertExists($a->documents->pluck('path')->all());
    expect($a->documents)->toHaveCount(2)->and($a->documents[0]->label)->toBe('Degree certificate')->and($a->documents[1]->label)->toBeNull();

    $this->actingAs($a, 'applicant')->get(route('intern.documents.show', 'passport'))->assertOk();
});

it('will not accept a document that is not an image or pdf', function () {
    Storage::fake('local');
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => $a->phone, 'exam_category_id' => discipline()->id,
        'documents' => [['label' => 'Bad', 'file' => UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')]],
    ])->assertSessionHasErrors('documents.0.file');
    expect(ApplicantDocument::count())->toBe(0);
});

it('blocks a phone or registration number another applicant already uses', function () {
    $intake = openIntake();
    applicant($intake, ['phone' => '08055555555', 'professional_reg_no' => 'PH/1']);
    $a = applicant($intake);

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => '0805-555-5555', 'professional_reg_no' => 'ph/1',
        'exam_category_id' => discipline()->id,
    ])->assertSessionHasErrors(['phone', 'professional_reg_no']);
});

it('will not submit an incomplete application', function () {
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.submit'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => $a->phone, 'exam_category_id' => discipline()->id,
    ])->assertRedirect(route('intern.profile.edit'))->assertSessionHas('error');

    expect($a->fresh()->status)->toBe('draft');
});

it('submits a complete application', function () {
    Storage::fake('local');
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.submit'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => $a->phone, 'exam_category_id' => discipline()->id,
        'passport' => pngFile(),
        'documents' => [
            ['label' => 'Degree', 'file' => UploadedFile::fake()->create('degree.pdf', 100, 'application/pdf')],
            ['label' => 'Licence', 'file' => UploadedFile::fake()->create('licence.jpg', 100, 'image/jpeg')],
        ],
    ])->assertRedirect(route('intern.dashboard'));

    expect($a->fresh()->status)->toBe('submitted')->and($a->fresh()->submitted_at)->not->toBeNull();
});

it('locks the application once it is submitted or the window has closed', function () {
    $open = openIntake();
    $submitted = applicant($open, ['status' => 'submitted']);
    $this->actingAs($submitted, 'applicant')->get(route('intern.profile.edit'))->assertRedirect(route('intern.dashboard'));
    $this->actingAs($submitted, 'applicant')->put(route('intern.profile.update'), [])->assertForbidden();

    $closed = openIntake(['name' => 'Old', 'year' => 2026, 'opens_at' => now()->subMonth(), 'closes_at' => now()->subDay()]);
    $late = applicant($closed);
    $this->actingAs($late, 'applicant')->put(route('intern.profile.update'), [])->assertForbidden();
});

// ---- Officer review ----

it('approves an applicant, locks the discipline and adds them to the exam list', function () {
    $intake = openIntake();
    $category = discipline();
    $exam = internExam($category);
    $a = submittedApplicant($intake, $category);
    $staff = officer();

    $this->actingAs($staff)->post(route('officer.applicants.approve', $a))->assertRedirect(route('officer.applicants.show', $a));

    $a->refresh();
    expect($a->status)->toBe('approved')
        ->and($a->discipline_locked_at)->not->toBeNull()
        ->and($a->documents_verified_by)->toBe($staff->id);

    $registration = ExamRegistration::where('candidate_type', 'applicant')->where('candidate_id', $a->id)->first();
    expect($registration)->not->toBeNull()->and($registration->exam_id)->toBe($exam->id)->and($registration->status)->toBe('approved');
    $this->assertDatabaseHas('registration_logs', ['exam_id' => $exam->id, 'action' => 'applicant_approved', 'user_id' => $staff->id]);

    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertRedirect(route('intern.dashboard'));
});

it('will not approve when no exam exists for the discipline and year', function () {
    $intake = openIntake();
    $category = discipline();
    internExam($category, 2026); // wrong year
    $a = submittedApplicant($intake, $category);

    $this->actingAs(officer())->post(route('officer.applicants.approve', $a))->assertSessionHas('error');

    expect($a->fresh()->status)->toBe('submitted')->and(ExamRegistration::count())->toBe(0);
});

it('approving twice does not create a second registration', function () {
    $intake = openIntake();
    $category = discipline();
    internExam($category);
    $a = submittedApplicant($intake, $category);
    $staff = officer();

    $this->actingAs($staff)->post(route('officer.applicants.approve', $a));
    $this->actingAs($staff)->post(route('officer.applicants.approve', $a))->assertSessionHas('error');

    expect(ExamRegistration::count())->toBe(1);
});

it('needs a reason to reject or return, and shows it to the applicant', function () {
    $intake = openIntake();
    $category = discipline();
    $a = submittedApplicant($intake, $category);
    $staff = officer();

    $this->actingAs($staff)->post(route('officer.applicants.reject', $a), ['note' => ''])->assertSessionHasErrors('note');

    $this->actingAs($staff)->post(route('officer.applicants.return', $a), ['note' => 'Passport is blurry.'])->assertSessionHas('status');
    expect($a->fresh()->status)->toBe('returned');

    $this->actingAs($a->fresh(), 'applicant')->get(route('intern.dashboard'))->assertSee('Passport is blurry.');
    $this->actingAs($a->fresh(), 'applicant')->get(route('intern.profile.edit'))->assertOk();
});

it('cannot return an application after the window has closed', function () {
    $closed = openIntake(['opens_at' => now()->subMonth(), 'closes_at' => now()->subDay()]);
    $a = submittedApplicant($closed, discipline());

    $this->actingAs(officer())->post(route('officer.applicants.return', $a), ['note' => 'Fix it.'])->assertSessionHas('error');

    expect($a->fresh()->status)->toBe('submitted');
});

it('rejects an application with a reason', function () {
    $a = submittedApplicant(openIntake(), discipline());

    $this->actingAs(officer())->post(route('officer.applicants.reject', $a), ['note' => 'Not a recognised qualification.']);

    expect($a->fresh()->status)->toBe('rejected')->and($a->fresh()->review_note)->toBe('Not a recognised qualification.');
});

it('keeps applicant review to exam officers and super admins', function () {
    $a = submittedApplicant(openIntake(), discipline());

    foreach (['invigilator', 'question_author', 'committee'] as $role) {
        $this->actingAs(officer($role))->get(route('officer.applicants.index'))->assertForbidden();
        $this->actingAs(officer($role))->post(route('officer.applicants.approve', $a))->assertForbidden();
    }

    $this->actingAs(officer('super_admin'))->get(route('officer.applicants.index'))->assertOk();
});

it('lets an exam officer manage registration windows', function () {
    $staff = officer();

    $this->actingAs($staff)->post(route('officer.intakes.store'), [
        'name' => 'Internship Intake 2028', 'year' => 2028, 'opens_at' => '2028-01-10T08:00', 'closes_at' => '2028-02-10T17:00',
    ])->assertRedirect(route('officer.intakes.index'));

    $intake = Intake::firstOrFail();
    expect($intake->created_by)->toBe($staff->id);

    $this->actingAs($staff)->put(route('officer.intakes.update', $intake), [
        'name' => $intake->name, 'year' => 2028, 'opens_at' => '2028-02-10T08:00', 'closes_at' => '2028-02-01T17:00',
    ])->assertSessionHasErrors('closes_at');
});

it('lists applicants for review', function () {
    $a = submittedApplicant(openIntake(), discipline());

    $this->actingAs(officer())->get(route('officer.applicants.index'))->assertOk()->assertSee($a->application_number);
    $this->actingAs(officer())->get(route('officer.applicants.show', $a))->assertOk()->assertSee($a->email);
});

// ---- After approval ----

it('shows the slip once a sitting is assigned, without a PIN', function () {
    $intake = openIntake();
    $category = discipline();
    $exam = internExam($category);
    $a = submittedApplicant($intake, $category);
    $a->forceFill(['status' => 'approved'])->save();

    $this->actingAs($a, 'applicant')->get(route('intern.slip'))->assertNotFound();

    $sitting = ExamSession::create([
        'exam_id' => $exam->id, 'name' => 'Pharmacy A', 'venue' => 'ICT Lab',
        'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(2),
    ]);
    ExamRegistration::create([
        'exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'applicant',
        'candidate_id' => $a->id, 'seat_number' => '7', 'status' => 'approved',
    ]);

    $this->actingAs($a, 'applicant')->get(route('intern.slip'))
        ->assertOk()->assertSee($a->application_number)->assertSee('ICT Lab')->assertDontSee('Your PIN');
});

it('lets an approved intern sign in on exam day with the application number and PIN', function () {
    $intake = openIntake();
    $category = discipline();
    $exam = internExam($category);
    $a = submittedApplicant($intake, $category);
    $sitting = ExamSession::create([
        'exam_id' => $exam->id, 'name' => 'Pharmacy A', 'status' => 'open',
        'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(2),
    ]);
    $registration = ExamRegistration::create([
        'exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'applicant',
        'candidate_id' => $a->id, 'status' => 'approved', 'admitted_at' => now(),
    ]);
    $pin = $registration->fresh()->issuePin();

    $firstDeviceToken = 'candidate-first-device';
    $secondDeviceToken = 'candidate-second-device';

    $this->withSession([SingleDeviceSession::SESSION_KEY => $firstDeviceToken])
        ->post(route('candidate.login.store'), ['exam_number' => strtolower($a->application_number), 'pin' => $pin])
        ->assertRedirect(route('candidate.dashboard'));

    expect($registration->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($firstDeviceToken));

    $this->withSession([SingleDeviceSession::SESSION_KEY => $secondDeviceToken])
        ->post(route('candidate.login.store'), ['exam_number' => strtolower($a->application_number), 'pin' => $pin])
        ->assertRedirect(route('candidate.dashboard'));
    expect($registration->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($secondDeviceToken));

    $this->withSession([
        CandidateAuth::SESSION_KEY => $registration->id,
        SingleDeviceSession::SESSION_KEY => $firstDeviceToken,
    ])
        ->get(route('candidate.dashboard'))
        ->assertRedirect(route('candidate.login'));
});

// ---- Several credentials and supporting documents ----

/** The basic profile fields every save needs. */
function profileFields(Applicant $a, array $more = []): array
{
    return ['surname' => 'Okafor', 'first_name' => 'Ada', 'phone' => $a->phone, 'exam_category_id' => ExamCategory::firstOrCreate(['code' => 'NUR'], ['kind' => 'intern_discipline', 'name' => 'Nursing'])->id] + $more;
}

function docRow(string $name = 'degree.pdf', string $label = ''): array
{
    return ['label' => $label, 'file' => UploadedFile::fake()->create($name, 100, 'application/pdf')];
}

it('shows an Add another document button and starts with enough rows for the minimum', function () {
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertOk()
        ->assertSee('Add another document')->assertSee('Upload at least')->assertSee('You still need to upload 2 more documents')
        ->assertSee('documents[__i__][file]', false);
});

it('stores several documents added in one go, each with its own label', function () {
    Storage::fake('local');
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [
        docRow('degree.pdf', 'Degree certificate'), docRow('licence.pdf', 'Professional licence'), docRow('nysc.pdf'),
    ]]))->assertRedirect(route('intern.profile.edit'))->assertSessionHasNoErrors();

    $docs = $a->fresh()->documents;
    expect($docs)->toHaveCount(3)->and($docs->pluck('label')->all())->toBe(['Degree certificate', 'Professional licence', null])
        ->and($docs[2]->displayName())->toBe('nysc.pdf');
    Storage::disk('local')->assertExists($docs->pluck('path')->all());

    // Adding more later keeps the earlier ones
    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [docRow('extra.pdf', 'Extra')]]))->assertSessionHasNoErrors();
    expect($a->fresh()->documents)->toHaveCount(4);
});

it('ignores rows left empty', function () {
    Storage::fake('local');
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [['label' => 'Nothing chosen'], docRow('real.pdf')]]))->assertSessionHasNoErrors();

    expect($a->fresh()->documents)->toHaveCount(1);
});

it('will not submit with fewer documents than the minimum, but will with enough', function () {
    Storage::fake('local');
    $a = applicant(openIntake());
    $fields = profileFields($a, ['passport' => pngFile()]);

    $this->actingAs($a, 'applicant')->put(route('intern.profile.submit'), $fields + ['documents' => [docRow()]])
        ->assertRedirect(route('intern.profile.edit'))->assertSessionHas('error', fn ($e) => str_contains($e, 'at least 2 documents'));
    expect($a->fresh()->status)->toBe('draft')->and($a->fresh()->documents)->toHaveCount(1);

    $this->actingAs($a, 'applicant')->put(route('intern.profile.submit'), profileFields($a, ['documents' => [docRow('second.pdf')]]))->assertRedirect(route('intern.dashboard'));
    expect($a->fresh()->status)->toBe('submitted');
});

it('follows the minimum set in system settings', function () {
    Storage::fake('local');
    app(Settings::class)->save(['intern.min_documents' => 1], null);
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.submit'), profileFields($a, ['passport' => pngFile(), 'documents' => [docRow()]]))->assertRedirect(route('intern.dashboard'));
    expect($a->fresh()->status)->toBe('submitted');

    app(Settings::class)->save(['intern.min_documents' => 4], null);
    $b = applicant(openIntake(['name' => 'Second', 'year' => 2028]));
    $this->actingAs($b, 'applicant')->put(route('intern.profile.submit'), profileFields($b, ['passport' => pngFile(), 'documents' => [docRow(), docRow('b.pdf'), docRow('c.pdf')]]))->assertSessionHas('error');
    expect($b->fresh()->status)->toBe('draft');
});

it('caps the number of documents and keeps nothing when over the cap', function () {
    Storage::fake('local');
    $a = applicant(openIntake());
    $max = Applicant::MAX_DOCUMENTS;

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => collect(range(1, $max))->map(fn ($i) => docRow("d{$i}.pdf"))->all()]))->assertSessionHasNoErrors();
    expect($a->fresh()->documents)->toHaveCount($max);

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [docRow('one-too-many.pdf')]]))->assertSessionHasErrors('documents');
    expect($a->fresh()->documents)->toHaveCount($max);

    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertOk()->assertDontSee('Add another document')->assertSee('reached the limit');
});

it('checks every row: wrong type or too large rejects the whole save', function () {
    Storage::fake('local');
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [
        docRow('good.pdf'), ['label' => 'Huge', 'file' => UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf')],
    ]]))->assertSessionHasErrors('documents.1.file');

    expect($a->fresh()->documents)->toHaveCount(0);
});

it('lets an applicant open and remove only their own documents, and only while editable', function () {
    Storage::fake('local');
    $intake = openIntake();
    $mine = applicant($intake);
    $other = applicant($intake);

    $this->actingAs($mine, 'applicant')->put(route('intern.profile.update'), profileFields($mine, ['documents' => [docRow('mine.pdf', 'Mine')]]));
    $this->actingAs($other, 'applicant')->put(route('intern.profile.update'), profileFields($other, ['documents' => [docRow('theirs.pdf', 'Theirs')]]));
    $mineDoc = $mine->fresh()->documents->first();
    $theirDoc = $other->fresh()->documents->first();

    $this->actingAs($mine, 'applicant')->get(route('intern.documents.file', $mineDoc))->assertOk();
    $this->actingAs($mine, 'applicant')->get(route('intern.documents.file', $theirDoc))->assertNotFound();
    $this->actingAs($mine, 'applicant')->delete(route('intern.documents.destroy', $theirDoc))->assertNotFound();
    expect(ApplicantDocument::count())->toBe(2);

    // The old single-credential route is gone
    $this->actingAs($mine, 'applicant')->get(route('intern.documents.show', 'credential'))->assertNotFound();

    $path = $mineDoc->path;
    $this->actingAs($mine, 'applicant')->delete(route('intern.documents.destroy', $mineDoc))->assertRedirect(route('intern.profile.edit'));
    expect(ApplicantDocument::find($mineDoc->id))->toBeNull();
    Storage::disk('local')->assertMissing($path);

    // Once submitted, nothing can be removed
    $other->forceFill(['status' => 'submitted'])->save();
    $this->actingAs($other, 'applicant')->delete(route('intern.documents.destroy', $theirDoc))->assertForbidden();
    expect(ApplicantDocument::find($theirDoc->id))->not->toBeNull();
});

it('shows the officer every document, and only an officer can open them', function () {
    Storage::fake('local');
    $intake = openIntake();
    $a = applicant($intake);
    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['documents' => [docRow('degree.pdf', 'Degree certificate'), docRow('licence.pdf', 'Practising licence')]]));
    $a->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
    $docs = $a->fresh()->documents;
    $staff = officer();

    $this->actingAs($staff)->get(route('officer.applicants.show', $a))->assertOk()
        ->assertSee('Degree certificate')->assertSee('Practising licence')->assertSee('2 of at least 2');
    $this->actingAs($staff)->get(route('officer.applicants.documents.file', [$a, $docs[0]]))->assertOk();

    // A document that belongs to someone else cannot be fetched through this applicant
    $other = applicant($intake);
    $this->actingAs($other, 'applicant')->put(route('intern.profile.update'), profileFields($other, ['documents' => [docRow('x.pdf')]]));
    $this->actingAs($staff)->get(route('officer.applicants.documents.file', [$a, $other->fresh()->documents->first()]))->assertNotFound();

    auth()->logout();
    $this->get(route('officer.applicants.documents.file', [$a, $docs[0]]))->assertRedirect(route('login'));
});

// ---- Email switched off

it('registers an applicant without trying to email while email is switched off', function () {
    Mail::fake();
    mailEnabled(false);
    openIntake();

    $this->post(route('intern.register.store'), [
        'surname' => 'Okafor', 'first_name' => 'Ada', 'email' => 'ada@example.com', 'phone' => '08012345678',
        'password' => 'Password123', 'password_confirmation' => 'Password123',
    ])->assertRedirect(route('intern.verify'));

    $applicant = Applicant::firstOrFail();
    Mail::assertNothingSent();
    expect($applicant->email_otp_hash)->toBeNull();

    $this->get(route('intern.verify'))->assertOk()
        ->assertSee('exam office will confirm')->assertSee($applicant->application_number)
        ->assertDontSee('Send me a new code');
});

it('does not send a new code while email is switched off', function () {
    Mail::fake();
    mailEnabled(false);
    $a = applicant(openIntake(), ['email_verified_at' => null]);

    $this->actingAs($a, 'applicant')->post(route('intern.verify.resend'))
        ->assertRedirect(route('intern.verify'))->assertSessionHas('status', fn ($s) => str_contains($s, 'exam office'));

    Mail::assertNothingSent();
});

it('lets the exam office mark an email verified while email is off, with a reason that is audited', function () {
    mailEnabled(false);
    $a = applicant(openIntake(), ['email_verified_at' => null]);
    $staff = officer();

    $this->actingAs($staff)->get(route('officer.applicants.show', $a))->assertOk()->assertSee('Mark email verified');

    $this->actingAs($staff)->post(route('officer.applicants.verify-email', $a), ['reason' => ''])->assertSessionHasErrors('reason');
    expect($a->fresh()->hasVerifiedEmail())->toBeFalse();

    $this->actingAs($staff)->post(route('officer.applicants.verify-email', $a), ['reason' => 'Showed the address at the exam office'])
        ->assertRedirect(route('officer.applicants.show', $a))->assertSessionHas('status');

    expect($a->fresh()->hasVerifiedEmail())->toBeTrue();

    $log = AuditLog::where('action', 'intern.email_verified_by_staff')->sole();
    expect($log->actor_id)->toBe($staff->id)
        ->and($log->reason)->toBe('Showed the address at the exam office')
        ->and($log->subject_id)->toBe($a->id);

    $this->actingAs($a->fresh(), 'applicant')->get(route('intern.dashboard'))->assertOk();
});

it('keeps staff verification for super admins and exam officers, and only while email is off', function () {
    mailEnabled(false);
    $a = applicant(openIntake(), ['email_verified_at' => null]);

    $this->actingAs(officer('committee'))->post(route('officer.applicants.verify-email', $a), ['reason' => 'Checked'])->assertForbidden();
    expect($a->fresh()->hasVerifiedEmail())->toBeFalse();

    mailEnabled();
    $this->actingAs(officer())->get(route('officer.applicants.show', $a))->assertOk()->assertDontSee('Mark email verified');
    $this->actingAs(officer())->post(route('officer.applicants.verify-email', $a), ['reason' => 'Checked'])->assertSessionHas('error');
    expect($a->fresh()->hasVerifiedEmail())->toBeFalse();
});

// ---- Where the files are kept (R2 on Render)

/** Point applicant files at a fake R2 bucket, as DOCUMENTS_DISK=r2 does on Render. */
function useR2(): void
{
    config(['filesystems.documents_disk' => 'r2']);
    Storage::fake('r2');
    Storage::fake('local');
}

it('keeps passport photos and documents in R2 when it is chosen, and nothing on the server', function () {
    useR2();
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, [
        'passport' => pngFile(),
        'documents' => [docRow('degree.pdf', 'Degree certificate')],
    ]))->assertRedirect(route('intern.profile.edit'));

    $a->refresh();
    $doc = $a->documents->first();
    Storage::disk('r2')->assertExists([$a->passport_path, $doc->path]);
    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and($doc->size_bytes)->toBe(100 * 1024)
        ->and($a->passport_size_bytes)->toBeGreaterThan(0);

    // Both the applicant and the officer open them through the app, never cached
    $this->actingAs($a, 'applicant')->get(route('intern.documents.file', $doc))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs($a, 'applicant')->get(route('intern.documents.show', 'passport'))->assertOk();
    $this->actingAs(officer())->get(route('officer.applicants.documents.file', [$a, $doc]))->assertOk();

    // Removing a document removes the file from R2 too
    $this->actingAs($a, 'applicant')->delete(route('intern.documents.destroy', $doc));
    Storage::disk('r2')->assertMissing($doc->path);
});

it('replaces the old passport photo in R2 rather than keeping both', function () {
    useR2();
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['passport' => pngFile('one.png')]));
    $first = $a->fresh()->passport_path;
    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['passport' => pngFile('two.png')]));

    Storage::disk('r2')->assertMissing($first);
    expect(Storage::disk('r2')->allFiles())->toHaveCount(1);
});

it('refuses new uploads once the storage limit is reached, keeping nothing', function () {
    useR2();
    app(Settings::class)->save(['intern.document_storage_limit_mb' => 100], null);
    $earlier = applicant(openIntake());
    ApplicantDocument::create(['applicant_id' => $earlier->id, 'original_name' => 'big.pdf', 'path' => 'applicants/x/big.pdf', 'size_bytes' => 100 * 1024 * 1024 - 50 * 1024]);
    $a = applicant(openIntake());

    $this->actingAs($a, 'applicant')->from(route('intern.profile.edit'))
        ->put(route('intern.profile.update'), profileFields($a, ['documents' => [docRow('degree.pdf')]]))
        ->assertSessionHasErrors(['documents' => 'Uploads are paused because document storage is full. Please contact the exam office.']);

    expect($a->fresh()->documents)->toHaveCount(0)
        ->and(Storage::disk('r2')->allFiles())->toBe([]);

    // Saving the rest of the profile without a new file still works
    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), array_merge(profileFields($a), ['surname' => 'Eze']))->assertSessionHasNoErrors();
    expect($a->fresh()->surname)->toBe('Eze');
});

it('shows officers how full document storage is', function () {
    useR2();
    app(Settings::class)->save(['intern.document_storage_limit_mb' => 100], null);
    $a = applicant(openIntake());
    ApplicantDocument::create(['applicant_id' => $a->id, 'original_name' => 'big.pdf', 'path' => 'applicants/x/big.pdf', 'size_bytes' => 95 * 1024 * 1024]);

    $this->actingAs(officer())->get(route('officer.applicants.index'))->assertOk()
        ->assertSee('Document storage used')->assertSee('95 MB of 100 MB')->assertSee('Storage is nearly full');

    ApplicantDocument::first()->update(['size_bytes' => 100 * 1024 * 1024]);
    $this->actingAs(officer())->get(route('officer.applicants.index'))->assertSee('Storage is full, so applicants cannot upload');
});

it('says a file is gone rather than failing when it is no longer stored', function () {
    useR2();
    $a = applicant(openIntake());
    $doc = ApplicantDocument::create(['applicant_id' => $a->id, 'original_name' => 'old.pdf', 'path' => 'applicants/x/wiped.pdf']);

    $this->actingAs(officer())->get(route('officer.applicants.documents.file', [$a, $doc]))
        ->assertNotFound()->assertSee('This file is no longer stored');
});

it('connects to R2 with the S3 driver', function () {
    config(['filesystems.disks.r2.key' => 'key', 'filesystems.disks.r2.secret' => 'secret', 'filesystems.disks.r2.bucket' => 'documents', 'filesystems.disks.r2.endpoint' => 'https://account.r2.cloudflarestorage.com']);

    expect(Storage::disk('r2')->getAdapter())->toBeInstanceOf(AwsS3V3Adapter::class);
});

it('asks the applicant to upload again any file that was lost, and does not count it', function () {
    useR2();
    $a = applicant(openIntake(), ['passport_path' => 'applicants/x/passport-gone.png', 'passport_size_bytes' => 10]);
    Storage::disk('r2')->put('applicants/x/kept.pdf', 'pdf');
    ApplicantDocument::create(['applicant_id' => $a->id, 'label' => 'Degree certificate', 'original_name' => 'kept.pdf', 'path' => 'applicants/x/kept.pdf']);
    ApplicantDocument::create(['applicant_id' => $a->id, 'label' => 'NYSC certificate', 'original_name' => 'nysc.pdf', 'path' => 'applicants/x/gone.pdf']);

    expect($a->fresh()->profileIsComplete())->toBeFalse();

    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertOk()
        ->assertSee('Please upload these files again')->assertSee('Passport photograph')->assertSee('NYSC certificate')
        ->assertSee('You still need to upload 1 more document');

    expect($a->fresh()->passport_path)->toBeNull()
        ->and($a->fresh()->documents->pluck('label')->all())->toBe(['Degree certificate']);

    // The notice stays on a reload, and goes once new files are uploaded
    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertSee('NYSC certificate');
    $this->actingAs($a, 'applicant')->put(route('intern.profile.update'), profileFields($a, ['passport' => pngFile(), 'documents' => [docRow('nysc.pdf', 'NYSC certificate')]]))
        ->assertSessionHasNoErrors();
    $this->actingAs($a, 'applicant')->get(route('intern.profile.edit'))->assertDontSee('Please upload these files again');

    expect($a->fresh()->profileIsComplete())->toBeTrue();
});

it('shows officers which files are lost and fills in the return note', function () {
    useR2();
    $a = submittedApplicant(openIntake(), discipline());
    Storage::disk('r2')->put('applicants/x/doc0.pdf', 'pdf');

    $this->actingAs(officer())->get(route('officer.applicants.show', $a))->assertOk()
        ->assertSee('2 files are no longer stored: Passport photograph, Statement of result.')
        ->assertSee('Return the application for correction')
        ->assertSee('Please upload these files again, as we could not keep them: Passport photograph, Statement of result.')
        ->assertSee('(1 of at least', false);

    Storage::disk('r2')->put('applicants/x/passport.jpg', 'jpg');
    Storage::disk('r2')->put('applicants/x/doc1.pdf', 'pdf');
    $this->actingAs(officer())->get(route('officer.applicants.show', $a))->assertDontSee('no longer stored');
});

it('lets an officer download all of an applicant\'s stored files as one ZIP, and audits it', function () {
    useR2();
    $a = submittedApplicant(openIntake(), discipline());
    Storage::disk('r2')->put('applicants/x/passport.jpg', 'photo');
    Storage::disk('r2')->put('applicants/x/doc0.pdf', 'degree');
    ApplicantDocument::create(['applicant_id' => $a->id, 'label' => 'Licence / 2026: copy', 'original_name' => 'lic.pdf', 'path' => 'applicants/x/lic.pdf']);
    Storage::disk('r2')->put('applicants/x/lic.pdf', 'licence');

    $response = $this->actingAs(officer())->get(route('officer.applicants.download', $a))->assertOk()
        ->assertDownload(str_replace('/', '-', $a->application_number).' documents.zip');

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();

    expect($names)->toBe(['00 Passport photograph.jpg', '01 Degree certificate.pdf', '02 Licence 2026 copy.pdf'])
        ->and($zip->getFromName('02 Licence 2026 copy.pdf'))->toBe('licence');
    $zip->close();

    expect(AuditLog::where('action', 'officer.applicants.documents_downloaded')->where('subject_label', $a->application_number)->exists())->toBeTrue();
});

it('says so when none of the applicant\'s files are stored, instead of an empty ZIP', function () {
    useR2();
    $a = submittedApplicant(openIntake(), discipline());

    $this->actingAs(officer())->get(route('officer.applicants.download', $a))
        ->assertRedirect(route('officer.applicants.show', $a))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'nothing to download'));
});

it('keeps applicants out of the officer ZIP download', function () {
    $a = submittedApplicant(openIntake(), discipline());

    $this->actingAs($a, 'applicant')->get(route('officer.applicants.download', $a))->assertRedirect();
});
