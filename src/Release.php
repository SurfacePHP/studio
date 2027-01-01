<?php

declare(strict_types=1);

namespace Studio;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use ZipArchive;

final class Release
{
    private string $sdk;
    private string $work;
    private string $project;
    private string $output;
    private array $config;
    private Filesystem $fs;

    public function __construct(private array $job)
    {
        $this->sdk = getenv('SURFACE_STUDIO_SDK');
        $this->work = getenv('SURFACE_STUDIO_DATA').'/.work-'.bin2hex(random_bytes(8));
        $this->project = $job['path'];
        $this->config = Profile::validate($job['config']);
        $this->output = $job['output'] ?? '';
        $this->fs = new Filesystem();
    }

    public static function withoutSecrets(): array
    {
        return ['SURFACE_STUDIO_TOKEN'=>false, 'STUDIO_STORE_PASS'=>false, 'STUDIO_KEY_PASS'=>false,
            'STUDIO_OTA_SECRET'=>false,
            'GH_TOKEN'=>false, 'GITHUB_TOKEN'=>false];
    }

    private function call(array $args, array $env = [], ?string $cwd = null): void
    {
        $process = new Process($args, $cwd ?? $this->work, $env + self::withoutSecrets(), null, null);
        $process->disableOutput();
        $status = $process->run(static fn($type, $chunk) => fwrite(STDOUT, $chunk));
        if ($status !== 0) {
            throw new RuntimeException(basename($args[0])." exited with code $status.");
        }
    }

    private function required(string $key): string
    {
        $value = $this->config[$key];
        if (!$value || !is_file($value) || !is_readable($value)) {
            throw new RuntimeException("Set a readable $key file in project settings.");
        }
        return realpath($value);
    }

    public function run(): void
    {
        if (!is_dir($this->project)) {
            throw new RuntimeException('Project directory is missing.');
        }
        foreach (['keystore','provision','playKey','appleKey'] as $field) {
            $file = $this->config[$field];
            if ($file !== '' && is_file($file) && str_starts_with(realpath($file), realpath($this->project).DIRECTORY_SEPARATOR)) {
                throw new RuntimeException("Move $field outside the project before packaging it.");
            }
        }
        $this->fs->mkdir($this->work, 0700);
        $task = $this->job['task'];
        $arg = $this->job['argument'] ?? '';
        $config = $this->config;
        echo "$task · {$config['label']} · {$config['version']} ({$config['code']}) · {$config['mode']}\n";
        try {
            match ($task) {
                'build' => $this->desktop(),
                'android', 'aab' => $this->android($task === 'aab'),
                'ipa' => $this->apple(),
                'publish' => $this->publish($arg),
                'ota', 'rollback' => (new Updates())->execute($this->job),
                'plugin-add', 'plugin-remove' => $this->plugin($task, $arg),
                'dispatch' => $this->dispatch(),
                'remote' => RemoteBuild::run($config, $arg, $this->work, $this->output),
                default => throw new RuntimeException('Unknown job.'),
            };
            if ($this->output && (!is_file($this->output) || !filesize($this->output))) {
                throw new RuntimeException('Missing build artifact.');
            }
        } finally {
            $this->fs->remove($this->work);
        }
    }

    public static function extension(string $format): string
    {
        if ($format === '') {
            return 'zip';
        }
        $allowed = match (PHP_OS_FAMILY) {
            'Windows' => ['exe', 'msi', 'msix'],
            'Darwin' => ['dmg', 'pkg'],
            'Linux' => ['appimage', 'flatpak', 'pacman', 'deb', 'rpm'],
            default => [],
        };
        if (!in_array($format, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported desktop package format.');
        }
        return ['appimage'=>'AppImage', 'pacman'=>'pkg.tar.zst'][$format] ?? $format;
    }

    private function plugin(string $task, string $package): void
    {
        if (is_file("$this->sdk/local-plugins.php") && (is_file("$this->sdk/catalog.sha256") || getenv('SURFACE_PLUGIN_CATALOG'))) {
            $this->call([PHP_BINARY, "$this->sdk/local-plugins.php", $task === 'plugin-add' ? 'add' : 'remove', $package], [], $this->project);
            return;
        }
        $this->call(['composer', $task === 'plugin-add' ? 'require' : 'remove',
            '--no-interaction', '--no-scripts', '--no-plugins', $package], [], $this->project);
    }

    private function desktop(): void
    {
        $target = "$this->work/Application".(PHP_OS_FAMILY === 'Darwin' ? '.app' : '');
        $command = PHP_OS_FAMILY === 'Windows'
            ? ['powershell.exe','-NoProfile','-ExecutionPolicy','Bypass','-File',"$this->sdk/surface.ps1"]
            : ["$this->sdk/surface"];
        $format = $this->job['argument'] ?? '';
        if ($format !== '') {
            $extension = self::extension($format);
            if (!str_ends_with($this->output, '.'.$extension)) {
                throw new RuntimeException('Unexpected package extension.');
            }
            $windows = PHP_OS_FAMILY === 'Windows';
            $args = [...$command, 'build', $this->project, $this->output, $windows ? '-Format' : '--format', $format];
            if ($this->config['mode'] === 'production') {
                $args[] = $windows ? '-Release' : '--release';
            }
            $this->call($args, [
                'SURFACE_MACOS_APP_ID'=>$this->config['appId'], 'SURFACE_MACOS_LABEL'=>$this->config['label'],
                'SURFACE_APP_BUILD'=>$this->config['code'],
            ]);
            return;
        }
        $this->call([...$command, 'build', $this->project, $target]);
        if (PHP_OS_FAMILY === 'Darwin') {
            $this->call(['ditto', '-c', '-k', '--keepParent', $target, $this->output]);
        } else {
            if (PHP_OS_FAMILY === 'Windows') {
                $this->call(['tar.exe','-a','-cf',$this->output,'Application']);
            } else {
                $this->call(['zip','-qry',$this->output,'Application']);
            }
        }
    }

    private function android(bool $bundle): void
    {
        $config = $this->config;
        $production = $config['mode'] === 'production';
        $tools = (getenv('ANDROID_SDK_ROOT') ?: getenv('ANDROID_HOME') ?: getenv('HOME').'/Android/Sdk').'/build-tools/36.0.0';
        $jar = getenv('BUNDLETOOL_JAR');
        if ($bundle && (!$jar || !is_file($jar))) {
            throw new RuntimeException('Set BUNDLETOOL_JAR to the official bundletool-all JAR before starting Studio.');
        }
        if ($production) {
            $store = $this->required('keystore');
            if (!$config['alias'] || !getenv('STUDIO_STORE_PASS')) {
                throw new RuntimeException('Configure the key alias and export STUDIO_STORE_PASS before launching Studio.');
            }
            $passwords = ['STUDIO_STORE_PASS'=>getenv('STUDIO_STORE_PASS'),
                'STUDIO_KEY_PASS'=>getenv('STUDIO_KEY_PASS') ?: getenv('STUDIO_STORE_PASS')];
        }
        $apk = "$this->work/base.apk";
        if (is_file("$this->sdk/android/build-apk.sh") && !is_file("$this->project/surface.web.json")) {
            $this->template($apk);
        } else {
            if ($config['icon'] || $production) {
                throw new RuntimeException('Install an SDK with the native Android template for release builds and icons.');
            }
            $this->call(["$this->sdk/surface", 'build', $this->project, $apk, '--platform', 'android']);
        }
        if ($bundle) {
            $this->bundle($tools, $jar, $apk);
            if ($production) {
                $this->call(['jarsigner','-keystore',$store,'-storepass:env','STUDIO_STORE_PASS','-keypass:env',
                    'STUDIO_KEY_PASS',$this->output,$config['alias']], $passwords);
                $this->call(['jarsigner','-verify',$this->output]);
            } else {
                echo "Unsigned development bundle. Use production for Google Play.\n";
            }
        } elseif ($production) {
            $this->call(["$tools/apksigner",'sign','--ks',$store,'--ks-key-alias',$config['alias'],
                '--ks-pass','env:STUDIO_STORE_PASS','--key-pass','env:STUDIO_KEY_PASS','--out',$this->output,$apk], $passwords);
            $this->call(["$tools/apksigner",'verify','--print-certs',$this->output]);
        } else {
            $this->fs->rename($apk, $this->output);
        }
    }

    private function template(string $apk): void
    {
        // Isolate manifest and resource edits from the installed SDK.
        $dir = "$this->work/android";
        $this->fs->mkdir($dir);
        foreach (['php.bin','sdk','lib','plugins','plugins.php','cli.php'] as $entry) {
            if (file_exists("$this->sdk/$entry")) {
                $this->fs->symlink("$this->sdk/$entry", "$this->work/$entry");
            }
        }
        foreach (glob("$this->sdk/android/*") as $entry) {
            if (!in_array(basename($entry), ['AndroidManifest.xml','res'], true)) {
                $this->fs->symlink($entry, "$dir/".basename($entry));
            }
        }
        if (is_dir("$this->sdk/android/res")) {
            $this->fs->mirror("$this->sdk/android/res", "$dir/res");
        }
        $xml = new \DOMDocument();
        $xml->load("$this->sdk/android/AndroidManifest.xml");
        $ns = 'http://schemas.android.com/apk/res/android';
        if ($this->config['mode'] === 'production') {
            $xml->getElementsByTagName('uses-sdk')->item(0)->setAttributeNS($ns, 'android:targetSdkVersion', '36');
        }
        if ($this->config['icon']) {
            $icon = $this->required('icon');
            $size = getimagesize($icon);
            if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] !== $size[1]) {
                throw new RuntimeException('Choose a square PNG icon.');
            }
            $this->fs->copy($icon, "$dir/res/drawable-nodpi/studio_icon.png");
            $xml->getElementsByTagName('application')->item(0)->setAttributeNS($ns, 'android:icon', '@drawable/studio_icon');
        }
        $xml->save("$dir/AndroidManifest.xml");
        $this->call(['bash', "$dir/build-apk.sh"], ['SURFACE_ANDROID_PROJECT'=>$this->project, 'SURFACE_ANDROID_OUTPUT'=>$apk]);
    }

    private function bundle(string $tools, string $jar, string $apk): void
    {
        $this->call(["$tools/aapt2",'convert','--output-format','proto','-o','proto.apk',$apk]);
        $source = new ZipArchive();
        $module = new ZipArchive();
        if ($source->open("$this->work/proto.apk") !== true || $module->open("$this->work/module.zip", ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot open Android bundle module.');
        }
        for ($i=0; $i<$source->numFiles; $i++) {
            $name = $source->getNameIndex($i);
            if (str_starts_with($name,'META-INF/') || str_ends_with($name,'/')) {
                continue;
            }
            $dest = match (true) {
                $name === 'AndroidManifest.xml' => "manifest/$name",
                (bool)preg_match('/^classes\d*\.dex$/', $name) => "dex/$name",
                $name === 'resources.pb' || preg_match('~^(res|assets|lib)/~', $name) => $name,
                default => "root/$name",
            };
            $path = "$this->work/entry-$i";
            $input = $source->getStreamIndex($i);
            $output = fopen($path, 'xb');
            $bytes = stream_copy_to_stream($input, $output);
            fclose($input);
            fclose($output);
            if ($bytes !== $source->statIndex($i)['size'] || !$module->addFile($path, $dest)) {
                throw new RuntimeException("Failed to convert $name.");
            }
        }
        $module->close();
        $source->close();
        $this->call(['java','-jar',$jar,'build-bundle','--modules=module.zip',"--output=$this->output"]);
        $this->call(['java','-jar',$jar,'validate',"--bundle=$this->output"]);
    }

    private function apple(): void
    {
        $source = getenv('SURFACE_SOURCE_ROOT');
        $identity = $this->config['identity'];
        if (!$identity || !$source || !is_file("$source/platform/apple/build-app.sh")) {
            throw new RuntimeException('Configure an Apple signing identity and SURFACE_SOURCE_ROOT on your Mac.');
        }
        $entitlements = $this->required('entitlements');
        $this->call(['bash',"$source/platform/apple/build-app.sh",'aarch64-apple-ios',$this->project], [
            'APPLE_APP_OUTPUT'=>$this->work,'APPLE_SIGN_IDENTITY'=>$identity,
            'APPLE_PROVISIONING_PROFILE'=>$this->required('provision'),'APPLE_ENTITLEMENTS'=>$entitlements,
        ]);
        $bundle = glob("$this->work/build.*/SurfacePHP.app")[0] ?? throw new RuntimeException('iOS bundle missing.');
        $this->fs->mkdir("$this->work/Payload");
        $this->fs->rename($bundle, "$this->work/Payload/SurfacePHP.app");
        $app = 'Payload/SurfacePHP.app';
        foreach (['CFBundleVersion'=>'code','CFBundleShortVersionString'=>'version'] as $key=>$field) {
            $this->call(['plutil','-replace',$key,'-string',$this->config[$field],"$app/Info.plist"]);
        }
        $this->call(['codesign','--force','--sign',$identity,'--entitlements',$entitlements,$app]);
        $this->call(['codesign','--verify','--deep','--strict',$app]);
        $this->call(['ditto','-c','-k','--keepParent','Payload',$this->output]);
    }

    private function publish(string $path): void
    {
        $args = str_ends_with($path, '.aab')
            ? ['supply','--aab',$path,'--track','internal','--release_status','draft','--json_key',$this->required('playKey'),
                '--package_name',$this->config['appId'],'--skip_upload_metadata','--skip_upload_images','--skip_upload_screenshots']
            : ['pilot','upload','--ipa',$path,'--api_key_path',$this->required('appleKey'),'--skip_waiting_for_build_processing'];
        $this->call(['fastlane',...$args], ['FASTLANE_SKIP_UPDATE_CHECK'=>'1','FASTLANE_OPT_OUT_USAGE'=>'1']);
    }

    private function dispatch(): void
    {
        if (!$this->config['repository']) {
            throw new RuntimeException('Configure a GitHub repository first.');
        }
        $this->call(['gh','workflow','run','surface.yml','--repo',$this->config['repository'],'--ref',$this->config['branch'],
            '-f','profile='.$this->config['mode']], ['GH_TOKEN'=>getenv('GH_TOKEN')]);
    }
}
