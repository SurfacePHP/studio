<?php

declare(strict_types=1);

namespace Studio;

/** Client-side verifier for a self-hosted Studio feed over HTTPS. */
final class AssetFeed
{
    private static function verify(string $json, string $publicKey, string $appId, string $channel, string $runtime): array
    {
        $signed = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!sodium_crypto_sign_verify_detached(base64_decode($signed['signature'], true), $signed['payload'], base64_decode($publicKey,true))) {
            throw new \RuntimeException('Invalid update signature.');
        }
        $manifest = json_decode($signed['payload'], true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['appId'] !== $appId || $manifest['channel'] !== $channel || $manifest['runtime'] !== $runtime
            || !is_int($manifest['revision']) || $manifest['revision'] < 1
            || !preg_match('/^[a-f0-9]{64}$/D', $manifest['sha256'])) {
            throw new \RuntimeException('Incompatible asset manifest.');
        }
        return $manifest;
    }

    /** Use a private cache directory per app, channel and runtime. */
    public static function activate(string $signed, string $archive, string $publicKey, string $appId, string $channel, string $runtime, string $cache): bool
    {
        $manifest = self::verify($signed, $publicKey, $appId, $channel, $runtime);
        $hash = $manifest['sha256'];
        $lock = fopen("$cache/update.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock asset cache.');
        }
        $active = "$cache/active.json";
        try {
            if (is_file($active)) {
                $previous = self::verify(file_get_contents($active), $publicKey, $appId, $channel, $runtime);
                if ($previous['revision'] >= $manifest['revision']) {
                    return false;
                }
            }
            if (!is_file($archive) || filesize($archive) > 64*1024*1024) {
                throw new \RuntimeException('Missing or oversized asset archive.');
            }
            $stage = tempnam($cache, 'bundle');
            if (!$stage || !copy($archive, $stage) || hash_file('sha256', $stage) !== $hash) {
                throw new \RuntimeException('Asset checksum mismatch.');
            }
            $zip = new \ZipArchive();
            if ($zip->open($stage, \ZipArchive::CHECKCONS) !== true) {
                throw new \RuntimeException('Invalid asset ZIP.');
            }
            $zip->close();
            $pointer = tempnam($cache, 'active');
            if (!$pointer || file_put_contents($pointer, $signed) !== strlen($signed)
                || !rename($stage, "$cache/$hash.zip") || !rename($pointer, $active)) {
                throw new \RuntimeException('Cannot activate assets.');
            }
            return true;
        } finally {
            foreach ([$stage ?? null, $pointer ?? null] as $temp) {
                if ($temp && is_file($temp)) {
                    unlink($temp);
                }
            }
            fclose($lock);
        }
    }

    public static function read(string $cache, string $name): ?string
    {
        if (!is_file("$cache/active.json") || !preg_match('~^(?!\.)(?!.*(?:/\.|\\\\))[^\\x00]+\\.(png|jpg|jpeg|webp|gif|woff2|css|avif)$~iD', $name)) {
            return null;
        }
        $active = json_decode(file_get_contents("$cache/active.json"), true);
        $hash = json_decode($active['payload'] ?? '{}', true)['sha256'] ?? '';
        $zip = new \ZipArchive();
        if (!preg_match('/^[a-f0-9]{64}$/D', $hash) || $zip->open("$cache/$hash.zip", \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $bytes = $zip->getFromName($name, 16*1024*1024+1);
        $zip->close();
        return $bytes === false || strlen($bytes) > 16*1024*1024 ? null : $bytes;
    }

    public static function fetch(string $base, string $publicKey, string $appId, string $channel, string $runtime, int $revision, string $cache): ?array
    {
        if (!str_starts_with($base, 'https://')) {
            throw new \InvalidArgumentException('Asset feeds require HTTPS.');
        }
        $base = rtrim($base, '/');
        $context = stream_context_create(['http'=>['follow_location'=>0, 'timeout'=>30]]);
        $signed = file_get_contents("$base/latest.json", false, $context, 0, 8192);
        $manifest = self::verify($signed, $publicKey, $appId, $channel, $runtime);
        if ($manifest['revision'] <= $revision) {
            return null;
        }
        $hash = $manifest['sha256'];
        $file = tempnam($cache, 'update');
        try {
            $input = fopen("$base/$hash.zip", 'rb', false, $context);
            $output = fopen($file, 'wb');
            if (!$input || !$output || stream_copy_to_stream($input, $output, 64*1024*1024+1) === false) {
                throw new \RuntimeException('Cannot download assets.');
            }
            fclose($input);
            fclose($output);
            if (!self::activate($signed, $file, $publicKey, $appId, $channel, $runtime, $cache)) {
                return null;
            }
        } finally {
            if ($file && is_file($file)) {
                unlink($file);
            }
        }
        return ['file'=>"$cache/$hash.zip",'revision'=>$manifest['revision']];
    }
}
