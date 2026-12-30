<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\Intake;
use App\Models\RegistrationLog;
use App\Support\Audit;
use App\Support\DocumentStorage;
use App\Support\MailGate;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ApplicantReviewController extends Controller
{
    public function index(Request $request): View
    {
        $status = (string) $request->query('status', 'submitted');
        $term = trim((string) $request->query('q'));

        $applicants = Applicant::with(['category', 'intake'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('intake'), fn ($q) => $q->where('intake_id', $request->integer('intake')))
            ->when($request->filled('discipline'), fn ($q) => $q->where('exam_category_id', $request->integer('discipline')))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('surname', 'like', "%{$term}%")
                ->orWhere('first_name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('application_number', 'like', '%'.strtoupper($term).'%')))
            ->orderBy('submitted_at')->orderBy('id')
            ->paginate(25)->withQueryString();

        return view('officer.applicants.index', [
            'applicants' => $applicants,
            'status' => $status,
            'term' => $term,
            'intakes' => Intake::orderByDesc('opens_at')->get(),
            'disciplines' => ExamCategory::where('kind', 'intern_discipline')->orderBy('name')->get(),
            'counts' => Applicant::select('status', DB::raw('count(*) as c'))->groupBy('status')->pluck('c', 'status'),
        ]);
    }

    public function show(Applicant $applicant): View
    {
        $applicant->load(['category', 'intake', 'reviewer', 'documents']);

        $registration = $applicant->registrations()->with(['exam', 'examSession'])->latest('id')->first();

        // Files whose record survived but whose contents did not (the host wiped its disk)
        $missing = $applicant->documents->reject->isStored()->map->displayName()->values()->all();

        if (filled($applicant->passport_path) && ! $applicant->passportIsStored()) {
            array_unshift($missing, 'Passport photograph');
        }

        return view('officer.applicants.show', [
            'applicant' => $applicant,
            'registration' => $registration,
            'exam' => $this->examFor($applicant),
            'missing' => $missing,
        ]);
    }

    /** Every file the applicant uploaded, in one ZIP, so the office can keep its own copy. */
    public function download(Applicant $applicant): BinaryFileResponse|RedirectResponse
    {
        $files = [];

        if (filled($applicant->passport_path) && $applicant->passportIsStored()) {
            $files['00 Passport photograph.'.$this->extension($applicant->passport_path)] = $applicant->passport_path;
        }

        foreach ($applicant->documents->filter->isStored()->values() as $i => $document) {
            $files[sprintf('%02d %s.%s', $i + 1, $this->safeName($document->displayName()), $this->extension($document->path))] = $document->path;
        }

        if ($files === []) {
            return $this->back($applicant, 'error', 'None of this applicant\'s files are stored any more, so there is nothing to download. Return the application so they can upload them again.');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'applicant-zip-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);
        $parts = [];

        // Copy each file to a local temporary file first: the documents disk may be remote
        foreach ($files as $name => $path) {
            $parts[] = $part = tempnam(sys_get_temp_dir(), 'applicant-doc-');
            $stream = DocumentStorage::disk()->readStream($path);
            file_put_contents($part, $stream);
            fclose($stream);
            $zip->addFile($part, $name);
        }

        $zip->close();
        array_map(unlink(...), $parts);

        Audit::record('officer.applicants.documents_downloaded', 'interns', 'Downloaded an intern\'s documents · '.$applicant->application_number, [
            'subject_type' => 'applicant',
            'subject_id' => $applicant->id,
            'subject_label' => $applicant->application_number,
            'meta' => ['files' => count($files)],
        ]);

        return response()->download($zipPath, str_replace('/', '-', $applicant->application_number).' documents.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }

    private function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'bin';
    }

    /** A label the applicant typed, made safe to use as a file name inside the ZIP. */
    private function safeName(string $name): string
    {
        $name = trim(preg_replace('/[^\pL\pN ._()-]+/u', ' ', $name) ?? '');
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '', ' .');

        return Str::limit($name, 80, '') ?: 'Document';
    }

    public function document(Applicant $applicant, string $kind): StreamedResponse
    {
        abort_unless($kind === 'passport', 404);

        return DocumentStorage::serve($applicant->passport_path);
    }

    /** One of the applicant's credentials or supporting documents. */
    public function documentFile(Applicant $applicant, ApplicantDocument $document): StreamedResponse
    {
        abort_unless($document->applicant_id === $applicant->id, 404);

        return DocumentStorage::serve($document->path, $document->original_name);
    }

    /**
     * Approve the documents: lock the discipline and put the applicant on the exam's candidate list.
     * An exam for the discipline and intake year must already exist.
     */
    public function approve(Request $request, Applicant $applicant): RedirectResponse
    {
        if ($applicant->status !== 'submitted') {
            return $this->back($applicant, 'error', 'Only a submitted application can be approved.');
        }

        $exam = $this->examFor($applicant);

        if (! $exam) {
            return $this->back($applicant, 'error', 'There is no open exam for '.$applicant->category?->name.' in '.$applicant->intake?->year.' yet. Create the exam first, then approve.');
        }

        DB::transaction(function () use ($applicant, $exam, $request) {
            $registration = ExamRegistration::firstOrCreate(
                ['exam_id' => $exam->id, 'candidate_type' => 'applicant', 'candidate_id' => $applicant->id],
                ['status' => 'approved'],
            );

            $applicant->forceFill([
                'status' => 'approved',
                'documents_verified_at' => now(),
                'documents_verified_by' => $request->user()->id,
                'discipline_locked_at' => now(),
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->id,
                'review_note' => null,
            ])->save();

            RegistrationLog::record($exam->id, 'applicant_approved', $applicant->application_number, null, $registration->id);
        });

        return $this->back($applicant, 'status', 'Approved and added to the '.$exam->title.' '.OrgType::person().' list.');
    }

    public function reject(Request $request, Applicant $applicant): RedirectResponse
    {
        return $this->decide($request, $applicant, 'rejected', 'Application rejected.');
    }

    public function returnForCorrection(Request $request, Applicant $applicant): RedirectResponse
    {
        if ($applicant->intake && ! $applicant->intake->isOpen()) {
            return $this->back($applicant, 'error', 'The registration window has closed, so the applicant cannot make corrections. Extend the closing date first.');
        }

        return $this->decide($request, $applicant, 'returned', 'Returned to the applicant for correction.');
    }

    /**
     * Confirm an applicant's email address for them. Only while email is switched off, when they
     * cannot receive a code; the reason (for example, how the address was checked) is audited.
     */
    public function verifyEmail(Request $request, Applicant $applicant): RedirectResponse
    {
        if ($applicant->hasVerifiedEmail()) {
            return $this->back($applicant, 'error', 'This email address is already verified.');
        }

        if (MailGate::enabled()) {
            return $this->back($applicant, 'error', 'Email is switched on, so the applicant can verify with the code we send them.');
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Say how you confirmed the email address, for example "Applicant showed it at the exam office".',
        ]);

        $applicant->forceFill([
            'email_verified_at' => now(),
            'email_otp_hash' => null,
            'email_otp_expires_at' => null,
            'email_otp_attempts' => 0,
        ])->save();

        Audit::record('intern.email_verified_by_staff', 'interns', 'Marked an intern\'s email as verified · '.$applicant->application_number, [
            'subject_type' => 'applicant',
            'subject_id' => $applicant->id,
            'subject_label' => $applicant->application_number,
            'reason' => $data['reason'],
            'meta' => ['email' => $applicant->email],
        ]);

        return $this->back($applicant, 'status', 'Email address marked as verified. The applicant can now complete their application.');
    }

    private function decide(Request $request, Applicant $applicant, string $status, string $message): RedirectResponse
    {
        if ($applicant->status !== 'submitted') {
            return $this->back($applicant, 'error', 'Only a submitted application can be reviewed.');
        }

        $data = $request->validate(['note' => ['required', 'string', 'max:1000']], [
            'note.required' => 'Write the reason. The applicant will see it.',
        ]);

        $applicant->forceFill([
            'status' => $status,
            'review_note' => $data['note'],
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ])->save();

        return $this->back($applicant, 'status', $message);
    }

    /** The exam this applicant sits: their discipline, in the intake's year. */
    private function examFor(Applicant $applicant): ?Exam
    {
        if (! $applicant->exam_category_id || ! $applicant->intake) {
            return null;
        }

        return Exam::where('exam_category_id', $applicant->exam_category_id)
            ->where('cycle_year', $applicant->intake->year)
            ->where('status', '!=', 'closed')
            ->latest('id')
            ->first();
    }

    private function back(Applicant $applicant, string $key, string $message): RedirectResponse
    {
        return redirect()->route('officer.applicants.show', $applicant)->with($key, $message);
    }
}
