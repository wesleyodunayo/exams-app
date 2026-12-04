<?php

namespace App\Http\Controllers\Intern;

use App\Http\Controllers\Controller;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ExamCategory;
use App\Support\DocumentStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View|RedirectResponse
    {
        $applicant = $request->user('applicant')->load('intake');

        if (! $applicant->canEditProfile()) {
            return redirect()->route('intern.dashboard');
        }

        // A file can vanish while its record stays (the host wiped its disk): ask for it again, and keep
        // saying what was lost until the application goes in
        $lost = array_values(array_unique([...$request->session()->get('lost_files', []), ...$applicant->clearLostFiles()]));
        $request->session()->put('lost_files', $lost);

        return view('intern.profile', [
            'applicant' => $applicant->load('documents'),
            'lostFiles' => $lost,
            'disciplines' => $this->disciplines(),
            'minDocuments' => Applicant::minDocuments(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $applicant = $this->editable($request);

        $this->save($request, $applicant);

        return redirect()->route('intern.profile.edit')->with('status', 'Saved. Submit your application when everything is complete.');
    }

    public function submit(Request $request): RedirectResponse
    {
        $applicant = $this->editable($request);

        $this->save($request, $applicant);
        $applicant->refresh();

        if (! $applicant->profileIsComplete()) {
            return redirect()->route('intern.profile.edit')
                ->with('error', 'Choose your discipline and upload your passport photo and at least '.Applicant::minDocuments().' '.Str::plural('document', Applicant::minDocuments()).' (credentials or supporting documents) before submitting.');
        }

        $applicant->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $request->session()->forget('lost_files');

        return redirect()->route('intern.dashboard')->with('status', 'Your application was submitted. We will review your documents.');
    }

    private function editable(Request $request): Applicant
    {
        $applicant = $request->user('applicant')->load('intake');

        abort_unless($applicant->canEditProfile(), 403, 'Your application can no longer be changed.');

        return $applicant;
    }

    private function save(Request $request, Applicant $applicant): void
    {
        $request->merge([
            'phone' => PhoneNumber::normalize((string) $request->input('phone')),
            'professional_reg_no' => strtoupper(trim((string) $request->input('professional_reg_no'))) ?: null,
        ]);

        $data = $request->validate([
            'surname' => ['required', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'other_names' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'regex:'.PhoneNumber::PATTERN, Rule::unique('applicants', 'phone')->ignore($applicant->id)],
            'professional_reg_no' => ['nullable', 'string', 'max:50', Rule::unique('applicants', 'professional_reg_no')->ignore($applicant->id)],
            'exam_category_id' => ['required', Rule::in($this->disciplines()->pluck('id')->all())],
            'passport' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
            'documents' => ['nullable', 'array', 'max:'.Applicant::MAX_DOCUMENTS],
            'documents.*.file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'documents.*.label' => ['nullable', 'string', 'max:100'],
        ], [
            'phone.unique' => 'Another application already uses this phone number.',
            'phone.regex' => 'Enter a valid phone number, for example 08012345678.',
            'professional_reg_no.unique' => 'Another application already uses this registration number.',
            'exam_category_id.required' => 'Choose your discipline.',
            'passport.max' => 'The passport photo must be 2 MB or smaller.',
            'documents.max' => 'You can upload at most '.Applicant::MAX_DOCUMENTS.' documents.',
            'documents.*.file.max' => 'Each document must be 5 MB or smaller.',
            'documents.*.file.mimes' => 'Documents must be PDF, JPG or PNG files.',
            'documents.*.file.uploaded' => 'A document could not be uploaded. Check that it is 5 MB or smaller and try again.',
            'documents.*.label.max' => 'A document name can be at most 100 characters.',
        ]);

        // The files chosen in this request (an empty row has none), and whether they fit under the limit
        $uploads = collect($request->file('documents', []))
            ->map(fn ($row) => $row['file'] ?? null)
            ->filter(fn ($file) => $file instanceof UploadedFile)
            ->map(fn ($file, $i) => ['file' => $file, 'label' => trim((string) $request->input("documents.{$i}.label")) ?: null]);

        if ($applicant->documents()->count() + $uploads->count() > Applicant::MAX_DOCUMENTS) {
            throw ValidationException::withMessages(['documents' => 'You can upload at most '.Applicant::MAX_DOCUMENTS.' documents. Remove one before adding another.']);
        }

        // Free storage has a hard ceiling: refuse new files before it is reached (a replaced passport frees its old size)
        $incoming = $uploads->sum(fn ($u) => $u['file']->getSize())
            + ($request->hasFile('passport') ? $request->file('passport')->getSize() - (int) $applicant->passport_size_bytes : 0);

        if ($incoming > 0 && ! DocumentStorage::hasRoomFor($incoming)) {
            throw ValidationException::withMessages([
                ($uploads->isNotEmpty() ? 'documents' : 'passport') => 'Uploads are paused because document storage is full. Please contact the exam office.',
            ]);
        }

        $fields = collect($data)->except(['passport', 'documents'])->all();

        if ($request->hasFile('passport')) {
            $fields['passport_path'] = $this->store($applicant, $request->file('passport'), 'passport', $applicant->passport_path);
            $fields['passport_size_bytes'] = $request->file('passport')->getSize();
        }

        foreach ($uploads as $upload) {
            ApplicantDocument::create([
                'applicant_id' => $applicant->id,
                'label' => $upload['label'],
                'original_name' => Str::limit($upload['file']->getClientOriginalName(), 240, ''),
                'path' => $this->store($applicant, $upload['file'], 'doc'),
                'size_bytes' => $upload['file']->getSize(),
            ]);
        }

        $applicant->update($fields);

        // New files are the answer to a "please upload again" notice; anything still short shows as missing documents
        if ($uploads->isNotEmpty() || $request->hasFile('passport')) {
            $request->session()->forget('lost_files');
        }
    }

    /** Files go on the private documents disk (see DocumentStorage) and are only served through the portals. */
    private function store(Applicant $applicant, UploadedFile $file, string $kind, ?string $old = null): string
    {
        if ($old) {
            DocumentStorage::disk()->delete($old);
        }

        return $file->storeAs(
            'applicants/'.$applicant->id,
            $kind.'-'.Str::random(16).'.'.strtolower($file->getClientOriginalExtension()),
            DocumentStorage::name(),
        );
    }

    /** @return Collection<int, ExamCategory> */
    private function disciplines()
    {
        return ExamCategory::where('kind', 'intern_discipline')->where('is_active', true)->orderBy('name')->get();
    }
}
