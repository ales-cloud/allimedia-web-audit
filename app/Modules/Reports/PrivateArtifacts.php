<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Security\LocalDirectoryLock;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class PrivateArtifacts
{
    /** @return ?list<string> Klíče v adresáři auditu, null při nedostupnosti. */
    public function files(string $auditId): ?array
    {
        if (!Str::isUuid($auditId)) {
            return null;
        }
        try {
            clearstatcache(true);
            $root = realpath(Storage::disk('local')->path(''));
            if ($root === false) {
                return null;
            }
            $parent = $root.'/audits';
            if (realpath($parent) !== $parent) {
                $entries = @scandir($root);
                return $entries !== false && !in_array('audits', $entries, true) ? [] : null;
            }
            $files = $this->entries($parent, $auditId);
            return $files === null ? null : array_map(
                static fn (string $file): string => 'audits/'.$auditId.'/'.$file,
                array_values(array_diff($files, ['.', '..']))
            );
        } catch (\Exception) {
            return null;
        }
    }

    public function delete(string $auditId, string $key): bool
    {
        if (!preg_match('~^audits/'.preg_quote($auditId, '~').'/[a-zA-Z0-9._-]+$~D', $key)
            || in_array(basename($key), ['.', '..'], true)) {
            return false;
        }
        $files = $this->files($auditId);
        if ($files === null) {
            return false;
        }
        if (!in_array($key, $files, true)) {
            return true;
        }

        try {
            $disk = Storage::disk('local');
            $path = $disk->path($key);
            return !is_link($path) && is_file($path) && $disk->delete($key)
                && ($remaining = $this->files($auditId)) !== null && !in_array($key, $remaining, true);
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @return resource|false|null Zámek, chybějící adresář (false) nebo nedostupný zámek (null).
     */
    public function lockDirectory(string $auditId)
    {
        if (!Str::isUuid($auditId)) {
            return null;
        }
        try {
            $disk = Storage::disk('local');
            $root = realpath($disk->path(''));
            $path = $disk->path('audits/'.$auditId);
            if ($root === false) {
                return null;
            }
            if (realpath($path) !== $root.'/audits/'.$auditId) {
                return $this->files($auditId) === [] ? false : null;
            }
            return LocalDirectoryLock::tryAcquire($root.'/audits/'.$auditId);
        } catch (\Exception) {
            return null;
        }
    }

    /** @return ?list<string> */
    private function entries(string $parent, string $name): ?array
    {
        $path = $parent.'/'.$name;
        clearstatcache(true, $path);
        if (realpath($path) !== $path) {
            $siblings = @scandir($parent);
            return $siblings !== false && !in_array($name, $siblings, true) ? [] : null;
        }
        $entries = @scandir($path);
        return $entries === false ? null : $entries;
    }
}
