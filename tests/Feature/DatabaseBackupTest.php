<?php

use App\Models\AuditLog;
use App\Models\ExamCategory;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\DatabaseBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

const BACKUP_PASSWORD = 'correct horse battery';

beforeEach(function () {
    config(['backup.password' => BACKUP_PASSWORD, 'backup.token' => 'nightly-token-123']);
});

function backupAdmin(string $role = 'super_admin'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

it('restores exactly what was backed up, including accents and binary data', function () {
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nursing Officer I', 'code' => 'NO1']);
    StaffCandidate::create(['file_number' => 'F/001', 'surname' => 'Ọlábísí', 'first_name' => 'Adé', 'cadre' => 'Nursing', 'level' => 'I']);
    $binary = random_bytes(64);
    DB::table('audit_logs')->insert(['category' => 'settings', 'action' => 'test', 'summary' => 'binary', 'reason' => $binary]);
    $before = DB::table('staff_candidates')->get()->map(fn ($r) => (array) $r)->all();

    $backup = DatabaseBackup::create();
    expect(file_get_contents($backup['path']))->not->toContain('Ọlábísí');

    StaffCandidate::query()->forceDelete();
    $category->update(['name' => 'Changed']);
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Added later', 'code' => 'LATE']);

    $result = DatabaseBackup::restore($backup['path'], BACKUP_PASSWORD);

    expect(DB::table('staff_candidates')->get()->map(fn ($r) => (array) $r)->all())->toBe($before)
        ->and(ExamCategory::pluck('name')->all())->toBe(['Nursing Officer I'])
        ->and(DB::table('audit_logs')->where('action', 'test')->value('reason'))->toBe($binary)
        ->and($result['tables']['staff_candidates'])->toBe(1)
        ->and($result['tables'])->not->toHaveKey('sessions');
});

it('handles a backup larger than one encrypted piece', function () {
    // Random text barely compresses, so this spans more than one 1 MB piece
    foreach (range(1, 4) as $i) {
        DB::table('audit_logs')->insert(['category' => 'settings', 'action' => 'big', 'summary' => 'big', 'reason' => base64_encode(random_bytes(400000))]);
    }
    $reasons = DB::table('audit_logs')->where('action', 'big')->orderBy('id')->pluck('reason')->all();

    $backup = DatabaseBackup::create();
    expect(filesize($backup['path']))->toBeGreaterThan(1048576);

    DB::table('audit_logs')->delete();
    DatabaseBackup::restore($backup['path'], BACKUP_PASSWORD);

    expect(DB::table('audit_logs')->where('action', 'big')->orderBy('id')->pluck('reason')->all())->toBe($reasons);
});

it('refuses a wrong password, a cut-short file and a changed byte, and changes nothing', function () {
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Kept', 'code' => 'KEEP']);
    $backup = DatabaseBackup::create();
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Made after the backup', 'code' => 'NEW']);
    $bytes = file_get_contents($backup['path']);

    $short = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($short, substr($bytes, 0, -10));
    $changed = tempnam(sys_get_temp_dir(), 'bk');
    $bytes[strlen($bytes) - 5] = chr(ord($bytes[strlen($bytes) - 5]) ^ 1);
    file_put_contents($changed, $bytes);

    expect(fn () => DatabaseBackup::restore($backup['path'], 'not the password'))->toThrow(RuntimeException::class, 'Wrong password')
        ->and(fn () => DatabaseBackup::restore($short, BACKUP_PASSWORD))->toThrow(RuntimeException::class)
        ->and(fn () => DatabaseBackup::restore($changed, BACKUP_PASSWORD))->toThrow(RuntimeException::class, 'damaged');

    expect(ExamCategory::pluck('name')->sort()->values()->all())->toBe(['Kept', 'Made after the backup']);
});

it('will not make a backup without a long enough password', function () {
    config(['backup.password' => 'short']);

    expect(DatabaseBackup::isConfigured())->toBeFalse()
        ->and(fn () => DatabaseBackup::create())->toThrow(RuntimeException::class, 'BACKUP_PASSWORD');
});

it('gives the nightly job a backup only with the right token, and audits it', function () {
    $this->get(route('backup.pull'))->assertNotFound();
    $this->withToken('wrong')->get(route('backup.pull'))->assertNotFound();

    config(['backup.token' => '']);
    $this->withToken('')->get(route('backup.pull'))->assertNotFound();
    config(['backup.token' => 'nightly-token-123']);

    $response = $this->withToken('nightly-token-123')->get(route('backup.pull'))->assertOk();
    expect(file_get_contents($response->baseResponse->getFile()->getPathname()))->toStartWith("ESBACKUP1\n")
        ->and(AuditLog::where('action', 'backup.downloaded')->exists())->toBeTrue();
});

it('lets only the super admin download a backup from System settings', function () {
    $this->actingAs(backupAdmin())->get(route('admin.settings.edit'))->assertOk()->assertSee('Download a backup');

    $this->actingAs(backupAdmin())->post(route('admin.backup.download'))->assertOk()
        ->assertDownload();
    expect(AuditLog::where('action', 'backup.downloaded')->value('actor_id'))->not->toBeNull();

    $this->actingAs(backupAdmin('exam_officer'))->post(route('admin.backup.download'))->assertForbidden();
});

it('says backups are not set up when there is no password', function () {
    config(['backup.password' => null]);

    $this->actingAs(backupAdmin())->get(route('admin.settings.edit'))->assertSee('Backups are not set up yet')->assertDontSee('Download a backup');
    $this->actingAs(backupAdmin())->from(route('admin.settings.edit'))->post(route('admin.backup.download'))
        ->assertRedirect(route('admin.settings.edit'))->assertSessionHas('error');
});

it('restores from the command line, and refuses a wrong password', function () {
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'From the backup', 'code' => 'BK']);
    $path = DatabaseBackup::create()['path'];
    ExamCategory::query()->delete();

    $this->artisan('exams:restore', ['file' => $path, '--password' => 'nope', '--force' => true])
        ->expectsOutputToContain('Wrong password')->assertFailed();
    expect(ExamCategory::count())->toBe(0);

    $this->artisan('exams:restore', ['file' => $path, '--password' => BACKUP_PASSWORD, '--force' => true])
        ->expectsOutputToContain('Restored the backup')->assertSuccessful();
    expect(ExamCategory::pluck('name')->all())->toBe(['From the backup']);
});

it('saves a backup from the command line', function () {
    $folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'esbackup-test-'.uniqid();
    mkdir($folder);

    $this->artisan('exams:backup', ['--path' => $folder])->expectsOutputToContain('Saved')->assertSuccessful();
    $files = glob($folder.DIRECTORY_SEPARATOR.'*.esbackup');
    expect($files)->toHaveCount(1)->and(file_get_contents($files[0]))->toStartWith("ESBACKUP1\n");
    array_map(unlink(...), $files);
    rmdir($folder);

    config(['backup.password' => null]);
    $this->artisan('exams:backup')->expectsOutputToContain('Set BACKUP_PASSWORD')->assertFailed();
});

it('writes each table after the tables it refers to, so Postgres can restore it', function () {
    $tables = DatabaseBackup::tables();
    $at = array_flip($tables);

    foreach ($tables as $table) {
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['foreign_table'] !== $table && isset($at[$key['foreign_table']])) {
                expect($at[$key['foreign_table']])->toBeLessThan($at[$table], "{$key['foreign_table']} must come before {$table}");
            }
        }
    }

    expect($at['users'])->toBeLessThan($at['exams'])
        ->and($at['exams'])->toBeLessThan($at['exam_registrations'])
        ->and($at['attempts'])->toBeLessThan($at['attempt_questions']);
});

it('lets the super admin replace all data with an uploaded backup, and audits it', function () {
    $admin = backupAdmin();
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'From the hall', 'code' => 'HALL']);
    $path = DatabaseBackup::create()['path'];
    ExamCategory::query()->delete();
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Only online', 'code' => 'ONLINE']);

    $upload = fn () => new UploadedFile($path, 'hall.esbackup', 'application/octet-stream', null, true);

    $this->actingAs($admin)->get(route('admin.settings.edit'))->assertSee('Restore from a backup');

    $this->actingAs($admin)->from(route('admin.settings.edit'))
        ->post(route('admin.backup.restore'), ['backup' => $upload(), 'backup_password' => BACKUP_PASSWORD, 'confirm' => 'replace'])
        ->assertSessionHasErrors('confirm');
    $this->actingAs($admin)->from(route('admin.settings.edit'))
        ->post(route('admin.backup.restore'), ['backup' => $upload(), 'backup_password' => 'not it', 'confirm' => 'REPLACE'])
        ->assertSessionHasErrors(['backup' => 'Wrong password, or the backup file is damaged. Nothing was changed.']);
    expect(ExamCategory::pluck('name')->all())->toBe(['Only online']);

    $this->actingAs(backupAdmin('exam_officer'))
        ->post(route('admin.backup.restore'), ['backup' => $upload(), 'backup_password' => BACKUP_PASSWORD, 'confirm' => 'REPLACE'])
        ->assertForbidden();

    $this->actingAs($admin)
        ->post(route('admin.backup.restore'), ['backup' => $upload(), 'backup_password' => BACKUP_PASSWORD, 'confirm' => 'REPLACE'])
        ->assertRedirect(route('admin.settings.edit'))->assertSessionHas('status');

    expect(ExamCategory::pluck('name')->all())->toBe(['From the hall'])
        ->and(AuditLog::where('action', 'backup.restored')->exists())->toBeTrue();
});
