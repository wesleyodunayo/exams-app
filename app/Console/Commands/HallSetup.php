<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use ZipArchive;

/**
 * Makes "ExamSphere Exam Hall Setup.exe": one file that puts ExamSphere on an exam-hall computer, with its own PHP,
 * nginx and database, and a window with buttons to run the hall (resources/hall). Run it on the
 * Windows computer ExamSphere is developed on, at the version the online site runs.
 *
 * The program is taken from git, so nothing that is only on this computer (.env, uploads, a
 * database) can get into it.
 */
class HallSetup extends Command
{
    /** The C# compiler that comes with Windows. */
    private const COMPILER = 'C:\\Windows\\Microsoft.NET\\Framework64\\v4.0.30319\\csc.exe';

    /** What the hall needs of the project: no tests, guides or notes. */
    private const PARTS = ['app', 'artisan', 'bootstrap', 'composer.json', 'composer.lock', 'config', 'database', 'lang', 'public', 'resources', 'routes'];

    /** PHP extensions ExamSphere uses, besides the ones built into PHP. */
    public const EXTENSIONS = ['curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sodium', 'sqlite3', 'zip'];

    /** Microsoft's C++ files PHP needs, which a fresh Windows may not have. */
    private const RUNTIME = ['vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll'];

    protected $signature = 'exams:hall-setup
        {--path= : The folder to save it in (storage/app/hall if left out)}
        {--composer=composer : How to run Composer}
        {--nginx= : Path to nginx.exe (default: the one that comes with Laravel Herd)}';

    protected $description = 'Make the ExamSphere Exam Hall setup program for exam-hall computers';

    public function handle(): int
    {
        $nginx = (string) ($this->option('nginx') ?: HallServer::HERD_NGINX);
        $target = (string) ($this->option('path') ?: storage_path('app/hall'));
        // Outside the project, or the code editor reads the thousands of files as they appear and the computer can freeze
        $work = str_replace('\\', '/', sys_get_temp_dir()).'/examsphere-hall-build';

        try {
            $this->checkReady($nginx);

            File::deleteDirectory($work);
            File::ensureDirectoryExists("{$work}/files/app");
            File::ensureDirectoryExists($target);

            $version = $this->version();
            $this->line("ExamSphere {$version}");

            $this->components->task('Copy ExamSphere', fn () => $this->copyApp($work));
            $this->components->task('Add its packages', fn () => $this->installPackages("{$work}/files/app"));
            $this->components->task('Add PHP and nginx', fn () => $this->copyPrograms("{$work}/files", $nginx));
            $this->components->task('Make the window', fn () => $this->compile('HallWindow.cs', "{$work}/files/ExamSphere Exam Hall.exe", $work));
            File::put("{$work}/files/version.txt", $version);
            $this->components->task('Pack it', fn () => $this->pack("{$work}/files", "{$work}/files.zip"));

            $setup = $target.DIRECTORY_SEPARATOR.'ExamSphere Exam Hall Setup.exe';
            $this->components->task('Make the setup program', fn () => $this->compile('HallSetup.cs', $setup, $work, "{$work}/files.zip"));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        $this->info(sprintf('Saved %s (%d MB)', realpath($setup), round(File::size($setup) / 1048576)));
        $this->line('Copy it to the hall computer and open it there. To let staff download it, put it online and set HALL_SETUP_URL.');

        return self::SUCCESS;
    }

    private function checkReady(string $nginx): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            throw new RuntimeException('Make the setup program on a Windows computer.');
        }

        foreach ([self::COMPILER => 'the C# compiler that comes with Windows', $nginx => 'nginx (give its path with --nginx=)', dirname(PHP_BINARY).'\\php-cgi.exe' => 'php-cgi.exe next to this PHP', public_path('build/manifest.json') => 'the page styles (run npm run build)'] as $file => $what) {
            if (! is_file($file)) {
                throw new RuntimeException("Could not find {$what}: {$file}");
            }
        }

        // What is packed is what was committed, so work left out would be a surprise in the hall
        if (trim($this->shell(['git', 'status', '--porcelain', '--untracked-files=no', '--', ...self::PARTS])) !== '') {
            throw new RuntimeException('Some changes to ExamSphere are not committed yet. The setup program is made from the last commit, so commit them first.');
        }
    }

    /** The commit's date and short name, such as 2026.12.29-04346b2 */
    private function version(): string
    {
        return trim($this->shell(['git', 'log', '-1', '--date=format:%Y.%m.%d', '--format=%cd-%h']));
    }

    private function copyApp(string $work): void
    {
        $this->shell(['git', 'archive', '--format=zip', "--output={$work}/app.zip", 'HEAD', ...self::PARTS]);

        $zip = new ZipArchive;
        if ($zip->open("{$work}/app.zip") !== true || ! $zip->extractTo("{$work}/files/app")) {
            throw new RuntimeException('Could not copy ExamSphere out of git.');
        }
        $zip->close();

        File::deleteDirectory("{$work}/files/app/resources/hall");
        File::copyDirectory(public_path('build'), "{$work}/files/app/public/build");
        File::ensureDirectoryExists("{$work}/files/app/bootstrap/cache");
    }

    private function installPackages(string $app): void
    {
        // A storage folder just for Composer's own artisan call; the hall keeps its storage apart, in "data"
        foreach (['framework/cache/data', 'framework/views', 'framework/sessions', 'logs'] as $folder) {
            File::ensureDirectoryExists("{$app}/storage/{$folder}");
        }

        // Start from the packages already here, so Composer downloads nothing. Left out: the ones for developers, and
        // thousands of small files describing Amazon's services, as the hall keeps its files on its own disk
        $lock = json_decode(File::get(base_path('composer.lock')), true);
        $leftOut = [...array_column($lock['packages-dev'], 'name'), 'aws/aws-sdk-php/src/data'];
        $windows = fn (string $path) => str_replace('/', '\\', $path);
        $copied = Process::timeout(900)->run([
            'robocopy', $windows(base_path('vendor')), $windows("{$app}/vendor"), '/E', '/R:3', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS',
            '/XD', ...array_map(fn (string $folder) => $windows(base_path("vendor/{$folder}")), $leftOut),
        ]);
        // Robocopy says 8 or more when a file could not be copied
        if ($copied->exitCode() >= 8) {
            throw new RuntimeException('Could not copy the packages: '.trim($copied->output()));
        }

        $this->shell([...explode(' ', (string) $this->option('composer')), 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress'], $app);
        File::deleteDirectory("{$app}/storage");
    }

    private function copyPrograms(string $files, string $nginx): void
    {
        $php = dirname(PHP_BINARY);
        File::ensureDirectoryExists("{$files}/php/ext");
        File::ensureDirectoryExists("{$files}/nginx");

        foreach ([...File::glob("{$php}/*.dll"), "{$php}/php.exe", "{$php}/php-cgi.exe", "{$php}/license.txt"] as $file) {
            if (! str_contains(basename($file), 'phpdbg')) {
                File::copy($file, "{$files}/php/".basename($file));
            }
        }

        foreach (self::EXTENSIONS as $extension) {
            if (! File::copy("{$php}/ext/php_{$extension}.dll", "{$files}/php/ext/php_{$extension}.dll")) {
                throw new RuntimeException("PHP here has no {$extension} extension.");
            }
        }

        foreach (self::RUNTIME as $file) {
            File::copy("C:\\Windows\\System32\\{$file}", "{$files}/php/{$file}");
            File::copy("C:\\Windows\\System32\\{$file}", "{$files}/nginx/{$file}");
        }

        File::copy($nginx, "{$files}/nginx/nginx.exe");
        foreach (File::glob(dirname($nginx).'/docs/LICENSE*') as $license) {
            File::copy($license, "{$files}/nginx/".basename($license));
        }
    }

    private function compile(string $source, string $output, string $work, ?string $payload = null): void
    {
        $this->shell(array_values(array_filter([
            self::COMPILER, '/nologo', '/target:winexe', '/platform:x64', '/optimize+', '/codepage:65001',
            '/reference:System.IO.Compression.dll', '/reference:System.IO.Compression.FileSystem.dll', '/reference:System.Web.Extensions.dll',
            '/win32icon:'.str_replace('/', '\\', public_path('favicon.ico')),
            '/win32manifest:'.str_replace('/', '\\', resource_path('hall/app.manifest')),
            '/resource:'.str_replace('/', '\\', public_path('brand/examsphere-tile.png')).',mark.png',
            $payload ? '/resource:'.str_replace('/', '\\', $payload).',files.zip' : null,
            '/out:'.str_replace('/', '\\', $output),
            str_replace('/', '\\', resource_path('hall/HallShared.cs')),
            str_replace('/', '\\', resource_path("hall/{$source}")),
        ])), $work);
    }

    private function pack(string $folder, string $archive): void
    {
        $zip = new ZipArchive;
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (File::allFiles($folder, true) as $file) {
            $zip->addFile($file->getPathname(), str_replace('\\', '/', $file->getRelativePathname()));
        }

        if (! $zip->close()) {
            throw new RuntimeException('Could not pack the files.');
        }
    }

    /** @param  list<string>  $command */
    private function shell(array $command, ?string $path = null): string
    {
        $result = Process::path($path ?? base_path())->timeout(900)->run($command);

        if ($result->failed()) {
            throw new RuntimeException(basename($command[0]).' failed: '.trim($result->errorOutput()."\n".$result->output()));
        }

        return $result->output();
    }
}
