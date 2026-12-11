<?php

declare(strict_types=1);

namespace App\Modules\Checks\Technical;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Audit\Enums\AuditCategory;
use App\Modules\Audit\Enums\CheckStatus as Status;
use App\Modules\Audit\Enums\Severity;
use App\Modules\Checks\Shared\HtmlFacts;
use App\Modules\Checks\Shared\RuleCheck;

final class InfrastructureChecks
{
    /** @return list<RuleCheck> */
    public function all(HtmlFacts $facts): array
    {
        $make = static fn (string $id, string $name, string $description, \Closure $evaluate): RuleCheck => new RuleCheck($id, $name, AuditCategory::Technical, $description, 'Prověřte deklarovanou konfiguraci v kontextu účelu stránky.', $evaluate, $facts);
        $rules = [];
        $rules[] = $make('transport.tls', 'Certifikát TLS', 'Úspěšný transport ověřil důvěryhodnost a hostname. Platnost se čte z certifikátu stejného spojení; nejde o audit protokolů ani cipher suites.', static function (PageSnapshot $p, array $f): array {
            $n = $f['transport']['network'];
            if (!$f['transport']['https_final']) {
                return [Status::NotApplicable, Severity::Informational, ['https' => false]];
            }
            if (!($n['tls_verified'] ?? false) || !isset($n['tls_not_before'], $n['tls_not_after'])) {
                return [Status::Unavailable, Severity::Informational, ['reason' => 'not_checked']];
            }
            $days = (int) floor(($n['tls_not_after'] - time()) / 86400);
            $valid = $n['tls_not_before'] <= time() && $days >= 0;
            return [$valid && $days >= 30 ? Status::Pass : Status::Warning, Severity::Medium, ['valid' => $valid, 'tls_verified' => true, 'days_remaining' => $days]];
        });
        $rules[] = $make('transport.dns', 'Pozorované DNS adresy', 'Pouze počty veřejných A/AAAA adres ověřených resolverem před připnutím IP. Chybějící IPv6 není chyba; DNSSEC, pošta ani autoritativní DNS se neověřují.', static function (PageSnapshot $p, array $f): array {
            $n = $f['transport']['network'];
            return [isset($n['dns_ipv4'], $n['dns_ipv6']) ? Status::Info : Status::Unavailable, Severity::Informational, ['dns_ipv4' => $n['dns_ipv4'] ?? 0, 'dns_ipv6' => $n['dns_ipv6'] ?? 0]];
        });
        $rules[] = $make('security.hsts', 'Strict-Transport-Security', 'Základní kontrola max-age na HTTPS. Absence je doporučení, nikoli potvrzená zranitelnost; preload se neověřuje.', static function (PageSnapshot $p, array $f): array {
            $t = $f['transport'];
            $status = !$t['https_final'] ? Status::NotApplicable : (!$t['observed'] ? Status::Unavailable : (!$t['hsts_present'] ? Status::Info : ($t['hsts_age'] > 0 ? Status::Pass : Status::Warning)));
            return [$status, Severity::Low, ['present' => $t['hsts_present'], 'max_age' => $t['hsts_age'] ?? 0]];
        });
        foreach ([
            ['csp', 'Content-Security-Policy', 'csp', 'basic', 'Omezená kontrola deklarace script-src/default-src a širokých povolení. Nepotvrzuje účinnost CSP, bezpečnost nonce ani soulad celé politiky.'],
            ['framing', 'Ochrana proti vložení do rámce', 'framing', 'basic', 'Deklarace frame-ancestors nebo X-Frame-Options. Jde o konfiguraci, nikoli důkaz clickjackingu.'],
            ['nosniff', 'X-Content-Type-Options', 'nosniff', 'valid', 'Ověření hodnoty nosniff; absence sama nedokládá zneužití.'],
            ['referrer', 'Referrer-Policy', 'referrer', 'valid', 'Poslední rozpoznaná politika; unsafe-url doporučujeme prověřit kvůli úniku adresy.'],
            ['permissions', 'Permissions-Policy', 'permissions', 'basic', 'Pouze základní tvar deklarace; podporu funkcí prohlížeče ani úplnou gramatiku neověřuje.'],
        ] as [$id, $name, $key, $kind, $description]) {
            $rules[] = $make('security.'.$id, $name, $description.' Chybějící hlavička je doporučení, ne potvrzená zranitelnost.', static function (PageSnapshot $p, array $f) use ($key, $kind): array {
                $t = $f['transport'];
                $present = $t[$key.'_present'];
                $valid = $t[$key.'_'.$kind];
                return [!$t['observed'] ? Status::Unavailable : (!$present ? Status::Info : ($valid ? ($kind === 'basic' ? Status::Info : Status::Pass) : Status::Warning)), Severity::Low, ['present' => $present, 'valid' => $valid]];
            });
        }
        $rules[] = $make('security.cookies', 'Atributy cookies', 'Pouze agregace Secure, HttpOnly a SameSite z finální odpovědi. Názvy a hodnoty nejsou ukládány. HttpOnly není nutné u všech cookies; účel cookies není známý.', static function (PageSnapshot $p, array $f): array {
            $n = $f['transport']['network'];
            if (!isset($n['cookies'])) {
                return [Status::Unavailable, Severity::Informational, ['reason' => 'not_checked']];
            }
            $e = array_intersect_key($n, array_flip(['cookies', 'cookie_secure_missing', 'cookie_httponly_missing', 'cookie_samesite_missing', 'cookie_samesite_invalid', 'cookie_invalid']));
            $warning = ($n['cookie_invalid'] ?? 0) + ($n['cookie_samesite_invalid'] ?? 0) > 0 || ($f['transport']['https_final'] && ($n['cookie_secure_missing'] ?? 0) > 0);
            return [$n['cookies'] === 0 ? Status::NotApplicable : ($warning ? Status::Warning : Status::Info), Severity::Low, $e];
        });
        foreach ([['favicon', 'Favicon', 'favicon_count', 'favicon_invalid'], ['charset', 'Deklarace charset', 'charset_count', null], ['viewport', 'Mobilní viewport', 'viewport_count', null]] as [$id, $name, $count, $invalid]) {
            $rules[] = $make('document.'.$id, $name, 'Kontrola deklarace ve zdrojovém HTML a dostupných hlavičkách, nikoli skutečného zobrazení ani dostupnosti ikony.', static function (PageSnapshot $p, array $f) use ($id, $count, $invalid): array {
                $valid = $invalid !== null ? $f[$invalid] === 0 : $f[$id.'_valid'];
                $single = $invalid !== null || $f[$count] === 1;
                return [$f[$count] === 0 ? Status::Info : ($valid && $single ? Status::Pass : Status::Warning), Severity::Low, ['count' => $f[$count], 'valid' => $valid]];
            });
        }
        $rules[] = $make('http.cache', 'HTTP cache', 'Pozorované deklarace cache finálního HTML. Direktivy no-store a private jsou legitimní; nepřítomnost cache není chyba. Kontrola neověřuje skutečné chování cache.', static function (PageSnapshot $p, array $f): array {
            $t = $f['transport'];
            return [!$t['observed'] ? Status::Unavailable : ($t['cache_conflict'] ? Status::Warning : Status::Info), Severity::Low, ['present' => $t['cache_present'], 'private_cache' => $t['cache_private'], 'conflict' => $t['cache_conflict']]];
        });
        $rules[] = $make('http.compression', 'Pozorování komprese', 'Transport záměrně žádá identity. Nezkomprimovaná odpověď neprokazuje nepodporovanou kompresi gzip/br. Aktivní vyjednávání ani dekomprese nejsou zapnuté.', static function (PageSnapshot $p, array $f): array {
            $t = $f['transport'];
            return [($t['network']['identity_requested'] ?? false) ? Status::Info : Status::Unavailable, Severity::Informational, ['identity_requested' => $t['network']['identity_requested'] ?? false, 'identity_received' => $t['compression_identity']]];
        });
        $rules[] = $make('http.content_type', 'Content-Type HTML', 'Kontrola MIME deklarace již získaného HTML. Odmítnuté transporty zůstávají neověřitelné, nejsou úspěšným měřením.', static fn (PageSnapshot $p, array $f): array => [!$f['transport']['observed'] ? Status::Unavailable : ($f['transport']['content_type_valid'] ? Status::Pass : Status::Warning), Severity::Low, ['valid' => $f['transport']['content_type_valid']]]);
        $rules[] = $make('http.scheme_consistency', 'Pozorovaný přechod HTTP na HTTPS', 'Pouze skutečný řetězec přesměrování. HTTPS vstup bez HTTP kroku neověřuje přesměrování alternativní HTTP adresy.', static fn (PageSnapshot $p, array $f): array => [!$f['transport']['https_final'] ? Status::Warning : ($f['transport']['http_transition_observed'] ? Status::Pass : Status::Unavailable), Severity::Low, ['http_observed' => $f['transport']['http_transition_observed'], 'https' => $f['transport']['https_final']]]);
        $rules[] = $make('security.mixed_content', 'HTTP podzdroje na HTTPS', 'Staticky deklarované HTTP zdroje prvních 500 prvků. Neprokazuje jejich skutečné načtení, blokaci ani dynamické podzdroje; nejde o browser test.', static fn (PageSnapshot $p, array $f): array => [!$f['transport']['https_final'] ? Status::NotApplicable : ($f['mixed_content'] > 0 ? Status::Warning : Status::Info), Severity::Medium, ['count' => $f['mixed_content'], 'sample_limit' => 500]]);
        return $rules;
    }
}
