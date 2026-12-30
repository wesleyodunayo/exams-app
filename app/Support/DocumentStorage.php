<?php

namespace App\Support;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The disk that holds applicant passport photos and documents.
 *
 * Set DOCUMENTS_DISK in .env: "local" for development, "r2" on Render (whose own disk is
 * wiped on every deploy). Files are private and only ever served through the portals.
 *
 * R2's free plan holds 10 GB and has no spending cap, so the "Document storage limit"
 * setting stops new uploads before that is reached.
 */
class DocumentStorage
{
    public static function name(): string
    {
        return (string) config('filesystems.documents_disk', 'local');
    }

    /** Whether files are kept away from this computer, as on the online site. */
    public static function isInTheCloud(): bool
    {
        return config('filesystems.disks.'.self::name().'.driver') !== 'local';
    }

    public static function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::name());

        return $disk;
    }

    /** Show a stored file in the browser, from whichever disk holds it. Never cached. */
    public static function serve(?string $path, ?string $name = null): StreamedResponse
    {
        abort_unless($path && self::disk()->exists($path), 404, 'This file is no longer stored. Ask the applicant to upload it again.');

        return self::disk()->response($path, $name, ['Cache-Control' => 'private, no-store']);
    }

    /** Bytes held for all applicants: documents and passport photos. */
    public static function usedBytes(): int
    {
        return (int) ApplicantDocument::sum('size_bytes') + (int) Applicant::sum('passport_size_bytes');
    }

    /** The "Document storage limit" setting, in bytes. */
    public static function limitBytes(): int
    {
        return Settings::int('intern.document_storage_limit_mb') * 1024 * 1024;
    }

    /** Whether this many more bytes still fit under the limit. */
    public static function hasRoomFor(int $bytes): bool
    {
        return self::usedBytes() + $bytes <= self::limitBytes();
    }

    /** "1.2 GB", "340 MB" */
    public static function human(int $bytes): string
    {
        return $bytes >= 1024 ** 3
            ? round($bytes / 1024 ** 3, 1).' GB'
            : max(0, (int) round($bytes / 1024 ** 2)).' MB';
    }
}
