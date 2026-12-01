<?php

namespace App\Http\Controllers\Intern;

use App\Http\Controllers\Controller;
use App\Models\ApplicantDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DocumentController extends Controller
{
    /** An applicant can open only their own passport photo. */
    public function show(Request $request, string $kind): BinaryFileResponse
    {
        abort_unless($kind === 'passport', 404);

        $path = $request->user('applicant')->passport_path;

        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path));
    }

    /** An applicant can open only their own credentials and supporting documents. */
    public function file(Request $request, ApplicantDocument $document): BinaryFileResponse
    {
        abort_unless($document->applicant_id === $request->user('applicant')->id && Storage::disk('local')->exists($document->path), 404);

        return response()->file(Storage::disk('local')->path($document->path));
    }

    /** Remove one of their own documents, while the application can still be changed. */
    public function destroy(Request $request, ApplicantDocument $document): RedirectResponse
    {
        $applicant = $request->user('applicant')->load('intake');

        abort_unless($document->applicant_id === $applicant->id, 404);
        abort_unless($applicant->canEditProfile(), 403, 'Your application can no longer be changed.');

        Storage::disk('local')->delete($document->path);
        $document->delete();

        return redirect()->route('intern.profile.edit')->with('status', 'Document removed.');
    }
}
