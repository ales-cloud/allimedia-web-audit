<?php

declare(strict_types=1);

namespace App\Modules\Security;

final class SecretFile
{
    public static function redis(mixed $path, mixed $fallback): ?string
    {
        if ($path === null || $path === '') {
            return is_string($fallback) ? $fallback : null;
        }
        if (!is_string($path) || is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 128) {
            throw new \RuntimeException('redis_secret_unavailable');
        }
        $value = trim((string) file_get_contents($path));
        if (!preg_match('/^[a-f0-9]{64}$/D', $value)) {
            throw new \RuntimeException('redis_secret_invalid');
        }
        return $value;
    }
}
