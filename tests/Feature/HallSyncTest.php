<?php

use App\Models\Applicant;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\HallTransfer;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Support\DatabaseBackup;
use App\Support\DocumentStorage;
use App\Support\HallPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(DocumentStorage::name());
});

afterEach(function () {
    @unlink(storage_path('app/'.HallPackage::STATE_FILE));
});

function hallStaff(string $role, string $name = 'Staff'): User
{
    $user = User::factory()->create(['name' => $name]);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/**
 * An approved exam with one frozen sitting, a picture question written by an author, and two seated
 * candidates (one from a list, one applicant).
 *
 * @return array{exam: Exam, sitting: ExamSession, question: Question, staff: StaffCandidate, applicant: Applicant, registration: ExamRegistration, author: User}
 */
function hallReadyExam(): array
{
    $author = hallStaff('question_author', 'Emeka Author');
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Level 8', 'code' => 'GL08']);
    $topic = Topic::create(['name' => 'Basic Science']);
    Storage::disk(DocumentStorage::name())->put('question-images/chart.png', 'chart-bytes');

    $question = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Which month was wettest?', 'status' => 'approved', 'image_path' => 'question-images/chart.png', 'created_by' => $author->id]);
    QuestionOption::create(['question_id' => $question->id, 'body' => 'June', 'is_correct' => true, 'position' => 1]);
    QuestionOption::create(['question_id' => $question->id, 'body' => 'March', 'is_correct' => false, 'position' => 2]);
    Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Not on the paper', 'status' => 'approved']);

    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Level 8 Promotion Exam', 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'status' => 'approved', 'allowed_networks' => ['10.0.0.0/8'], 'created_by' => $author->id]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'Science', 'question_count' => 1, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Morning', 'capacity' => 10, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now(), 'frozen_at' => now()]);
    ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => 1, 'marks' => 1, 'seconds_allowed' => 60]);

    $staff = StaffCandidate::create(['file_number' => 'ATA/1', 'surname' => 'Adebayo', 'first_name' => 'Kemi']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $staff->id, 'seat_number' => '1', 'status' => 'registered']);
    $applicant = Applicant::create(['exam_category_id' => $category->id, 'application_number' => 'APP-1', 'surname' => 'Bello', 'first_name' => 'Tunde', 'email' => 'tunde@example.test', 'phone' => '0800', 'password' => 'secret-password', 'email_otp_hash' => 'otp']);
    ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'applicant', 'candidate_id' => $applicant->id, 'seat_number' => '2', 'status' => 'registered']);

    return compact('exam', 'sitting', 'question', 'staff', 'applicant', 'registration', 'author');
}

it('sends a ready exam to the hall, locking it here and showing its hall key', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();

    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam))->assertRedirect(route('officer.exams.show', $exam));

    $transfer = $exam->openHallTransfer();
    expect($exam->isInHall())->toBeTrue()
        ->and($transfer->hall_key)->toMatch('/^([A-Z0-9]{4}-){4}[A-Z0-9]{4}$/')
        ->and(DB::table('hall_transfers')->value('hall_key'))->not->toContain($transfer->hall_key);

    $this->actingAs($officer)->get(route('officer.exams.show', $exam))->assertOk()->assertSee('At the exam hall')->assertSee($transfer->hall_key);
});

it('will not send an exam that is not ready', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam, 'sitting' => $sitting] = hallReadyExam();
    $sitting->paper->update(['frozen_at' => null]);

    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam))->assertSessionHas('error', fn ($m) => str_contains($m, 'Every sitting needs a frozen paper.'));

    expect($exam->isInHall())->toBeFalse();
});

it('changes nothing about an exam at the hall, and keeps its candidates from signing in here', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam, 'sitting' => $sitting, 'registration' => $registration] = hallReadyExam();
    $exam->hallTransfers()->create(['package_id' => (string) Str::uuid(), 'hall_key' => HallTransfer::newKey(), 'sent_at' => now()]);

    $this->actingAs($officer)->post(route('officer.exams.sittings.store', $exam), ['name' => 'Extra', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'capacity' => 5])
        ->assertSessionHas('error', 'This exam is at the exam hall, so it cannot be changed here until its results come back.');
    $this->actingAs($officer)->post(route('invigilator.check-in', $registration))->assertSessionHas('error');
    $this->actingAs($officer)->get(route('officer.exams.sittings.index', $exam))->assertOk();

    expect($exam->sessions()->count())->toBe(1)->and($registration->fresh()->status)->toBe('registered');

    // A candidate admitted before it was sent still cannot sit it here
    $registration->update(['status' => 'admitted', 'admitted_at' => now()]);
    $sitting->update(['starts_at' => now()->subMinutes(5)]);
    $pin = $registration->issuePin();
    auth()->logout();
    $this->post(route('candidate.login.store'), ['exam_number' => 'ATA/1', 'pin' => $pin])
        ->assertSessionHasErrors(['exam_number' => 'This exam is taking place at the exam hall. Please sign in on a computer in the hall.']);
});

it('packs the exam for the hall and loads it there with the same ids and only what it needs', function () {
    $officer = hallStaff('exam_officer', 'Bisi Officer');
    $invigilator = hallStaff('invigilator', 'Musa Invigilator');
    $retired = hallStaff('exam_officer', 'Old Officer');
    $retired->forceFill(['is_active' => false])->save();
    $ready = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $ready['exam']));
    $transfer = $ready['exam']->openHallTransfer();

    $response = $this->actingAs($officer)->get(route('officer.exams.hall.export', $ready['exam']))->assertOk();
    $file = tempnam(sys_get_temp_dir(), 'hall-');
    copy($response->baseResponse->getFile()->getPathname(), $file);
    expect($response->headers->get('content-disposition'))->toContain('.examhall');

    // On the hall computer: an empty database of its own
    Storage::fake(DocumentStorage::name());
    $loaded = HallPackage::load($file, strtolower(str_replace('-', ' ', $transfer->hall_key)));
    @unlink($file);

    expect($loaded['exam_title'])->toBe('Level 8 Promotion Exam')
        ->and(Exam::sole()->id)->toBe($ready['exam']->id)
        ->and(Exam::sole()->allowed_networks)->toBeNull()
        ->and(ExamSession::sole()->id)->toBe($ready['sitting']->id)
        ->and(ExamRegistration::count())->toBe(2)
        ->and(Question::pluck('stem')->all())->toBe(['Which month was wettest?'])
        ->and(Question::sole()->created_by)->toBeNull()
        ->and(QuestionOption::count())->toBe(2)
        ->and(User::orderBy('name')->pluck('name')->all())->toBe(['Bisi Officer', 'Musa Invigilator'])
        ->and(User::where('name', 'Musa Invigilator')->value('password'))->toBe($invigilator->password)
        ->and(DB::table('applicants')->value('password'))->toBeNull()
        ->and(DB::table('applicants')->value('email_otp_hash'))->toBeNull()
        ->and(HallTransfer::count())->toBe(0)
        ->and(HallPackage::state())->toMatchArray(['package_id' => $transfer->package_id, 'exam_title' => 'Level 8 Promotion Exam']);

    Storage::disk(DocumentStorage::name())->assertExists('question-images/chart.png');
    expect(Storage::disk(DocumentStorage::name())->get('question-images/chart.png'))->toBe('chart-bytes');
});

it('refuses a wrong hall key or a backup, and changes nothing', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));
    $package = HallPackage::export($exam->openHallTransfer());

    expect(fn () => HallPackage::load($package['path'], 'AAAA-AAAA-AAAA-AAAA-AAAA'))->toThrow(RuntimeException::class, 'Wrong hall key, or the package file is damaged.');
    expect(Exam::count())->toBe(1)->and(HallTransfer::count())->toBe(1);

    $backup = DatabaseBackup::create(str_repeat('b', 16));
    expect(fn () => HallPackage::load($backup['path'], $exam->openHallTransfer()->hall_key))->toThrow(RuntimeException::class, 'This is not an exam-hall package.');
    expect(fn () => iterator_to_array(DatabaseBackup::lines($package['path'], str_repeat('b', 16))))->toThrow(RuntimeException::class, 'This is not a backup of this app.');

    @unlink($package['path']);
    @unlink($backup['path']);
});

it('only loads packages on a hall computer, and keeps answers that have not been taken back', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));
    $transfer = $exam->openHallTransfer();
    $package = HallPackage::export($transfer);

    config(['filesystems.documents_disk' => 'r2']);
    expect(fn () => HallPackage::load($package['path'], $transfer->hall_key))->toThrow(RuntimeException::class, 'Load hall packages on the exam-hall computer, not on the online site.');
    config(['filesystems.documents_disk' => 'local']);

    DB::table('attempts')->insert(['exam_registration_id' => ExamRegistration::first()->id, 'exam_paper_id' => ExamPaper::first()->id, 'status' => 'in_progress', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('exams:hall-load', ['file' => $package['path'], '--key' => $transfer->hall_key])
        ->expectsOutputToContain('Take the results back to the online site first.')
        ->assertFailed();

    $this->artisan('exams:hall-load', ['file' => $package['path'], '--key' => $transfer->hall_key, '--force' => true])
        ->expectsOutputToContain('Loaded Level 8 Promotion Exam')
        ->assertSuccessful();
    expect(DB::table('attempts')->count())->toBe(0);

    @unlink($package['path']);
});

it('refuses a package from a newer ExamSphere, whose extra columns would be lost, and changes nothing', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));
    $transfer = $exam->openHallTransfer();
    $package = HallPackage::export($transfer);
    $exam->update(['title' => 'Already on this computer']);
    DB::table('migrations')->orderByDesc('id')->limit(1)->delete();

    $this->artisan('exams:hall-load', ['file' => $package['path'], '--key' => $transfer->hall_key])
        ->expectsOutputToContain('This package comes from a newer version of ExamSphere')
        ->assertFailed();

    expect(Exam::sole()->title)->toBe('Already on this computer')
        ->and(HallPackage::state())->toBeNull();
    @unlink($package['path']);
});

it('tells the exam hall window what the computer holds, before and after loading and as candidates write', function () {
    $status = function (): array {
        Artisan::call('exams:hall-status');

        return json_decode(trim(Artisan::output()), true);
    };
    expect($status())->toMatchArray(['exam' => null, 'candidates' => 0, 'sittings' => [], 'unsaved' => false, 'saved_at' => null]);

    $officer = hallStaff('exam_officer');
    ['exam' => $exam, 'sitting' => $sitting] = hallReadyExam();
    $sitting->update(['starts_at' => '2027-01-12 09:00:00', 'ends_at' => '2027-01-12 11:30:00']);
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));
    $transfer = $exam->openHallTransfer();
    config(['app.timezone' => 'Africa/Lagos']);
    $package = HallPackage::export($transfer);

    // The window passes the hall key in the environment, where other programs cannot read it off the command line
    putenv('HALL_KEY='.$transfer->hall_key);
    try {
        $this->artisan('exams:hall-load', ['file' => $package['path']])->assertSuccessful();
    } finally {
        putenv('HALL_KEY');
        @unlink($package['path']);
    }

    expect($status())->toMatchArray([
        'exam' => 'Level 8 Promotion Exam', 'timezone' => 'Africa/Lagos', 'candidates' => 2, 'writing' => 0, 'finished' => 0, 'waiting' => 2,
        'sittings' => ['Morning, Tue 12 Jan, 9:00 AM to 11:30 AM'], 'unsaved' => false,
    ]);

    [$first, $second] = ExamRegistration::orderBy('id')->pluck('id')->all();
    $attempt = fn (int $registration, string $state) => ['exam_registration_id' => $registration, 'exam_paper_id' => ExamPaper::first()->id, 'status' => $state, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    DB::table('attempts')->insert([$attempt($first, 'in_progress'), $attempt($second, 'submitted')]);

    expect($status())->toMatchArray(['writing' => 1, 'finished' => 1, 'waiting' => 0, 'unsaved' => true]);
});

it('links to the setup program from an exam at the hall once its address is set', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));

    $this->get(route('officer.exams.show', $exam))->assertOk()->assertDontSee('Download the setup program');

    config(['app.hall_setup_url' => 'https://files.example.test/ExamSphere-Exam-Hall-Setup.exe']);
    $this->get(route('officer.exams.show', $exam))->assertOk()->assertSee('https://files.example.test/ExamSphere-Exam-Hall-Setup.exe');
});

/**
 * Send the exam to the hall, then play the hall's part on this same database: load the package, sit
 * the exam (one candidate from the list, one late addition, the applicant absent) and save the
 * results file. The online data is then put back as it was, ready for the results to come home.
 *
 * @return array{officer: User, exam: Exam, file: string, registration: ExamRegistration}
 */
function hallTripWithResults(): array
{
    $officer = hallStaff('exam_officer', 'Bisi Officer');
    $ready = hallReadyExam();
    test()->actingAs($officer)->post(route('officer.exams.hall.send', $ready['exam']));
    $transfer = $ready['exam']->openHallTransfer();
    $package = HallPackage::export($transfer);
    $online = DatabaseBackup::create(str_repeat('o', 16));

    // ---- In the hall ----
    HallPackage::load($package['path'], $transfer->hall_key);
    $sectionId = DB::table('exam_sections')->value('id');
    $paperQuestion = DB::table('exam_paper_questions')->first();
    $right = DB::table('question_options')->where('is_correct', true)->value('id');
    $applicantRegistration = DB::table('exam_registrations')->where('candidate_type', 'applicant')->value('id');

    DB::table('exam_registrations')->where('id', $ready['registration']->id)->update(['status' => 'completed', 'checked_in_at' => now(), 'checked_in_by' => $officer->id, 'admitted_at' => now()]);
    DB::table('exam_registrations')->where('id', $applicantRegistration)->update(['status' => 'absent']);
    $late = StaffCandidate::create(['file_number' => 'ATA/9', 'surname' => 'Late', 'first_name' => 'Comer']);
    DB::table('exam_registrations')->insert(['id' => 700, 'exam_id' => $ready['exam']->id, 'exam_session_id' => $ready['sitting']->id, 'candidate_type' => 'staff', 'candidate_id' => $late->id, 'seat_number' => '9', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('exam_sessions')->update(['paused_seconds' => 120]);

    // High ids on purpose: they must not survive the trip home
    foreach ([[500, 900, $ready['registration']->id, true], [501, 901, 700, false]] as [$attemptId, $resultId, $registrationId, $correct]) {
        DB::table('attempts')->insert(['id' => $attemptId, 'exam_registration_id' => $registrationId, 'exam_paper_id' => $paperQuestion->exam_paper_id, 'status' => 'submitted', 'started_at' => now()->subHour(), 'submitted_at' => now(), 'session_token_hash' => 'hall-only', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('attempt_questions')->insert(['attempt_id' => $attemptId, 'exam_paper_question_id' => $paperQuestion->id, 'exam_section_id' => $sectionId, 'position' => 1, 'option_order' => '[]', 'seconds_allowed' => 60, 'selected_option_ids' => json_encode([$correct ? $right : 0]), 'status' => 'answered', 'is_correct' => $correct, 'marks_awarded' => $correct ? 1 : 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('attempt_events')->insert(['attempt_id' => $attemptId, 'event_type' => 'submitted', 'recorded_by' => $officer->id, 'created_at' => now()]);
        DB::table('results')->insert(['id' => $resultId, 'attempt_id' => $attemptId, 'exam_registration_id' => $registrationId, 'exam_id' => $ready['exam']->id, 'total_marks' => $correct ? 1 : 0, 'max_marks' => 1, 'percentage' => $correct ? 100 : 0, 'passed' => $correct, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('section_results')->insert(['result_id' => $resultId, 'exam_section_id' => $sectionId, 'marks' => $correct ? 1 : 0, 'max_marks' => 1, 'correct_count' => $correct ? 1 : 0, 'wrong_count' => $correct ? 0 : 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('registration_logs')->insert(['exam_id' => $ready['exam']->id, 'exam_registration_id' => 700, 'action' => 'candidate_added', 'detail' => 'Late Comer', 'user_id' => $officer->id, 'created_at' => now()]);
    DB::table('audit_logs')->insert(['actor_id' => $officer->id, 'actor_name' => 'Bisi Officer', 'category' => 'candidates', 'action' => 'invigilator.check-in', 'summary' => 'Checked in Kemi Adebayo', 'exam_id' => $ready['exam']->id, 'created_at' => now()]);

    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hall-results-'.Str::random(8);
    mkdir($folder);
    test()->artisan('exams:hall-results', ['--path' => $folder])->assertSuccessful();
    expect(HallPackage::hasAnswersNotTakenBack())->toBeFalse();
    $file = glob($folder.DIRECTORY_SEPARATOR.'*.examresults')[0];

    // ---- Back online ----
    DatabaseBackup::restore($online['path'], str_repeat('o', 16));
    @unlink($online['path']);
    @unlink($package['path']);

    return ['officer' => $officer, 'exam' => $ready['exam']->fresh(), 'file' => $file, 'registration' => $ready['registration']];
}

function uploadHallResults(User $officer, Exam $exam, string $file)
{
    return test()->actingAs($officer)->post(route('officer.exams.hall.import', $exam), [
        'results' => new UploadedFile($file, basename($file), null, null, true),
    ]);
}

it('brings the results home from the hall, linked up, ranked and unlocked', function () {
    ['officer' => $officer, 'exam' => $exam, 'file' => $file, 'registration' => $registration] = hallTripWithResults();

    uploadHallResults($officer, $exam, $file)
        ->assertRedirect(route('officer.exams.show', $exam))
        ->assertSessionHas('status', fn ($m) => str_contains($m, '2 result(s) from 2 attempt(s)') && str_contains($m, '1 candidate(s) added in the hall'));

    $kemi = Result::where('exam_registration_id', $registration->id)->sole();
    $late = ExamRegistration::where('candidate_type', 'staff')->where('candidate_id', StaffCandidate::where('file_number', 'ATA/9')->value('id'))->sole();

    expect($exam->isInHall())->toBeFalse()
        ->and($exam->hallTransfers()->sole()->returned_by)->toBe($officer->id)
        ->and(DB::table('attempts')->whereIn('id', [500, 501])->exists())->toBeFalse()
        ->and(DB::table('attempts')->whereNotNull('session_token_hash')->exists())->toBeFalse()
        ->and($kemi->attempt->exam_registration_id)->toBe($registration->id)
        ->and($kemi->rank_position)->toBe(1)
        ->and($kemi->sections()->sole()->marks)->toEqual(1)
        ->and(DB::table('attempt_questions')->where('attempt_id', $kemi->attempt_id)->value('is_correct'))->toBeTruthy()
        ->and(DB::table('attempt_events')->where('attempt_id', $kemi->attempt_id)->value('event_type'))->toBe('submitted')
        ->and($registration->fresh()->status)->toBe('completed')
        ->and($registration->fresh()->checked_in_by)->toBe($officer->id)
        ->and(ExamRegistration::where('candidate_type', 'applicant')->value('status'))->toBe('absent')
        ->and($late->exam_id)->toBe($exam->id)
        ->and(Result::where('exam_registration_id', $late->id)->value('rank_position'))->toBe(2)
        ->and(DB::table('registration_logs')->where('action', 'candidate_added')->value('exam_registration_id'))->toBe($late->id)
        ->and(DB::table('audit_logs')->where('summary', 'In the exam hall: Checked in Kemi Adebayo')->exists())->toBeTrue()
        ->and(ExamSession::sole()->paused_seconds)->toBe(120);

    // A second upload of the same file finds the exam no longer at the hall
    uploadHallResults($officer, $exam, $file)->assertSessionHas('error', 'This exam is not at an exam hall.');
    expect(DB::table('attempts')->count())->toBe(2);

    @unlink($file);
});

it('refuses results from a different trip to the hall, and changes nothing', function () {
    ['officer' => $officer, 'exam' => $exam, 'file' => $file] = hallTripWithResults();
    $exam->openHallTransfer()->update(['package_id' => (string) Str::uuid()]);

    uploadHallResults($officer, $exam, $file)->assertSessionHas('error', 'These results are from a different trip to the exam hall, so they were not added.');

    expect($exam->isInHall())->toBeTrue()
        ->and(DB::table('attempts')->count())->toBe(0)
        ->and(StaffCandidate::where('file_number', 'ATA/9')->exists())->toBeFalse();

    @unlink($file);
});

it('waits for candidates still writing before saving the hall results', function () {
    $officer = hallStaff('exam_officer');
    $ready = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $ready['exam']));
    $transfer = $ready['exam']->openHallTransfer();
    $package = HallPackage::export($transfer);
    HallPackage::load($package['path'], $transfer->hall_key);
    @unlink($package['path']);

    DB::table('exam_sessions')->update(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    DB::table('attempts')->insert(['exam_registration_id' => $ready['registration']->id, 'exam_paper_id' => ExamPaper::value('id'), 'status' => 'in_progress', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('exams:hall-results', ['--path' => sys_get_temp_dir()])
        ->expectsOutputToContain('1 candidate(s) are still writing.')
        ->assertFailed();
});

it('shows a banner on the exam pages while it is at the hall', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam, 'sitting' => $sitting] = hallReadyExam();

    $this->actingAs($officer)->get(route('officer.exams.candidates.index', $exam))->assertOk()->assertDontSee('This exam is at the exam hall.');

    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));

    foreach ([route('officer.exams.sittings.index', $exam), route('officer.exams.candidates.index', $exam), route('officer.exams.sittings.edit', [$exam, $sitting])] as $page) {
        $this->actingAs($officer)->get($page)->assertOk()->assertSee('This exam is at the exam hall.');
    }
});

it('calls an exam back from the hall with a reason, unlocking it here', function () {
    $officer = hallStaff('exam_officer');
    ['exam' => $exam] = hallReadyExam();
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));

    $this->actingAs($officer)->post(route('officer.exams.hall.cancel', $exam), ['reason' => ''])->assertSessionHasErrors('reason');
    expect($exam->isInHall())->toBeTrue();

    $this->actingAs($officer)->post(route('officer.exams.hall.cancel', $exam), ['reason' => 'The hall generator failed.'])
        ->assertRedirect(route('officer.exams.show', $exam))
        ->assertSessionHas('status', fn ($m) => str_contains($m, 'unlocked'));

    $transfer = $exam->hallTransfers()->sole();
    expect($exam->isInHall())->toBeFalse()
        ->and($transfer->cancelled_by)->toBe($officer->id)
        ->and($transfer->cancel_reason)->toBe('The hall generator failed.')
        ->and(DB::table('audit_logs')->where('action', 'officer.exams.hall.cancel')->value('reason'))->toBe('The hall generator failed.');

    $this->actingAs($officer)->get(route('officer.exams.sittings.index', $exam))->assertOk()->assertDontSee('This exam is at the exam hall.');
});

it('refuses results from a trip that was called back, even once the exam is sent again', function () {
    ['officer' => $officer, 'exam' => $exam, 'file' => $file] = hallTripWithResults();

    $this->actingAs($officer)->post(route('officer.exams.hall.cancel', $exam), ['reason' => 'Wrong day.']);
    uploadHallResults($officer, $exam, $file)->assertSessionHas('error', 'This exam is not at an exam hall.');

    // The new trip has a new hall key, so the old file does not even open
    $this->actingAs($officer)->post(route('officer.exams.hall.send', $exam));
    uploadHallResults($officer, $exam, $file)->assertSessionHas('error', "The results file does not match this exam's hall key, or it is damaged.");

    expect(DB::table('attempts')->count())->toBe(0)->and($exam->isInHall())->toBeTrue();

    @unlink($file);
});
