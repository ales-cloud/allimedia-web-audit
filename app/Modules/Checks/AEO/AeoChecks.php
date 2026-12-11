<?php

declare(strict_types=1);

namespace App\Modules\Checks\AEO;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class AeoChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $rules = [];
        foreach (config('aeo_crawlers.agents') as $key => $agent) {
            $rules[] = new RuleCheck(
                'aeo.robots.'.$key,
                'Pravidla '.$agent['token'],
                AuditCategory::AEO,
                $agent['meaning'].' Výsledek se týká konkrétní analyzované cesty. Povolení není záruka citování, dostupnosti ani indexace.',
                null,
                static fn (PageSnapshot $page, array $f): array => [isset($f['ai_robots'][$key]) && $f['ai_robots'][$key]['observed'] ? CheckStatus::Info : CheckStatus::Unavailable, Severity::Informational,
                    $f['ai_robots'][$key] ?? ['reason' => 'not_observed']],
                $facts
            );
        }
        foreach (['status' => 'Dostupnost llms.txt', 'structure' => 'Struktura llms.txt', 'links' => 'Odkazy llms.txt', 'consistency' => 'Konzistence llms.txt'] as $key => $name) {
            $rules[] = new RuleCheck(
                'aeo.llms.'.$key,
                $name,
                AuditCategory::AEO,
                'Volitelný soubor podle návrhu llms.txt. Absence není chyba ani ranking faktor; odkazy se nekontrolují externím načítáním.',
                'Zkontrolujte Markdown a deklarované odkazy; soubor je dobrovolný.',
                static function (PageSnapshot $p, array $f) use ($key): array {
                    $m = $f['llms'] ?? null;
                    if ($m === null || !$m['observed']) {
                        return [CheckStatus::Unavailable, Severity::Informational, ['reason' => 'not_observed']];
                    }
                    if (in_array($m['status'], [404, 410], true)) {
                        return [CheckStatus::Info, Severity::Informational, ['http_status' => $m['status'], 'optional' => true]];
                    }
                    if (!$m['available'] || $m['limited']) {
                        return [CheckStatus::Unavailable, Severity::Informational, ['http_status' => $m['status'], 'limited' => $m['limited']]];
                    }
                    $bad = match ($key) {
                        'status' => !$m['mime_valid'], 'structure' => $m['title'] !== 1 || $m['description'] === 0,
                        'links' => $m['invalid_links'] > 0, default => $m['duplicates'] > 0,
                    };
                    return [$bad ? CheckStatus::Warning : CheckStatus::Info, $bad ? Severity::Low : Severity::Informational, $m];
                },
                $facts
            );
        }
        foreach (['main' => 'Vymezení hlavního obsahu', 'intro' => 'Úvodní odstavec', 'questions' => 'Otázkové nadpisy', 'answers' => 'Odpovědi pod otázkami',
            'definitions' => 'Definiční struktura', 'lists' => 'Seznamy v obsahu', 'tables' => 'Tabulky v obsahu', 'contact' => 'Kontaktní signály',
            'about' => 'O nás / O mně', 'operator' => 'Informace o provozovateli', 'author_profiles' => 'Autorské profily',
            'sources' => 'Odkazy na odborné zdroje', 'references' => 'Reference a případové studie', 'dates' => 'Deklarovaná data v HTML'] as $key => $name) {
            $rules[] = $this->metric('aeo.content.'.$key, $name, 'aeo_content', $key, $facts, true);
        }
        foreach (['organization' => 'Organizace a provozovatel', 'person' => 'Osoby ve strukturovaných datech', 'author' => 'Autor obsahu', 'publisher' => 'Vydavatel obsahu',
            'dates' => 'Publikace a aktualizace', 'same_as' => 'Propojení identity', 'duplicates' => 'Opakované definice entit', 'conflicts' => 'Konfliktní definice entit',
            'unresolved' => 'Nedeklarované místní reference', 'isolated' => 'Izolované entity', 'contact_conflicts' => 'Konzistence kontaktních deklarací'] as $key => $name) {
            $rules[] = $this->metric('aeo.entities.'.$key, $name, 'aeo_entities', $key, $facts, false, in_array($key, ['conflicts', 'contact_conflicts'], true));
        }
        foreach (['questions' => 'FAQ otázky', 'duplicates' => 'Duplicitní FAQ otázky', 'empty' => 'Prázdné FAQ odpovědi'] as $key => $name) {
            $rules[] = new RuleCheck(
                'aeo.faq.'.$key,
                $name,
                AuditCategory::AEO,
                'FAQ signály ve zdrojovém HTML a podporovaných strukturovaných datech. HTML je orientační; nejde o důkaz relevance odpovědi ani rich result.',
                'Ručně ověřte otázky a doplňte konkrétní odpovědi bez zbytečných duplicit.',
                static function (PageSnapshot $p, array $f) use ($key): array {
                    if (!isset($f['aeo_content'], $f['aeo_entities']) || ($f['structured']['limited'] ?? true) || ($f['structured']['jsonld_invalid'] ?? 0) > 0) {
                        return [CheckStatus::Unavailable, Severity::Informational, ['reason' => 'missing_or_limited_facts']];
                    }
                    $count = $f['aeo_content']['faq_'.$key] + $f['aeo_entities']['faq_'.$key];
                    $questions = $f['aeo_content']['faq_questions'] + $f['aeo_entities']['faq_questions'];
                    return [$questions === 0 ? CheckStatus::NotApplicable : ($key !== 'questions' && $count > 0 ? CheckStatus::Warning : CheckStatus::Info), Severity::Low, ['count' => $count, 'heuristic' => true]];
                },
                $facts
            );
        }
        foreach (['missing' => 'Produktová informační vrstva', 'gtin' => 'Produktové GTIN', 'reviews' => 'Produktové recenze', 'conflicts' => 'Produkt a viditelné HTML', 'breadcrumbs' => 'Produktová navigace'] as $key => $name) {
            $rules[] = new RuleCheck(
                'aeo.product.'.$key,
                $name,
                AuditCategory::AEO,
                'Pouze stránky s Product ve zdrojových datech. Název, popis, značka, SKU, obrázek, Offer, cena, měna a dostupnost jsou deklarativní signály. HTML porovnává název a jednoznačné explicitní itemprop hodnoty ceny, měny či dostupnosti, ne skutečný render. Recenze/GTIN nejsou univerzální povinnost.',
                'Zkontrolujte úplnost a soulad produktových deklarací s viditelnou stránkou.',
                static function (PageSnapshot $p, array $f) use ($key): array {
                    $m = $f['aeo_entities'] ?? null;
                    if ($m === null || ($f['structured']['limited'] ?? true) || ($f['structured']['jsonld_invalid'] ?? 0) > 0) {
                        return [CheckStatus::Unavailable, Severity::Informational, ['reason' => 'missing_or_limited_facts']];
                    }
                    if ($m['products'] === 0) {
                        return [CheckStatus::NotApplicable, Severity::Informational, ['products' => 0]];
                    }
                    $count = $m[$key === 'breadcrumbs' ? 'breadcrumbs' : 'product_'.$key] ?? 0;
                    return [$key === 'conflicts' && $m['product_comparisons'] === 0 ? CheckStatus::Unavailable : (in_array($key, ['missing', 'conflicts'], true) && $count > 0 ? CheckStatus::Warning : CheckStatus::Info), Severity::Low,
                        ['products' => $m['products'], 'count' => $count, 'comparisons' => $m['product_comparisons']]];
                },
                $facts
            );
        }
        return $rules;
    }

    private function metric(string $id, string $name, string $source, string $metric, HtmlFacts $facts, bool $heuristic, bool $warn = false): RuleCheck
    {
        return new RuleCheck(
            $id,
            $name,
            AuditCategory::AEO,
            $heuristic ? 'Orientační signál českého/anglického zdrojového HTML, nikoli hodnocení kvality, odbornosti nebo uživatelského záměru.' : 'Pozorování podporovaných Schema.org deklarací; neověřuje skutečnou identitu, autoritu ani pravdivost. Nejde o oficiální E-E-A-T skóre.',
            'Ručně ověřte kontext a sjednoťte rozporné deklarace.',
            static function (PageSnapshot $page, array $f) use ($source, $metric, $heuristic, $warn): array {
                if (!isset($f[$source]) || (!$heuristic && (($f['structured']['limited'] ?? true) || ($f['structured']['jsonld_invalid'] ?? 0) > 0))) {
                    return [CheckStatus::Unavailable, Severity::Informational, ['reason' => 'missing_or_limited_facts']];
                }
                if ($metric === 'contact_conflicts' && $f[$source]['contact_comparisons'] === 0) {
                    return [CheckStatus::Unavailable, Severity::Informational, ['comparisons' => 0]];
                }
                $count = $f[$source][$metric];
                return [$warn && $count > 0 ? CheckStatus::Warning : CheckStatus::Info, $warn ? Severity::Low : Severity::Informational, ['count' => $count, 'heuristic' => $heuristic]];
            },
            $facts
        );
    }
}
