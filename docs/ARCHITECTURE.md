# Architektura Allimedia Web Audit

Auditní pipeline zpracovává jednotlivé kroky asynchronně. PostgreSQL uchovává stavy a verzované výsledky. Redis koordinuje fronty, kvóty, časová okna a souběh. Dokončení, zrušení a expirace mají vlastní stavové přechody.

| Oblast | Odpovědnost |
| --- | --- |
| [Audit](../app/Modules/Audit) | Stav auditu, povolený rozsah, kroky fronty, vazby mezi stránkami a výsledky. |
| [Crawling](../app/Modules/Crawling) | Načítání podkladů přes izolovaný HTTP transport, omezení odpovědí, DNS/IP politika, pravidla robots.txt a sitemap. |
| [Browser](../app/Modules/Browser) | Oddělená fronta pro Chromium, broker podzdrojů, axe-core a privátní snímky. |
| [Checks](../app/Modules/Checks) | Typované výsledky pravidel nad získanými fakty pro techniku, SEO a AEO. |
| [Reports](../app/Modules/Reports) | HTML náhled a plný report, bodovací snapshoty, posouzení nálezů, privátní PDF, export podkladů a retence. |
| [Manual](../app/Modules/Manual), [Integrations](../app/Modules/Integrations) | Ruční schvalování a přenos z WordPressu, evidence výmazů a oddělené rozhraní kontaktů. |

## Získávání podkladů

Aplikační proces předává práci HTTP workeru přes Unix socket. Síťová politika workeru omezuje odchozí provoz. Před požadavkem se kontroluje rozsah auditu, rezervují se prostředky a cílová veřejná IP se připíná ke spojení. Worker nemá přímý přístup k PostgreSQL ani Redis.

Chromium běží bez vlastní sítě. U řízeného browserového měření získá povolené podzdroje přes aplikační broker a stejný HTTP worker. Renderer PDF používá oddělenou roli, omezenou šablonu a vložené prostředky. [Bezpečnostní hranice](SECURITY.md)

## Výsledky

Pravidla pracují nad získanými fakty. Report uvádí jednotlivé nálezy, důkazy a omezení. Skóre vychází ze způsobilých výsledků a zachovává použitou metodiku i míru pokrytí. Recenze a schválení jsou vázané na snapshot podkladů. Klientský report shrnuje priority, zatímco úplná příloha umožňuje dohledat i informativní a neověřené výsledky.

Lokální ukázka používá verzované HTML podklady. Ruční integrace s WordPressem vyžaduje odpovídající verzi pluginu mimo tento repozitář.
