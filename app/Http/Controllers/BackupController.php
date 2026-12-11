<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\DatabaseBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Hands out encrypted database backups: to the super admin, and to the nightly backup job. */
class BackupController extends Controller
{
    /** The super admin's "Download a backup" button on System settings. */
    public function download(): BinaryFileResponse|RedirectResponse
    {
        if (! DatabaseBackup::isConfigured()) {
            return back()->with('error', 'Backups are not set up yet. Set BACKUP_PASSWORD on the server first.');
        }

        return $this->send('Downloaded a database backup');
    }

    /** For the nightly job. Answers only to the right token, and looks like a missing page otherwise. */
    public function pull(Request $request): BinaryFileResponse
    {
        $token = (string) config('backup.token');

        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 404);
        abort_unless(DatabaseBackup::isConfigured(), 503, 'Backups are not set up yet. Set BACKUP_PASSWORD on the server.');

        return $this->send('The nightly backup job fetched a database backup');
    }

    private function send(string $summary): BinaryFileResponse
    {
        $backup = DatabaseBackup::create();

        Audit::record('backup.downloaded', 'settings', $summary, [
            'meta' => ['tables' => $backup['tables'], 'rows' => $backup['rows'], 'bytes' => filesize($backup['path'])],
        ]);

        return response()->download($backup['path'], DatabaseBackup::fileName(), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }
}
