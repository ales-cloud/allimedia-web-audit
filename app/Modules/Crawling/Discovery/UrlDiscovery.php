<?php

declare(strict_types=1);

namespace App\Modules\Crawling\Discovery;

use App\Modules\Audit\Audit;
use App\Modules\Crawling\CrawlFailure;
use App\Modules\Security\UrlSafetyPolicy;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UrlDiscovery
{
    public function __construct(private UrlSafetyPolicy $safety, private RobotsPolicy $robots)
    {
    }

    /** @param list<array<string, mixed>> $alternates */
    public function add(Audit $audit, string $reference, string $base, string $source, int $depth, string $kind = 'html', array $alternates = []): void
    {
        DB::transaction(function () use ($audit, $reference, $base, $source, $depth, $kind, $alternates): void {
            $current = Audit::whereKey($audit->id)->lockForUpdate()->firstOrFail();
            if (in_array($current->status, \App\Modules\Audit\AuditLifecycle::TERMINAL, true) || $current->expires_at->isPast()) {
                throw new CrawlFailure('audit_cancelled');
            }
            $this->addLocked($audit, $reference, $base, $source, $depth, $kind, $alternates);
        });
    }

    /** @param list<array<string, mixed>> $alternates */
    private function addLocked(Audit $audit, string $reference, string $base, string $source, int $depth, string $kind, array $alternates): void
    {
        if (!in_array($kind, ['html', 'sitemap', 'image'], true)) {
            return;
        }
        try {
            $url = $this->safety->resolve($reference, $base, $audit->host, $kind);
        } catch (\InvalidArgumentException|CrawlFailure) {
            // Mimo scope a citlivé adresy se neukládají ani jako důkaz.
            return;
        }
        $query = DB::table('audit_discovered_urls')->where('audit_id', $audit->id);
        $existing = (clone $query)->where('url_hash', hash('sha256', $url->value))->where('kind', $kind)->first();
        if ($existing !== null) {
            $values = [];
            if ($source === 'sitemap') {
                $values['in_sitemap'] = true;
            }
            if ($alternates !== []) {
                $previous = $existing->alternates === null ? [] : json_decode(Crypt::decryptString($existing->alternates), true, 16, JSON_THROW_ON_ERROR);
                $values['alternates'] = Crypt::encryptString(json_encode(array_slice(array_values(array_unique([...$previous, ...$alternates], SORT_REGULAR)), 0, 100), JSON_THROW_ON_ERROR));
            }
            if ($depth < $existing->depth) {
                $values['depth'] = $depth;
                if ($existing->reason === 'depth_limit' && $depth <= $audit->scope['max_depth']) {
                    $decision = $this->robots->decide($audit->robots_policy ?? [], $url->value);
                    $values['status'] = $decision['allowed'] ? 'pending' : 'skipped';
                    $values['reason'] = $decision['allowed'] ? null : $decision['reason'];
                }
            }
            if ($values !== []) {
                (clone $query)->where('id', $existing->id)->update($values);
            }
            return;
        }
        if ((clone $query)->count() >= config('audit_pipeline.max_discovered') || ($kind === 'image' && (clone $query)->where('kind', 'image')->count() >= config('audit_pipeline.max_images'))) {
            return;
        }
        $reason = null;
        if ($depth > $audit->scope['max_depth'] && $kind === 'html') {
            $reason = 'depth_limit';
        } elseif ($depth > config('audit_pipeline.max_sitemap_depth') && $kind === 'sitemap') {
            $reason = 'sitemap_depth_limit';
        } elseif ($audit->robots_policy !== null) {
            $decision = $this->robots->decide($audit->robots_policy, $url->value);
            if (!$decision['allowed']) {
                $reason = $decision['reason'];
            }
        }
        DB::table('audit_discovered_urls')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'audit_id' => $audit->id, 'url' => Crypt::encryptString($url->value),
            'url_hash' => hash('sha256', $url->value), 'source' => $source, 'kind' => $kind, 'depth' => $depth,
            'in_sitemap' => $source === 'sitemap', 'alternates' => $alternates === [] ? null : Crypt::encryptString(json_encode(array_slice($alternates, 0, 100), JSON_THROW_ON_ERROR)),
            'status' => $reason === null ? 'pending' : 'skipped', 'reason' => $reason,
            'priority' => $source === 'start' ? 0 : (preg_match('~/(?:kontakt|contact|sluzby|services|o-nas)/?$~', $url->value) ? 1 : 10),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $audit->update(['pages_discovered' => DB::table('audit_discovered_urls')->where('audit_id', $audit->id)->where('kind', 'html')->count()]);
    }
}
