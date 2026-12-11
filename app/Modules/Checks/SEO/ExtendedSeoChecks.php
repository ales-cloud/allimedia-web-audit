<?php

declare(strict_types=1);

namespace App\Modules\Checks\SEO;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory as Category;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class ExtendedSeoChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $rules = [];
        $count = static function (string $id, string $name, string $metric, string $description, string $fix, Severity $severity = Severity::Low, bool $heuristic = false) use ($facts): RuleCheck {
            return new RuleCheck(
                $id,
                $name,
                Category::SEO,
                $description,
                $fix,
                static fn (PageSnapshot $p, array $f): array => [$f[$metric] > 0 ? Status::Warning : Status::Pass, $severity, ['count' => $f[$metric], 'sample_limit' => 200, 'heuristic' => $heuristic]],
                $facts
            );
        };
        $rules[] = $count('links.empty', 'Prázdné odkazy', 'empty_links', 'Prázdné href či # u aktivního odkazu; technické kotvy bez ovládacího obsahu a deklarovaná tlačítka jsou vynechány.', 'Doplňte smysluplný cíl nebo použijte tlačítko.', heuristic: true);
        $rules[] = new RuleCheck(
            'links.duplicates',
            'Opakované interní odkazy',
            Category::SEO,
            'Opakované cíle mohou být záměrnou navigací; nejde o prokázanou chybu.',
            null,
            static fn (PageSnapshot $p, array $f): array => [$f['duplicate_links'] > 0 ? Status::Info : Status::Pass, Severity::Informational, ['count' => $f['duplicate_links'], 'heuristic' => true]],
            $facts
        );
        $rules[] = $count('links.anchor', 'Popisnost interních odkazů', 'empty_anchors', 'Prázdný přístupný text odkazu včetně ALT obrázku a aria-label.', 'Doplňte popisný text či přístupný název odkazu.', Severity::Medium);
        $rules[] = $count('links.anchor_generic', 'Obecné texty odkazů', 'generic_anchors', 'Heuristika obecných textů jako zde nebo více; vyžaduje posouzení kontextu.', 'Zvažte konkrétní popis cílového obsahu.', heuristic: true);
        $rules[] = $count('images.alt_missing', 'Obrázky bez ALT', 'missing_alt', 'Chybějící atribut ALT není totéž jako záměrně prázdný ALT dekorace.', 'Doplňte alternativní text, u dekorace prázdný ALT.', Severity::Medium);
        $rules[] = new RuleCheck(
            'images.alt_empty',
            'Prázdné ALT',
            Category::SEO,
            'Prázdný ALT může správně označovat dekorativní obrázek. Role presentation/none či aria-hidden je jen podpůrný signál; kontext nebyl ručně ověřen.',
            null,
            static fn (PageSnapshot $p, array $f): array => [$f['image_count'] === 0 ? Status::NotApplicable : Status::Info, Severity::Informational, ['empty_alt' => $f['empty_alt'], 'decorative' => $f['decorative'], 'sample_limit' => 200]],
            $facts
        );
        $rules[] = $count('images.alt_suspicious', 'Podezřelé alternativní texty', 'suspicious_alt', 'Heuristika generických názvů souborů v ALT, nikoli automatický důkaz špatného popisu.', 'Ručně posuďte ALT a nahraďte název souboru popisem významu.', heuristic: true);
        $rules[] = $count('images.alt_duplicates', 'Shodné ALT různých obrázků', 'duplicate_alt', 'Stejný ALT na různých src může být správně; zhodnoťte význam obrázků.', 'Prověřte, zda stejné popisy odpovídají skutečnému obsahu.', heuristic: true);
        $rules[] = $count('images.dimensions', 'Rozměry obrázků', 'missing_dimensions', 'Chybějící kladné HTML width/height nebo jednoznačně rezervující inline CSS; externí CSS může místo zajistit, CLS zde neměříme.', 'Rezervujte poměr stran pomocí width/height nebo ověřeného CSS.', heuristic: true);
        $rules[] = new RuleCheck(
            'images.lazy',
            'Lazy loading obrázků',
            Category::SEO,
            'Počet loading=lazy ve vzorku; hero obrázek nemá být automaticky lazy.',
            null,
            static fn (PageSnapshot $p, array $f): array => [$f['image_count'] === 0 ? Status::NotApplicable : Status::Info, Severity::Informational, ['count' => $f['lazy_images'], 'image_count' => $f['image_count']]],
            $facts
        );
        foreach (['title' => 'titulek', 'description' => 'popis', 'image' => 'obrázek', 'url' => 'URL'] as $key => $label) {
            $rules[] = new RuleCheck(
                'metadata.og_'.$key,
                'Open Graph: '.$label,
                Category::SEO,
                'Volitelná metadata pro sdílení. Jejich absence není kritická SEO chyba a cíle se nestahují.',
                'Doplňte jednu odpovídající hodnotu og:'.$key.'.',
                static fn (PageSnapshot $p, array $f): array => [$f['og_'.$key] === 0 ? Status::Info : ($f['og_'.$key] === 1 && (!in_array($key, ['image', 'url'], true) || $f['og_'.$key.'_valid']) ? Status::Pass : Status::Warning), Severity::Low, ['count' => $f['og_'.$key]]],
                $facts
            );
        }
        $rules[] = new RuleCheck(
            'metadata.twitter',
            'Twitter/X Cards',
            Category::SEO,
            'Přítomnost a známý typ volitelné Twitter/X Card; úplnou validaci platformy nenahrazuje.',
            'Použijte jednu platnou twitter:card podle obsahu.',
            static fn (PageSnapshot $p, array $f): array => [$f['twitter_card'] === 0 ? Status::Info : ($f['twitter_card'] === 1 && $f['twitter_valid'] ? Status::Pass : Status::Warning), Severity::Low, ['count' => $f['twitter_card'], 'valid' => $f['twitter_valid']]],
            $facts
        );
        $rules[] = $count('metadata.robots_conflicts', 'Konfliktní robots direktivy', 'robots_conflicts', 'Vzájemně protichůdné index/noindex či follow/nofollow v meta robots a X-Robots-Tag pro obecný crawler a Googlebot.', 'Sjednoťte pokyny v HTML i HTTP hlavičkách.', Severity::Medium);
        $rules[] = new RuleCheck(
            'metadata.canonical_final',
            'Canonical a finální URL',
            Category::SEO,
            'Rozdíl může být záměrnou kanonizací duplicit; není automaticky chybou.',
            'Prověřte, zda canonical skutečně označuje preferovanou verzi.',
            static fn (PageSnapshot $p, array $f): array => [$f['canonical_hash'] === null ? Status::NotApplicable : ($f['canonical_mismatch'] ? Status::Info : Status::Pass), Severity::Low, ['different' => $f['canonical_mismatch']]],
            $facts
        );
        $rules[] = $count('hreflang.codes', 'Platnost hreflang', 'hreflang_invalid', 'Jazyky ISO 639-1, volitelný ISO 15924 skript a region ISO 3166-1 alpha-2 ze Symfony Intl; podporováno x-default. Hreflang má používat úplné HTTP(S) URL včetně schématu.', 'Opravte kód jazyka/regionu a použijte úplnou HTTP(S) URL.', Severity::Medium);
        $rules[] = $count('hreflang.duplicates', 'Duplicitní hreflang', 'hreflang_duplicates', 'Opakované jazykové anotace ve zdrojovém HTML.', 'Ponechte jednu konzistentní definici pro jazyk.');
        $rules[] = $count('hreflang.conflicts', 'Konfliktní hreflang', 'hreflang_conflicts', 'Stejný jazyk ukazuje na různé normalizované cíle.', 'Sjednoťte cílovou URL každé jazykové varianty.', Severity::Medium);
        $rules[] = new RuleCheck(
            'hreflang.x_default',
            'Hreflang x-default',
            Category::SEO,
            'Informativní detekce volitelné výchozí jazykové varianty.',
            null,
            static fn (PageSnapshot $p, array $f): array => [count($f['alternates']) === 0 ? Status::NotApplicable : Status::Info, Severity::Informational, ['count' => $f['x_default']]],
            $facts
        );
        return $rules;
    }
}
