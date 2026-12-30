<?php

namespace App\Console\Commands;

use App\Support\Snapshots;
use App\Support\SoundClips;
use Illuminate\Console\Command;

/**
 * Deletes webcam photos and sound clips once they are older than Snapshots::KEEP_DAYS. Scheduled daily in
 * routes/console.php, inside every organisation when there are several.
 */
class DeleteSnapshots extends Command
{
    protected $signature = 'exams:delete-snapshots';

    protected $description = 'Delete webcam photos and sound clips of candidates once they are '.Snapshots::KEEP_DAYS.' days old';

    public function handle(): int
    {
        $photos = Snapshots::deleteOld();
        $clips = SoundClips::deleteOld();

        $this->info($photos === 1 ? '1 photo deleted.' : "{$photos} photos deleted.");
        $this->info($clips === 1 ? '1 sound clip deleted.' : "{$clips} sound clips deleted.");

        return self::SUCCESS;
    }
}
