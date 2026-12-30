<?php

namespace App\Enums;

use App\Support\OrgType;

/** The extras an exam or the organisation can use. */
enum AddOn: string
{
    case QuestionAnalytics = 'question_analytics';
    case WebcamSnapshots = 'webcam_snapshots';
    case SoundClips = 'sound_clips';
    case PracticeTests = 'practice_tests';

    public function label(): string
    {
        return match ($this) {
            self::QuestionAnalytics => 'Question analytics',
            self::WebcamSnapshots => 'Webcam snapshots',
            self::SoundClips => 'Sound clips',
            self::PracticeTests => 'Practice tests',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::QuestionAnalytics => 'How well each question tells stronger and weaker '.OrgType::people().' apart, and how often each answer was chosen.',
            self::WebcamSnapshots => 'Photos of each '.OrgType::person().' from their camera during exams that ask for them, for invigilators and exam officers to check. Kept for 90 days.',
            self::SoundClips => 'Listens to each '.OrgType::person().'\'s microphone during exams that ask for it, and keeps short clips only when there is talking or noise. Kept for 90 days.',
            self::PracticeTests => 'A practice bank kept apart from exam questions, and practice tests students reach with access codes you give out or sell.',
        };
    }
}
