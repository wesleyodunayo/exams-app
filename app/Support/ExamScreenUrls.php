<?php

namespace App\Support;

/**
 * Where the exam page sends its requests. The real exam and the practice exam use the same page
 * and screens, each with its own set of addresses, so a practice run can never reach a real attempt.
 */
final class ExamScreenUrls
{
    /** @return array{take: string, save: string, event: string, state: string, begin: string, next: string} */
    public static function real(): array
    {
        return [
            'take' => route('candidate.exam.take'),
            'save' => route('candidate.exam.answer'),
            'event' => route('candidate.exam.event'),
            'state' => route('candidate.exam.state'),
            'begin' => route('candidate.exam.section-begin'),
            'next' => route('candidate.exam.next'),
        ];
    }

    /** @return array{take: string, save: string, event: string, state: string, begin: string, next: string} */
    public static function practice(): array
    {
        return [
            'take' => route('practice.take'),
            'save' => route('practice.answer'),
            'event' => route('practice.event'),
            'state' => route('practice.state'),
            'begin' => route('practice.begin'),
            'next' => route('practice.next'),
        ];
    }
}
