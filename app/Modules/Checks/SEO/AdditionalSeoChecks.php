<?php

declare(strict_types=1);

namespace App\Modules\Checks\SEO;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class AdditionalSeoChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $make = static fn (string $id, string $name, string $description, \Closure $evaluate): RuleCheck => new RuleCheck($id, $name, AuditCategory::SEO, $description, 'Ověřte záměr a soulad deklarací stránky.', $evaluate, $facts);
        return [
            $make('seo.language', 'Jazyk HTML', 'Syntaktická kontrola lang podle BCP 47, nikoli rozpoznání jazyka textu.', static fn (PageSnapshot $p, array $f): array => [!$f['lang_present'] ? Status::Info : ($f['lang_valid'] ? Status::Pass : Status::Warning), Severity::Low, ['present' => $f['lang_present'], 'valid' => $f['lang_valid']]]),
            $make('seo.short_content', 'Podezřele krátký obsah', 'Heuristika: méně než 100 slov po odebrání skriptů a vybraných navigačních prvků. Není to univerzální požadavek ani hodnocení kvality obsahu. Dynamický obsah se neměří.', static fn (PageSnapshot $p, array $f): array => [$f['word_count'] < 100 ? Status::Warning : Status::Info, Severity::Low, ['word_count' => $f['word_count'], 'heuristic' => true, 'recommended_min' => 100]]),
            $make('seo.indexability', 'Deklarovaná indexovatelnost', 'Souhrn HTTP 2xx a efektivního noindex pro obecné roboty a Googlebot. Neprokazuje indexaci vyhledávačem ani dostupnost pro všechny roboty.', static fn (PageSnapshot $p, array $f): array => [$p->httpStatus >= 200 && $p->httpStatus < 300 && !$f['effective_noindex'] ? Status::Info : Status::Warning, Severity::Low, ['noindex' => $f['effective_noindex'], 'http_status' => $p->httpStatus]]),
            $make('metadata.social_consistency', 'Canonical a Open Graph URL', 'Porovnání normalizované canonical a og:url, jsou-li obě platné. Odlišnost může být záměrná; cíle se nenačítají.', static fn (PageSnapshot $p, array $f): array => [!$f['social_comparable'] ? Status::Unavailable : ($f['social_mismatch'] ? Status::Warning : Status::Pass), Severity::Low, ['different' => $f['social_mismatch'], 'comparable' => $f['social_comparable']]]),
        ];
    }
}
