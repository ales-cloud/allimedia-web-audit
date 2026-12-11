<?php

declare(strict_types=1);

namespace App\Modules\Checks\Technical;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory as Category;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class TechnicalChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $make = static fn (string $id, string $name, string $description, ?string $fix, \Closure $evaluate): RuleCheck => new RuleCheck($id, $name, Category::Technical, $description, $fix, $evaluate, $facts);
        return [
            $make('technical.http_status', 'HTTP stav', 'Stav skutečně získané HTTP odpovědi.', 'Prověřte dostupnost URL a správný HTTP stav.', static fn (PageSnapshot $p): array => [$p->httpStatus < 400 ? Status::Pass : Status::Fail, $p->httpStatus < 400 ? Severity::Informational : Severity::High, ['http_status' => $p->httpStatus]]),
            $make('technical.https', 'HTTPS', 'Vyhodnocení schématu finální URL; nejde o úplný audit konfigurace TLS.', 'Používejte HTTPS se správným certifikátem.', static fn (PageSnapshot $p): array => [str_starts_with($p->url, 'https://') ? Status::Pass : Status::Warning, Severity::Medium, ['https' => str_starts_with($p->url, 'https://')]]),
            $make('technical.redirect', 'HTTP přesměrování', 'Počet bezpečně ověřených přesměrování této odpovědi.', null, static fn (PageSnapshot $p, array $f): array => [($f['redirect_count'] ?? count($p->redirects)) > 0 ? Status::Info : Status::NotApplicable, Severity::Informational, ['redirect_count' => $f['redirect_count'] ?? count($p->redirects)]]),
            $make('technical.redirect_chain', 'Řetězec přesměrování', 'Více přesměrování zvyšuje počet požadavků; samo o sobě nedokládá nefunkční web.', 'Zkraťte zbytečné řetězce na přímé přesměrování.', static fn (PageSnapshot $p, array $f): array => [($f['redirect_count'] ?? count($p->redirects)) > 1 ? Status::Warning : Status::Pass, Severity::Low, ['redirect_count' => $f['redirect_count'] ?? count($p->redirects)]]),
            $make('technical.canonical', 'Canonical', 'Syntaktická kontrola canonical. Chybějící volitelný tag není kritická chyba a cíl se automaticky neprochází.', 'Ověřte záměr canonical a případné duplicitní značky.', static fn (PageSnapshot $p, array $f): array => [$f['canonical_count'] === 0 ? Status::Info : ($f['canonical_count'] === 1 && $f['canonical_valid'] ? Status::Pass : Status::Warning), Severity::Low, ['count' => $f['canonical_count'], 'valid' => $f['canonical_valid']]]),
            $make('technical.robots', 'Dostupnost robots.txt', 'Výsledek skutečného získání robots.txt. Chybějící soubor není automaticky technická chyba.', 'Prověřte dostupnost a zamýšlená pravidla robots.txt.', static fn (PageSnapshot $p): array => [$p->robotsState === 'available' ? Status::Pass : ($p->robotsState === 'unavailable' ? Status::Info : Status::Unavailable), Severity::Informational, ['state' => $p->robotsState ?? 'not_checked']]),
            $make('technical.sitemap', 'Dostupnost sitemap', 'Výsledek načtení a bezpečného parsování alespoň jedné sitemap v povoleném scope.', 'Ověřte dostupnost a syntaxi sitemap.', static fn (PageSnapshot $p): array => [$p->sitemapState === 'available' ? Status::Pass : ($p->sitemapState === 'unavailable' ? Status::Info : Status::Unavailable), Severity::Low, ['state' => $p->sitemapState ?? 'not_checked']]),
            $make('links.internal', 'Interní odkazy', 'Počet interních odkazů v omezeném vzorku prvních 200 odkazů zdrojového HTML.', null, static fn (PageSnapshot $p, array $f): array => [Status::Info, Severity::Informational, ['count' => $f['internal_links'], 'sample_limit' => 200]]),
            $make('links.external', 'Externí odkazy', 'Externí odkazy se počítají, jejich cíle nebyly stahované. Vzorek nejvýše 200 odkazů.', null, static fn (PageSnapshot $p, array $f): array => [Status::Info, Severity::Informational, ['count' => $f['external_links'], 'sample_limit' => 200]]),
            $make('links.known_broken', 'Ověřené interní chybové URL', 'Stav interních odkazů podle skutečně získaných odpovědí. Neověřené a externí cíle nejsou označené za nefunkční.', 'Prověřte získané chybové URL; externí cíle nebyly ověřované.', static fn (PageSnapshot $p): array => [$p->knownLinks === null ? Status::Unavailable : ($p->knownLinks['known_broken_links'] > 0 ? Status::Warning : Status::Info), Severity::Medium, $p->knownLinks ?? ['reason' => 'not_checked']]),
        ];
    }
}
