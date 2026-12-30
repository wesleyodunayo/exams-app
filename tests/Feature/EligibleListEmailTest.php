<?php

use App\Models\AuditLog;
use App\Models\EligibleList;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\StaffCandidate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

/* Every staff candidate needs their own email address: result codes and decisions are sent to it. */

function emlUser(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/** A staff exam. Codes are unique per call so this can be used twice in one test. */
function emlExam(string $name = 'Nursing Officer I', array $o = []): Exam
{
    $category = ExamCategory::firstOrCreate(['name' => $name], ['kind' => 'staff_cadre', 'code' => 'E'.substr(md5($name), 0, 8)]);

    return Exam::create($o + [
        'exam_category_id' => $category->id, 'title' => $name.' Exam '.uniqid(), 'cycle_year' => 2026, 'paper_mode' => 'fixed_set',
        'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown',
    ]);
}

function emlCsv(array $rows, string $header = 'file_number,surname,first_name,cadre,level,department,phone,email'): UploadedFile
{
    return UploadedFile::fake()->createWithContent('list.csv', $header."\n".implode("\n", $rows)."\n");
}

function emlImport(Exam $exam, UploadedFile $file, ?User $by = null)
{
    return test()->actingAs($by ?? emlUser())->post(route('officer.exams.candidates.import', $exam), ['file' => $file]);
}

function emlCandidate(Exam $exam, string $file, ?string $email, string $status = 'approved'): ExamRegistration
{
    $c = StaffCandidate::create(['file_number' => $file, 'surname' => 'Okoro', 'first_name' => 'Ada', 'email' => $email]);

    return ExamRegistration::create(['exam_id' => $exam->id, 'candidate_type' => 'staff', 'candidate_id' => $c->id, 'status' => $status]);
}

// ---- Import ----

it('imports a list when every row has a valid email, and stores it in lower case', function () {
    $exam = emlExam();

    emlImport($exam, emlCsv(['FN/1,Eze,Ngozi,Nursing Officer I,,Nursing,0803,Ngozi.Eze@Example.com', 'FN/2,Bello,Amina,,,Pharmacy,,amina@example.com']))
        ->assertRedirect()->assertSessionHas('status')->assertSessionMissing('import_errors');

    expect(StaffCandidate::count())->toBe(2)
        ->and(StaffCandidate::where('file_number', 'FN/1')->value('email'))->toBe('ngozi.eze@example.com');
});

it('refuses a file with no email column at all', function () {
    $exam = emlExam();

    emlImport($exam, emlCsv(['FN/1,Eze,Ngozi'], 'file_number,surname,first_name'))
        ->assertSessionHas('import_errors', fn ($e) => str_contains(implode(' ', $e), '"email" column'));

    expect(StaffCandidate::count())->toBe(0)->and(EligibleList::count())->toBe(0);
});

it('refuses rows with a blank email and names each row, importing nothing', function () {
    $exam = emlExam();

    emlImport($exam, emlCsv(['FN/1,Eze,Ngozi,,,,,ngozi@example.com', 'FN/2,Bello,Amina,,,,,', 'FN/3,Obi,Emeka,,,,,   ']))
        ->assertSessionHas('import_error_total', 2)
        ->assertSessionHas('import_errors', fn ($e) => str_contains($e[0], 'Row 3') && str_contains($e[0], 'email address is missing') && str_contains($e[1], 'Row 4'));

    expect(StaffCandidate::count())->toBe(0)->and(ExamRegistration::count())->toBe(0)->and(EligibleList::count())->toBe(0);
});

it('still refuses an email that is not valid', function () {
    emlImport(emlExam(), emlCsv(['FN/1,Eze,Ngozi,,,,,not-an-email']))
        ->assertSessionHas('import_errors', fn ($e) => str_contains($e[0], 'not valid'));

    expect(StaffCandidate::count())->toBe(0);
});

it('refuses the same email on two rows, in any capitalisation', function () {
    emlImport(emlExam(), emlCsv(['FN/1,Eze,Ngozi,,,,,shared@example.com', 'FN/2,Bello,Amina,,,,,SHARED@example.com']))
        ->assertSessionHas('import_errors', fn ($e) => str_contains($e[0], 'Row 3') && str_contains($e[0], 'also used on row 2'));

    expect(StaffCandidate::count())->toBe(0);
});

it('refuses an email that already belongs to a different staff member', function () {
    $exam = emlExam();
    StaffCandidate::create(['file_number' => 'FN/9', 'surname' => 'Other', 'first_name' => 'Person', 'email' => 'taken@example.com']);

    emlImport($exam, emlCsv(['FN/1,Eze,Ngozi,,,,,Taken@example.com']))
        ->assertSessionHas('import_errors', fn ($e) => str_contains($e[0], 'already belongs to FN/9'));

    expect(StaffCandidate::where('file_number', 'FN/1')->exists())->toBeFalse();
});

it('lets the same person keep their own email when they are on a second exam', function () {
    $first = emlExam('Nursing Officer I');
    $second = emlExam('Pharmacist II');

    emlImport($first, emlCsv(['FN/1,Eze,Ngozi,,,,,ngozi@example.com']))->assertSessionHas('status');
    emlImport($second, emlCsv(['FN/1,Eze,Ngozi,,,,,ngozi@example.com']))->assertSessionHas('status')->assertSessionMissing('import_errors');

    expect(StaffCandidate::count())->toBe(1)->and(ExamRegistration::count())->toBe(2);
});

it('gives the template an email on both sample rows', function () {
    $csv = $this->actingAs(emlUser())->get(route('officer.exams.candidates.template', emlExam()))->assertOk()->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim($csv))));

    expect($lines)->toHaveCount(3);
    foreach (array_slice($lines, 1) as $line) {
        expect(str_getcsv($line, ',', '"', '')[8])->toContain('@');
    }
});

it('imports a list made from the template, with its candidate_id and group columns', function () {
    $exam = emlExam();
    $csv = $this->actingAs(emlUser())->get(route('officer.exams.candidates.template', $exam))->streamedContent();

    emlImport($exam, UploadedFile::fake()->createWithContent('list.csv', $csv))
        ->assertSessionHas('status')->assertSessionMissing('import_errors');

    expect(StaffCandidate::orderBy('file_number')->pluck('cadre', 'file_number')->all())
        ->toBe(['C/0001' => 'Nursing Officer I', 'C/0002' => 'Nursing Officer I']);
});

// ---- Adding one candidate ----

it('requires an email when adding a new candidate by file number', function () {
    $exam = emlExam();
    $new = ['file_number' => 'fn/20', 'surname' => 'Eze', 'first_name' => 'Ngozi', 'reason' => 'Missed from the list'];

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.add', $exam), $new)->assertSessionHasErrors('email');
    expect(StaffCandidate::count())->toBe(0);

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.add', $exam), $new + ['email' => ' Ngozi@Example.com '])->assertSessionHas('status');
    expect(StaffCandidate::first()->email)->toBe('ngozi@example.com')->and(StaffCandidate::first()->file_number)->toBe('FN/20');
});

it('does not ask again for an email the person already has on record', function () {
    $exam = emlExam();
    StaffCandidate::create(['file_number' => 'FN/20', 'surname' => 'Eze', 'first_name' => 'Ngozi', 'email' => 'ngozi@example.com']);

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.add', $exam), ['file_number' => 'FN/20', 'surname' => 'Eze', 'first_name' => 'Ngozi', 'reason' => 'Missed from the list'])
        ->assertSessionHasNoErrors()->assertSessionHas('status');

    expect(StaffCandidate::first()->email)->toBe('ngozi@example.com')->and(ExamRegistration::count())->toBe(1);
});

it('refuses an added candidate whose email belongs to someone else', function () {
    $exam = emlExam();
    StaffCandidate::create(['file_number' => 'FN/9', 'surname' => 'Other', 'first_name' => 'Person', 'email' => 'taken@example.com']);

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.add', $exam), ['file_number' => 'FN/21', 'surname' => 'Eze', 'first_name' => 'Ngozi', 'email' => 'taken@example.com', 'reason' => 'Missed'])
        ->assertSessionHasErrors('email');

    expect(StaffCandidate::where('file_number', 'FN/21')->exists())->toBeFalse();
});

// ---- Fixing candidates who already have none ----

it('warns about candidates with no email and offers a way to add one', function () {
    $exam = emlExam();
    emlCandidate($exam, 'FN/1', null);
    emlCandidate($exam, 'FN/2', '');
    emlCandidate($exam, 'FN/3', 'fine@example.com');

    $page = $this->actingAs(emlUser())->get(route('officer.exams.candidates.index', $exam))->assertOk();
    $page->assertSee('2 candidates on this exam have no email address')->assertSee('Add email')->assertSee('No email');

    // A removed candidate with no email is not counted
    emlCandidate($exam, 'FN/4', null, 'removed');
    $this->actingAs(emlUser())->get(route('officer.exams.candidates.index', $exam))->assertSee('2 candidates on this exam have no email address');
});

it('shows no warning when everyone has an email', function () {
    $exam = emlExam();
    emlCandidate($exam, 'FN/1', 'one@example.com');

    $this->actingAs(emlUser())->get(route('officer.exams.candidates.index', $exam))->assertOk()->assertDontSee('no email address')->assertDontSee('Add email');
});

it('adds an email to an existing candidate, with a reason, and records it as a sensitive change', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', null);
    $officer = emlUser();

    $this->actingAs($officer)->post(route('officer.exams.candidates.email', [$exam, $reg]), ['email' => ' New@Example.com ', 'reason' => 'Collected from HR'])
        ->assertRedirect(route('officer.exams.candidates.index', $exam))->assertSessionHas('status');

    expect($reg->candidate->fresh()->email)->toBe('new@example.com');

    $log = AuditLog::where('action', 'reg.email_updated')->first();
    expect($log)->not->toBeNull()->and($log->isSensitive())->toBeTrue()->and($log->actor_id)->toBe($officer->id)
        ->and($log->reason)->toBe('Collected from HR')->and($log->subject_id)->toBe($reg->id)
        ->and($log->summary)->toContain('added');
});

it('says "changed" when an existing email is replaced, and never stores the address in the log', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', 'old@example.com');

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $reg]), ['email' => 'new@example.com', 'reason' => 'Left the old address'])->assertSessionHas('status');

    $log = AuditLog::where('action', 'reg.email_updated')->first();
    expect($log->summary)->toContain('changed')->and(json_encode($log->getAttributes()))->not->toContain('new@example.com')->not->toContain('old@example.com');
});

it('needs a reason and a valid address to set an email', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', null);
    $go = fn (array $d) => $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $reg]), $d);

    $go(['email' => 'new@example.com', 'reason' => ''])->assertSessionHasErrors('reason');
    $go(['email' => 'nope', 'reason' => 'Collected from HR'])->assertSessionHasErrors('email');
    $go(['email' => '', 'reason' => 'Collected from HR'])->assertSessionHasErrors('email');

    expect($reg->candidate->fresh()->email)->toBeNull();
});

it('will not give a candidate an email that someone else already has', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', null);
    emlCandidate($exam, 'FN/2', 'taken@example.com');

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $reg]), ['email' => 'TAKEN@example.com', 'reason' => 'Collected from HR'])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'already belongs to FN/2'));

    expect($reg->candidate->fresh()->email)->toBeNull();
});

it('lets someone re-save their own address without being told it is taken', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', 'mine@example.com');

    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $reg]), ['email' => 'mine@example.com', 'reason' => 'Confirming it is right'])->assertSessionHas('status');
});

it('keeps the email action to exam officers, staff registrations of this exam, and open exams', function () {
    $exam = emlExam();
    $reg = emlCandidate($exam, 'FN/1', null);
    $payload = ['email' => 'new@example.com', 'reason' => 'Collected from HR'];

    // Other roles
    foreach (['question_author', 'reviewer', 'invigilator', 'committee'] as $role) {
        $this->actingAs(emlUser($role))->post(route('officer.exams.candidates.email', [$exam, $reg]), $payload)->assertForbidden();
    }

    // A registration that belongs to another exam
    $other = emlExam('Pharmacist II');
    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$other, $reg]), $payload)->assertNotFound();

    // An intern registration (interns sign up with their own email)
    $intern = ExamRegistration::create(['exam_id' => $exam->id, 'candidate_type' => 'applicant', 'candidate_id' => 1, 'status' => 'approved']);
    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $intern]), $payload)->assertNotFound();

    // A closed exam
    $exam->update(['status' => 'closed']);
    $this->actingAs(emlUser())->post(route('officer.exams.candidates.email', [$exam, $reg]), $payload)->assertSessionHas('error');

    expect($reg->candidate->fresh()->email)->toBeNull();
});
