<?php

namespace App\Services;

use App\Models\Applicant;
use App\Models\Attempt;
use App\Models\AttemptSnapshot;
use App\Models\AttemptSoundClip;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\StaffCandidate;
use App\Support\OrgType;
use App\Support\Snapshots;
use App\Support\SoundClips;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the invigilator's live view shows: for each candidate admitted to a sitting, whether their
 * exam page is in touch, how far they have got and how much time they have left. Read only.
 */
class LiveSitting
{
    /** The page refreshes this often. The exam page itself checks in every 15 seconds. */
    public const REFRESH_SECONDS = 12;

    /** No word from the exam page for this long (three missed check-ins) and the candidate shows as out of touch. */
    public const QUIET_AFTER_SECONDS = TabAwayService::HEARTBEAT_GAP_SECONDS;

    /** Shown in this order in the summary, and as each candidate's state. */
    public const STATES = [
        'quiet' => 'No contact',
        'away' => 'Left the exam page',
        'online' => 'Writing',
        'paused' => 'Paused',
        'waiting' => 'Not started',
        'finished' => 'Finished',
    ];

    /**
     * One row per candidate who is admitted, writing or finished, by seat.
     *
     * @return Collection<int, array{registration: ExamRegistration, candidate: StaffCandidate|Applicant|null, state: string, answered: int, total: int, seconds_left: ?int, last_contact: ?CarbonInterface, times_away: int, finished_at: ?CarbonInterface, submit_reason: ?string, photos: bool, photo: ?AttemptSnapshot, camera: ?string, listens: bool, clips: int, noise_at: ?CarbonInterface, microphone: ?string}>
     */
    public function rows(ExamSession $sitting): Collection
    {
        $sitting->loadMissing('exam.sections');
        $wholeExam = $sitting->exam->isWholeExamTimed();
        $now = now();
        // While the sitting is paused no clock runs: time left is what it was when the pause began
        $clock = $sitting->paused_at ?? $now;

        $registrations = ExamRegistration::where('exam_session_id', $sitting->id)
            ->whereIn('status', ['admitted', 'in_progress', 'completed'])
            ->get();

        $attempts = Attempt::whereIn('exam_registration_id', $registrations->pluck('id'))
            ->where('status', '!=', 'void')
            ->withCount([
                'questions as total_questions',
                'questions as answered_questions' => fn ($q) => $q->whereNotNull('answered_at'),
                'events as times_away' => fn ($q) => $q->where('event_type', 'tab_hidden'),
                'events as times_back' => fn ($q) => $q->where('event_type', 'tab_visible'),
            ])
            ->withSum(['questions as unserved_seconds' => fn ($q) => $q->where('status', 'pending')->whereNull('deadline_at')], 'seconds_allowed')
            ->withMax(['questions as current_deadline' => fn ($q) => $q->where('status', 'pending')->whereNotNull('deadline_at')], 'deadline_at')
            ->orderBy('attempt_no')
            ->get()
            ->keyBy('exam_registration_id'); // the latest attempt wins

        // On an exam that takes webcam photos, the latest of each candidate
        $photos = Snapshots::takenFor($sitting->exam)
            ? AttemptSnapshot::whereIn('id', AttemptSnapshot::whereIn('attempt_id', $attempts->pluck('id'))->groupBy('attempt_id')->selectRaw('max(id)'))->get()->keyBy('attempt_id')
            : null;

        // On an exam that keeps sound clips, each candidate's latest clip and how many
        $clips = SoundClips::takenFor($sitting->exam)
            ? AttemptSoundClip::whereIn('attempt_id', $attempts->pluck('id'))->groupBy('attempt_id')
                ->selectRaw('attempt_id, count(*) as clips, max(taken_at) as latest')->get()->keyBy('attempt_id')
            : null;

        $candidates = [
            'staff' => StaffCandidate::whereIn('id', $registrations->where('candidate_type', 'staff')->pluck('candidate_id'))->get()->keyBy('id'),
            'applicant' => Applicant::whereIn('id', $registrations->where('candidate_type', 'applicant')->pluck('candidate_id'))->get()->keyBy('id'),
        ];

        return $registrations
            ->sortBy(fn (ExamRegistration $r) => (int) $r->seat_number)
            ->map(function (ExamRegistration $registration) use ($attempts, $candidates, $sitting, $wholeExam, $clock, $now, $photos, $clips) {
                $attempt = $attempts->get($registration->id);
                $sound = $attempt ? $clips?->get($attempt->id) : null;
                $lastClip = $sound?->latest ? Carbon::parse($sound->latest) : null;
                $lastContact = $attempt ? collect([$attempt->last_heartbeat_at, $attempt->last_seen_at])->filter()->max() : null;
                $running = $attempt?->status === 'in_progress';

                return [
                    'registration' => $registration,
                    'candidate' => $candidates[$registration->candidate_type][$registration->candidate_id] ?? null,
                    'state' => match (true) {
                        ! $attempt => 'waiting',
                        ! $running => 'finished',
                        $sitting->isPaused() => 'paused',
                        $attempt->times_away > $attempt->times_back => 'away',
                        ! $lastContact || $lastContact->lt($now->copy()->subSeconds(self::QUIET_AFTER_SECONDS)) => 'quiet',
                        default => 'online',
                    },
                    'answered' => (int) ($attempt?->answered_questions ?? 0),
                    'total' => (int) ($attempt?->total_questions ?? 0),
                    'seconds_left' => $running ? $this->secondsLeft($attempt, $registration, $sitting, $wholeExam, $clock) : null,
                    'last_contact' => $lastContact,
                    'times_away' => (int) ($attempt?->times_away ?? 0),
                    'finished_at' => $running ? null : $attempt?->submitted_at,
                    'submit_reason' => $running ? null : $attempt?->submit_reason,
                    'photos' => $photos !== null,
                    'photo' => $attempt ? $photos?->get($attempt->id) : null,
                    'camera' => $attempt?->camera,
                    'listens' => $clips !== null,
                    'clips' => (int) ($sound?->clips ?? 0),
                    'noise_at' => $lastClip?->gt($now->copy()->subSeconds(SoundClips::RECENT_SECONDS)) ? $lastClip : null,
                    'microphone' => $attempt?->microphone,
                ];
            })
            ->values();
    }

    /**
     * How many candidates are in each state.
     *
     * @param  Collection<int, array{state: string}>  $rows
     * @return array<string, int>
     */
    public function summary(Collection $rows): array
    {
        $counts = $rows->countBy('state');

        return collect(self::STATES)->map(fn ($label, $state) => (int) ($counts[$state] ?? 0))->all();
    }

    /**
     * The live view's charts, in the shape x-chart takes: candidates by state, and how far along
     * and how much time is left for those still writing.
     *
     * @param  Collection<int, array{state: string, answered: int, total: int, seconds_left: ?int}>  $rows
     * @param  array<string, int>  $summary
     * @return array{states: array<string, mixed>, progress: array<string, mixed>, time: array<string, mixed>}
     */
    public function charts(Collection $rows, array $summary): array
    {
        $writing = $rows->filter(fn (array $row) => in_array($row['state'], ['online', 'away', 'quiet', 'paused'], true));

        $progress = ['Under 25%' => 0, '25–49%' => 0, '50–74%' => 0, '75–99%' => 0, 'All answered' => 0];
        foreach ($writing->where('total', '>', 0) as $row) {
            $share = $row['answered'] / $row['total'] * 100;
            $progress[match (true) {
                $share >= 100 => 'All answered',
                $share >= 75 => '75–99%',
                $share >= 50 => '50–74%',
                $share >= 25 => '25–49%',
                default => 'Under 25%',
            }]++;
        }

        $time = ['Under 5 min' => 0, '5–15 min' => 0, '15–30 min' => 0, '30–60 min' => 0, 'Over an hour' => 0];
        foreach ($writing->whereNotNull('seconds_left') as $row) {
            $minutes = $row['seconds_left'] / 60;
            $time[match (true) {
                $minutes < 5 => 'Under 5 min',
                $minutes < 15 => '5–15 min',
                $minutes < 30 => '15–30 min',
                $minutes <= 60 => '30–60 min',
                default => 'Over an hour',
            }]++;
        }

        return [
            'states' => [
                'label' => ucfirst(OrgType::people()).' in this sitting by what they are doing now',
                'type' => 'doughnut', 'centre' => 'Admitted', 'height' => 180,
                'labels' => array_values(self::STATES),
                // The two that need someone to walk over keep the warning colours, as in the list
                'series' => [['label' => ucfirst(OrgType::people()), 'data' => array_values($summary), 'colour' => ['bad', 'warn', 1, 2, 'muted', 3]]],
                'empty' => 'Nobody has been admitted to this sitting yet.',
            ],
            'progress' => [
                'label' => ucfirst(OrgType::people()).' still writing, by the share of questions answered',
                'type' => 'bar', 'height' => 200,
                'labels' => array_keys($progress),
                'series' => [['label' => ucfirst(OrgType::people()), 'data' => $writing->isEmpty() ? [] : array_values($progress), 'colour' => 1]],
                'empty' => 'No one is writing yet.',
            ],
            'time' => [
                'label' => ucfirst(OrgType::people()).' still writing, by the time they have left',
                'type' => 'bar', 'height' => 200,
                'labels' => array_keys($time),
                'series' => [['label' => ucfirst(OrgType::people()), 'data' => $writing->isEmpty() ? [] : array_values($time), 'colour' => 1]],
                'empty' => 'No one is writing yet.',
            ],
        ];
    }

    private function secondsLeft(Attempt $attempt, ExamRegistration $registration, ExamSession $sitting, bool $wholeExam, CarbonInterface $clock): int
    {
        if ($wholeExam) {
            if (! $attempt->deadline_at) {
                // Still on the start screen: the clock has not begun
                return (int) round($sitting->exam->totalSeconds() * (float) ($registration->extra_time_multiplier ?: 1));
            }

            return max(0, (int) $clock->diffInSeconds($attempt->deadline_at, false));
        }

        // One timer per question: what is left on the current one, and the full time of those still to come
        $current = $attempt->current_deadline ? max(0, (int) $clock->diffInSeconds(Carbon::parse($attempt->current_deadline), false)) : 0;

        return $current + (int) $attempt->unserved_seconds;
    }
}
