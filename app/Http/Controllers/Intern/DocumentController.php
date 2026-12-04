<?php

namespace App\Http\Controllers\Intern;

use App\Http\Controllers\Controller;
use App\Models\ApplicantDocument;
use App\Support\DocumentStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    /** An applicant can open only their own passport photo. */
    public function show(Request $request, string $kind): StreamedResponse
    {
        abort_unless($kind === 'passport', 404);

        return DocumentStorage::serve($request->user('applicant')->passport_path);
    }

    /** An applicant can open only their own credentials and supporting documents. */
    public function file(Request $request, ApplicantDocument $document): StreamedResponse
    {
        abort_unless($document->applicant_id === $request->user('applicant')->id, 404);

        return DocumentStorage::serve($document->path, $document->original_name);
    }

    /** Remove one of their own documents, while the application can still be changed. */
    public function destroy(Request $request, ApplicantDocument $document): RedirectResponse
    {
        $applicant = $request->user('applicant')->load('intake');

        abort_unless($document->applicant_id === $applicant->id, 404);
        abort_unless($applicant->canEditProfile(), 403, 'Your application can no longer be changed.');

        DocumentStorage::disk()->delete($document->path);
        $document->delete();

        return redirect()->route('intern.profile.edit')->with('status', 'Document removed.');
    }
}
