<?php

declare(strict_types=1);

return [
    'version' => '2026-10-09.1',
    'tools' => [
        'pagespeed' => ['name' => 'PageSpeed Insights', 'url' => 'https://pagespeed.web.dev/', 'rules' => ['http.cache', 'http.compression'], 'description' => 'Samostatné měření výkonu, které tento audit neprovádí.', 'instructions' => 'Ručně vložte veřejnou URL a porovnejte laboratorní a případně dostupná uživatelská data.', 'limitations' => 'Jiné měření a čas; zde uvedené HTTP signály nejsou výsledkem PageSpeed.', 'prefill' => false],
        'schema' => ['name' => 'Schema Markup Validator', 'url' => 'https://validator.schema.org/', 'rules' => ['structured.*', 'aeo.entities.*', 'aeo.product.*'], 'description' => 'Kontrola syntaxe a deklarací Schema.org.', 'instructions' => 'Použijte veřejnou URL nebo vložte pouze očištěný veřejný zdrojový kód.', 'limitations' => 'Odlišné podporované profily; neověřuje faktickou pravdivost deklarací.', 'prefill' => false],
        'rich_results' => ['name' => 'Google Rich Results Test', 'url' => 'https://search.google.com/test/rich-results', 'rules' => ['structured.*', 'aeo.product.*'], 'description' => 'Způsobilost podporovaných typů pro rozšířené výsledky Google.', 'instructions' => 'Ručně zadejte veřejnou URL nebo očištěný kód.', 'limitations' => 'Pouze podporované typy Google; pozitivní výsledek nezaručuje zobrazení.', 'prefill' => false],
        'headers' => ['name' => 'Security Headers', 'url' => 'https://securityheaders.com/', 'rules' => ['security.*'], 'description' => 'Nezávislé pozorování bezpečnostních HTTP hlaviček.', 'instructions' => 'Zadejte pouze veřejnou adresu, kterou smíte nechat ověřit. Zvažte zveřejňování výsledku externím nástrojem.', 'limitations' => 'Odlišná metodika; chybějící hlavička není sama důkaz zranitelnosti.', 'prefill' => false],
        'tls' => ['name' => 'SSL Labs', 'url' => 'https://www.ssllabs.com/ssltest/', 'rules' => ['transport.*', 'technical.https'], 'description' => 'Samostatné širší posouzení konfigurace veřejného TLS serveru.', 'instructions' => 'Zadejte veřejný hostname, který smíte nechat otestovat; zvažte dostupné nastavení zveřejnění výsledku.', 'limitations' => 'Audit ověřuje pouze pozorované spojení, nikoli všechny TLS protokoly a šifry.', 'prefill' => false],
        'wave' => ['name' => 'WAVE', 'url' => 'https://wave.webaim.org/', 'rules' => ['images.alt_*', 'seo.heading_hierarchy'], 'description' => 'Doplňkové automatické posouzení přístupnosti.', 'instructions' => 'Ručně vložte veřejnou URL a doplňte ruční kontrolu stránky.', 'limitations' => 'Automatická kontrola nenahrazuje ruční posouzení WCAG; tento audit WCAG certifikaci neprovádí.', 'prefill' => false],
    ],
];
