<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The disk that holds applicant passports and credentials.
 *
 * Set DOCUMENTS_DISK in .env: "local" for development, or "documents" / "s3" on a host
 * where the container's own disk is wiped on every deploy (e.g. Render).
 */
class DocumentStorage
{
    public static function name(): string
    {
        return (string) config('filesystems.documents_disk', 'local');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::name());
    }
}
