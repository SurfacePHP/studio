<?php

declare(strict_types=1);

namespace Studio;

use InvalidArgumentException;

final class Profile
{
    public static function defaults(string $name): array
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
        return [
            'label' => $name, 'appId' => 'dev.surfacephp.app'.$slug, 'version' => '1.0.0', 'code' => '1',
            'mode' => 'development', 'icon' => '', 'development' => '', 'production' => '',
            'keystore' => '', 'alias' => '', 'identity' => '', 'provision' => '', 'entitlements' => '',
            'playKey' => '', 'appleKey' => '', 'host' => '127.0.0.1', 'repository' => '', 'branch' => 'main',
            'runtime' => '1', 'assets' => 'public', 'channel' => 'staging',
        ];
    }

    public static function validate(array $values): array
    {
        $config = self::defaults('App');
        foreach ($config as $key => $default) {
            $value = $values[$key] ?? $default;
            if (!is_string($value) || strlen($value) > 4096 || str_contains($value, "\0")) {
                throw new InvalidArgumentException("Invalid $key");
            }
            $config[$key] = trim($value);
        }
        foreach ([
            'label' => '/^[^\x00-\x1f]{1,80}$/uD',
            'appId' => '/^[A-Za-z][A-Za-z0-9]*(?:\.[A-Za-z][A-Za-z0-9]*)+$/D',
            'version' => '/^\d+\.\d+\.\d+$/D', 'code' => '/^[1-9]\d{0,9}$/D',
            'mode' => '/^(development|production)$/D', 'channel' => '/^(production|staging)$/D',
            'alias' => '/^(?:[a-zA-Z0-9][a-zA-Z0-9._-]*)?$/D',
            'runtime' => '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/D',
            'repository' => '~^(?:[\w-]+/[\w.-]+)?$~D', 'branch' => '~^[\w][\w./-]*$~D',
        ] as $key => $pattern) {
            if (!preg_match($pattern, $config[$key])) {
                throw new InvalidArgumentException("Invalid $key. Check the project settings.");
            }
        }
        if ((int) $config['code'] > 2100000000) {
            throw new InvalidArgumentException('Build number exceeds 2100000000.');
        }
        if (!filter_var($config['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !preg_match('/^(127\.0\.0\.1$|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $config['host'])) {
            throw new InvalidArgumentException('Preview host must be localhost or a private LAN IPv4 address.');
        }
        foreach (['development', 'production'] as $mode) {
            self::variables($config[$mode]);
        }
        return $config;
    }

    private static function variables(string $text): array
    {
        $env = [];
        foreach (preg_split('/\R/', $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^((?:APP|PUBLIC)_[A-Z0-9_]+)=(.*)$/D', $line, $parts)
                || preg_match('/PASS|TOKEN|SECRET|KEY|CREDENTIAL/', $parts[1])) {
                throw new InvalidArgumentException('Use non-secret APP_ or PUBLIC_ variables, one NAME=value per line.');
            }
            $env[$parts[1]] = $parts[2];
        }
        return $env;
    }

    public static function environment(array $config): array
    {
        $env = [
            'APP_ENV' => $config['mode'], 'SURFACE_STUDIO_TOKEN' => false,
            'SURFACE_APP_ID' => $config['appId'], 'SURFACE_APP_LABEL' => $config['label'],
            'SURFACE_APP_VERSION' => $config['version'], 'SURFACE_ANDROID_VERSION_NAME' => $config['version'],
            'SURFACE_ANDROID_VERSION_CODE' => $config['code'],
        ];
        foreach (['ANDROID', 'APPLE'] as $platform) {
            $env["SURFACE_{$platform}_APP_ID"] = $config['appId'];
            $env["SURFACE_{$platform}_LABEL"] = $config['label'];
        }
        return $env + self::variables($config[$config['mode']]);
    }

    public static function plugins(string $path): array
    {
        $manifest = "$path/composer.json";
        if (!is_file($manifest) || !is_readable($manifest)) {
            return [];
        }
        $requires = json_decode(file_get_contents($manifest), true)['require'] ?? [];
        return array_filter((array) $requires, static fn($v, $k) => is_string($v) && str_starts_with((string)$k, 'surfacephp/'), ARRAY_FILTER_USE_BOTH);
    }
}
