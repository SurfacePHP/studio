<?php

declare(strict_types=1);

use Studio\Workspace;

require __DIR__ . '/../vendor/autoload.php';

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/surface-studio-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
try {
    putenv("SURFACE_STUDIO_DATA=$root");
    putenv("SURFACE_STUDIO_SDK=$root/missing-sdk");
    mkdir("$root/my project");
    touch("$root/my project/app.php");
    $studio = new Workspace();
    $studio->recover();
    $studio->action(['action' => 'import', 'path' => "$root/my project"]);
    $id = $studio->state()['projects'][0]['id'];
    $studio->action(['action' => 'setup', 'id' => 1]);
    $studio = new Workspace();
    $studio->recover();
    ensure($studio->state()['hideSetup'], 'Setup preference did not persist');

    $queue = ['action' => 'queue', 'id' => $id];
    foreach (['../app', '--release', 'ipa', 'apk'] as $format) {
        try {
            $studio->action($queue + ['task' => 'build', 'argument' => $format]);
            throw new RuntimeException('Unexpected desktop format accepted');
        } catch (InvalidArgumentException) {
        }
    }
    $expected = match (PHP_OS_FAMILY) {
        'Linux' => ['appimage'=>'AppImage', 'flatpak'=>'flatpak', 'pacman'=>'pkg.tar.zst', 'deb'=>'deb', 'rpm'=>'rpm'],
        'Darwin' => ['dmg'=>'dmg', 'pkg'=>'pkg'],
        'Windows' => ['exe'=>'exe', 'msi'=>'msi', 'msix'=>'msix'],
    };
    foreach ([''=>'zip'] + $expected as $format => $extension) {
        ensure(Studio\Release::extension($format) === $extension, 'Wrong artifact extension');
    }
    try {
        $studio->action($queue + ['task' => 'unknown']);
        throw new RuntimeException('Unexpected task accepted');
    } catch (InvalidArgumentException) {
    }
    $cancelled = $studio->action($queue + ['task' => 'build']);
    $studio->action(['action' => 'cancel', 'id' => $cancelled['jobId']]);
    $failed = $studio->action($queue + ['task' => 'check']);
    $studio->tick();
    ensure(array_column($studio->state()['jobs'], 'status') === ['failed', 'cancelled'], 'Invalid job state');
    $log = $studio->action(['action' => 'log', 'id' => $failed['jobId']]);
    ensure(str_contains($log['log'], 'SDK'), 'Missing task failure reason');
    $job = $failed['jobId'];
    file_put_contents("$root/$job.log", "\033[31mMissing SDK\033[0m\nPairing token: private1\n"
        ."surfacego://connect?token=private2\nAuthorization: Bearer private3\n"
        ."API_KEY=private4\nhttps://user:private5@example.test/\n");
    $result = $studio->action(['action'=>'log','id'=>$job]);
    ensure(str_contains($result['log'], 'private1'), 'Raw output changed');
    ensure(!str_contains(json_encode($result['report']), 'private'), 'Agent report leaked credentials');
    ensure(str_contains($result['report']['log'], 'Missing SDK') && $result['report']['status']==='failed', 'Missing diagnostics');
    foreach ([false,true] as $builds) {
        $tools = $studio->action(['action'=>'test-mcp','builds'=>$builds])['tools'];
        ensure(in_array('job_log',$tools,true) && in_array('queue',$tools,true)===$builds, 'MCP permissions mismatch');
    }
    if (PHP_OS_FAMILY === 'Linux') {
        $build = $studio->action($queue + ['task'=>'build', 'argument'=>'deb'])['jobId'];
        $file = realpath($root)."/build-$build.deb";
        file_put_contents($file, 'package');
        $db = new PDO("sqlite:$root/studio.sqlite");
        $db->prepare("UPDATE jobs SET status='succeeded', output=? WHERE id=?")->execute([$file, $build]);
        $db->prepare("UPDATE requests SET config=? WHERE job=?")->execute(['{"mode":"production"}', $build]);
        unset($db);
        ensure($studio->artifact($build) === $file, 'Wrong package');
        symlink($file, "$file.sig");
        try {
            $studio->artifact($build, true);
            throw new RuntimeException('Accepted linked signature');
        } catch (InvalidArgumentException) {
        }
        unlink("$file.sig");
        file_put_contents("$file.sig", 'signature');
        ensure($studio->artifact($build, true) === "$file.sig", 'Missing signature');
        ensure($studio->state()['jobs'][0]['signedPackage'], 'No signature download');
    }
    $studio->action(['action' => 'remove', 'id' => $id]);
    ensure(!$studio->state()['jobs'] && is_file("$root/my project/app.php"), 'Unsafe removal');
    echo "Studio workspace, preferences, queue and logs passed\n";
} finally {
    unset($studio);
    unlink("$root/my project/app.php");
    rmdir("$root/my project");
    foreach (glob("$root/*") as $file) {
        unlink($file);
    }
    rmdir($root);
}
