<?php

declare(strict_types=1);

namespace App\Modules\Checks\SEO;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class StructuredChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $make = static fn (string $id, string $name, string $description, \Closure $evaluate): RuleCheck => new RuleCheck('structured.'.$id, $name, AuditCategory::SEO, $description.' Analýza je offline, omezená na podporovaný profil Schema.org; neověřuje nárok na rozšířené výsledky Googlu.', 'Prověřte značení a jeho soulad s obsahem stránky.', $evaluate, $facts);
        $rules = [
            $make('jsonld_syntax', 'Syntaxe JSON-LD', 'Nativní parser JSON, nejvýše 20 bloků a 256 KiB. Kontexty se nikdy nestahují; aliasy, vlastní kontexty a pokročilé konstrukce nejsou podporované.', static function (PageSnapshot $p, array $f): array {
                $s = $f['structured'];
                return [$s['jsonld_invalid'] > 0 ? Status::Warning : ($s['jsonld_limited'] ? Status::Unavailable : ($s['jsonld_scripts'] === 0 ? Status::NotApplicable : Status::Info)), Severity::Low, ['count' => $s['jsonld_scripts'], 'invalid' => $s['jsonld_invalid'], 'limited' => $s['jsonld_limited']]];
            }),
            $make('microdata', 'Extrakce Microdata', 'Vlastnosti patří nejbližšímu itemscope; vnořené entity jsou oddělené. Itemref zatím není podporované. Nejvýše 200 entit a 2000 uzlů na položku.', static function (PageSnapshot $p, array $f): array {
                $s = $f['structured'];
                return [$s['microdata_limited'] ? Status::Unavailable : ($s['microdata_items'] === 0 ? Status::NotApplicable : Status::Info), Severity::Informational, ['count' => $s['microdata_items'], 'limited' => $s['microdata_limited']]];
            }),
        ];
        foreach ([
            ['entities', 'Typy strukturovaných entit', 'invalid_types', 'unknown_types', 'Rozpoznání 12 vybraných typů. Neznámý typ není prohlášen za neplatný.'],
            ['properties', 'Doporučené vlastnosti entit', 'missing_properties', 'supported_entities', 'Redakční doporučení podle typu; chybějící vlastnost není neplatnost Schema.org ani nesplněný požadavek Googlu.'],
            ['ids', 'Identifikátory entit', 'invalid_ids', 'duplicate_ids', 'Duplicitní @id mohou legitimně spojovat popis jedné entity a jsou pouze informací. Kontroluje se syntaxe HTTP identifikátorů a blank nodes.'],
            ['references', 'Vztahy @id', 'invalid_references', 'unresolved_local_refs', 'Syntaxe referencí; nedeklarovaný lokální uzel je informace. Externí odkazy se neověřují a nejsou označeny za nefunkční.'],
            ['same_as', 'Odkazy sameAs', 'invalid_same_as', 'same_as', 'Pouze syntaxe absolutních HTTP/HTTPS adres; identitu osoby či organizace ani dostupnost cíle neověřuje.'],
            ['urls', 'URL strukturovaných dat', 'invalid_urls', 'different_page_urls', 'Syntaxe URL a počty odlišných WebPage URL; odlišnost může popisovat jinou stránku a není sama chybou.'],
            ['html_consistency', 'Soulad deklarovaného jazyka', 'html_conflicts', 'supported_entities', 'Porovnání primárního jazyka hlavní WebPage.inLanguage s html[lang]. Nehodnotí skutečný jazyk ani pravdivost ostatního textu.'],
        ] as [$id, $name, $problem, $other, $description]) {
            $rules[] = $make($id, $name, $description, static function (PageSnapshot $p, array $f) use ($problem, $other): array {
                $s = $f['structured'];
                $status = $s['limited'] || $s['jsonld_invalid'] > 0 ? Status::Unavailable : ($s[$problem] > 0 ? Status::Warning : ($s['entities'] === 0 ? Status::NotApplicable : Status::Info));
                return [$status, Severity::Low, [$problem => $s[$problem], $other => $s[$other], 'limited' => $s['limited']]];
            });
        }
        return $rules;
    }
}
