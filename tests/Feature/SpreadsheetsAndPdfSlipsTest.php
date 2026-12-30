<?php

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Result;
use App\Models\SectionResult;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\ResultSlipPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;

uses(RefreshDatabase::class);

/* Lists uploaded as Excel as well as CSV, downloads in either, and result slips as PDF. */

function sheetOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function sheetExam(): Exam
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);

    return Exam::create(['exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown']);
}

/** An Excel file as an upload, written the way Excel keeps numbers: as numbers. */
function xlsxUpload(array $rows, string $name = 'list.xlsx'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'test-xlsx-').'.xlsx';
    $writer = SimpleExcelWriter::create($path)->noHeaderRow();
    foreach ($rows as $row) {
        $writer->addRow($row);
    }
    $writer->close();

    return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

/** @return list<list<mixed>> every row of a downloaded Excel file */
function xlsxRows($response): array
{
    $path = $response->baseResponse->getFile()->getPathname();

    return SimpleExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()->map(fn ($row) => array_values($row))->all();
}

/** A released result for a candidate, with the PIN that opens it on the candidate's side. */
function releasedResult(string $number = 'C/1'): array
{
    $exam = Exam::where('title', 'Annual Assessment')->first() ?? sheetExam();
    $exam->update(['results_released_at' => now()->subDay()]);
    $section = ExamSection::firstOrCreate(['exam_id' => $exam->id, 'position' => 1], ['title' => 'General Knowledge', 'question_count' => 10, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::firstOrCreate(['exam_id' => $exam->id, 'name' => 'Session 1'], ['capacity' => 10, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(2)]);
    $paper = ExamPaper::firstOrCreate(['exam_session_id' => $sitting->id], ['generated_at' => now()->subDays(3), 'frozen_at' => now()->subDays(3)]);

    $candidate = StaffCandidate::create(['file_number' => $number, 'surname' => 'Okoro', 'first_name' => 'Ádá', 'email' => strtolower(str_replace('/', '', $number)).'@example.com']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'completed']);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => now()->subDays(2), 'submitted_at' => now()->subDays(2)]);
    $result = Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $registration->id, 'exam_id' => $exam->id, 'total_marks' => 8, 'max_marks' => 10, 'percentage' => 80, 'passed' => true, 'rank_position' => 1]);
    SectionResult::create(['result_id' => $result->id, 'exam_section_id' => $section->id, 'marks' => 8, 'max_marks' => 10, 'correct_count' => 8, 'wrong_count' => 2, 'unanswered_count' => 0]);

    return ['exam' => $exam, 'result' => $result, 'registration' => $registration, 'pin' => $registration->issuePin()];
}

function expectPdf($response, string $filename): void
{
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Content-Disposition'))->toContain($filename)
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
}

// ---- Uploads

it('imports a candidate list straight from an Excel file, with numbers Excel kept as numbers', function () {
    $exam = sheetExam();

    $this->actingAs(sheetOfficer())->post(route('officer.exams.candidates.import', $exam), ['file' => xlsxUpload([
        ['candidate_id', 'surname', 'first_name', 'department', 'phone', 'email'],
        [1001, 'Eze', 'Ngozi', 'Finance', '08030000001', 'Ngozi@Example.com'],
        ['C/1002', 'Bello', 'Amina', 'Admin', 8030000002, 'amina@example.com'],
    ])])->assertSessionHasNoErrors()->assertSessionMissing('import_errors');

    expect(StaffCandidate::orderBy('file_number')->get(['file_number', 'phone', 'email'])->toArray())->toBe([
        ['file_number' => '1001', 'phone' => '08030000001', 'email' => 'ngozi@example.com'],
        ['file_number' => 'C/1002', 'phone' => '8030000002', 'email' => 'amina@example.com'],
    ]);
});

it('names the row with the problem as Excel numbers it, blank rows included', function () {
    $exam = sheetExam();

    $this->actingAs(sheetOfficer())->post(route('officer.exams.candidates.import', $exam), ['file' => xlsxUpload([
        ['candidate_id', 'surname', 'first_name', 'email'],
        ['C/1', 'Eze', 'Ngozi', 'ngozi@example.com'],
        [],
        ['C/2', 'Bello', 'Amina', ''],
    ])])->assertSessionHas('import_errors', fn ($errors) => str_starts_with($errors[0], 'Row 4:') && str_contains($errors[0], 'email address is missing'));

    expect(StaffCandidate::count())->toBe(0);
});

it('takes back its own Excel template as it is', function () {
    $exam = sheetExam();
    $officer = sheetOfficer();

    $template = $this->actingAs($officer)->get(route('officer.exams.candidates.template', [$exam, 'format' => 'xlsx']))->assertOk();
    expect($template->headers->get('Content-Disposition'))->toContain('eligible-list-template.xlsx')
        ->and(xlsxRows($template)[0])->toBe(['candidate_id', 'surname', 'first_name', 'other_names', 'group', 'level', 'department', 'phone', 'email']);

    $copy = tempnam(sys_get_temp_dir(), 'test-xlsx-').'.xlsx';
    copy($template->baseResponse->getFile()->getPathname(), $copy);
    $this->actingAs($officer)->post(route('officer.exams.candidates.import', $exam), ['file' => new UploadedFile($copy, 'eligible-list-template.xlsx', null, null, true)])
        ->assertSessionHasNoErrors()->assertSessionMissing('import_errors');

    expect(StaffCandidate::orderBy('file_number')->pluck('phone', 'file_number')->all())->toBe(['C/0001' => '08030000001', 'C/0002' => null]);
});

it('refuses a file that is neither CSV nor Excel', function () {
    $exam = sheetExam();

    $this->actingAs(sheetOfficer())->post(route('officer.exams.candidates.import', $exam), ['file' => UploadedFile::fake()->create('list.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors(['file' => 'Upload a CSV or Excel (.xlsx) file.']);

    $this->actingAs(sheetOfficer())->post(route('bank.import.store'), ['file' => UploadedFile::fake()->create('questions.docx', 10)])
        ->assertSessionHasErrors(['file' => 'Upload a CSV or Excel (.xlsx) file.']);
});

// ---- Downloads

it('downloads the results as Excel with the same columns as the CSV', function () {
    ['exam' => $exam] = releasedResult();
    $officer = sheetOfficer();

    $rows = xlsxRows($this->actingAs($officer)->get(route('results.exams.export', [$exam, 'format' => 'xlsx']))->assertOk());
    $csv = $this->actingAs($officer)->get(route('results.exams.export', $exam))->assertOk()->streamedContent();
    $csvHeader = str_getcsv(strtok(ltrim($csv, "\xEF\xBB\xBF"), "\n"), ',', '"', '');

    $line = array_combine($rows[0], $rows[1]);
    expect($rows[0])->toBe($csvHeader)
        ->and($line['Candidate ID / application no.'])->toBe('C/1')
        ->and($line['First name'])->toBe('Ádá')
        ->and((float) $line['Total marks'])->toBe(8.0)
        ->and($line['Result'])->toBe('Pass');
});

// ---- PDF result slips

it('gives staff the result slips as one PDF, or one candidate\'s slip', function () {
    ['exam' => $exam, 'result' => $result] = releasedResult('C/1');
    releasedResult('C/2');
    $officer = sheetOfficer();

    expectPdf($this->actingAs($officer)->get(route('results.exams.slips', [$exam, 'format' => 'pdf'])), 'annual-assessment-result-slips.pdf');
    expectPdf($this->actingAs($officer)->get(route('results.slip', [$result, 'format' => 'pdf'])), 'annual-assessment-c1.pdf');

    // Not before the results are released
    $exam->update(['results_released_at' => null]);
    $this->actingAs($officer)->get(route('results.exams.slips', [$exam, 'format' => 'pdf']))->assertRedirect()->assertSessionHas('error');
});

it('lets a candidate download their own slip as a PDF, and nobody else\'s', function () {
    RateLimiter::clear('myresults-pin-ip:127.0.0.1');
    $mine = releasedResult('C/1');
    $theirs = releasedResult('C/2');

    $this->get(route('myresults.slip', $mine['result']))->assertRedirect(route('myresults.request'));

    $this->post(route('myresults.pin'), ['exam_number' => 'C/1', 'pin' => $mine['pin']])->assertRedirect(route('myresults.show'));
    $this->get(route('myresults.show'))->assertOk()->assertSee(route('myresults.slip', $mine['result']));

    expectPdf($this->get(route('myresults.slip', $mine['result'])), 'annual-assessment-c1.pdf');
    $this->get(route('myresults.slip', $theirs['result']))->assertNotFound();
});

it('splits a large exam\'s slips into PDFs of 100, so a small server does not run out of memory', function () {
    expect(ResultSlipPdf::parts(100))->toBe([1 => 'slips 1 to 100'])
        ->and(ResultSlipPdf::parts(201))->toBe([1 => 'slips 1 to 100', 2 => 'slips 101 to 200', 3 => 'slips 201 to 201']);

    foreach (range(1, 101) as $i) {
        ['exam' => $exam] = releasedResult('C/'.$i);
    }
    $officer = sheetOfficer();

    $this->actingAs($officer)->get(route('results.exams.show', $exam))->assertOk()
        ->assertSee('Download slips 1 to 100 (PDF)')->assertSee('Download slips 101 to 101 (PDF)')->assertDontSee('Download all slips (PDF)');

    expectPdf($this->actingAs($officer)->get(route('results.exams.slips', [$exam, 'format' => 'pdf', 'part' => 2])), 'annual-assessment-result-slips-part-2.pdf');
    $this->actingAs($officer)->get(route('results.exams.slips', [$exam, 'format' => 'pdf', 'part' => 3]))->assertNotFound();
});
