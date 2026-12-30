<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Time away from the exam tab, measured on the server.
 *
 * The browser only says "hidden" and "visible"; it never decides how long an absence lasted.
 * Each absence runs from the server's time of a tab_hidden event to its time of the next
 * tab_visible. A heartbeat every few seconds also opens an absence the page failed to report,
 * and closes one whose return never arrived. Gaps in the heartbeat are flagged for review only.
 *
 * The penalty is worked out from these absences only while exam.tab_penalty_enabled is 1,
 * and only with the rule that was in force when the candidate submitted.
 */
class TabAwayService
{
    /**
     * How often the exam page checks in. Heartbeats are most of the requests during an exam, so
     * this sets how many candidates one server can hold; it also bounds how late a pause reaches
     * the screen, and how late an absence the page failed to report is noticed.
     */
    public const HEARTBEAT_SECONDS = 15;

    /** Heartbeats this far apart (three missed in a row) are flagged for review: the connection, or the page, went quiet. */
    public const HEARTBEAT_GAP_SECONDS = 3 * self::HEARTBEAT_SECONDS;

    public function hidden(Attempt $attempt, ?Request $request = null, string $source = 'page'): void
    {
        if ($this->openAbsence($attempt)) {
            return; // already away; a second report changes nothing
        }

        $this->record($attempt, 'tab_hidden', $request, $source === 'page' ? null : ['source' => $source]);
    }

    /** Close the open absence, if any. @return int|null seconds away, by the server's clock */
    public function visible(Attempt $attempt, ?Request $request = null, string $source = 'page'): ?int
    {
        $open = $this->openAbsence($attempt);

        if (! $open) {
            return null; // nothing to close, so nothing to record
        }

        $now = now();
        $seconds = max(0, $now->getTimestamp() - $open->created_at->getTimestamp());

        $this->record($attempt, 'tab_visible', $request, ['away_seconds' => $seconds] + ($source === 'page' ? [] : ['source' => $source]), $now);

        return $seconds;
    }

    /** Seconds away of an absence that closed in the last few seconds, for the page's "welcome back" message. */
    public function recentReturn(Attempt $attempt): ?int
    {
        $event = AttemptEvent::where('attempt_id', $attempt->id)
            ->where('event_type', 'tab_visible')
            ->where('created_at', '>=', now()->subSeconds(10))
            ->latest('id')
            ->first();

        return isset($event?->meta['away_seconds']) ? (int) $event->meta['away_seconds'] : null;
    }

    /** The exam page checks in every few seconds and says whether it can be seen. */
    public function heartbeat(Attempt $attempt, bool $isVisible, ?Request $request = null): void
    {
        $last = $attempt->last_heartbeat_at;
        $gap = $last ? now()->getTimestamp() - $last->getTimestamp() : 0;

        // A long silence while the page was not reported hidden: flag it, never charge for it
        if ($gap >= self::HEARTBEAT_GAP_SECONDS && ! $this->openAbsence($attempt)) {
            $this->record($attempt, 'heartbeat_gap', $request, ['gap_seconds' => $gap]);
        }

        if ($isVisible) {
            $this->visible($attempt, $request, 'heartbeat');
        } else {
            $this->hidden($attempt, $request, 'heartbeat');
        }

        $attempt->forceFill(['last_heartbeat_at' => now()])->save();
    }

    /** Forget the last heartbeat, for pages without one (a section introduction), so their time is not a gap. */
    public function pause(Attempt $attempt): void
    {
        if ($attempt->last_heartbeat_at) {
            $attempt->forceFill(['last_heartbeat_at' => null])->save();
        }
    }

    /**
     * Every absence, paired from the events by the server's clock. One still open when the exam
     * ended runs until submission.
     *
     * @return list<array{from: Carbon, to: Carbon, seconds: int}>
     */
    public function absences(Attempt $attempt): array
    {
        $events = AttemptEvent::where('attempt_id', $attempt->id)
            ->whereIn('event_type', ['tab_hidden', 'tab_visible'])
            ->orderBy('id')
            ->get(['event_type', 'created_at']);

        return $this->pair($events, $attempt);
    }

    /**
     * How often, and for how long in all, each candidate was away, for a list of attempts.
     *
     * @param  Collection<int, Attempt>  $attempts
     * @return Collection<int, array{times: int, seconds: int}> by attempt id
     */
    public function totals(Collection $attempts): Collection
    {
        $events = AttemptEvent::whereIn('attempt_id', $attempts->pluck('id'))
            ->whereIn('event_type', ['tab_hidden', 'tab_visible'])
            ->orderBy('id')
            ->get(['attempt_id', 'event_type', 'created_at'])
            ->groupBy('attempt_id');

        return $attempts->mapWithKeys(function (Attempt $attempt) use ($events) {
            $absences = $this->pair($events[$attempt->id] ?? collect(), $attempt);

            return [$attempt->id => ['times' => count($absences), 'seconds' => array_sum(array_column($absences, 'seconds'))]];
        });
    }

    /** "45s" or "3 min 20s" */
    public static function duration(int $seconds): string
    {
        return $seconds < 60 ? $seconds.'s' : intdiv($seconds, 60).' min'.($seconds % 60 > 0 ? ' '.($seconds % 60).'s' : '');
    }

    /**
     * @param  Collection<int, AttemptEvent>  $events  one attempt's departures and returns, in order
     * @return list<array{from: Carbon, to: Carbon, seconds: int}>
     */
    private function pair(Collection $events, Attempt $attempt): array
    {
        $absences = [];
        $from = null;

        foreach ($events as $event) {
            if ($event->event_type === 'tab_hidden') {
                $from ??= $event->created_at;
            } elseif ($from) {
                $absences[] = $this->absence($from, $event->created_at);
                $from = null;
            }
        }

        if ($from) {
            $absences[] = $this->absence($from, $attempt->submitted_at ?? now());
        }

        return $absences;
    }

    public static function isEnabled(): bool
    {
        return Settings::int('exam.tab_penalty_enabled') === 1;
    }

    /**
     * The rule to fix on a result when it is first worked out, or null while the penalty is off.
     *
     * @return array{allowed_seconds: int, free_absences: int, marks_each: int, cap: int}|null
     */
    public static function currentRule(): ?array
    {
        if (! self::isEnabled()) {
            return null;
        }

        return [
            'allowed_seconds' => Settings::int('exam.tab_allowed_seconds'),
            'free_absences' => Settings::int('exam.tab_free_absences'),
            'marks_each' => Settings::int('exam.tab_penalty_marks'),
            'cap' => Settings::int('exam.tab_penalty_cap'),
        ];
    }

    /**
     * Marks to take off, and how many absences were too long. Nothing at all while the penalty is
     * switched off, or when the result has no rule (it was submitted while the penalty was off).
     *
     * @param  array{allowed_seconds: int, free_absences: int, marks_each: int, cap: int}|null  $rule
     * @return array{marks: float, absences: int}
     */
    public function penaltyFor(Attempt $attempt, ?array $rule): array
    {
        if (! $rule || ! self::isEnabled()) {
            return ['marks' => 0.0, 'absences' => 0];
        }

        $tooLong = count(array_filter($this->absences($attempt), fn (array $a) => $a['seconds'] > (int) $rule['allowed_seconds']));
        $charged = max(0, $tooLong - (int) $rule['free_absences']);
        $marks = min((float) $rule['cap'], $charged * (float) $rule['marks_each']);

        return ['marks' => round(max(0.0, $marks), 2), 'absences' => $tooLong];
    }

    /** The absence still open, if the last visibility event is a departure. */
    private function openAbsence(Attempt $attempt): ?AttemptEvent
    {
        $last = AttemptEvent::where('attempt_id', $attempt->id)
            ->whereIn('event_type', ['tab_hidden', 'tab_visible'])
            ->latest('id')
            ->first();

        return $last?->event_type === 'tab_hidden' ? $last : null;
    }

    /** @return array{from: Carbon, to: Carbon, seconds: int} */
    private function absence(Carbon $from, Carbon $to): array
    {
        return ['from' => $from, 'to' => $to, 'seconds' => max(0, $to->getTimestamp() - $from->getTimestamp())];
    }

    private function record(Attempt $attempt, string $type, ?Request $request, ?array $meta, ?Carbon $at = null): void
    {
        AttemptEvent::create([
            'attempt_id' => $attempt->id,
            'event_type' => $type,
            'meta' => $meta,
            'ip_address' => $request?->ip(),
            'created_at' => $at ?? now(),
        ]);
    }
}
