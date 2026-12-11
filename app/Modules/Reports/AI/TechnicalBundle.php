<?php

declare(strict_types=1);

namespace App\Modules\Reports\AI;

use App\Modules\Audit\Audit;
use App\Modules\Reports\PrivateArtifacts;
use App\Modules\Security\LocalDirectoryLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class TechnicalBundle
{
    private const STAGING = 'report-exports';
    private const STALE_SECONDS = 3600;

    public function __construct(private PrivateArtifacts $artifacts)
    {
    }

    /** @param list<string> $packages */
    public function bytes(Audit $audit, array $packages, string $template): string
    {
        $export = app(AuditExport::class);
        $parts = $export->parts($audit, $packages, $template);
        $manifest = $export->manifest($parts);
        $files = [];
        foreach ($parts as $i => $part) {
            $files['part-'.($i + 1).'.json'] = json_encode($part, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
            $files['part-'.($i + 1).'.md'] = $export->markdown($part);
        }
        $scores = DB::table('audit_scores')->where('audit_id', $audit->id)->whereIn('category', $packages)->orderBy('category')->get(['category', 'value', 'score_version', 'source_hash', 'methodology', 'breakdown', 'created_at']);
        $files['scoring-snapshots.json'] = json_encode($scores, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $manifest['files'] = [];
        foreach ($files as $name => $body) {
            $manifest['files'][$name] = ['sha256' => hash('sha256', $body), 'bytes' => strlen($body)];
        }
        abort_if(array_sum(array_map(strlen(...), $files)) > config('ai.export_max_bytes'), 422, 'Úplný balíček překračuje bezpečný limit; vyberte jednotlivé oblasti.');
        $files['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $staging = $disk->path(self::STAGING);
        if (!is_dir($staging)) {
            @mkdir($staging, 0700);
        }
        if ($root === false || realpath($staging) !== $root.'/'.self::STAGING) {
            throw new \RuntimeException('Privátní prostor pro technický balíček není dostupný.');
        }
        $key = self::STAGING.'/'.Str::uuid();
        $directory = $root.'/'.$key;
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Privátní adresář technického balíčku nelze vytvořit.');
        }

        $lock = LocalDirectoryLock::tryAcquire($directory);
        if ($lock === null) {
            throw new \RuntimeException('Privátní adresář technického balíčku nelze uzamknout.');
        }
        try {
            $zip = new \ZipArchive();
            if ($zip->open($directory.'/bundle.zip', \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Technický balíček nelze připravit.');
            }
            foreach ($files as $name => $body) {
                if (!$zip->addFromString($name, $body)) {
                    throw new \RuntimeException('Technický balíček je neúplný.');
                }
            }
            if (!$zip->close() || !is_string($bytes = $disk->get($key.'/bundle.zip'))) {
                throw new \RuntimeException('Technický balíček je neúplný.');
            }
            return $bytes;
        } finally {
            unset($zip);
            $this->removeStage($directory);
            fclose($lock);
        }
    }

    public function prune(): void
    {
        try {
            clearstatcache(true);
            $root = realpath(Storage::disk('local')->path(''));
        } catch (\Exception) {
            return;
        }
        if ($root === false) {
            return;
        }
        $cutoff = now()->getTimestamp() - self::STALE_SECONDS;
        $staging = $root.'/'.self::STAGING;
        foreach ($this->uuidDirectories($staging) as $directory) {
            $mtime = @filemtime($directory);
            if ($mtime === false || $mtime > $cutoff || ($lock = LocalDirectoryLock::tryAcquire($directory)) === null) {
                continue;
            }
            try {
                $this->removeStage($directory);
            } finally {
                fclose($lock);
            }
        }

        // Starší procesy ukládaly ZIP i pomocný soubor libzip přímo k auditu.
        foreach ($this->uuidDirectories($root.'/audits') as $directory) {
            $auditId = basename($directory);
            foreach (@scandir($directory) ?: [] as $name) {
                if (preg_match('/^export-([a-f0-9-]{36})\.zip(?:\.[a-zA-Z0-9]{6})?$/D', $name, $match)
                    && Str::isUuid($match[1]) && !is_link($directory.'/'.$name)
                    && ($mtime = @filemtime($directory.'/'.$name)) !== false && $mtime <= $cutoff) {
                    $this->artifacts->delete($auditId, 'audits/'.$auditId.'/'.$name);
                }
            }
        }
    }

    /** @return iterable<string> */
    private function uuidDirectories(string $parent): iterable
    {
        if (realpath($parent) !== $parent) {
            return;
        }
        foreach (@scandir($parent) ?: [] as $name) {
            $directory = $parent.'/'.$name;
            if (Str::isUuid($name) && realpath($directory) === $directory && is_dir($directory)) {
                yield $directory;
            }
        }
    }

    private function removeStage(string $directory): void
    {
        foreach (@scandir($directory) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($directory.'/'.$name);
            }
        }
        @rmdir($directory);
    }
}
