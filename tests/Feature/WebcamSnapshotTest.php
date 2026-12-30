<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptSnapshot;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\DocumentStorage;
use App\Support\Snapshots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/* Webcam photos of candidates during exams that ask for them. A single-organisation install has every add-on. */

beforeEach(function () {
    Storage::fake(DocumentStorage::name());
});

/** A candidate part-way through an exam that takes photos (or not). @return array{registration: ExamRegistration, attempt: Attempt, sitting: ExamSession} */
function photographed(bool $takesPhotos = true): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'webcam_snapshots' => $takesPhotos]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now()->subMinutes(10)]);

    return compact('registration', 'attempt', 'sitting');
}

function sendPhoto(ExamRegistration $registration, string $reason = 'start', ?UploadedFile $photo = null)
{
    return test()->withSession([CandidateAuth::SESSION_KEY => $registration->id])
        ->post(route('candidate.exam.snapshot'), ['photo' => $photo ?? UploadedFile::fake()->image('photo.jpg', 320, 240), 'reason' => $reason], ['Accept' => 'application/json']);
}

function photoStaff(string $role): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('keeps the photos the exam page sends, but not ones only moments apart', function () {
    ['registration' => $registration, 'attempt' => $attempt] = photographed();

    sendPhoto($registration)->assertOk()->assertJson(['kept' => true]);
    sendPhoto($registration, 'interval')->assertOk()->assertJson(['kept' => false]);

    $this->travel(Snapshots::FEWEST_SECONDS_APART + 1)->seconds();
    sendPhoto($registration, 'return')->assertOk()->assertJson(['kept' => true]);

    $photos = AttemptSnapshot::where('attempt_id', $attempt->id)->orderBy('id')->get();
    expect($photos->pluck('reason')->all())->toBe(['start', 'return'])
        ->and($attempt->fresh()->camera)->toBe('working');
    Storage::disk(DocumentStorage::name())->assertExists($photos->pluck('path')->all());

    // Only small JPEGs, for a reason the page gives
    sendPhoto($registration, 'whenever')->assertUnprocessable();
    sendPhoto($registration, 'interval', UploadedFile::fake()->create('photo.jpg', Snapshots::MAX_KB + 50, 'image/jpeg'))->assertUnprocessable();
});

it('takes no photos on an exam that does not ask for them', function () {
    ['registration' => $registration] = photographed(takesPhotos: false);

    sendPhoto($registration)->assertNotFound();
    expect(AttemptSnapshot::count())->toBe(0);
});

it('tells the candidate in the rules, and lets them write on without a camera', function () {
    ['registration' => $registration, 'attempt' => $attempt] = photographed();

    $this->withSession([CandidateAuth::SESSION_KEY => $registration->id])->get(route('candidate.dashboard'))
        ->assertOk()->assertSee('data-camera-rule', false)->assertSee('kept for 90 days');

    $refuse = fn () => $this->withSession([CandidateAuth::SESSION_KEY => $registration->id])->postJson(route('candidate.exam.event'), ['type' => 'camera_refused'])->assertOk();
    $refuse();
    $refuse();

    expect($attempt->fresh()->camera)->toBe('refused')
        ->and(AttemptEvent::where('attempt_id', $attempt->id)->pluck('event_type')->all())->toBe(['camera_refused']);
});

it('shows the photos to invigilators in the live view and to exam officers on the results', function () {
    ['registration' => $registration, 'attempt' => $attempt, 'sitting' => $sitting] = photographed();
    sendPhoto($registration)->assertOk();
    $photo = AttemptSnapshot::sole();

    $invigilator = photoStaff('invigilator');
    $this->actingAs($invigilator)->get(route('invigilator.sittings.live.board', $sitting))->assertOk()
        ->assertSee(route('invigilator.snapshot', $photo), false);
    $this->actingAs($invigilator)->get(route('invigilator.snapshot', $photo))->assertOk();

    $this->actingAs(photoStaff('exam_officer'))->get(route('results.attempts.show', $attempt))->assertOk()
        ->assertSee('data-photos', false)->assertSee(route('invigilator.snapshot', $photo), false);

    // Nobody else
    $this->actingAs(photoStaff('question_author'))->get(route('invigilator.snapshot', $photo))->assertForbidden();
});

it('shows a candidate with no camera in the live view', function () {
    ['attempt' => $attempt, 'sitting' => $sitting] = photographed();
    $attempt->forceFill(['camera' => 'missing'])->save();

    $this->actingAs(photoStaff('invigilator'))->get(route('invigilator.sittings.live.board', $sitting))->assertOk()
        ->assertSee('data-camera-off', false)->assertSee('No camera');
});

it('deletes photos once they are 90 days old', function () {
    ['attempt' => $attempt] = photographed();
    $disk = Storage::disk(DocumentStorage::name());
    $photo = fn (int $daysAgo) => tap($attempt->snapshots()->create(['path' => "snapshots/{$attempt->id}/{$daysAgo}.jpg", 'reason' => 'interval', 'size_bytes' => 10, 'taken_at' => now()->subDays($daysAgo)]),
        fn ($snapshot) => $disk->put($snapshot->path, 'jpeg'));
    $old = $photo(Snapshots::KEEP_DAYS + 1);
    $photo(Snapshots::KEEP_DAYS - 1);

    $this->artisan('exams:delete-snapshots')->expectsOutputToContain('1 photo deleted.')->assertSuccessful();

    expect(AttemptSnapshot::where('attempt_id', $attempt->id)->count())->toBe(1)
        ->and(AttemptSnapshot::find($old->id))->toBeNull();
    $disk->assertMissing($old->path);
});

it('lets the exam officer switch photos on for an exam', function () {
    $exam = photographed(takesPhotos: false)['registration']->exam;

    $this->actingAs(photoStaff('exam_officer'))->get(route('officer.exams.edit', $exam))->assertOk()->assertSee('Take webcam photos')
        ->assertSeeText('Candidates with no camera still write.')->assertDontSee('&lt;?php', false);
});

it('switches photos on and off from the page of an exam already approved', function () {
    ['registration' => $registration] = photographed(takesPhotos: false);
    $exam = $registration->exam;
    $exam->update(['status' => 'approved']);
    $officer = photoStaff('exam_officer');

    $this->actingAs($officer)->get(route('officer.exams.show', $exam))->assertOk()->assertSee('data-webcam-switch', false)->assertSee('Switch on');

    $this->actingAs($officer)->post(route('officer.exams.webcam', $exam), ['webcam_snapshots' => 1])
        ->assertRedirect(route('officer.exams.show', $exam))->assertSessionHas('status', fn ($m) => str_starts_with($m, 'Webcam photos are on.'));
    expect($exam->fresh()->webcam_snapshots)->toBeTrue();
    sendPhoto($registration)->assertOk()->assertJson(['kept' => true]);

    $this->actingAs($officer)->post(route('officer.exams.webcam', $exam), ['webcam_snapshots' => 0])->assertSessionHas('status');
    expect($exam->fresh()->webcam_snapshots)->toBeFalse();
    sendPhoto($registration)->assertNotFound();

    // Only exam officers and super admins
    $this->actingAs(photoStaff('invigilator'))->post(route('officer.exams.webcam', $exam), ['webcam_snapshots' => 1])->assertForbidden();
});
