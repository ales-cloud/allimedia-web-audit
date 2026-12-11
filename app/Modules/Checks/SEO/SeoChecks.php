<?php

declare(strict_types=1);

namespace App\Modules\Checks\SEO;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory as Category;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class SeoChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $make = static fn (string $id, string $name, string $description, string $fix, \Closure $evaluate): RuleCheck => new RuleCheck($id, $name, Category::SEO, $description, $fix, $evaluate, $facts);
        return [
            $make('seo.title', 'Title', 'Existence jednoho neprázdného titulku ve zdrojovém HTML.', 'Doplňte jeden výstižný title.', static fn (PageSnapshot $p, array $f): array => [$f['title_count'] === 1 && $f['title_length'] > 0 ? Status::Pass : Status::Warning, Severity::Medium, ['count' => $f['title_count'], 'characters' => $f['title_length']]]),
            $make('seo.title_length', 'Délka title', 'Rozmezí 30–60 znaků je pouze orientační doporučení, nikoli limit vyhledávače.', 'Zvažte stručný a výstižný titulek podle obsahu stránky.', static fn (PageSnapshot $p, array $f): array => [$f['title_length'] === 0 ? Status::NotApplicable : ($f['title_length'] >= 30 && $f['title_length'] <= 60 ? Status::Pass : Status::Info), Severity::Low, ['characters' => $f['title_length'], 'recommended_min' => 30, 'recommended_max' => 60, 'heuristic' => true]]),
            $make('seo.description', 'Meta description', 'Existence jednoho neprázdného popisu; nejde o přímý důkaz vlivu na pořadí ve vyhledávání.', 'Doplňte jeden relevantní popis stránky.', static fn (PageSnapshot $p, array $f): array => [$f['description_count'] === 1 && $f['description_length'] > 0 ? Status::Pass : Status::Warning, Severity::Low, ['count' => $f['description_count'], 'characters' => $f['description_length']]]),
            $make('seo.description_length', 'Délka meta description', 'Rozmezí 70–160 znaků je orientační doporučení, nikoli univerzální technická povinnost.', 'Zvažte přiměřeně stručný popis obsahu.', static fn (PageSnapshot $p, array $f): array => [$f['description_length'] === 0 ? Status::NotApplicable : ($f['description_length'] >= 70 && $f['description_length'] <= 160 ? Status::Pass : Status::Warning), Severity::Low, ['characters' => $f['description_length'], 'recommended_min' => 70, 'recommended_max' => 160]]),
            $make('seo.h1', 'Hlavní nadpis H1', 'Přítomnost H1 ve zdrojovém HTML.', 'Použijte smysluplný hlavní nadpis.', static fn (PageSnapshot $p, array $f): array => [$f['h1'] > 0 ? Status::Pass : Status::Warning, Severity::Medium, ['count' => $f['h1']]]),
            $make('seo.h1_count', 'Počet H1', 'Více H1 není automaticky neplatné HTML ani kritická SEO chyba.', 'Prověřte sémantickou strukturu a účel hlavních nadpisů.', static fn (PageSnapshot $p, array $f): array => [$f['h1'] === 0 ? Status::NotApplicable : ($f['h1'] === 1 ? Status::Pass : Status::Info), Severity::Low, ['count' => $f['h1'], 'heuristic' => true]]),
            $make('seo.h2', 'Nadpisy H2', 'Počet H2; jejich absence může být pro krátkou stránku správná.', 'Posuďte strukturu podle skutečného obsahu.', static fn (PageSnapshot $p, array $f): array => [Status::Info, Severity::Informational, ['count' => $f['h2']]]),
            $make('seo.h3', 'Nadpisy H3', 'Počet H3; nejde o povinnou značku každé stránky.', 'Posuďte strukturu podle skutečného obsahu.', static fn (PageSnapshot $p, array $f): array => [Status::Info, Severity::Informational, ['count' => $f['h3']]]),
            $make('seo.heading_hierarchy', 'Hierarchie nadpisů', 'Přeskakování úrovní a prázdné nadpisy jsou podnět k ručnímu posouzení, nikoli automatická certifikace.', 'Uspořádejte nadpisy podle struktury dokumentu.', static fn (PageSnapshot $p, array $f): array => [$f['heading_skips'] + $f['empty_headings'] === 0 ? Status::Pass : Status::Warning, Severity::Low, ['skipped_levels' => $f['heading_skips'], 'empty_headings' => $f['empty_headings'], 'heuristic' => true]]),
            $make('seo.noindex', 'Meta robots noindex', 'Noindex je zjištěný pokyn, který může být záměrný. Nenahrazuje ověření indexace ve vyhledávači.', 'Ověřte, zda je vyloučení z indexace záměrné.', static fn (PageSnapshot $p, array $f): array => [$f['noindex'] ? Status::Warning : Status::Pass, Severity::Medium, ['noindex' => $f['noindex']]]),
        ];
    }
}
