<?php

namespace App\Http\Middleware;

use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While an exam is at an exam-hall server, nothing about it changes here: not its sections, sittings,
 * papers or candidates, and nobody is checked in. Looking is still fine. The hall's own pages are
 * left alone, as they are how it comes back.
 */
class EnsureExamNotInHall
{
    public const MESSAGE = 'This exam is at the exam hall, so it cannot be changed here until its results come back.';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || str_starts_with((string) $request->route()?->getName(), 'officer.exams.hall.')) {
            return $next($request);
        }

        $exam = $this->examOf($request);

        if ($exam?->isInHall()) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MESSAGE], 423)
                : back()->with('error', self::MESSAGE);
        }

        return $next($request);
    }

    private function examOf(Request $request): ?Exam
    {
        $route = $request->route();
        $exam = $route?->parameter('exam');
        $sitting = $route?->parameter('sitting');
        $registration = $route?->parameter('registration');

        return match (true) {
            $exam instanceof Exam => $exam,
            $sitting instanceof ExamSession => $sitting->exam,
            $registration instanceof ExamRegistration => $registration->exam,
            default => null,
        };
    }
}
