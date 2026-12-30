<?php

namespace App\Support;

use App\Enums\AddOn;
use App\Models\Attempt;
use App\Models\AttemptSoundClip;
use App\Models\Exam;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sound clips, an add-on: on an exam that asks for them, the exam page listens to the candidate's
 * microphone for the whole exam, measuring the sound on the computer only. Nothing is sent while it is
 * quiet; when there is talking or noise well above the room's usual level, it sends a short clip.
 * Kept on the organisation's private uploads disk for KEEP_DAYS, then deleted (exams:delete-snapshots).
 * A candidate with no microphone, or who refuses it, still writes: the attempt records why.
 */
class SoundClips
{
    public const FOLDER = 'sound-clips';

    public const KEEP_DAYS = Snapshots::KEEP_DAYS;

    /** How long each clip lasts */
    public const CLIP_SECONDS = 15;

    /** The most clips kept for one candidate in one exam */
    public const MOST_PER_ATTEMPT = 40;

    /** The largest clip taken, in kilobytes: the page sends about 45 */
    public const MAX_KB = 400;

    /** Closer together than this, a clip is not kept */
    public const FEWEST_SECONDS_APART = 30;

    /** A clip in this many seconds shows the candidate as noisy in the live view */
    public const RECENT_SECONDS = 120;

    /** What browsers record in: WebM in most, MP4 in Safari, Ogg in some others */
    public const MIME_TYPES = ['audio/webm', 'video/webm', 'audio/ogg', 'audio/mp4', 'video/mp4'];

    public const MICROPHONE_LABELS = [
        'working' => 'Microphone on',
        'refused' => 'Microphone refused',
        'missing' => 'No microphone',
    ];

    public static function takenFor(Exam $exam): bool
    {
        return $exam->sound_clips && AddOns::has(AddOn::SoundClips);
    }

    /** Keep a clip, unless the last one was moments ago or the candidate already has the most. */
    public static function store(Attempt $attempt, UploadedFile $clip, int $seconds, int $loudness): ?AttemptSoundClip
    {
        $kept = $attempt->soundClips();
        $last = (clone $kept)->max('taken_at');

        if ((clone $kept)->count() >= self::MOST_PER_ATTEMPT
            || ($last !== null && now()->diffInSeconds($last, true) < self::FEWEST_SECONDS_APART)) {
            return null;
        }

        $mime = (string) $clip->getMimeType();
        $extension = match (true) {
            str_contains($mime, 'mp4') => 'm4a',
            str_contains($mime, 'ogg') => 'ogg',
            default => 'webm',
        };
        $path = DocumentStorage::disk()->putFileAs(self::FOLDER.'/'.$attempt->id, $clip, Str::uuid().'.'.$extension);
        $attempt->forceFill(['microphone' => 'working'])->save();

        return $attempt->soundClips()->create([
            'path' => $path,
            'mime' => Str::limit($mime, 40, ''),
            'size_bytes' => (int) $clip->getSize(),
            'seconds' => max(1, min($seconds, self::CLIP_SECONDS + 5)),
            'loudness' => max(0, min($loudness, 100)),
            'taken_at' => now(),
        ]);
    }

    public static function url(AttemptSoundClip $clip): string
    {
        return route('invigilator.sound-clip', $clip);
    }

    public static function serve(AttemptSoundClip $clip): StreamedResponse
    {
        abort_unless(DocumentStorage::disk()->exists($clip->path), 404);

        return DocumentStorage::disk()->response($clip->path, null, ['Content-Type' => str_starts_with($clip->mime, 'video/') ? str_replace('video/', 'audio/', $clip->mime) : $clip->mime, 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Delete clips older than KEEP_DAYS. @return int how many */
    public static function deleteOld(): int
    {
        $deleted = 0;

        AttemptSoundClip::where('taken_at', '<', now()->subDays(self::KEEP_DAYS))->chunkById(500, function ($clips) use (&$deleted) {
            DocumentStorage::disk()->delete($clips->pluck('path')->all());
            AttemptSoundClip::whereKey($clips->modelKeys())->delete();
            $deleted += $clips->count();
        });

        return $deleted;
    }
}
