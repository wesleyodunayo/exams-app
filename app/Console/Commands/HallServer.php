<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\View;
use RuntimeException;
use Throwable;

/**
 * Turns a Windows computer with Laravel Herd into the exam server for the lab: nginx answers the lab
 * computers on the local network and hands PHP to several php-cgi workers, so a whole hall can sit an
 * exam at once without the internet. It runs until Ctrl+C, or until the ExamSphere Exam Hall window asks it
 * to stop, restarting any worker that stops.
 */
class HallServer extends Command
{
    /** nginx as installed by Laravel Herd on Windows. */
    public const HERD_NGINX = 'C:\\Program Files\\Herd\\resources\\app.asar.unpacked\\resources\\bin\\nginx\\nginx.exe';

    /** In storage while the server runs: the port it answers on. */
    public const RUNNING_FILE = 'app/private/hall-server/running.json';

    /** Made in storage by the ExamSphere Exam Hall window to stop the server, as it has no Ctrl+C to press. */
    public const STOP_FILE = 'app/private/hall-server/stop';

    /** Workers listen on 127.0.0.1 from this port upwards. */
    public const FIRST_WORKER_PORT = 9101;

    /**
     * Added to each worker's environment: php-cgi otherwise quits after 500 requests; the hall
     * serves plain http://, so links must not be forced to https:// as they are online; and each
     * long-lived worker keeps its PostgreSQL connection open instead of opening one per request.
     * nginx hands over each lab computer's own address, so no forwarded address is believed: a
     * candidate cannot claim to be on the exam centre's network.
     *
     * @var array<string, string>
     */
    public const WORKER_ENV = ['PHP_FCGI_MAX_REQUESTS' => '0', 'FORCE_HTTPS' => 'false', 'DB_PERSISTENT' => 'true', 'TRUSTED_PROXIES' => 'none'];

    protected $signature = 'exams:hall-server
        {--port=8080 : The port the lab computers connect to}
        {--workers=8 : How many PHP workers answer at the same time}
        {--php-cgi= : Path to php-cgi.exe (default: next to the PHP running this command)}
        {--nginx= : Path to nginx.exe (default: the one that comes with Laravel Herd)}';

    protected $description = 'Run the exam-hall server: the lab computers sit the exam on this computer over the local network';

    /** @var array<string, resource> name => process */
    private array $processes = [];

    private bool $running = true;

    public function handle(): int
    {
        $port = (int) $this->option('port');
        $workers = max(1, min(32, (int) $this->option('workers')));

        try {
            $phpCgi = $this->find($this->option('php-cgi') ?: dirname(PHP_BINARY).DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi'), 'php-cgi', '--php-cgi');
            $nginx = $this->find($this->option('nginx') ?: self::HERD_NGINX, 'nginx', '--nginx');
            $this->checkReady($port, $workers);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->warnings();

        self::compileViews();
        try {
            self::cacheForWorkers();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $prefix = storage_path('app/private/hall-server');
        foreach (['', '/conf', '/logs', '/temp'] as $folder) {
            if (! is_dir($prefix.$folder)) {
                mkdir($prefix.$folder, 0755, true);
            }
        }
        file_put_contents($prefix.'/conf/nginx.conf', self::nginxConfig($port, $workers, public_path()));

        File::delete([storage_path(self::STOP_FILE), storage_path(self::RUNNING_FILE)]);
        $this->trapStop();

        for ($i = 0; $i < $workers; $i++) {
            $this->startWorker($phpCgi, self::FIRST_WORKER_PORT + $i);
        }
        $this->start('nginx', [$nginx, '-p', $prefix, '-c', 'conf/nginx.conf'], $prefix);

        sleep(1);
        if (! $this->alive('nginx')) {
            $this->stopAll();
            self::clearWorkerCaches();
            $this->error('nginx did not start. See '.$prefix.DIRECTORY_SEPARATOR.'logs'.DIRECTORY_SEPARATOR.'error.log');

            return self::FAILURE;
        }

        File::put(storage_path(self::RUNNING_FILE), json_encode(['port' => $port, 'started_at' => now()->toIso8601String()]));

        $this->newLine();
        $this->info("The exam-hall server is running with {$workers} PHP workers.");
        $this->line('On each lab computer, open:');
        foreach (self::addresses() as $address) {
            $this->line("    <options=bold>http://{$address}:{$port}</>");
        }
        $this->line("On this computer: http://127.0.0.1:{$port}");
        $this->newLine();
        $this->line('If the lab computers cannot connect, allow nginx through Windows Firewall on private networks.');
        $this->line('Keep this window open during the exam. Press Ctrl+C to stop the server.');

        $restarts = 0;
        while ($this->running) {
            sleep(1);

            if (is_file(storage_path(self::STOP_FILE))) {
                break;
            }

            if (! $this->alive('nginx')) {
                $this->error('nginx stopped unexpectedly. Stopping the server; start it again with the same command.');
                break;
            }

            for ($i = 0; $i < $workers; $i++) {
                $name = 'worker '.(self::FIRST_WORKER_PORT + $i);
                if (! $this->alive($name)) {
                    $restarts++;
                    $this->warn(now()->format('H:i:s')." A PHP worker stopped and was restarted ({$restarts} so far).");
                    $this->startWorker($phpCgi, self::FIRST_WORKER_PORT + $i);
                }
            }
        }

        $this->stopAll();
        self::clearWorkerCaches();
        File::delete([storage_path(self::STOP_FILE), storage_path(self::RUNNING_FILE)]);
        $this->info('The exam-hall server has stopped.');

        return self::SUCCESS;
    }

    /**
     * The nginx configuration: the app's public folder on the given port, PHP shared across the workers.
     */
    public static function nginxConfig(int $port, int $workers, string $publicPath): string
    {
        $root = str_replace('\\', '/', $publicPath);
        $upstream = implode("\n", array_map(fn (int $i) => '        server 127.0.0.1:'.(self::FIRST_WORKER_PORT + $i).';', range(0, $workers - 1)));

        return <<<NGINX
        # Written by php artisan exams:hall-server. Changes are overwritten on the next start.
        worker_processes 1;
        error_log logs/error.log warn;
        pid logs/nginx.pid;

        events {
            worker_connections 1024;
        }

        http {
            types {
                text/html html;
                text/css css;
                application/javascript js mjs;
                application/json json;
                image/svg+xml svg;
                image/png png;
                image/jpeg jpg jpeg;
                image/gif gif;
                image/webp webp;
                image/x-icon ico;
                font/woff2 woff2;
                font/woff woff;
                text/plain txt;
            }
            default_type application/octet-stream;

            access_log off;
            sendfile off;
            keepalive_timeout 5;
            client_max_body_size 64m;
            client_body_temp_path temp/client;
            fastcgi_temp_path temp/fastcgi;
            proxy_temp_path temp/proxy;
            uwsgi_temp_path temp/uwsgi;
            scgi_temp_path temp/scgi;

            upstream php_workers {
        {$upstream}
            }

            server {
                listen {$port};
                root "{$root}";
                index index.php;
                charset utf-8;

                location / {
                    try_files \$uri \$uri/ /index.php?\$query_string;
                }

                location ~ /\.(?!well-known) {
                    deny all;
                }

                location ~ \.php$ {
                    fastcgi_pass php_workers;
                    fastcgi_read_timeout 120;
                    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
                    fastcgi_param QUERY_STRING \$query_string;
                    fastcgi_param REQUEST_METHOD \$request_method;
                    fastcgi_param CONTENT_TYPE \$content_type;
                    fastcgi_param CONTENT_LENGTH \$content_length;
                    fastcgi_param SCRIPT_NAME \$fastcgi_script_name;
                    fastcgi_param REQUEST_URI \$request_uri;
                    fastcgi_param DOCUMENT_URI \$document_uri;
                    fastcgi_param DOCUMENT_ROOT \$document_root;
                    fastcgi_param SERVER_PROTOCOL \$server_protocol;
                    fastcgi_param GATEWAY_INTERFACE CGI/1.1;
                    fastcgi_param SERVER_SOFTWARE nginx;
                    fastcgi_param REMOTE_ADDR \$remote_addr;
                    fastcgi_param REMOTE_PORT \$remote_port;
                    fastcgi_param SERVER_ADDR \$server_addr;
                    fastcgi_param SERVER_PORT \$server_port;
                    fastcgi_param SERVER_NAME \$server_name;
                    fastcgi_param REDIRECT_STATUS 200;
                    fastcgi_param HTTP_PROXY "";
                }
            }
        }

        NGINX;
    }

    /**
     * This computer's addresses on the local network, for the lab computers to type in.
     *
     * @return list<string>
     */
    public static function addresses(): array
    {
        $addresses = gethostbynamel(gethostname()) ?: [];

        $usable = array_values(array_filter($addresses, fn (string $ip) => ! str_starts_with($ip, '127.') && ! str_starts_with($ip, '169.254.')));

        return $usable ?: ['<this computer\'s network address>'];
    }

    /**
     * Settings that do not come from .env: typed into the terminal earlier (they stay until the window
     * closes) and quietly overriding the file.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function settingsNotFromEnvFile(array $names, ?string $envFile = null): array
    {
        $envFile ??= app()->environmentFilePath();
        $fromFile = is_file($envFile) ? Dotenv::parse((string) file_get_contents($envFile)) : [];

        return array_values(array_filter($names, fn (string $name) => getenv($name) !== false && ($fromFile[$name] ?? null) !== getenv($name)));
    }

    /**
     * Compiles every page before the workers start: several workers compiling the same page at the
     * same moment collide on Windows, and the candidate sees an error. view:cache does not prevent
     * it there, as it names each page by its file path (views\layouts\app.blade.php) while a request
     * names it as the view finder does (views/layouts/app.blade.php), so the two never match.
     *
     * @return int how many pages were compiled
     */
    public static function compileViews(): int
    {
        $compiler = app('blade.compiler');
        $compiled = 0;

        foreach (config('view.paths') as $root) {
            foreach (File::allFiles($root) as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $name = str_replace(['/', '\\'], '.', substr($file->getRelativePathname(), 0, -strlen('.blade.php')));

                try {
                    $compiler->compile(View::getFinder()->find($name));
                    $compiled++;
                } catch (Throwable) {
                    // A page that cannot be compiled fails the same way when it is opened
                }
            }
        }

        return $compiled;
    }

    /** The caches that spare each request reading every settings, route and listener file again. */
    public const WORKER_CACHES = ['config', 'route', 'event'];

    /**
     * Builds the settings, route and listener caches the workers start from, in a process that has
     * the workers' environment: the settings cache keeps the values it was built with, so building
     * it anywhere else would undo WORKER_ENV.
     */
    public static function cacheForWorkers(): void
    {
        foreach (self::WORKER_CACHES as $cache) {
            $result = Process::path(base_path())->env(self::WORKER_ENV)->run([PHP_BINARY, 'artisan', "{$cache}:cache"]);

            if ($result->failed()) {
                self::clearWorkerCaches();

                throw new RuntimeException("php artisan {$cache}:cache failed: ".trim($result->errorOutput() ?: $result->output()));
            }
        }
    }

    /** Removed when the server stops, so a change to .env counts again everywhere else. */
    public static function clearWorkerCaches(): void
    {
        foreach (self::WORKER_CACHES as $cache) {
            Process::path(base_path())->run([PHP_BINARY, 'artisan', "{$cache}:clear"]);
        }
    }

    /**
     * The hall runs on a database on this computer: PostgreSQL installed here, or SQLite. One across
     * the internet (such as the online site's) makes every saved answer wait on that connection.
     *
     * @return list<string>
     */
    public static function databaseWarnings(string $driver, ?string $host): array
    {
        if ($driver === 'sqlite') {
            return [];
        }

        if ($driver !== 'pgsql') {
            return ["The exam-hall server is meant to use PostgreSQL on this computer, not {$driver}: set DB_CONNECTION=pgsql in .env."];
        }

        if (! in_array(strtolower((string) $host), ['127.0.0.1', 'localhost', '::1'], true)) {
            return ["The PostgreSQL database is on {$host}, not on this computer. The hall must not depend on another machine or the internet: install PostgreSQL here and set DB_HOST=127.0.0.1 in .env."];
        }

        return [];
    }

    private function find(string $path, string $name, string $option): string
    {
        if (! is_file($path)) {
            throw new RuntimeException("Could not find {$name} at {$path}. Install Laravel Herd, or give its path with {$option}=");
        }

        return $path;
    }

    private function checkReady(int $port, int $workers): void
    {
        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $leftovers = self::settingsNotFromEnvFile(['DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);

            throw new RuntimeException('Could not open the '.DB::getDriverName().' database: '.strtok($e->getMessage(), "\n")
                .($leftovers ? "\nThis window has database settings of its own (".implode(', ', $leftovers).') that override .env. Close it, open a new terminal and try again.' : ''));
        }

        if (! is_file(public_path('build/manifest.json'))) {
            throw new RuntimeException('The page styles are not built yet. Run npm ci and then npm run build first.');
        }

        foreach ([$port, ...range(self::FIRST_WORKER_PORT, self::FIRST_WORKER_PORT + $workers - 1)] as $taken) {
            $socket = @fsockopen('127.0.0.1', $taken, $code, $message, 0.3);
            if ($socket) {
                fclose($socket);

                throw new RuntimeException("Port {$taken} is already in use. Is the exam-hall server already running in another window?");
            }
        }
    }

    /** Settings that work online but slow down or break a hall full of candidates. */
    private function warnings(): void
    {
        if (config('app.debug')) {
            $this->warn('APP_DEBUG is on: set APP_DEBUG=false in .env so candidates never see error details.');
        }
        $host = DB::connection()->getConfig('host');
        $this->line('Database: '.DB::getDriverName().($host ? " on {$host}" : '').' ('.DB::connection()->getDatabaseName().')');
        foreach (self::databaseWarnings(DB::getDriverName(), $host) as $warning) {
            $this->warn($warning);
        }
        if (config('session.driver') === 'database') {
            $this->warn('SESSION_DRIVER is database: set SESSION_DRIVER=file in .env for a faster hall server.');
        }
        if (config('cache.default') === 'database') {
            $this->warn('CACHE_STORE is database: set CACHE_STORE=file in .env for a faster hall server.');
        }
    }

    private function startWorker(string $phpCgi, int $port): void
    {
        $command = [$phpCgi, '-b', "127.0.0.1:{$port}"];

        if ($ini = php_ini_loaded_file()) {
            array_splice($command, 1, 0, ['-c', $ini]);
        }

        $this->start('worker '.$port, [...$command, '-d', 'opcache.enable=1', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M'], base_path(), self::WORKER_ENV);
    }

    /** @param  list<string>  $command */
    private function start(string $name, array $command, string $cwd, array $env = []): void
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $cwd, $env ? [...getenv(), ...$env] : null);

        if (! is_resource($process)) {
            throw new RuntimeException("Could not start {$name}.");
        }

        $this->processes[$name] = $process;
    }

    private function alive(string $name): bool
    {
        return isset($this->processes[$name]) && proc_get_status($this->processes[$name])['running'];
    }

    private function trapStop(): void
    {
        $stop = function () {
            $this->running = false;
        };

        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler($stop);
        } elseif (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, $stop);
            pcntl_signal(SIGTERM, $stop);
        }
    }

    private function stopAll(): void
    {
        foreach ($this->processes as $name => $process) {
            $pid = proc_get_status($process)['pid'];

            // nginx starts a worker of its own: stop the whole tree
            if (PHP_OS_FAMILY === 'Windows') {
                exec("taskkill /F /T /PID {$pid} 2>NUL");
            } else {
                proc_terminate($process);
            }

            proc_close($process);
            unset($this->processes[$name]);
        }
    }
}
