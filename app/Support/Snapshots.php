<?php

namespace App\Support;

use App\Enums\AddOn;
use App\Models\Attempt;
use App\Models\AttemptSnapshot;
use App\Models\Exam;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Webcam snapshots, an add-on: on an exam that asks for them, the exam page takes a small photo of
 * the candidate at the start, then about every few minutes, and when they come back to the exam tab.
 * Kept on the organisation's private uploads disk for KEEP_DAYS, then deleted (exams:delete-snapshots).
 * A candidate with no camera, or who refuses it, still writes: the attempt records why there are none.
 */
class Snapshots
{
    public const FOLDER = 'snapshots';

    /** How long photos are kept */
    public const KEEP_DAYS = 90;

    /** The largest photo taken, in kilobytes: the page sends about 15 */
    public const MAX_KB = 200;

    /** The page takes one at a random moment in each stretch of this many seconds */
    public const EVERY_SECONDS = 300;

    /** Closer together than this, a photo is not kept, so a page cannot fill the disk */
    public const FEWEST_SECONDS_APART = 20;

    public const REASONS = ['start', 'interval', 'return'];

    public const CAMERA_LABELS = [
        'working' => 'Camera on',
        'refused' => 'Camera refused',
        'missing' => 'No camera',
    ];

    public static function takenFor(Exam $exam): bool
    {
        return $exam->webcam_snapshots && AddOns::has(AddOn::WebcamSnapshots);
    }

    /** Keep a photo, unless the last one was only moments ago. */
    public static function store(Attempt $attempt, UploadedFile $photo, string $reason): ?AttemptSnapshot
    {
        $last = $attempt->snapshots()->max('taken_at');

        if ($last !== null && now()->diffInSeconds($last, true) < self::FEWEST_SECONDS_APART) {
            return null;
        }

        $path = DocumentStorage::disk()->putFileAs(self::FOLDER.'/'.$attempt->id, $photo, Str::uuid().'.jpg');
        $attempt->forceFill(['camera' => 'working'])->save();

        return $attempt->snapshots()->create([
            'path' => $path,
            'reason' => $reason,
            'size_bytes' => (int) $photo->getSize(),
            'taken_at' => now(),
        ]);
    }

    public static function url(AttemptSnapshot $snapshot): string
    {
        return route('invigilator.snapshot', $snapshot);
    }

    public static function serve(AttemptSnapshot $snapshot): StreamedResponse
    {
        abort_unless(DocumentStorage::disk()->exists($snapshot->path), 404);

        // A photo never changes at its address, and the live view shows it again every few seconds
        return DocumentStorage::disk()->response($snapshot->path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** Delete photos older than KEEP_DAYS. @return int how many */
    public static function deleteOld(): int
    {
        $deleted = 0;

        AttemptSnapshot::where('taken_at', '<', now()->subDays(self::KEEP_DAYS))->chunkById(500, function ($snapshots) use (&$deleted) {
            DocumentStorage::disk()->delete($snapshots->pluck('path')->all());
            AttemptSnapshot::whereKey($snapshots->modelKeys())->delete();
            $deleted += $snapshots->count();
        });

        return $deleted;
    }
}
