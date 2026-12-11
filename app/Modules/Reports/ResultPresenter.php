<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Reports\AI\ExportRedactor;
use App\Modules\Reports\Data\TransparentResult;

final class ResultPresenter
{
    public function __construct(private ExportRedactor $redactor, private VerificationCatalog $verification)
    {
    }

    /** @param array<string, int|string> $storedEvidence */
    public function present(\stdClass $row, string $name, string $mode, ?string $displayUrl = null, bool $publicTarget = false, array $storedEvidence = []): TransparentResult
    {
        $raw = json_decode($row->evidence, true, 32, JSON_THROW_ON_ERROR);
        $evidence = $this->redactor->evidence($raw) + $storedEvidence;
        $profile = config('audit_transparency.default');
        $specificRule = app(RuleInterpretation::class)->forRule($row->rule_key);
        $profile['importance'] = $row->rules_version === config('audit_pipeline.rules_version') ? $specificRule['explanation'] : $this->redactor->text($row->explanation);
        foreach (config('audit_transparency.profiles') as $prefix => $specific) {
            if (str_starts_with($row->rule_key, $prefix)) {
                $profile = array_replace($profile, $specific);
                break;
            }
        }
        $missing = in_array($row->status, ['unavailable', 'error', 'not_applicable'], true);
        $heuristic = ($raw['heuristic'] ?? false) === true || str_starts_with($row->rule_key, 'aeo.content.') || str_starts_with($row->rule_key, 'aeo.faq.')
            || in_array($row->rule_key, ['seo.h1_count', 'seo.heading_hierarchy', 'seo.title_length', 'links.duplicates', 'links.empty', 'links.redirected', 'images.dimensions'], true);
        $action = match ($row->status) {
            'fail' => 'Nutná oprava', 'warning' => 'Doporučená optimalizace', 'info' => 'Volitelná úprava',
            'pass' => 'Zachovat doložené funkční nastavení', 'not_applicable' => 'Bez návrhu změny', default => 'Nejprve ručně ověřit',
        };
        $recommendation = $row->recommendation !== null ? $this->redactor->text($row->recommendation) : match ($row->status) {
            'pass' => 'V analyzovaném vzorku není potřeba oprava. Zachovejte funkční nastavení.',
            'info' => 'Informativní zjištění nevyžaduje automatickou opravu. Změnu zvažte pouze podle účelu stránky.',
            'not_applicable' => 'Kontrola se na tento vzorek nevztahuje. Nejde o nedostatek.',
            default => 'Před případnou změnou ručně ověřte uvedené skutečnosti; nedostupný údaj není závada webu.',
        };
        $method = $missing ? 'Z uložených údajů nelze provést úplné vyhodnocení této kontroly.' : $profile['method'];
        if ($mode === 'fixture') {
            $method = 'Lokální testovací data; žádný skutečný web ani síťové měření. '.$method;
        }
        $label = ReportVocabulary::STATES[$row->status] ?? 'Nelze ověřit';
        $result = $label;
        if (!$missing) {
            if (str_starts_with($row->rule_key, 'aeo.llms.') && in_array($raw['http_status'] ?? null, [404, 410], true)) {
                $result = 'Volitelný llms.txt nebyl dostupný (HTTP '.$raw['http_status'].'). Nejde o závadu ani bodovou sankci.';
            } elseif ($row->rule_key === 'aeo.llms.status' && isset($evidence['status']) && is_int($evidence['status'])) {
                $result = 'Volitelný llms.txt: pozorovaný HTTP stav '.$evidence['status'].'.';
            } elseif ($row->rule_key === 'technical.canonical' && isset($evidence['count'])) {
                $result = $evidence['count'] === 0 ? 'Na stránce nebyl nalezen canonical odkaz. Jeho absence nemusí být problém.' : 'Na stránce bylo nalezeno '.$evidence['count'].' canonical odkazů.';
            } elseif (isset($evidence['allowed']) && is_bool($evidence['allowed'])) {
                $result = 'Robots.txt pro tento identifikátor a cestu deklaruje '.($evidence['allowed'] ? 'povolení.' : 'blokování.').' Nejde o známku kvality webu.';
            } elseif (isset($evidence['count']) && is_int($evidence['count'])) {
                $result .= ' · Počet nalezených výskytů: '.$evidence['count'].'.';
            } elseif (isset($evidence['http_status']) && is_int($evidence['http_status'])) {
                $result .= ' · Pozorovaný HTTP stav: '.$evidence['http_status'].'.';
            }
        }
        if ($row->rule_key === 'seo.h1') {
            $result = isset($evidence['count']) ? 'Ve zdrojovém HTML bylo nalezeno '.$evidence['count'].' nadpisů H1.' : $result;
            $profile['importance'] = 'Hlavní nadpis pomáhá čtenáři určit téma stránky. Absence ve zdrojovém HTML nevylučuje doplnění JavaScriptem.';
            $profile['manual'] = 'Na uvedené URL zkontrolujte H1 ve zdrojovém HTML i vykresleném DOM. Po opravě ověřte výstižný nadpis podle skutečného tématu stránky.';
        }
        if ($row->rule_key === 'images.dimensions') {
            $profile['importance'] = 'HTML width a height pomáhají rezervovat místo obrázku. Rozměry nebo poměr stran může zajistit CSS. Chybějící atributy neprokazují měřený CLS.';
            $profile['manual'] = 'V DevTools ověřte atributy obrázků, vypočtené CSS a rezervované místo před načtením. Skutečný posun layoutu vyžaduje samostatné měření.';
        }
        if ($row->rule_key === 'links.duplicates') {
            $profile['importance'] = 'Opakovaný cíl v menu, patičce nebo obsahu může být správně. Samotný počet duplicit neprokazuje chybu ani negativní SEO dopad.';
            $action = 'Posoudit navigaci v kontextu';
        }
        if ($row->rule_key === 'aeo.faq.empty') {
            $profile['importance'] = 'Heuristika hledá odpověď za otázkou ve zdrojovém DOM. Akordeon, JSON-LD nebo JavaScript může mít jinou strukturu. Podezření není potvrzená prázdná odpověď.';
            $action = 'Ručně ověřit odpovědi ve vykreslené stránce';
        }
        if ($row->status === 'pass') {
            $result = $name.': uložené vyhodnocení je v pořádku v uvedeném vzorku. '.($result !== $label ? $result : '');
            $recommendation = 'Zachovejte doložené nastavení; tato kontrola nevyžaduje změnu. '.$specificRule['explanation'];
            $result = match ($row->rule_key) {
                'seo.language' => 'Na kontrolované stránce je syntakticky správně deklarovaný jazyk dokumentu. Konkrétní jazyk nemusí být v historickém důkazu uložený.',
                'seo.title' => 'Stránka má jeden neprázdný titulek o '.($evidence['characters'] ?? 'neurčeném počtu').' znacích. Jeho text nebyl zpětně rekonstruován.',
                'technical.http_status' => 'Získaná odpověď stránky má HTTP stav '.($evidence['http_status'] ?? 'neuvedený').'.',
                'technical.https' => 'Finální získaná URL používá HTTPS. Samotné schéma neprokazuje úplnou konfiguraci TLS.',
                default => $result,
            };
        }
        $limitations = ['Pouze získaný vzorek; bez vykreslení JavaScriptu a bez ověření změn po auditu.', 'Jistota vyjadřuje pozorování nebo heuristiku, nikoli míru obchodního či SEO dopadu.'];
        if (str_starts_with($row->rule_key, 'browser.')) {
            $limitations[0] = 'Pozorované vykreslení a geometrie platí pouze pro uvedený viewport a čas; částečné či offline načtení neprokazuje přesnou podobu živého webu. Automatická analýza nenahrazuje ruční WCAG posouzení.';
        }
        if ($heuristic) {
            $limitations[] = 'Orientační heuristika: neprokazuje kvalitu, odbornost ani uživatelský záměr.';
        }
        return new TransparentResult(
            $row->rule_key,
            $row->rules_version,
            config('audit_transparency.version'),
            $name,
            $row->category,
            $row->status,
            $row->severity,
            $missing ? null : ($row->confidence === null ? null : (float) $row->confidence),
            $result,
            $this->redactor->text($row->explanation),
            $profile['importance'],
            $recommendation,
            $action,
            $method,
            $heuristic,
            $evidence,
            $evidence === [] ? 'Technický důkaz není dostupný. Uložený výsledek neobsahuje bezpečně zobrazitelné technické údaje; obsah se znovu nestahuje.' : null,
            $displayUrl,
            isset($row->created_at) ? (string) $row->created_at : null,
            $this->verification->forRule($row->rule_key, $publicTarget),
            $profile['manual'],
            $limitations
        );
    }

    public function priority(\stdClass $row): int
    {
        return in_array($row->status, ['fail', 'warning'], true)
            ? (['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'informational' => 4][$row->severity] ?? 4)
            : (['pass' => 5, 'info' => 6, 'unavailable' => 7, 'error' => 7, 'not_applicable' => 8][$row->status] ?? 9);
    }

    public function positiveSignal(TransparentResult $result): bool
    {
        $count = $result->evidence['count'] ?? null;
        return $result->status === 'info' && is_int($count) && $count > 0
            && in_array($result->ruleId, ['aeo.content.main', 'aeo.content.intro', 'aeo.content.answers', 'aeo.content.contact', 'aeo.content.about',
                'aeo.entities.organization', 'aeo.entities.person', 'aeo.entities.author', 'aeo.entities.publisher', 'aeo.entities.same_as', 'aeo.faq.questions'], true);
    }
}
