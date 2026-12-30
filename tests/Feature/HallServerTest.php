<?php

use App\Console\Commands\HallServer;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\View;

it('serves the public folder on the chosen port and shares PHP across every worker', function () {
    $config = HallServer::nginxConfig(8080, 3, 'C:\\Exams\\exams-app\\public');

    expect($config)->toContain('listen 8080;')
        ->toContain('root "C:/Exams/exams-app/public";')
        ->toContain('server 127.0.0.1:9101;')
        ->toContain('server 127.0.0.1:9103;')
        ->not->toContain('server 127.0.0.1:9104;')
        ->toContain('try_files $uri $uri/ /index.php?$query_string;')
        ->toContain('fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;')
        ->toContain('location ~ /\.(?!well-known)')
        ->toContain('keepalive_timeout 5;');
});

it('says what to install when nginx or php-cgi cannot be found', function () {
    $this->artisan('exams:hall-server', ['--nginx' => 'C:\\nowhere\\nginx.exe', '--php-cgi' => PHP_BINARY])
        ->expectsOutputToContain('Could not find nginx at C:\\nowhere\\nginx.exe')
        ->assertFailed();
});

it('refuses to start when the database cannot be opened', function () {
    config([
        'database.connections.unreachable' => ['driver' => 'sqlite', 'database' => base_path('no-such-folder/exams.sqlite'), 'prefix' => ''],
        'database.default' => 'unreachable',
    ]);

    $this->artisan('exams:hall-server', ['--nginx' => PHP_BINARY, '--php-cgi' => PHP_BINARY])
        ->expectsOutputToContain('Could not open the sqlite database')
        ->assertFailed();
});

it('keeps hall links on plain http in production, while the online site stays on https', function () {
    $this->app->detectEnvironment(fn () => 'production');
    expect(HallServer::WORKER_ENV)->toMatchArray(['FORCE_HTTPS' => 'false', 'DB_PERSISTENT' => 'true', 'TRUSTED_PROXIES' => 'none']);

    config(['app.force_https' => false]);
    (new AppServiceProvider($this->app))->boot();
    expect(url('/build/app.css'))->toStartWith('http://');

    config(['app.force_https' => true]);
    (new AppServiceProvider($this->app))->boot();
    expect(url('/build/app.css'))->toStartWith('https://');
});

it('compiles every page under the name a request will look for', function () {
    $compiler = app('blade.compiler');
    $compiledPath = $compiler->getCompiledPath(View::getFinder()->find('layouts.dashboard'));
    File::delete($compiledPath);

    expect(HallServer::compileViews())->toBeGreaterThan(50)
        ->and(File::exists($compiledPath))->toBeTrue()
        ->and($compiler->isExpired(View::getFinder()->find('layouts.dashboard')))->toBeFalse();
});

it('builds the workers\' caches with the workers\' settings, and clears them again', function () {
    Process::fake();

    HallServer::cacheForWorkers();
    HallServer::clearWorkerCaches();

    foreach (['config', 'route', 'event'] as $cache) {
        Process::assertRan(fn ($process) => $process->command === [PHP_BINARY, 'artisan', "{$cache}:cache"]
            && $process->environment['FORCE_HTTPS'] === 'false' && $process->environment['DB_PERSISTENT'] === 'true');
        Process::assertRan(fn ($process) => $process->command === [PHP_BINARY, 'artisan', "{$cache}:clear"]);
    }
});

it('clears what it built and stops when a cache cannot be built', function () {
    Process::fake(['*route:cache*' => Process::result(errorOutput: 'Unable to prepare route', exitCode: 1), '*' => Process::result()]);

    expect(fn () => HallServer::cacheForWorkers())->toThrow(RuntimeException::class, 'php artisan route:cache failed: Unable to prepare route');
    Process::assertRan(fn ($process) => $process->command === [PHP_BINARY, 'artisan', 'config:clear']);
});

it('accepts PostgreSQL on this computer and warns about one on another machine', function () {
    expect(HallServer::databaseWarnings('pgsql', '127.0.0.1'))->toBe([])
        ->and(HallServer::databaseWarnings('pgsql', 'localhost'))->toBe([])
        ->and(HallServer::databaseWarnings('pgsql', 'dpg-example.oregon-postgres.render.com')[0])->toContain('not on this computer')
        ->and(HallServer::databaseWarnings('mysql', '127.0.0.1')[0])->toContain('set DB_CONNECTION=pgsql');
});

it('spots database settings typed into the terminal that override .env', function () {
    $envFile = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($envFile, "DB_CONNECTION=sqlite\nDB_DATABASE=hall.sqlite\n");
    putenv('HALL_TEST_SAME=sqlite');
    putenv('HALL_TEST_TYPED=pgsql');
    file_put_contents($envFile, "HALL_TEST_SAME=sqlite\n", FILE_APPEND);

    try {
        expect(HallServer::settingsNotFromEnvFile(['HALL_TEST_SAME', 'HALL_TEST_TYPED', 'HALL_TEST_UNSET'], $envFile))->toBe(['HALL_TEST_TYPED']);
    } finally {
        putenv('HALL_TEST_SAME');
        putenv('HALL_TEST_TYPED');
        unlink($envFile);
    }
});
