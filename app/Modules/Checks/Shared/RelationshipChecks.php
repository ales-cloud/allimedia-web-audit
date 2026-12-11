<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory as Category;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;

final class RelationshipChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $definitions = [
            ['links.target_status', 'HTTP stavy interních cílů', 'technical', 'Stavy již získaných cílů ve stejném auditu; neověřené cíle nejsou chyby.', 'Opravte odkazy na potvrzené chybové cíle.', Severity::Medium],
            ['links.redirected', 'Interní odkazy přes redirect', 'technical', 'Odkazy na již ověřené přesměrované URL.', 'Odkazujte přímo na finální bezpečnou URL.', Severity::Low],
            ['links.chains', 'Řetězce interních odkazů', 'technical', 'Více než jeden redirect ověřeného cíle.', 'Zkraťte zbytečné řetězce přesměrování.', Severity::Low],
            ['links.noncanonical', 'Odkazy na nekanonické stránky', 'seo', 'Ověřený cíl deklaruje jinou canonical URL; záměr posuďte ručně.', 'Preferujte odkazy na zamýšlenou kanonickou verzi.', Severity::Low],
            ['links.noindex', 'Odkazy na noindex stránky', 'seo', 'Získaný interní cíl má noindex; může jít o správné vyloučení.', 'Ověřte záměr odkazování a indexace cíle.', Severity::Low],
            ['links.depth', 'Hloubka prokliku', 'seo', 'Nejkratší známá cesta HTML odkazy od vstupní stránky. Hloubka ze sitemap není hloubka prokliku.', 'Prověřte dostupnost důležitých stránek z navigace.', Severity::Informational],
            ['links.potential_orphan', 'Potenciálně osiřelé URL sitemap', 'seo', 'URL ze sitemap bez známé cesty z úvodní stránky. Limitovaný vzorek nedokazuje skutečnou osiřelost.', 'Prověřte interní prolinkování ručně mimo tento omezený vzorek.', Severity::Low],
            ['hreflang.targets', 'Ověřené cíle hreflang', 'seo', 'Existence pouze již získaných cílů v povoleném scope; jiné vztahy zůstávají neověřené.', 'Opravte anotace na prokazatelně chybové cíle.', Severity::Medium],
            ['hreflang.reciprocal', 'Vzájemnost hreflang', 'seo', 'Zpětné reference jen mezi oběma skutečně analyzovanými stránkami; HTML a sitemap se vyhodnocují společně.', 'Doplňte vzájemné jazykové reference.', Severity::Medium],
            ['hreflang.canonical', 'Hreflang a canonical cíle', 'seo', 'Získaný jazykový cíl deklaruje jinou canonical; neověřené cíle nejsou chyby.', 'Sjednoťte hreflang s kanonickými jazykovými verzemi.', Severity::Low],
            ['images.broken', 'Ověřené interní obrázky', 'technical', 'Omezený HEAD vzorek obrázků přes izolovaný worker. Neověřené cíle ani HTTP 405 nejsou nefunkční obrázky.', 'Opravte odkazy na potvrzené HTTP 4xx/5xx obrázků.', Severity::Medium],
            ['metadata.title_duplicates', 'Shodné title napříč stránkami', 'seo', 'Normalizované titulky pouze různých získaných finálních URL; text se neukládá.', 'Použijte relevantní titulky rozlišující obsah jednotlivých stránek.', Severity::Low],
            ['metadata.description_duplicates', 'Shodné meta description', 'seo', 'Shodné popisy pouze v analyzovaném vzorku různých finálních URL.', 'Zvažte popisy podle konkrétního obsahu.', Severity::Low],
            ['sitemap.status', 'Stav URL v sitemap', 'technical', '3xx vychází z první odpovědi před redirectem, 4xx/5xx z finální získané odpovědi.', 'Zařaďte do sitemap přímé dostupné kanonické URL.', Severity::Medium],
            ['sitemap.noindex', 'Noindex URL v sitemap', 'seo', 'Pouze skutečně analyzované URL deklarované v sitemap.', 'Sjednoťte sitemap se zamýšlenou indexací.', Severity::Medium],
        ];
        return array_map(static function (array $d) use ($facts): RuleCheck {
            [$id, $name, $category, $explanation, $fix, $severity] = $d;
            return new RuleCheck($id, $name, Category::from($category), $explanation, $fix, static function (PageSnapshot $p) use ($id, $severity): array {
                $evidence = $p->relations[$id] ?? null;
                if ($evidence === null) {
                    return [Status::Unavailable, Severity::Informational, ['reason' => 'not_checked']];
                }
                $status = Status::from($evidence['result']);
                if ($id === 'links.redirected') {
                    $status = $status === Status::Warning ? Status::Info : $status;
                    $evidence['heuristic'] = true;
                }
                unset($evidence['result']);
                return [$status, $severity, $evidence];
            }, $facts);
        }, $definitions);
    }
}
