<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamSession;
use App\Services\AttemptService;
use App\Support\Audit;
use App\Support\CentreNetwork;
use App\Support\OrgType;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ExamSittingController extends Controller
{
    public function index(Exam $exam): View
    {
        $exam->load('category');

        $sittings = $exam->sessions()
            ->with('paper')
            ->withCount(['registrations as assigned_count' => fn ($q) => $q->where('status', '!=', 'removed')])
            ->orderBy('starts_at')
            ->get();

        return view('officer.exams.sittings', compact('exam', 'sittings'));
    }

    public function store(Request $request, Exam $exam): RedirectResponse
    {
        $exam->sessions()->create($this->validated($request, $exam) + ['status' => 'scheduled']);

        return redirect()->route('officer.exams.sittings.index', $exam)->with('status', 'Sitting added.');
    }

    public function edit(Exam $exam, ExamSession $sitting): View
    {
        $this->belongs($exam, $sitting);

        return view('officer.exams.sitting-edit', compact('exam', 'sitting'));
    }

    public function update(Request $request, Exam $exam, ExamSession $sitting): RedirectResponse
    {
        $this->belongs($exam, $sitting);

        $data = $this->validated($request, $exam);
        $assigned = $sitting->registrations()->where('status', '!=', 'removed')->count();

        if ($data['capacity'] < $assigned) {
            throw ValidationException::withMessages([
                'capacity' => "{$assigned} ".OrgType::people().' are already assigned to this sitting. Move some out before lowering the capacity.',
            ]);
        }

        $sitting->update($data);

        return redirect()->route('officer.exams.sittings.index', $exam)->with('status', 'Sitting saved.');
    }

    public function close(Exam $exam, ExamSession $sitting, AttemptService $attempts): RedirectResponse
    {
        $this->belongs($exam, $sitting);
        $sitting->update(['status' => 'closed']);

        // Exams walked away from in this sitting are submitted now, if their time is fully over
        $submitted = $attempts->finishAbandoned($exam->id, $sitting->id);
        if ($submitted > 0) {
            Audit::record('results.unfinished_submitted', 'results', "Submitted {$submitted} unfinished ".Str::plural('exam', $submitted)." (when closing {$sitting->name}) · {$exam->title}", [
                'exam_id' => $exam->id, 'subject_type' => 'exam', 'subject_id' => $exam->id, 'subject_label' => $exam->title,
                'meta' => ['count' => $submitted, 'how' => 'when closing a sitting', 'sitting' => $sitting->name],
            ]);
        }

        return redirect()->route('officer.exams.sittings.index', $exam)->with('status', 'Sitting closed. '.ucfirst(OrgType::people()).' can no longer sign in to it.'
            .($submitted > 0 ? " {$submitted} unfinished ".Str::plural('exam', $submitted).' left by '.OrgType::people().' who did not come back '.($submitted === 1 ? 'was' : 'were').' submitted with the answers saved so far.' : ''));
    }

    public function reopen(Exam $exam, ExamSession $sitting): RedirectResponse
    {
        $this->belongs($exam, $sitting);
        $sitting->update(['status' => 'scheduled']);

        return redirect()->route('officer.exams.sittings.index', $exam)->with('status', 'Sitting reopened.');
    }

    public function destroy(Exam $exam, ExamSession $sitting): RedirectResponse
    {
        $this->belongs($exam, $sitting);

        if ($sitting->registrations()->where('status', '!=', 'removed')->exists()) {
            return redirect()->route('officer.exams.sittings.index', $exam)
                ->with('error', ucfirst(OrgType::people()).' are assigned to this sitting. Move them out first.');
        }

        $sitting->delete();

        return redirect()->route('officer.exams.sittings.index', $exam)->with('status', 'Sitting deleted.');
    }

    private function belongs(Exam $exam, ExamSession $sitting): void
    {
        abort_unless($sitting->exam_id === $exam->id, 404);
    }

    private function validated(Request $request, Exam $exam): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'venue' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'capacity' => ['required', 'integer', 'between:1,2000'],
            'allowed_networks' => CentreNetwork::rules(),
        ]);

        // Only sent while the network restriction is switched on; otherwise what is stored is kept
        if (array_key_exists('allowed_networks', $data)) {
            $data['allowed_networks'] = CentreNetwork::parse($data['allowed_networks']) ?: null;
        }

        // The window must be long enough for the exam itself
        $needed = $exam->totalSeconds();
        $window = Carbon::parse($data['ends_at'])->getTimestamp() - Carbon::parse($data['starts_at'])->getTimestamp();

        if ($needed > 0 && $window < $needed) {
            $minutes = (int) ceil($needed / 60);
            throw ValidationException::withMessages([
                'ends_at' => "The exam takes about {$minutes} minutes, so the sitting needs to be at least that long. ".ucfirst(OrgType::people()).' with extra time need more.',
            ]);
        }

        return $data;
    }
}
