<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\OrgType;
use Illuminate\Http\Request;

/** A staff member who is also a candidate in an exam cannot invigilate it or change its sitting. */
trait GuardsInvigilation
{
    private function guard(Request $request, ExamSession $sitting): void
    {
        abort_if(
            in_array($sitting->exam_id, $this->candidateExamIds($request->user()), true),
            403,
            'You are '.OrgType::aPerson().' in this exam, so you cannot invigilate it.'
        );
    }

    /** @return int[] ids of exams where this user's file number is on the candidate list */
    private function candidateExamIds(User $user): array
    {
        if (! $user->file_number) {
            return [];
        }

        $ids = StaffCandidate::where('file_number', strtoupper(trim($user->file_number)))->pluck('id');

        return ExamRegistration::where('candidate_type', 'staff')->whereIn('candidate_id', $ids)
            ->where('status', '!=', 'removed')->pluck('exam_id')->all();
    }
}
