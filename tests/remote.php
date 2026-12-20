<?php
declare(strict_types=1);

use Studio\Profile;
use Studio\Workspace;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';
if (PHP_OS_FAMILY === 'Windows') {
    exit("This fixture uses POSIX command shims.\n");
}
$fs = new Filesystem();
$dir = sys_get_temp_dir().'/studio-remote-'.bin2hex(random_bytes(8));
$fs->mkdir("$dir/app", 0700);
$fs->touch("$dir/app/app.php");
putenv("SURFACE_STUDIO_DATA=$dir");
putenv("SURFACE_STUDIO_SDK=$dir/missing");
putenv("PATH=$dir:".getenv('PATH'));
putenv('STUDIO_STORE_PASS=test');
$shim = <<<'PHP'
#!/usr/bin/env php
<?php
if (getenv('STUDIO_STORE_PASS')) exit(9);
if ($argv[1] === 'api' && $argv[2] !== '--method') {
    echo 'active';
} elseif ($argv[1] === 'api') {
    $payload = json_decode(stream_get_contents(STDIN),true);
    if ($payload['ref'] !== 'main') exit(6);
    echo json_encode(['workflow_run_id'=>match ($payload['inputs']['target']) {'windows'=>34,'ios'=>35}]);
} elseif ($argv[2] === 'view') {
    echo '{"status":"completed","conclusion":"success","headBranch":"main","headSha":"test"}';
} elseif ($argv[2] === 'download') {
    $target = $argv[3] === '35' ? 'ios' : 'windows';
    if ($argv[array_search('-n',$argv)+1] !== "surface-$target") exit(5);
    $dest = $argv[array_search('-D',$argv)+1];
    mkdir($dest);
    $zip = new ZipArchive();
    $zip->open("$dest/Application.zip", ZipArchive::CREATE);
    $zip->addFromString('target', $target);
    $zip->close();
} else exit(4);
PHP;
try {
    $fs->dumpFile("$dir/gh", $shim);
    chmod("$dir/gh", 0700);
    $workspace = new Workspace();
    $workspace->recover();
    $workspace->action(['action'=>'import','path'=>"$dir/app"]);
    $workspace->action(['action'=>'install-workflow','id'=>1]);
    if (!is_file("$dir/app/.github/workflows/surface-build.yml")) throw new RuntimeException('Missing workflow');
    $workspace->action(['action'=>'configure','id'=>1,'config'=>['repository'=>'example/demo']+Profile::defaults('Demo')]);
    foreach ([['action'=>'install-workflow'],['action'=>'queue','task'=>'remote','argument'=>'github:unknown'],
        ['action'=>'queue','task'=>'remote','argument'=>'unknown:ios']] as $bad) {
        try {
            $workspace->action($bad+['id'=>1]);
            throw new RuntimeException('Accepted invalid operation');
        } catch (InvalidArgumentException) {}
    }
    foreach (['github:windows','github:ios'] as $arg) {
        $id = $workspace->action(['action'=>'queue','id'=>1,'task'=>'remote','argument'=>$arg])['jobId'];
        $deadline = time()+15;
        do {
            $workspace->tick();
            $job = $workspace->state()['jobs'][0];
            usleep(30000);
        } while (!$job['ended'] && time()<$deadline);
        if ($job['status']!=='succeeded' || $job['remote']!==$arg) throw new RuntimeException($workspace->report($id)['log']);
        $zip = new ZipArchive();
        $zip->open($workspace->artifact($id));
        if ($zip->getFromName('target')!==explode(':',$arg)[1]) throw new RuntimeException('Wrong artifact');
        $zip->close();
        echo "$arg dispatch and download passed (mock transport)\n";
    }
} finally {
    unset($workspace);
    $fs->remove($dir);
}
