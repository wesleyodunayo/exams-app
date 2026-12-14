<?php

use App\Console\Commands\HallServer;

it('serves the public folder on the chosen port and shares PHP across every worker', function () {
    $config = HallServer::nginxConfig(8080, 3, 'C:\\Exams\\exams-app\\public');

    expect($config)->toContain('listen 8080;')
        ->toContain('root "C:/Exams/exams-app/public";')
        ->toContain('server 127.0.0.1:9101;')
        ->toContain('server 127.0.0.1:9103;')
        ->not->toContain('server 127.0.0.1:9104;')
        ->toContain('try_files $uri $uri/ /index.php?$query_string;')
        ->toContain('fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;')
        ->toContain('location ~ /\.(?!well-known)');
});

it('says what to install when nginx or php-cgi cannot be found', function () {
    $this->artisan('exams:hall-server', ['--nginx' => 'C:\\nowhere\\nginx.exe', '--php-cgi' => PHP_BINARY])
        ->expectsOutputToContain('Could not find nginx at C:\\nowhere\\nginx.exe')
        ->assertFailed();
});
