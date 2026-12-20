<?php

declare(strict_types=1);

namespace Studio;

function ensure(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, "$message\n");
        exit(1);
    }
}

ensure($argc === 1 || ($argc === 2 && $argv[1] === '--no-open'), 'Usage: php start.php [--no-open]');
ensure(extension_loaded('pdo_sqlite'), 'Studio requires pdo_sqlite');
$app = __DIR__;
ensure(is_file("$app/vendor/autoload.php") && is_file("$app/public/build/app.js"),
    'Prepare Studio first: composer install && bun install --frozen-lockfile && bun run build');
$home = getenv('HOME') ?: getenv('USERPROFILE');
ensure((bool) ($home || getenv('SURFACE_STUDIO_DATA')), 'Set SURFACE_STUDIO_DATA to a writable directory');
$sdk = getenv('SURFACE_STUDIO_SDK') ?: (getenv('SURFACE_INSTALL_DIR') ?: "$home/.surfacephp/sdk");
$sdk = realpath($sdk) ?: $sdk;
umask(0077);
$data = getenv('SURFACE_STUDIO_DATA') ?: "$home/.surfacephp/studio";
ensure(is_dir($data) || mkdir($data, 0700, true), 'Cannot create Studio data directory');
$data = realpath($data);
$lock = fopen("$data/server.lock", 'c');
ensure(flock($lock, LOCK_EX | LOCK_NB), 'Studio is already running');
putenv("SURFACE_STUDIO_DATA=$data");
putenv("SURFACE_STUDIO_SDK=$sdk");
putenv('SURFACE_STUDIO_TOKEN=' . bin2hex(random_bytes(32)));
require "$app/vendor/autoload.php";

$address = '127.0.0.1:8731';
$webEnv = array_diff_key(getenv(), Release::withoutSecrets());
$webEnv['SURFACE_STUDIO_TOKEN'] = getenv('SURFACE_STUDIO_TOKEN');
$server = proc_open([PHP_BINARY, '-S', $address, '-t', "$app/public"], [STDIN, STDOUT, STDERR], $pipes, $app, $webEnv);
ensure(is_resource($server), 'Cannot start Studio');
try {
    $workspace = new Workspace();
    $workspace->recover();
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        ensure(proc_get_status($server)['running'], 'Studio server exited');
        $socket = @stream_socket_client("tcp://$address", $errno, $error, 0.2);
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(20000);
    }
    ensure($socket && proc_get_status($server)['running'], 'Studio server unavailable');
    echo "Surface Studio: http://$address/ (Ctrl+C to stop)\n";
    if ($argc === 1) {
        $open = match (PHP_OS_FAMILY) {
            'Windows' => ['rundll32.exe', 'url.dll,FileProtocolHandler'],
            'Darwin' => ['open'],
            default => ['xdg-open'],
        };
        unset($webEnv['SURFACE_STUDIO_TOKEN']);
        $browser = @proc_open([...$open, "http://$address/"], [STDIN, STDOUT, STDERR], $pipes, null, $webEnv);
    }
    $running = true;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, static function () use (&$running) { $running = false; });
        }
    }
    while ($running && proc_get_status($server)['running']) {
        $workspace->tick();
        usleep(250000);
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    if (isset($workspace)) {
        $workspace->stop();
    }
}
