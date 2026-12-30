<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptSoundClip;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\DocumentStorage;
use App\Support\SoundClips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/* Short sound clips, kept only when there is talking or noise, during exams that ask for them. A single-organisation install has every add-on. */

beforeEach(function () {
    Storage::fake(DocumentStorage::name());
});

/** A candidate part-way through an exam that keeps sound clips (or not). @return array{registration: ExamRegistration, attempt: Attempt, sitting: ExamSession} */
function listenedTo(bool $keepsClips = true): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'sound_clips' => $keepsClips]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now()->subMinutes(10)]);

    return compact('registration', 'attempt', 'sitting');
}

function sendClip(ExamRegistration $registration, ?UploadedFile $clip = null, int $seconds = 15)
{
    return test()->withSession([CandidateAuth::SESSION_KEY => $registration->id])
        ->post(route('candidate.exam.sound'), ['clip' => $clip ?? UploadedFile::fake()->create('clip.webm', 45, 'audio/webm'), 'seconds' => $seconds, 'loudness' => 62], ['Accept' => 'application/json']);
}

function soundStaff(string $role): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('keeps the clips the exam page sends, spaced out and up to a limit', function () {
    ['registration' => $registration, 'attempt' => $attempt] = listenedTo();

    sendClip($registration)->assertOk()->assertJson(['kept' => true]);
    sendClip($registration)->assertOk()->assertJson(['kept' => false]);

    $clip = AttemptSoundClip::sole();
    expect($clip)->seconds->toBe(15)->loudness->toBe(62)
        ->and($attempt->fresh()->microphone)->toBe('working');
    Storage::disk(DocumentStorage::name())->assertExists($clip->path);

    // Never more than the most for one candidate
    foreach (range(2, SoundClips::MOST_PER_ATTEMPT + 1) as $n) {
        $this->travel(SoundClips::FEWEST_SECONDS_APART + 1)->seconds();
        sendClip($registration);
    }
    expect(AttemptSoundClip::count())->toBe(SoundClips::MOST_PER_ATTEMPT);

    // Only sound files, and small ones
    $this->travel(SoundClips::FEWEST_SECONDS_APART + 1)->seconds();
    sendClip($registration, UploadedFile::fake()->create('clip.webm', 10, 'text/plain'))->assertUnprocessable();
    sendClip($registration, UploadedFile::fake()->create('clip.webm', SoundClips::MAX_KB + 50, 'audio/webm'))->assertUnprocessable();
});

it('keeps no clips on an exam that does not ask for them', function () {
    sendClip(listenedTo(keepsClips: false)['registration'])->assertNotFound();
    expect(AttemptSoundClip::count())->toBe(0);
});

it('tells the candidate in the rules, and lets them write on without a microphone', function () {
    ['registration' => $registration, 'attempt' => $attempt] = listenedTo();

    $this->withSession([CandidateAuth::SESSION_KEY => $registration->id])->get(route('candidate.dashboard'))
        ->assertOk()->assertSee('data-microphone-rule', false)->assertSee('Nothing is recorded while it is quiet');

    $this->withSession([CandidateAuth::SESSION_KEY => $registration->id])->postJson(route('candidate.exam.event'), ['type' => 'microphone_missing'])->assertOk();

    expect($attempt->fresh()->microphone)->toBe('missing')
        ->and(AttemptEvent::where('attempt_id', $attempt->id)->pluck('event_type')->all())->toBe(['microphone_missing']);
});

it('flags noise in the live view and plays the clips to exam officers', function () {
    ['registration' => $registration, 'attempt' => $attempt, 'sitting' => $sitting] = listenedTo();
    sendClip($registration)->assertOk();
    $clip = AttemptSoundClip::sole();

    $invigilator = soundStaff('invigilator');
    $this->actingAs($invigilator)->get(route('invigilator.sittings.live.board', $sitting))->assertOk()
        ->assertSee('data-noise', false)->assertSee('1 sound clip');
    $this->actingAs($invigilator)->get(route('invigilator.sound-clip', $clip))->assertOk();

    // A while later the flag goes, the count stays
    $this->travel(SoundClips::RECENT_SECONDS + 1)->seconds();
    $this->actingAs($invigilator)->get(route('invigilator.sittings.live.board', $sitting))->assertOk()
        ->assertDontSee('data-noise', false)->assertSee('1 sound clip');

    $this->actingAs(soundStaff('exam_officer'))->get(route('results.attempts.show', $attempt))->assertOk()
        ->assertSee('data-sound-clips', false)->assertSee(route('invigilator.sound-clip', $clip), false);

    $this->actingAs(soundStaff('question_author'))->get(route('invigilator.sound-clip', $clip))->assertForbidden();
});

it('deletes clips once they are 90 days old', function () {
    ['attempt' => $attempt] = listenedTo();
    $disk = Storage::disk(DocumentStorage::name());
    $clip = fn (int $daysAgo) => tap($attempt->soundClips()->create(['path' => "sound-clips/{$attempt->id}/{$daysAgo}.webm", 'mime' => 'audio/webm', 'size_bytes' => 10, 'seconds' => 15, 'loudness' => 50, 'taken_at' => now()->subDays($daysAgo)]),
        fn ($kept) => $disk->put($kept->path, 'webm'));
    $old = $clip(SoundClips::KEEP_DAYS + 1);
    $clip(SoundClips::KEEP_DAYS - 1);

    $this->artisan('exams:delete-snapshots')->expectsOutputToContain('1 sound clip deleted.')->assertSuccessful();

    expect(AttemptSoundClip::count())->toBe(1)->and(AttemptSoundClip::find($old->id))->toBeNull();
    $disk->assertMissing($old->path);
});

it('switches sound clips on and off from the page of an exam already approved', function () {
    ['registration' => $registration] = listenedTo(keepsClips: false);
    $exam = $registration->exam;
    $exam->update(['status' => 'approved']);
    $officer = soundStaff('exam_officer');

    $this->actingAs($officer)->get(route('officer.exams.show', $exam))->assertOk()->assertSee('data-sound-switch', false);

    $this->actingAs($officer)->post(route('officer.exams.sound', $exam), ['sound_clips' => 1])->assertSessionHas('status');
    expect($exam->fresh()->sound_clips)->toBeTrue();
    sendClip($registration)->assertOk()->assertJson(['kept' => true]);

    $this->actingAs($officer)->post(route('officer.exams.sound', $exam), ['sound_clips' => 0])->assertSessionHas('status');
    expect($exam->fresh()->sound_clips)->toBeFalse();

    // And on the form of an exam still in draft
    $exam->update(['status' => 'draft']);
    $this->actingAs($officer)->get(route('officer.exams.edit', $exam))->assertOk()->assertSee('Keep sound clips')
        ->assertSeeText('Candidates with no microphone still write.')->assertDontSee('&lt;?php', false);
});
