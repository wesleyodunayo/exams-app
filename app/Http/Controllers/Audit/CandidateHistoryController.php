<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Models\AttemptEvent;
use App\Models\AuditLog;
use App\Models\ExamRegistration;
use App\Support\AuditCatalog;
use App\Support\OrgType;
use Illuminate\View\View;

class CandidateHistoryController extends Controller
{
    public function show(ExamRegistration $registration): View
    {
        $registration->load(['exam', 'examSession', 'attempts']);

        $candidate = $registration->candidate;
        $name = $candidate?->full_name ?? ucfirst(OrgType::person());
        $number = $candidate?->file_number ?? $candidate?->application_number;

        // What staff did to this registration
        $items = AuditLog::where('subject_type', 'registration')->where('subject_id', $registration->id)->get()->map(fn (AuditLog $l) => [
            'at' => $l->created_at,
            'who' => $l->actor_name ?? ($l->action === 'appeal.opened' ? $name : 'System'),
            'text' => preg_replace('/ · .*/', '', $l->summary),
            'detail' => $l->reason,
            'kind' => $l->isSensitive() ? 'warn' : 'staff',
            'ip' => $l->ip_address,
        ]);

        // What happened during the exam itself
        $events = AttemptEvent::whereIn('attempt_id', $registration->attempts->pluck('id'))->orderBy('id')->get()->map(function (AttemptEvent $e) use ($name) {
            $meta = $e->meta ?? [];
            $text = AuditCatalog::ATTEMPT_EVENTS[$e->event_type] ?? ucfirst(str_replace('_', ' ', $e->event_type));

            if ($e->event_type === 'question_timed_out' && isset($meta['position'])) {
                $text = 'Question '.$meta['position'].' timed out';
            }

            $away = isset($meta['away_seconds']) ? 'Away for '.$meta['away_seconds'].' second'.($meta['away_seconds'] == 1 ? '' : 's') : null;
            $gap = isset($meta['gap_seconds']) ? 'Nothing heard from the exam page for '.$meta['gap_seconds'].' seconds' : null;
            $byHeartbeat = ($meta['source'] ?? null) === 'heartbeat' ? 'Noticed by the page check-in' : null;

            return [
                'at' => $e->created_at,
                'who' => $name,
                'text' => $text,
                'detail' => collect([$away ?? $gap ?? (isset($meta['reason']) ? 'Reason: '.str_replace('_', ' ', $meta['reason']) : null), $byHeartbeat])->filter()->implode(' · ') ?: null,
                'kind' => in_array($e->event_type, ['tab_hidden', 'fullscreen_exit', 'window_blur', 'heartbeat_gap'], true) ? 'flag' : 'candidate',
                'ip' => $e->ip_address,
            ];
        });

        return view('audit.registration', [
            'registration' => $registration,
            'name' => $name,
            'number' => $number,
            'timeline' => $items->concat($events)->sortBy(fn ($i) => $i['at']->getTimestamp() * 1000 + 0)->values(),
            'flags' => $events->where('kind', 'flag')->count(),
        ]);
    }
}
