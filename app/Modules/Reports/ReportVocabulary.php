<?php

declare(strict_types=1);

namespace App\Modules\Reports;

final class ReportVocabulary
{
    public const TECH_CATEGORIES = ['cms' => 'CMS', 'ecommerce' => 'E-commerce', 'backend' => 'Backendový framework', 'runtime' => 'Běhové prostředí', 'frontend' => 'Frontendový framework', 'builder' => 'Page builder', 'webserver' => 'Webserver', 'cdn_waf' => 'CDN / WAF', 'analytics' => 'Analytika', 'marketing' => 'Marketing', 'consent' => 'Souhlasy cookies', 'seo_plugin' => 'SEO plugin'];
    public const TECH_SOURCES = ['generator' => 'Meta generator', 'asset' => 'Adresa veřejného zdroje', 'attribute' => 'HTML atribut', 'class' => 'HTML třída', 'header_name' => 'Název HTTP hlavičky', 'server' => 'HTTP Server', 'powered_by' => 'HTTP X-Powered-By', 'cookie_name' => 'Název cookie'];

    public static function group(string $key): string
    {
        return match (explode('.', $key)[0]) {
            'links' => 'Broken links a interní prolinkování', 'hreflang' => 'Hreflang a vícejazyčnost',
            'images' => 'Obrázky', 'metadata', 'sitemap' => 'Metadata a sitemap',
            'seo' => 'Základní SEO', 'security' => 'Bezpečnostní konfigurace', 'structured' => 'Strukturovaná data',
            'aeo' => match (explode('.', $key)[1] ?? '') {
                'robots' => 'Politiky AI přístupu', 'llms' => 'Volitelný llms.txt', 'entities' => 'Entity a důvěryhodnost',
                'product' => 'Produktová informační vrstva', 'faq' => 'FAQ signály', default => 'Obsahové signály (orientační)',
            },
            'transport' => 'TLS a DNS', 'http' => 'HTTP konfigurace', 'document' => 'Deklarace dokumentu', default => 'Technické kontroly',
        };
    }
    public const STATES = ['pending' => 'Čeká', 'queued' => 'Ve frontě', 'running' => 'Probíhá', 'completed' => 'Dokončeno', 'partial' => 'Částečně dokončeno', 'failed' => 'Nedokončeno', 'cancelled' => 'Zrušeno', 'expired' => 'Vypršelo', 'pass' => 'V pořádku', 'warning' => 'Varování', 'fail' => 'Chyba', 'info' => 'Informace', 'not_applicable' => 'Nevztahuje se', 'unavailable' => 'Nelze ověřit', 'error' => 'Chyba měření'];

    public const METRICS = ['http_status' => 'HTTP stav', 'https' => 'Používá HTTPS', 'redirect_count' => 'Počet přesměrování', 'count' => 'Počet', 'valid' => 'Platná syntaxe', 'state' => 'Dostupnost', 'sample_limit' => 'Limit vzorku', 'characters' => 'Počet znaků', 'recommended_min' => 'Doporučené minimum', 'recommended_max' => 'Doporučené maximum', 'skipped_levels' => 'Přeskočené úrovně', 'empty_headings' => 'Prázdné nadpisy', 'noindex' => 'Pokyn noindex', 'known_broken_links' => 'Ověřené chybové cíle', 'known_targets' => 'Ověřené cíle', 'unverified_targets' => 'Neověřené cíle', 'reason' => 'Důvod', 'heuristic' => 'Heuristické posouzení', 'empty_alt' => 'Prázdné ALT', 'decorative' => 'Signály dekorace', 'image_count' => 'Obrázky ve vzorku', 'different' => 'Odlišná kanonická URL', 'depth' => 'Známá hloubka prokliku', 'potential_orphan' => 'Potenciálně osiřelá URL', 'analyzed_pages' => 'Zpracované stránky vzorku', 'final_http_status' => 'Finální HTTP stav', 'http_4xx_5xx' => 'Cíle se stavem 4xx/5xx'];

    public const SEVERITIES = ['informational' => 'Informativní', 'low' => 'Nízká', 'medium' => 'Střední', 'high' => 'Vysoká', 'critical' => 'Kritická'];

    public static function reason(?string $value): string
    {
        return match ($value) {
            'available' => 'Dostupné', 'unavailable' => 'Nedostupné', 'invalid' => 'Neplatný obsah', 'unreachable' => 'Nelze bezpečně získat',
            'not_checked' => 'Neověřeno', 'page_limit' => 'Dosažen limit stránek', 'audit_budget', 'quota_denied', 'target_quota' => 'Dosažen bezpečnostní limit požadavků nebo dat',
            'audit_timeout', 'timeout', 'job_timeout' => 'Vypršel časový limit', 'worker_unavailable' => 'HTTP worker není dostupný',
            'dns_failed' => 'Doménu se nepodařilo bezpečně přeložit na IP adresu (DNS)',
            'robots_disallow' => 'Zakázáno pravidly robots.txt', 'robots_unreachable', 'robots_invalid' => 'Robots.txt nelze bezpečně vyhodnotit',
            'crawler_disabled' => 'Crawler je vypnutý', 'out_of_scope' => 'Cíl je mimo povolený rozsah', 'blocked_ip' => 'Síťový cíl je zakázaný',
            'duplicate_audit' => 'Pro tuto registrovatelnou doménu již probíhá audit', 'concurrency_limit' => 'Kapacita souběžných auditů je vyčerpaná',
            'domain_quota' => 'Dosažen hodinový limit auditů domény',
            'processing_error' => 'Zpracování nebylo dokončeno', default => 'Měření nebylo dokončeno nebo je omezené',
        };
    }

    public static function metric(string $key): string
    {
        return [
            'status' => 'HTTP stav souboru', 'available' => 'Soubor je dostupný',
            'observed' => 'Skutečně pozorováno', 'file_present' => 'Soubor byl získán', 'allowed' => 'Deklarované povolení cesty', 'optional' => 'Dobrovolný signál',
            'products' => 'Produktové deklarace', 'comparisons' => 'Doložená porovnání', 'title' => 'Hlavní nadpis', 'description' => 'Popisné odstavce',
            'sections' => 'Podnadpisy', 'links' => 'Odkazy', 'duplicates' => 'Duplicity', 'invalid_links' => 'Neplatné odkazy',
            'relative_links' => 'Relativní odkazy', 'absolute_links' => 'Absolutní odkazy', 'external_links' => 'Externí odkazy (neověřené)', 'mime_valid' => 'Podporovaný MIME',
            'present' => 'Deklarace přítomna', 'max_age' => 'Max-age v sekundách', 'days_remaining' => 'Zbývá dnů platnosti',
            'tls_verified' => 'Ověřena důvěryhodnost a hostname', 'dns_ipv4' => 'Ověřené IPv4 adresy', 'dns_ipv6' => 'Ověřené IPv6 adresy',
            'cookies' => 'Počet cookies', 'cookie_secure_missing' => 'Cookies bez Secure', 'cookie_httponly_missing' => 'Cookies bez HttpOnly',
            'cookie_samesite_missing' => 'Cookies bez SameSite', 'cookie_samesite_invalid' => 'SameSite=None bez Secure', 'cookie_invalid' => 'Neplatné cookies',
            'private_cache' => 'Soukromá nebo vypnutá cache', 'conflict' => 'Rozporná deklarace', 'identity_requested' => 'Vyžádána odpověď identity',
            'identity_received' => 'Odpověď bez komprese', 'http_observed' => 'Pozorován HTTP krok', 'word_count' => 'Počet slov', 'comparable' => 'Deklarace lze porovnat',
            'invalid' => 'Chybné bloky', 'limited' => 'Omezený rozsah analýzy', 'invalid_types' => 'Neplatný tvar typu', 'unknown_types' => 'Typy mimo podporovaný profil',
            'supported_entities' => 'Rozpoznané entity', 'missing_properties' => 'Chybějící doporučené vlastnosti', 'invalid_ids' => 'Neplatné identifikátory',
            'duplicate_ids' => 'Opakované identifikátory', 'invalid_references' => 'Neplatné reference', 'unresolved_local_refs' => 'Nedeklarované lokální uzly',
            'invalid_same_as' => 'Syntakticky neplatné sameAs', 'same_as' => 'Odkazy sameAs', 'invalid_urls' => 'Syntakticky neplatné URL',
            'different_page_urls' => 'Odlišné URL WebPage', 'html_conflicts' => 'Rozdílné deklarace primárního jazyka',
        ][$key] ?? self::METRICS[$key] ?? 'Technický údaj';
    }

    /** @param array<string, int|float|bool|string> $evidence */
    public static function evidenceText(array $evidence): string
    {
        $parts = [];
        foreach ($evidence as $key => $value) {
            $label = $key === 'observed_final_address' ? 'Pozorovaná finální URL' : self::metric($key);
            if (preg_match('/^observed_target_(\d+)(?:_(http_status|redirects))?$/D', $key, $match)) {
                $label = match ($match[2] ?? '') {
                    'http_status' => 'HTTP stav cíle '.$match[1], 'redirects' => 'Počet redirectů cíle '.$match[1], default => 'Ověřený cíl '.$match[1],
                };
            }
            $parts[] = $label.': '.(is_bool($value) ? ($value ? 'ano' : 'ne') : (string) $value);
        }
        return implode(' · ', $parts);
    }
}
