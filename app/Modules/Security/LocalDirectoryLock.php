<?php

declare(strict_types=1);

namespace App\Modules\Security;

final class LocalDirectoryLock
{
    /** @return resource|null */
    public static function tryAcquire(string $directory)
    {
        clearstatcache(true, $directory);
        if (realpath($directory) !== $directory || !is_dir($directory)) {
            return null;
        }
        // Zámek drží samotný adresář. Po ukončení procesu jej uvolní jádro.
        $handle = @fopen($directory, 'rb');
        if ($handle === false) {
            return null;
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            clearstatcache(true, $directory);
            if (is_dir($directory)) {
                return $handle;
            }
        }
        fclose($handle);
        return null;
    }
}
