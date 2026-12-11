<?php

declare(strict_types=1);

namespace App\Modules\Checks\Technical;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class BrowserChecks
{
    public const MOBILE = ['overflow_px' => 'Horizontální přetékání', 'offscreen' => 'Prvky mimo šířku viewportu', 'small_text' => 'Orientační drobný text',
        'small_targets' => 'Orientační velikost dotykových cílů', 'oversized_images' => 'Obrázky přesahující viewport', 'overflowing_forms' => 'Formulářová pole přesahující viewport',
        'tight_spacing' => 'Orientační rozestupy dotykových cílů', 'covered_targets' => 'Orientační překrytí ovládání', 'navigation_hidden' => 'Orientační viditelnost navigace', 'responsive_image_issues' => 'Orientační proporce a rozlišení obrázků'];
    public const AXE = ['contrast' => ['color-contrast'], 'button_names' => ['button-name', 'link-name'], 'labels' => ['label', 'select-name'],
        'alt' => ['image-alt', 'input-image-alt'], 'aria' => ['aria-valid-attr', 'aria-valid-attr-value', 'aria-required-attr', 'aria-allowed-attr'],
        'duplicate_ids' => ['duplicate-id-aria'], 'language' => ['html-has-lang', 'html-lang-valid'], 'landmarks' => ['region', 'landmark-one-main', 'landmark-unique']];
    public const AXE_NAMES = ['contrast' => 'Automatická kontrola kontrastu', 'button_names' => 'Přístupné názvy ovládání', 'labels' => 'Popisky formulářových polí',
        'alt' => 'Textové alternativy obrázků', 'aria' => 'Základní správnost ARIA', 'duplicate_ids' => 'Duplicitní ID v ARIA vztazích', 'language' => 'Deklarovaný jazyk dokumentu', 'landmarks' => 'Orientační body stránky'];
    public const AXE_SOLUTIONS = ['contrast' => 'Ověřte kontrast textu proti skutečnému pozadí a upravte barvu nebo pozadí při zachování brandingu.',
        'button_names' => 'Doplňte smysluplný přístupný název tlačítka nebo odkazu, přednostně viditelným textem.',
        'labels' => 'Propojte pole s viditelným label pomocí for/id; placeholder není náhrada popisku.',
        'alt' => 'Doplňte významovou textovou alternativu obrázku; dekorativní obrázky posuďte zvlášť.',
        'aria' => 'Použijte platné ARIA atributy a hodnoty odpovídající roli; přednost má nativní HTML.',
        'duplicate_ids' => 'Odstraňte duplicitní ID a opravte odkazy popisků a ARIA vztahů.',
        'language' => 'Deklarujte platný jazyk dokumentu a odlišně jazykových částí.',
        'landmarks' => 'Uspořádejte hlavní obsah a navigaci do srozumitelných landmarků s odpovídajícími názvy.'];

    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $rules = [];
        foreach (self::MOBILE as $key => $name) {
            $rules[] = $this->rule('browser.mobile.'.$key, $name, $facts, static function (array $viewports) use ($key): array {
                $counts = array_filter(array_column(array_column($viewports, 'measurement'), $key), static fn ($value) => $value !== null);
                if ($counts === []) {
                    return [CheckStatus::Unavailable, ['reason' => 'measurement_not_available']];
                }
                if ($key === 'navigation_hidden' && array_sum(array_column(array_column($viewports, 'measurement'), 'navigation_total')) === 0) {
                    return [CheckStatus::NotApplicable, ['reason' => 'no_navigation_detected']];
                }
                $count = max($counts);
                $heuristic = in_array($key, ['small_text', 'small_targets', 'tight_spacing', 'covered_targets', 'navigation_hidden', 'responsive_image_issues'], true);
                return [$heuristic ? CheckStatus::Info : ($count > 0 ? CheckStatus::Warning : CheckStatus::Pass), ['count' => $count, 'heuristic' => $heuristic,
                    'viewports' => array_map(static fn ($v) => ['viewport' => $v['key'], 'width' => $v['width'], 'height' => $v['height'], 'count' => $v['measurement'][$key] ?? null, 'elements' => $v['measurement']['elements'][$key] ?? []], $viewports)]];
            });
        }
        foreach (self::AXE as $key => $ids) {
            $rules[] = $this->rule('browser.axe.'.$key, self::AXE_NAMES[$key], $facts, static function (array $viewports) use ($ids): array {
                $count = $incomplete = 0;
                $performed = false;
                $evidence = [];
                foreach ($viewports as $viewport) {
                    $localCount = $localIncomplete = 0;
                    $elements = [];
                    foreach ($viewport['accessibility']['violations'] as $violation) {
                        if (in_array($violation['id'], $ids, true)) {
                            $count += $violation['count'];
                            $localCount += $violation['count'];
                            $elements[] = ['axe_rule_id' => $violation['id'], 'wcag' => $violation['wcag'] ?? [], 'elements' => $violation['elements'] ?? []];
                        }
                    }
                    foreach ($viewport['accessibility']['incomplete'] as $violation) {
                        if (in_array($violation['id'], $ids, true)) {
                            $incomplete += $violation['count'];
                            $localIncomplete += $violation['count'];
                        }
                    }
                    $performed = $performed || array_intersect($viewport['accessibility']['passes'], $ids) !== [];
                    $evidence[] = ['viewport' => $viewport['key'], 'width' => $viewport['width'], 'height' => $viewport['height'], 'count' => $localCount, 'manual_review' => $localIncomplete, 'findings' => $elements];
                }
                return [$count > 0 ? CheckStatus::Warning : ($incomplete > 0 ? CheckStatus::Unavailable : ($performed ? CheckStatus::Pass : CheckStatus::NotApplicable)), ['count' => $count, 'manual_review' => $incomplete, 'axe_version' => '4.11.0', 'axe_rule_ids' => $ids, 'viewports' => $evidence]];
            }, self::AXE_SOLUTIONS[$key]);
        }
        $rules[] = $this->rule('browser.network', 'Dostupnost zdrojů při vykreslení', $facts, static fn (array $v): array => [CheckStatus::Info, ['requested' => array_sum(array_column(array_column($v, 'network'), 'requested')), 'blocked' => array_sum(array_column(array_column($v, 'network'), 'blocked')), 'transferred_bytes' => $v[0]['network']['transferred_bytes'] === null ? null : array_sum(array_column(array_column($v, 'network'), 'transferred_bytes')), 'decoded_bytes' => $v[0]['network']['decoded_bytes'] === null ? null : array_sum(array_column(array_column($v, 'network'), 'decoded_bytes')),
            'viewports' => array_map(static fn ($p) => ['viewport' => $p['key'], 'network' => $p['network']], $v)]]);
        $rules[] = $this->rule('browser.performance', 'Laboratorní vykreslení podkladů', $facts, static fn (array $v): array => [CheckStatus::Info, ['count' => count($v), 'field_data' => false, 'inp_ms' => null, 'ttfb_ms' => null,
            'viewports' => array_map(static fn ($p) => ['viewport' => $p['key'], 'width' => $p['width'], 'height' => $p['height'], 'metrics' => $p['metrics']], $v)]]);
        return $rules;
    }

    /** @param \Closure(list<array<string, mixed>>): array{CheckStatus, array<string, mixed>} $evaluate */
    private function rule(string $id, string $name, HtmlFacts $facts, \Closure $evaluate, ?string $recommendation = null): RuleCheck
    {
        return new RuleCheck(
            $id,
            $name,
            AuditCategory::Technical,
            'Pozorování izolovaného Chromium za uvedených podmínek. Rozlišujeme offline HTML, úplné a částečné načtení povolených zdrojů. Automatická analýza není certifikace WCAG ani skutečná uživatelská zkušenost.',
            $recommendation ?? 'Porovnejte stránku ve stejném viewportu a ověřte geometrické důkazy. Zkontrolujte nenačtené zdroje a výjimky WCAG ručně. U přístupných názvů a popisků použijte odpovídající HTML nebo ARIA; zachovejte čitelný kontrast, proporce obrázků a ovladatelné formuláře.',
            static function (PageSnapshot $page, array $f) use ($evaluate): array {
                $browser = $f['browser'] ?? null;
                if (!is_array($browser) || !in_array($browser['source'] ?? '', ['chromium_snapshot', 'chromium_live'], true) || ($browser['viewports'] ?? []) === []) {
                    return [CheckStatus::Unavailable, Severity::Informational, ['reason' => 'browser_not_performed']];
                }
                [$status, $evidence] = $evaluate($browser['viewports']);
                return [$status, $status === CheckStatus::Warning ? Severity::Low : Severity::Informational,
                    $evidence + ['source' => $browser['source'], 'engine' => $browser['engine'], 'measured_at' => $browser['measured_at'], 'subresources_blocked' => $browser['source'] === 'chromium_snapshot',
                        'render_states' => array_column($browser['viewports'], 'render_state')]];
            },
            $facts
        );
    }
}
