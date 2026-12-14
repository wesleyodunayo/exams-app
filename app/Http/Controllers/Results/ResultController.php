<?php

declare(strict_types=1);

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Controller;
use App\Models\AnswerKeyCorrection;
use App\Models\Appeal;
use App\Models\Applicant;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\Question;
use App\Models\RegistrationLog;
use App\Models\Result;
use App\Models\StaffCandidate;
use App\Services\AttemptService;
use App\Services\RankingService;
use App\Services\ResultNotifier;
use App\Services\TabAwayService;
use App\Support\Audit;
use App\Support\MailBudget;
use App\Support\MailGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResultController extends Controller
{
    public function __construct(private RankingService $ranking) {}

    // ---- Screens ----

    /** Exams that have results, or are scheduled or closed. */
    public function index(): View
    {
        // Postgres has a real boolean type, so compare it directly instead of "= 1".
        $withResults = Result::select('exam_id', DB::raw('count(*) as submitted'), DB::raw('sum(case when passed then 1 else 0 end) as passed'), DB::raw('avg(percentage) as average'))
            ->groupBy('exam_id')->get()->keyBy('exam_id');

        $exams = Exam::with('category')
            ->where(fn ($q) => $q->whereIn('id', $withResults->keys())->orWhereIn('status', ['scheduled', 'closed']))
            ->latest('updated_at')
            ->get();

        $registered = ExamRegistration::whereIn('exam_id', $exams->pluck('id'))->where('status', '!=', 'removed')
            ->select('exam_id', DB::raw('count(*) as c'))->groupBy('exam_id')->pluck('c', 'exam_id');

        return view('results.index', compact('exams', 'withResults', 'registered'));
    }

    public function show(Request $request, Exam $exam): View
    {
        $exam->load('category', 'sections');
        $rows = $this->rows($exam);

        // Filters
        $outcome = $request->query('outcome', 'all');
        $term = mb_strtolower(trim((string) $request->query('q')));

        $shown = $rows->filter(function ($row) use ($outcome, $term) {
            if ($outcome === 'pass' && ! $row['result']->passed) {
                return false;
            }
            if ($outcome === 'fail' && $row['result']->passed) {
                return false;
            }
            if ($outcome === 'shortlisted' && ! $row['shortlisted']) {
                return false;
            }
            if ($term !== '') {
                return str_contains(mb_strtolower($row['name'].' '.$row['number']), $term);
            }

            return true;
        })->values();

        $all = $rows->pluck('result');

        return view('results.show', [
            'notifications' => app(ResultNotifier::class)->summary($exam),
            'exam' => $exam,
            'rows' => $shown,
            'outcome' => $outcome,
            'stats' => [
                'submitted' => $all->count(),
                'passed' => $all->where('passed', true)->count(),
                'average' => $all->count() ? round($all->avg('percentage'), 1) : null,
                'highest' => $all->count() ? (float) $all->max('percentage') : null,
            ],
            'registrationCounts' => ExamRegistration::where('exam_id', $exam->id)->select('status', DB::raw('count(*) as c'))->groupBy('status')->pluck('c', 'status'),
            'sittingAverages' => $this->sittingAverages($rows),
            'tieSection' => $this->ranking->tieBreakSection($exam),
            'canManage' => in_array($request->user()->role, ['exam_officer', 'super_admin'], true),
            'tiesAtCutoff' => $exam->top_n && $rows->where('shortlisted', true)->count() > $exam->top_n,
            'unfinished' => app(AttemptService::class)->unfinished($exam->id),
        ]);
    }

    /**
     * Submit, as they stand, the exams candidates walked away from (a computer that died, a candidate
     * who left). Only once the sitting has ended and the whole exam's time has passed, so nobody who
     * could still be writing is cut off. Done here because the free host has no scheduler.
     */
    public function finishUnfinished(AttemptService $attempts, Exam $exam): RedirectResponse
    {
        $count = $attempts->finishAbandoned($exam->id);

        if ($count === 0) {
            return $this->back($exam, 'error', 'No unfinished exam can be submitted yet. Each one can be submitted once its sitting and the whole exam time have passed.');
        }

        $this->recordAbandoned($exam, $count, 'by hand');

        return $this->back($exam, 'status', $count.' unfinished '.Str::plural('exam', $count).' submitted with the answers saved so far. '.($count === 1 ? 'Its result is' : 'Their results are').' now in the list.');
    }

    private function recordAbandoned(Exam $exam, int $count, string $how): void
    {
        Audit::record('results.unfinished_submitted', 'results', "Submitted {$count} unfinished ".Str::plural('exam', $count)." ({$how}) · {$exam->title}", [
            'exam_id' => $exam->id, 'subject_type' => 'exam', 'subject_id' => $exam->id, 'subject_label' => $exam->title,
            'meta' => ['count' => $count, 'how' => $how],
        ]);
    }

    /** One candidate's attempt in detail, for appeals and checking. */
    public function attempt(Attempt $attempt): View
    {
        $attempt->load('registration.exam.sections', 'result.sections', 'events');
        $registration = $attempt->registration;
        $candidate = $registration->candidate;

        $questions = $attempt->questions()->with('paperQuestion.question.options', 'section')->get();

        return view('results.attempt', [
            'attempt' => $attempt,
            'exam' => $registration->exam,
            'registration' => $registration,
            'candidate' => $candidate,
            'result' => $attempt->result,
            'questions' => $questions,
            'corrections' => AnswerKeyCorrection::where('exam_id', $registration->exam_id)->orderBy('id')->get()->keyBy('question_id'),
            'appeals' => Appeal::where('exam_registration_id', $registration->id)->latest('id')->get(),
            'events' => $attempt->events()->orderBy('id')->get(),
            'absences' => app(TabAwayService::class)->absences($attempt),
            'rank' => $attempt->result ? $this->ranking->ranked($registration->exam)->firstWhere(fn ($r) => $r['result']->id === $attempt->result->id)['rank'] ?? null : null,
        ]);
    }

    /**
     * Give back the marks a tab-away penalty took, with a reason. The score from the answers
     * was never changed, so the total simply returns to it. Recorded in the audit log.
     */
    public function waivePenalty(Request $request, Result $result, AttemptService $attempts): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], [
            'reason.required' => 'Say why the penalty is waived.',
        ]);

        $back = redirect()->route('results.attempts.show', $result->attempt_id);

        if (! $result->hasPenalty() || $result->penalty_waived) {
            return $back->with('error', 'There is no penalty to waive on this result.');
        }

        $result->loadMissing('exam', 'registration');
        $before = (float) $result->total_marks;

        DB::transaction(function () use ($result, $request, $data, $attempts) {
            $result->forceFill([
                'penalty_waived' => true,
                'penalty_waiver_reason' => $data['reason'],
                'penalty_waived_by' => $request->user()->id,
                'penalty_waived_at' => now(),
            ])->save();

            $attempts->rescore($result->attempt);

            if ($result->exam->results_released_at) {
                $this->ranking->persist($result->exam);
            }
        });

        $result->refresh();

        Audit::record('results.penalty_waived', 'results', 'Waived a tab-away penalty of '.$this->marks((float) $result->penalty_marks).' · '.$this->candidateLabel($result), [
            'subject_type' => 'registration',
            'subject_id' => $result->exam_registration_id,
            'subject_label' => $this->candidateLabel($result),
            'exam_id' => $result->exam_id,
            'reason' => $data['reason'],
            'meta' => ['total_before' => $before, 'total_after' => (float) $result->total_marks, 'penalty' => (float) $result->penalty_marks],
        ]);

        return $back->with('status', 'Penalty waived. The total is back to the score from the answers.');
    }

    private function marks(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.').' mark'.($n == 1 ? '' : 's');
    }

    private function candidateLabel(Result $result): string
    {
        $candidate = $result->registration?->candidate;

        return (string) ($candidate?->file_number ?? $candidate?->application_number ?? 'registration '.$result->exam_registration_id);
    }

    /** How each question performed: a quick check that the paper was fair and the answer keys are right. */
    public function analysis(Exam $exam): View
    {
        $exam->load('sections');

        // Same boolean fix as index(): compare is_correct directly instead of "= 1".
        $stats = DB::table('attempt_questions as aq')
            ->join('attempts as a', 'a.id', '=', 'aq.attempt_id')
            ->join('exam_registrations as r', 'r.id', '=', 'a.exam_registration_id')
            ->join('exam_paper_questions as pq', 'pq.id', '=', 'aq.exam_paper_question_id')
            ->where('r.exam_id', $exam->id)->where('a.status', 'submitted')
            ->select(
                'pq.question_id', 'pq.exam_section_id',
                DB::raw('count(*) as total'),
                DB::raw('sum(case when aq.is_correct then 1 else 0 end) as correct'),
                DB::raw('sum(case when aq.is_correct is null then 1 else 0 end) as unanswered'),
                DB::raw("sum(case when aq.status = 'timed_out' then 1 else 0 end) as timed_out")
            )
            ->groupBy('pq.question_id', 'pq.exam_section_id')
            ->get();

        $questions = Question::with('topic')->whereIn('id', $stats->pluck('question_id'))->get()->keyBy('id');

        $rows = $stats->map(fn ($s) => [
            'question' => $questions[$s->question_id] ?? null,
            'section' => $exam->sections->firstWhere('id', $s->exam_section_id),
            'total' => (int) $s->total,
            'correctPct' => $s->total ? round($s->correct / $s->total * 100) : 0,
            'unansweredPct' => $s->total ? round($s->unanswered / $s->total * 100) : 0,
            'timedOutPct' => $s->total ? round($s->timed_out / $s->total * 100) : 0,
        ])->filter(fn ($r) => $r['question'])->sortBy('correctPct')->values();

        return view('results.analysis', compact('exam', 'rows'));
    }

    // ---- Release ----

    public function release(Request $request, Exam $exam): RedirectResponse
    {
        if (! Result::where('exam_id', $exam->id)->exists()) {
            return $this->back($exam, 'error', 'There are no results to release yet.');
        }

        // Exams walked away from would block the release for ever: submit them first
        if (($abandoned = app(AttemptService::class)->finishAbandoned($exam->id)) > 0) {
            $this->recordAbandoned($exam, $abandoned, 'when releasing results');
        }

        $writing = ExamRegistration::where('exam_id', $exam->id)->where('status', 'in_progress')->count();
        if ($writing > 0) {
            $after = app(AttemptService::class)->unfinished($exam->id)->max('after');

            return $this->back($exam, 'error', "{$writing} candidate(s) are still writing, so results cannot be released yet."
                .($after ? ' If they have left, their exams can be submitted from '.$after->format('g:i A, j M').'; releasing then does it for you.' : ''));
        }

        // The release always goes ahead; only the email part waits while email is switched off
        $notify = $request->boolean('notify') && $exam->result_release !== 'hidden';
        $mailOn = MailGate::enabled();

        DB::transaction(function () use ($exam, $notify, $mailOn) {
            $this->ranking->persist($exam);
            $exam->update(['results_released_at' => now()]);
            Result::where('exam_id', $exam->id)->update(['released_at' => now()]);
            RegistrationLog::record($exam->id, 'results_released', 'Candidates see: '.$exam->result_release.($notify && $mailOn ? ' · candidates emailed' : ''));
        });

        if ($notify && $mailOn) {
            $left = MailBudget::noticesLeftToday();
            $this->emailCandidates($exam);

            return $this->back($exam, 'status', 'Results released. Ranks and the shortlist are saved. '.match (true) {
                $left === null => 'Emails to candidates are going out now.',
                $left === 0 => 'Today\'s bulk email limit has been reached, so candidates will be emailed when you press "Email candidates now" after '.MailBudget::resetsAtLabel().'.',
                default => "Emails to candidates are going out now, up to {$left} today. Anyone left over can be emailed tomorrow from this page.",
            });
        }

        if ($notify) {
            return $this->back($exam, 'status', 'Results released. Ranks and the shortlist are saved, and result slips are available. Email is switched off, so candidates were not emailed.');
        }

        return $this->back($exam, 'status', 'Results released. Ranks and the shortlist are saved, and result slips are available.');
    }

    /** Email (or email again) everyone who has not yet been told about the current release. */
    public function notify(Exam $exam): RedirectResponse
    {
        if (! $exam->results_released_at) {
            return $this->back($exam, 'error', 'Release the results first.');
        }

        if ($exam->result_release === 'hidden') {
            return $this->back($exam, 'error', 'This exam is set to show candidates nothing, so there is nothing to tell them.');
        }

        if (! MailBudget::canSendNotice()) {
            return $this->back($exam, 'error', 'Today\'s limit of '.MailBudget::noticeLimit().' bulk emails has been reached. Try again after '.MailBudget::resetsAtLabel().'.');
        }

        $this->emailCandidates($exam);

        $left = MailBudget::noticesLeftToday();

        return $this->back($exam, 'status', 'Emails are going out to candidates who have not been told yet'
            .($left === null ? '.' : ", up to {$left} more today. Anyone left over can be emailed tomorrow."));
    }

    /** Runs after the page has been sent, so the officer is not left waiting on the mail server. */
    private function emailCandidates(Exam $exam): void
    {
        dispatch(fn () => app(ResultNotifier::class)->notify($exam->fresh()))->afterResponse();
    }

    public function withdraw(Exam $exam): RedirectResponse
    {
        DB::transaction(function () use ($exam) {
            $exam->update(['results_released_at' => null]);
            Result::where('exam_id', $exam->id)->update(['released_at' => null]);
            RegistrationLog::record($exam->id, 'results_withdrawn');
        });

        return $this->back($exam, 'status', 'Release withdrawn. Results are hidden from candidates again.');
    }

    public function recalculate(Exam $exam): RedirectResponse
    {
        $this->ranking->persist($exam);

        return $this->back($exam, 'status', 'Ranks and the shortlist recalculated and saved.');
    }

    // ---- Exports and slips ----

    public function export(Exam $exam): StreamedResponse
    {
        $exam->load('sections');
        $rows = $this->rows($exam);

        $header = ['Rank', 'File / application no.', 'Surname', 'First name', 'Cadre', 'Department', 'Sitting'];
        foreach ($exam->sections as $s) {
            $header[] = $s->title.' (marks)';
        }
        array_push($header, 'Score from answers', 'Tab-away penalty', 'Penalty waived', 'Total marks', 'Out of', 'Percentage', 'Result', 'Shortlisted', 'Submitted at', 'Tab-switch flags');

        $filename = Str::slug($exam->title).'-results.csv';

        return response()->streamDownload(function () use ($rows, $exam, $header) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads accented names correctly
            fputcsv($out, $header, ',', '"', '');

            foreach ($rows as $row) {
                $r = $row['result'];
                $line = [$row['rank'], $row['number'], $row['candidate']->surname ?? '', $row['candidate']->first_name ?? '', trim(($row['candidate']->cadre ?? '').' '.($row['candidate']->level ?? '')), $row['candidate']->department ?? '', $row['sitting'] ?? ''];

                foreach ($exam->sections as $s) {
                    $line[] = (float) ($r->sections->firstWhere('exam_section_id', $s->id)?->marks ?? 0);
                }

                array_push($line, $r->rawMarks(), $r->penaltyApplied(), $r->hasPenalty() && $r->penalty_waived ? 'Yes' : '', (float) $r->total_marks, (float) $r->max_marks, (float) $r->percentage, $r->passed ? 'Pass' : 'Fail', $row['shortlisted'] ? 'Yes' : '', $r->attempt->submitted_at?->format('Y-m-d H:i'), $row['flags']);
                fputcsv($out, $line, ',', '"', '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function print(Exam $exam): View
    {
        $exam->load('category', 'sections');

        return view('results.print', ['exam' => $exam, 'rows' => $this->rows($exam)]);
    }

    public function slips(Exam $exam): View|RedirectResponse
    {
        return $this->slipPages($exam, $this->rows($exam));
    }

    public function slip(Result $result): View|RedirectResponse
    {
        $exam = Exam::with('sections')->findOrFail($result->exam_id);

        return $this->slipPages($exam, $this->rows($exam)->filter(fn ($r) => $r['result']->id === $result->id)->values());
    }

    // ---- Helpers ----

    private function slipPages(Exam $exam, $rows): View|RedirectResponse
    {
        if (! $exam->results_released_at) {
            return $this->back($exam, 'error', 'Release the results first. Slips are only available once results are released.');
        }
        if ($exam->result_release === 'hidden') {
            return $this->back($exam, 'error', 'This exam is set to show candidates nothing. Change "What candidates see" on the exam to pass/fail or full breakdown to print slips.');
        }

        return view('results.slips', ['exam' => $exam->load('sections'), 'rows' => $rows]);
    }

    /** Ranked results with the candidate's details, ready for the screens and exports. */
    private function rows(Exam $exam)
    {
        $ranked = $this->ranking->ranked($exam);
        $registrations = $ranked->map(fn ($row) => $row['result']->attempt->registration);

        $staff = StaffCandidate::whereIn('id', $registrations->where('candidate_type', 'staff')->pluck('candidate_id'))->get()->keyBy('id');
        $applicants = Applicant::whereIn('id', $registrations->where('candidate_type', 'applicant')->pluck('candidate_id'))->get()->keyBy('id');

        $flags = AttemptEvent::whereIn('attempt_id', $ranked->map(fn ($r) => $r['result']->attempt_id))
            ->where('event_type', 'tab_hidden')
            ->select('attempt_id', DB::raw('count(*) as c'))->groupBy('attempt_id')->pluck('c', 'attempt_id');

        return $ranked->map(function ($row) use ($staff, $applicants, $flags) {
            $registration = $row['result']->attempt->registration;
            $candidate = $registration->candidate_type === 'staff' ? $staff[$registration->candidate_id] ?? null : $applicants[$registration->candidate_id] ?? null;

            return $row + [
                'candidate' => $candidate ?? new StaffCandidate,
                'registration' => $registration,
                'name' => $candidate?->full_name ?? '–',
                'number' => $candidate?->file_number ?? $candidate?->application_number ?? '',
                'sitting' => $registration->examSession?->name,
                'sittingId' => $registration->exam_session_id,
                'flags' => (int) ($flags[$row['result']->attempt_id] ?? 0),
            ];
        });
    }

    private function sittingAverages($rows): array
    {
        return $rows->groupBy('sittingId')->map(fn ($group) => [
            'name' => $group->first()['sitting'] ?? '–',
            'count' => $group->count(),
            'average' => round($group->avg(fn ($r) => (float) $r['result']->percentage), 1),
        ])->sortBy('name')->values()->all();
    }

    private function back(Exam $exam, string $key, string $message): RedirectResponse
    {
        return redirect()->route('results.exams.show', $exam)->with($key, $message);
    }
}
