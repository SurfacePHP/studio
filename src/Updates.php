<?php

declare(strict_types=1);

namespace Studio;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/** Static asset feeds. The native app must opt in and pin the verification key. */
final class Updates
{
    public static function feed(array $config): string
    {
        return getenv('SURFACE_STUDIO_DATA').'/feeds/'.$config['appId'].'/'.$config['runtime'].'/'.$config['channel'];
    }

    public function execute(array $job): void
    {
        if (!function_exists('sodium_crypto_sign_detached') || !class_exists(ZipArchive::class)) {
            throw new RuntimeException('Asset updates need PHP sodium and zip.');
        }
        $config = $job['config'];
        $dir = self::feed($config);
        $fs = new Filesystem();
        $key = getenv('SURFACE_STUDIO_DATA').'/keys/'.$config['appId'].'.key';
        $fs->mkdir([$dir,dirname($key)], 0700);
        if (!is_file($key)) {
            if (is_file("$dir/latest.json")) {
                throw new RuntimeException('Restore the original signing key before publishing.');
            }
            $fs->dumpFile($key, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
            chmod($key, 0600);
        }
        $secret = file_get_contents($key);
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        $current = is_file("$dir/latest.json")
            ? json_decode(file_get_contents("$dir/latest.json"), true, flags: JSON_THROW_ON_ERROR) : [];
        $before = json_decode($current['payload'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if ($current && !sodium_crypto_sign_verify_detached(base64_decode($current['signature']), $current['payload'], base64_decode($public))) {
            throw new RuntimeException('Existing feed signature is invalid.');
        }
        foreach (['appId','channel','runtime'] as $field) {
            if ($current && ($before[$field] ?? null) !== $config[$field]) {
                throw new RuntimeException('Existing feed belongs to a different app, channel or runtime.');
            }
        }
        if ($job['task'] === 'rollback') {
            $digest = $before['previous'] ?? '';
            if (!preg_match('/^[a-f0-9]{64}$/D', $digest) || !is_file("$dir/$digest.zip")
                || hash_file('sha256', "$dir/$digest.zip") !== $digest) {
                throw new RuntimeException('No previous compatible asset bundle available.');
            }
        } else {
            $root = realpath($job['path'].'/'.$config['assets']);
            if (!$root || !is_dir($root) || !str_starts_with($root, realpath($job['path']).DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Select an asset subdirectory inside the project.');
            }
            $zip = new ZipArchive();
            if ($zip->open($job['output'], ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Cannot create asset archive.');
            }
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                $name = str_replace('\\','/',substr($entry->getPathname(), strlen($root)+1));
                if (!$entry->isFile() || $entry->isLink() || preg_match('~(^|/)\.~',$name)
                    || !preg_match('/\.(png|jpg|jpeg|webp|gif|woff2|css|avif)$/iD', $name)) {
                    continue;
                }
                if ($entry->getSize() > 16*1024*1024) {
                    throw new RuntimeException("Asset exceeds the 16 MiB client limit: $name");
                }
                if (!$zip->addFile($entry->getPathname(), $name)) {
                    throw new RuntimeException("Cannot add asset: $name");
                }
            }
            if (!$zip->numFiles || !$zip->close()) {
                throw new RuntimeException('No supported assets. Use images, WOFF2 fonts or CSS.');
            }
            if (filesize($job['output']) > 64*1024*1024) {
                throw new RuntimeException('Asset archive exceeds the 64 MiB client limit.');
            }
            $digest = hash_file('sha256', $job['output']);
            $fs->copy($job['output'], "$dir/$digest.zip", true);
        }
        $payload = json_encode([
            'appId'=>$config['appId'], 'channel'=>$config['channel'], 'runtime'=>$config['runtime'],
            'revision'=>($before['revision'] ?? 0)+1, 'sha256'=>$digest,
            'previous'=>($before['sha256'] ?? null) === $digest ? ($before['previous'] ?? null) : ($before['sha256'] ?? null),
        ], JSON_THROW_ON_ERROR);
        $fs->dumpFile("$dir/latest.json", json_encode([
            'payload'=>$payload,'signature'=>base64_encode(sodium_crypto_sign_detached($payload,$secret)),
        ], JSON_THROW_ON_ERROR));
        echo "Feed: $dir\nPinned public key: $public\n$payload\n";
    }
}
