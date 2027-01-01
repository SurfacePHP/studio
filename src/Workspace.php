<?php

declare(strict_types=1);

namespace Studio;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

final class Workspace
{
    private Connection $db;
    private string $data;
    private string $sdk;
    private string $cli;
    private ?Process $process = null;
    private int $active = 0;

    public function __construct()
    {
        $this->data = realpath(getenv('SURFACE_STUDIO_DATA')) ?: getenv('SURFACE_STUDIO_DATA');
        $this->sdk = getenv('SURFACE_STUDIO_SDK');
        $this->cli = $this->sdk . (PHP_OS_FAMILY === 'Windows' ? '/surface.ps1' : '/surface');
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => "$this->data/studio.sqlite"]);
        $this->db->executeStatement('PRAGMA busy_timeout = 5000');
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
    }

    public function recover(): void
    {
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS projects (
            id INTEGER PRIMARY KEY, name TEXT NOT NULL, path TEXT UNIQUE NOT NULL)');
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS settings (
            name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, project INTEGER REFERENCES projects(id) ON DELETE CASCADE,
            task TEXT NOT NULL, status TEXT NOT NULL, created INTEGER NOT NULL, ended INTEGER, output TEXT)');
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS profiles (
            project INTEGER PRIMARY KEY REFERENCES projects(id) ON DELETE CASCADE, config TEXT NOT NULL)');
        $this->db->executeStatement('CREATE TABLE IF NOT EXISTS requests (
            job INTEGER PRIMARY KEY REFERENCES jobs(id) ON DELETE CASCADE, config TEXT NOT NULL, argument TEXT NOT NULL)');
        $this->db->executeStatement("UPDATE jobs SET status='interrupted', ended=? WHERE status IN ('running','stopping')", [time()]);
    }

    public function state(): array
    {
        $projects = $this->db->fetchAllAssociative('SELECT * FROM projects ORDER BY id DESC');
        foreach ($projects as &$project) {
            $project['config'] = $this->profile($project);
            $project['plugins'] = (object) Profile::plugins($project['path']);
        }
        $jobs = $this->db->fetchAllAssociative("SELECT jobs.*, json_extract(config,'$.mode') AS mode,
                CASE WHEN jobs.task='remote' THEN requests.argument END AS remote,
                json_extract(config,'$.version') AS version FROM jobs LEFT JOIN requests ON requests.job=jobs.id ORDER BY id DESC");
        foreach ($jobs as $index => $job) {
            $jobs[$index]['signedPackage'] = $this->hasSignature($job);
        }
        return [
            'projects' => $projects,
            'jobs' => $jobs,
            'platform' => PHP_OS_FAMILY === 'Darwin' ? 'macOS' : PHP_OS_FAMILY,
            'sdk' => is_file($this->cli) && is_file("$this->sdk/sdk-version")
                ? trim(file_get_contents("$this->sdk/sdk-version")) : null,
            'data' => $this->data,
            'mcp' => $this->mcp(),
            'go' => $this->hasGo(),
            'hideSetup' => $this->db->fetchOne("SELECT value FROM settings WHERE name='hideSetup'") === '1',
        ];
    }

    private function mcp(): array
    {
        $env = ['SURFACE_STUDIO_DATA'=>$this->data, 'SURFACE_STUDIO_SDK'=>$this->sdk];
        if (PHP_OS_FAMILY === 'Linux' && basename(PHP_BINARY) === 'php.bin') {
            $env['LD_LIBRARY_PATH'] = dirname(PHP_BINARY).'/lib';
        }
        if (PHP_OS_FAMILY === 'Windows' && getenv('SURFACE_PHP_EXTENSION_DIR')) {
            $env['SURFACE_PHP_EXTENSION_DIR'] = getenv('SURFACE_PHP_EXTENSION_DIR');
            $env['PHPRC'] = php_ini_loaded_file() ?: dirname(PHP_BINARY).'/php.ini';
        }
        return ['command'=>PHP_BINARY, 'args'=>[dirname(__DIR__).'/mcp.php'], 'env'=>$env];
    }

    private function testMcp(bool $builds): array
    {
        $server = $this->mcp();
        $args = [$server['command'], ...$server['args']];
        if ($builds) {
            $args[] = '--allow-builds';
        }
        $input = <<<'JSON'
        {"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"Studio","version":"1"}}}
        {"jsonrpc":"2.0","method":"notifications/initialized"}
        {"jsonrpc":"2.0","id":2,"method":"tools/list"}
        {"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"projects","arguments":{}}}
        JSON;
        try {
            // Pass handles directly: cmd.exe output redirection can lose the response under Wine.
            $request = tmpfile();
            $response = tmpfile();
            fwrite($request, $input."\n");
            rewind($request);
            $env = $server['env'] + array_diff_key(getenv(), Release::withoutSecrets());
            $process = proc_open($args, [$request, $response, tmpfile()], $pipes, $this->data, $env);
            $deadline = microtime(true) + 5;
            while (proc_get_status($process)['running']) {
                if (microtime(true) >= $deadline) {
                    proc_terminate($process);
                    break;
                }
                usleep(20000);
            }
            if (proc_close($process) !== 0) {
                throw new \RuntimeException('MCP process failed');
            }
            rewind($response);
            $lines = explode("\n", trim(stream_get_contents($response)));
            $responses = array_map(static fn($line)=>json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
            $names = array_column($responses[1]['result']['tools'] ?? [], 'name');
            if (isset($responses[0]['result']['serverInfo'], $responses[2]['result']['content'])
                && in_array('job_log',$names,true) && in_array('queue',$names,true) === $builds) {
                return ['tools'=>$names];
            }
        } catch (\Throwable) {
            // Never send process output or environment details to the browser.
        }
        throw new InvalidArgumentException('MCP test failed. Check the PHP executable, mcp.php and workspace permissions.');
    }

    public function report(int $id): array
    {
        $task = $this->db->fetchAssociative("SELECT j.id, p.name AS project, j.task, j.status,
            json_extract(r.config,'$.mode') AS profile, json_extract(r.config,'$.version') AS version
            FROM jobs j JOIN projects p ON p.id=j.project LEFT JOIN requests r ON r.job=j.id WHERE j.id=?", [$id]);
        if (!$task) {
            throw new InvalidArgumentException('Task no longer exists.');
        }
        $path = "$this->data/$id.log";
        $size = is_file($path) ? filesize($path) : 0;
        $text = $size ? file_get_contents($path, offset: max(0, $size - 65536), length: 65536) : '';
        $raw = mb_scrub($text, 'UTF-8');
        $clean = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $raw);
        if ($size > 65536) {
            $clean = preg_replace('/^[^\n]*\n?/', '', $clean);
        }
        $clean = preg_replace([
            '/^.*(?:Pairing (?:token|URI):|surfacego:\/\/|[▀▄█]|Authorization:|Cookie:).*$/imu',
            '~-----BEGIN [^\\r\\n]*PRIVATE KEY-----.*?(?:-----END [^\\r\\n]*PRIVATE KEY-----|\\z)~s',
            '/^.*(?:token|secret|password|passwd|api[_-]?key|store_pass|key_pass)["\x27]?\s*[:=].*$/im',
            '~https?://[^/\s]+@~i',
            '/\b(?:gh[pousr]_|github_pat_|sk-)[\w-]{12,}/',
        ], '[redacted]', $clean);
        $report = $task + [
            'platform'=>PHP_OS_FAMILY,
            'currentSdk'=>is_file("$this->sdk/sdk-version") ? trim(file_get_contents("$this->sdk/sdk-version")) : null,
            'truncated'=>$size > 65536,
            'log'=>preg_replace('/(?:\[redacted\]\s*){2,}/', "[redacted]\n", $clean ?? ''),
        ];
        return ['log'=>$raw, 'report'=>$report];
    }

    private function profile(array $project): array
    {
        $saved = $this->db->fetchOne('SELECT config FROM profiles WHERE project=?', [$project['id']]);
        return ($saved ? json_decode($saved, true, flags: JSON_THROW_ON_ERROR) : []) + Profile::defaults($project['name']);
    }

    private function hasSignature(array $job): bool
    {
        return PHP_OS_FAMILY === 'Linux' && $job['task'] === 'build' && $job['mode'] === 'production'
            && $job['status'] === 'succeeded' && is_string($job['output'])
            && preg_match('/\.(AppImage|flatpak|pkg\.tar\.zst|deb|rpm)$/D', $job['output'])
            && is_file($job['output'].'.sig') && !is_link($job['output'].'.sig');
    }

    public function artifact(int $id, bool $signature = false): string
    {
        $job = $this->db->fetchAssociative("SELECT jobs.*, json_extract(config,'$.mode') AS mode
            FROM jobs LEFT JOIN requests ON requests.job=jobs.id WHERE id=? AND status='succeeded'", [$id]);
        $path = $job['output'] ?? null;
        if (!is_string($path) || !is_file($path) || is_link($path) || dirname(realpath($path)) !== $this->data) {
            throw new InvalidArgumentException('Artifact unavailable.');
        }
        if ($signature) {
            if (!$this->hasSignature($job)) {
                throw new InvalidArgumentException('Signature unavailable.');
            }
            return $path.'.sig';
        }
        return $path;
    }

    private function hasGo(): bool
    {
        return is_file("$this->sdk/preview-server.php");
    }

    private function command(string $task, string ...$args): Process
    {
        if (!is_file($this->cli)) {
            throw new InvalidArgumentException('Install the Surface SDK to run commands.');
        }
        $cli = PHP_OS_FAMILY === 'Windows'
            ? ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $this->cli]
            : [$this->cli];
        return new Process([...$cli, $task, ...$args], $this->data, ['SURFACE_STUDIO_TOKEN' => false]);
    }

    private function chooseFolder(): ?string
    {
        $message = 'Cannot open the folder picker. Paste the full folder path instead.';
        // Allow the native dialog's 180-second timeout to fire before PHP ends the request.
        set_time_limit(210);
        if (PHP_OS_FAMILY === 'Windows') {
            $command = [getenv('SystemRoot').'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe',
                '-NoProfile', '-STA', '-ExecutionPolicy', 'Bypass', '-File', __DIR__.'/ChooseFolder.ps1'];
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $command = ['/usr/bin/osascript', '-e', 'try', '-e', 'POSIX path of (choose folder)', '-e', 'end try'];
        } elseif (is_executable('/usr/bin/zenity')) {
            $command = ['/usr/bin/zenity', '--file-selection', '--directory', '--title=Choose a folder'];
        } elseif (is_executable('/usr/bin/kdialog')) {
            $command = ['/usr/bin/kdialog', '--getexistingdirectory', getenv('HOME') ?: '/'];
        } else {
            throw new InvalidArgumentException($message);
        }
        $picker = new Process($command, env: Release::withoutSecrets() + ['SURFACE_STUDIO_TOKEN'=>false], timeout: 180);
        try {
            $status = $picker->run();
        } catch (\Symfony\Component\Process\Exception\ExceptionInterface) {
            throw new InvalidArgumentException($message);
        }
        $path = rtrim($picker->getOutput(), "\r\n");
        if ($status === 1 && PHP_OS_FAMILY === 'Linux' && !$picker->getErrorOutput()) {
            return null;
        }
        if ($status !== 0 || ($path !== '' && !is_dir($path))) {
            throw new InvalidArgumentException($message);
        }
        return $path === '' ? null : (realpath($path) ?: null);
    }

    private function add(string $path, bool $create): void
    {
        $path = trim($path);
        if (PHP_OS_FAMILY === 'Windows') {
            $path = trim($path, '"');
        }
        if (!preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $path) || preg_match('/[\x00-\x1f]/', $path)) {
            throw new InvalidArgumentException('Enter an absolute local path.');
        }
        if ($create) {
            if (file_exists($path) || is_link($path)) {
                throw new InvalidArgumentException('Choose a new directory or import the existing project.');
            }
            $process = $this->command('new', $path);
            if ($process->run() !== 0) {
                throw new InvalidArgumentException($process->getErrorOutput() ?: 'Project creation failed.');
            }
        }
        $path = realpath($path);
        if (!$path || (!is_file("$path/app.php") && !is_file("$path/surface.web.json"))) {
            throw new InvalidArgumentException('Select a folder containing app.php or surface.web.json.');
        }
        if ($this->db->fetchOne('SELECT id FROM projects WHERE path=?', [$path])) {
            throw new InvalidArgumentException('This project is already in your workspace.');
        }
        $this->db->insert('projects', ['path' => $path, 'name' => basename($path)]);
    }

    public function action(array $input): array
    {
        $id = (int) ($input['id'] ?? 0);
        $action = $input['action'] ?? '';
        switch ($action) {
            case 'choose-folder':
                return ['folder' => $this->chooseFolder()];
            case 'refresh':
                break;
            case 'test-mcp':
                return $this->testMcp(($input['builds'] ?? false) === true);
            case 'configure':
                if (!$this->db->fetchOne('SELECT id FROM projects WHERE id=?', [$id])) {
                    throw new InvalidArgumentException('Unknown project.');
                }
                $profile = Profile::validate($input['config'] ?? []);
                $this->db->executeStatement('INSERT OR REPLACE INTO profiles(project,config) VALUES (?,?)',
                    [$id, json_encode($profile, JSON_THROW_ON_ERROR)]);
                break;
            case 'devices':
                $adb = new Process(['adb', 'devices', '-l'], env: Release::withoutSecrets(), timeout: 5);
                if ($adb->run() !== 0) {
                    throw new InvalidArgumentException('Install Android platform-tools and add adb to PATH.');
                }
                return ['devices' => trim($adb->getOutput())];
            case 'setup':
                $this->db->executeStatement("INSERT OR REPLACE INTO settings(name,value) VALUES ('hideSetup',?)",
                    [$id ? '1' : '0']);
                break;
            case 'new':
            case 'import':
                $this->add((string) ($input['path'] ?? ''), $action === 'new');
                break;
            case 'log':
                return $this->report($id);
            case 'cancel':
                $this->db->executeStatement("UPDATE jobs SET ended=CASE WHEN status='queued' THEN ? ELSE ended END,
                    status=CASE status WHEN 'queued' THEN 'cancelled' ELSE 'stopping' END
                    WHERE id=? AND status IN ('running','queued')", [time(),$id]);
                break;
            case 'remove':
                if ($this->db->fetchOne("SELECT id FROM jobs WHERE project=? AND status IN ('queued','running','stopping')", [$id])) {
                    throw new InvalidArgumentException('Stop active tasks before removing the project.');
                }
                $ids = $this->db->fetchFirstColumn('SELECT id FROM jobs WHERE project=?', [$id]);
                $this->db->delete('projects', ['id' => $id]);
                foreach ($ids as $jobId) {
                    if (is_file("$this->data/$jobId.log")) {
                        unlink("$this->data/$jobId.log");
                    }
                }
                break;
            case 'install-workflow':
                $path = $this->db->fetchOne('SELECT path FROM projects WHERE id=?', [$id]);
                if (!$path) {
                    throw new InvalidArgumentException('Unknown project.');
                }
                RemoteBuild::install($path);
                break;
            case 'queue':
                $task = $input['task'] ?? '';
                $allowed = ['build', 'check', 'run', 'plugin-add', 'plugin-remove', 'ota', 'rollback', 'dispatch', 'publish', 'remote'];
                if (PHP_OS_FAMILY === 'Linux') {
                    $allowed[] = 'android';
                    $allowed[] = 'aab';
                } elseif (PHP_OS_FAMILY === 'Darwin') {
                    $allowed[] = 'ipa';
                }
                if ($this->hasGo()) {
                    $allowed[] = 'go';
                }
                $project = $this->db->fetchAssociative('SELECT * FROM projects WHERE id=?', [$id]);
                if (!in_array($task, $allowed, true) || !$project) {
                    throw new InvalidArgumentException('Unavailable project or action.');
                }
                $profile = Profile::validate($this->profile($project));
                $argument = (string) ($input['argument'] ?? '');
                if ($task === 'build') {
                    Release::extension($argument);
                }
                if ($task === 'remote') {
                    RemoteBuild::format($argument, $profile);
                }
                if (str_starts_with($task, 'plugin-') && !preg_match('~^surfacephp/[a-z0-9][a-z0-9-]+$~D', $argument)) {
                    throw new InvalidArgumentException('Expected surfacephp/package-name.');
                }
                if ($task === 'publish') {
                    $source = $this->db->fetchAssociative('SELECT config FROM requests JOIN jobs ON job=id WHERE id=? AND project=?', [(int)$argument,$id]);
                    $argument = $this->artifact((int)$argument);
                    $original = json_decode($source['config'] ?? '{}', true);
                    if (($original['mode'] ?? '') !== 'production' || $original['appId'] !== $profile['appId']
                        || !in_array(pathinfo($argument, PATHINFO_EXTENSION), ['ipa', 'aab'], true)
                        || ($input['confirm'] ?? '') !== $profile['appId']) {
                        throw new InvalidArgumentException('Confirm the production build with its application ID.');
                    }
                }
                return $this->db->transactional(function () use ($id, $task, $profile, $argument) {
                    $this->db->insert('jobs', ['project' => $id, 'task' => $task, 'status' => 'queued', 'created' => time()]);
                    $job = (int) $this->db->lastInsertId();
                    $this->db->insert('requests', ['job' => $job, 'config' => json_encode($profile, JSON_THROW_ON_ERROR), 'argument' => $argument]);
                    return ['jobId' => $job];
                });
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
        return [];
    }

    public function tick(): void
    {
        if ($this->process) {
            if ($this->db->fetchOne('SELECT status FROM jobs WHERE id=?', [$this->active]) === 'stopping') {
                $this->stop();
            } elseif (!$this->process->isRunning()) {
                $this->finish($this->process->isSuccessful() ? 'succeeded' : 'failed');
            }
            return;
        }
        $job = $this->db->fetchAssociative("SELECT j.id, j.task, p.path, p.id AS project, p.name, r.config, r.argument
            FROM jobs j JOIN projects p ON p.id=j.project LEFT JOIN requests r ON r.job=j.id
            WHERE j.status='queued' ORDER BY j.id LIMIT 1");
        if (!$job || !$this->db->update('jobs', ['status' => 'running'], ['id' => $job['id'], 'status' => 'queued'])) {
            return;
        }
        $this->active = (int) $job['id'];
        $log = "$this->data/$this->active.log";
        try {
            $task = $job['task'];
            $config = $job['config'] ? json_decode($job['config'], true, flags: JSON_THROW_ON_ERROR) : Profile::defaults($job['name']);
            $env = Profile::environment($config);
            $env['SURFACE_STUDIO_DATA'] = $this->data;
            $env['SURFACE_STUDIO_SDK'] = $this->sdk;
            if (in_array($task, ['run', 'check', 'go'], true)) {
                $args = $task === 'go' ? ['--host', $config['host']] : [];
                $this->process = $this->command($task, $job['path'], ...$args);
                $this->process->setEnv($env + Release::withoutSecrets());
            } else {
                $ext = $task === 'build' ? Release::extension($job['argument'] ?? '')
                    : (['android'=>'apk', 'aab'=>'aab', 'ipa'=>'ipa', 'ota'=>'zip'][$task] ?? null);
                if ($task === 'remote') {
                    $ext = RemoteBuild::format($job['argument'], $config);
                }
                if ($ext) {
                    $job['output'] = "$this->data/build-$this->active.$ext";
                    $this->db->update('jobs', ['output' => $job['output']], ['id' => $this->active]);
                }
                $job['config'] = $config;
                $env += Release::withoutSecrets();
                if (in_array($task, ['android','aab'],true) && $config['mode']==='production') {
                    $env['STUDIO_STORE_PASS'] = getenv('STUDIO_STORE_PASS');
                    $env['STUDIO_KEY_PASS'] = getenv('STUDIO_KEY_PASS');
                }
                if (in_array($task, ['dispatch','remote'], true)) {
                    $env['GH_TOKEN'] = getenv('GH_TOKEN');
                }
                $this->process = new Process([PHP_BINARY, __DIR__.'/worker.php'], $this->data, $env, json_encode($job, JSON_THROW_ON_ERROR));
            }
            $this->process->setTimeout(null);
            $this->process->disableOutput();
            $this->process->start(static function ($type, $chunk) use ($log) {
                file_put_contents($log, $chunk, FILE_APPEND);
            });
        } catch (\Throwable $error) {
            file_put_contents($log, $error->getMessage(), FILE_APPEND);
            $this->finish('failed');
        }
    }

    private function finish(string $status): void
    {
        $this->db->update('jobs', ['status' => $status, 'ended' => time()], ['id' => $this->active]);
        $this->process = null;
    }

    public function stop(): void
    {
        if ($this->process) {
            $this->process->stop(1);
            $this->finish('cancelled');
        }
    }
}
