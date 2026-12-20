<?php

declare(strict_types=1);

use Studio\Profile;
use Studio\AssetFeed;
use Studio\Workspace;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require dirname(__DIR__).'/vendor/autoload.php';

$root = sys_get_temp_dir().'/studio-test-'.bin2hex(random_bytes(8));
$fs = new Filesystem();
$fs->mkdir("$root/app/public", 0700);
$fs->dumpFile("$root/app/app.php", '<?php return [];');
putenv("SURFACE_STUDIO_DATA=$root");
putenv('SURFACE_STUDIO_SDK='.(getenv('SURFACE_STUDIO_SDK') ?: "$root/missing"));
$workspace = new Workspace();
$workspace->recover();
$workspace->action(['action'=>'import','path'=>"$root/app"]);
$config = Profile::defaults('Fixture');
$workspace->action(['action'=>'configure','id'=>1,'config'=>$config]);
$run = static function (string $task) use ($workspace): array {
    $id = $workspace->action(['id'=>1, 'action'=>'queue','task'=>$task])['jobId'];
    $deadline = time()+150;
    do {
        $workspace->tick();
        $job = $workspace->state()['jobs'][0];
        if (time() >= $deadline) {
            throw new RuntimeException("$task timed out");
        }
        usleep(50000);
    } while (!$job['ended']);
    if ($job['status'] !== 'succeeded') {
        throw new RuntimeException($workspace->action(['action'=>'log','id'=>$id])['log']);
    }
    echo "$task passed\n";
    return $job;
};
try {
    $fs->dumpFile("$root/app/public/app.css",'body{color:red}');
    $fs->dumpFile("$root/app/public/.env",'not for export');
    $fs->dumpFile("$root/app/public/index.php",'<?php');
    $one = $run('ota');
    $feed = Studio\Updates::feed($config);
    $key = base64_encode(sodium_crypto_sign_publickey_from_secretkey(
        file_get_contents("$root/keys/{$config['appId']}.key")
    ));
    $fs->mkdir("$root/cache");
    $apply = static fn(string $manifest, string $archive) => AssetFeed::activate(
        $manifest, $archive, $key, $config['appId'], $config['channel'], $config['runtime'], "$root/cache"
    );
    $first = file_get_contents("$feed/latest.json");
    if (!$apply($first, $one['output']) || $apply($first, $one['output'])) {
        throw new RuntimeException('Asset feed must reject replayed revisions');
    }
    $zip = new ZipArchive();
    $zip->open($workspace->artifact($one['id']));
    if ($zip->numFiles !== 1 || $zip->getNameIndex(0) !== 'app.css') {
        throw new RuntimeException('Unexpected asset');
    }
    $zip->close();
    $fs->dumpFile("$root/app/public/app.css",'body{color:blue}');
    $two = $run('ota');
    $next = file_get_contents("$feed/latest.json");
    foreach ([[str_replace('staging', 'production', $next), $two['output']], [$next, $one['output']]] as [$message, $file]) {
        try {
            $apply($message, $file);
            throw new LogicException('Accepted invalid update');
        } catch (RuntimeException) {
        }
    }
    if (!$apply($next, $two['output']) || AssetFeed::read("$root/cache", 'app.css') !== 'body{color:blue}') {
        throw new RuntimeException('Asset activation failed');
    }
    $run('rollback');
    if (!$apply(file_get_contents("$feed/latest.json"), $one['output'])
        || AssetFeed::read("$root/cache", 'app.css') !== 'body{color:red}'
        || AssetFeed::read("$root/cache", 'index.php') !== null) {
        throw new RuntimeException('Client rollback failed');
    }
    $signed = json_decode(file_get_contents(Studio\Updates::feed($config).'/latest.json'), true);
    $manifest = json_decode($signed['payload'],true);
    if ($manifest['revision'] !== 3 || $manifest['sha256'] !== hash_file('sha256',$one['output'])) {
        throw new RuntimeException('Invalid rollback');
    }
    if (in_array('--android', $argv, true)) {
        $config['mode'] = 'production';
        $config['keystore'] = "$root/fixture.p12";
        $config['alias'] = 'fixture';
        putenv('STUDIO_STORE_PASS='.bin2hex(random_bytes(16)));
        (new Process(['keytool','-genkeypair','-keystore',$config['keystore'],'-storepass:env','STUDIO_STORE_PASS',
            '-alias','fixture','-keyalg','RSA','-dname','CN=Fixture'], env:['STUDIO_STORE_PASS'=>getenv('STUDIO_STORE_PASS')]))->mustRun();
        $workspace->action(['action'=>'configure','id'=>1,'config'=>$config]);
        $run('android');
        $run('aab');
    }
} finally {
    $workspace->stop();
    unset($run, $workspace);
    $fs->remove($root);
}
