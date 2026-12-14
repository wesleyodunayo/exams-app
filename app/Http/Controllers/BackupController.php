<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\DatabaseBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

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

    /**
     * Replace everything on this site with an uploaded backup: how the results of an exam run on the
     * exam-hall server come back online, on a host with no shell. All or nothing: on any problem,
     * nothing changes.
     */
    public function restore(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'backup' => ['required', 'file', 'max:65536'],
            'backup_password' => ['required', 'string'],
            'confirm' => ['required', 'in:REPLACE'],
        ], [
            'backup.required' => 'Choose the backup file to restore.',
            'backup.max' => 'That file is too big to be an ExamSphere backup.',
            'confirm.in' => 'Type REPLACE in capitals to confirm.',
            'confirm.required' => 'Type REPLACE in capitals to confirm.',
        ], ['backup_password' => 'backup password']);

        // A large backup takes a while to write on a small server
        set_time_limit(0);

        try {
            $result = DatabaseBackup::restore($request->file('backup')->getRealPath(), $data['backup_password']);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }

            return back()->withErrors(['backup' => ($e instanceof RuntimeException ? $e->getMessage() : 'The backup could not be restored.').' Nothing was changed.']);
        }

        $made = Carbon::parse($result['created_at'])->timezone(config('app.timezone'))->format('j M Y, g:i A');
        $rows = array_sum($result['tables']);

        // Recorded after the restore, so the entry is not replaced along with the rest of the log
        Audit::record('backup.restored', 'settings', "Replaced all data with a backup made {$made}", [
            'meta' => ['backup_made' => $result['created_at'], 'tables' => count($result['tables']), 'rows' => $rows, 'skipped_tables' => $result['skipped_tables'], 'dropped_columns' => $result['dropped_columns']],
        ]);

        return redirect()->route('admin.settings.edit')->with('status', "Restored the backup made {$made}: {$rows} rows in ".count($result['tables']).' tables.');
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
