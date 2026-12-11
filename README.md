# Allimedia Web Audit

**Stav: Vývojový prototyp. Další komerční rozvoj je pozastaven.**

Allimedia Web Audit shromažďuje ověřitelné podklady pro technický audit webu, SEO a posouzení srozumitelnosti obsahu pro vyhledávače a odpovědní systémy (AEO). Výsledky spojuje s důkazy a uvádí rozsah i omezení měření. Repozitář slouží jako ukázka návrhu a implementace. Aplikace není určena k produkčnímu nasazení.

## Technologie

Aplikace používá PHP 8.4 a Laravel 13 s Blade, Livewire a JavaScriptem. Vite sestavuje rozhraní v Tailwind CSS v4. PostgreSQL 17 uchovává auditní data a Redis 7.4 zajišťuje cache, kvóty a fronty řízené Laravel Horizon. Docker Compose odděluje aplikační služby od crawleru a rendererů. Browserové měření a sazbu PDF zajišťuje Playwright s Chromiem. Kód se ověřuje pomocí PHPUnit, Pint, Larastanu, integračních testů a Playwright UI testů.

## Architektura

Moduly v [app/Modules](app/Modules) oddělují řízení auditu a front, získávání podkladů, pravidla, reporty, autorizaci a integrace. Auditní fronta předává jednotlivé kroky izolovanému HTTP crawleru. Ten kontroluje URL, DNS odpovědi a cílové IP adresy, připíná IP k připojení a znovu ověřuje každé přesměrování. Chromium má samostatný renderer bez přímé sítě. Povolené podzdroje může získat výhradně zprostředkovatel podzdrojů (resource broker) přes stejnou kontrolovanou cestu.

Nad získanými fakty vzniká HTML report a podle oprávnění klientské PDF, technická příloha nebo export podkladů pro ruční práci s AI. Přílohy jsou na privátním disku. Ruční WordPress integrace umožňuje import a předání podepsaných podkladů. Plugin Allimedia Leads má samostatný zdrojový projekt. [Architektura aplikace](docs/ARCHITECTURE.md)

## Co prototyp obsahuje

- Lokální ukázka z verzovaných HTML podkladů s výsledky, důkazy, skóre a pokrytím měření.
- Katalog **154 pravidel** pro techniku, SEO a AEO. Katalog zahrnuje bodované kontroly, informativní pozorování i pravidla, která vyžadují další data. Počet skutečně vyhodnocených pravidel se liší podle rozsahu a dostupných podkladů.
- Administrace vlastníka s MFA, přehled front, odborné posouzení nálezů a schvalování obsahu klientského reportu.
- Browserové podklady včetně omezených snímků a automatických kontrol přístupnosti pomocí axe-core. Samostatné klientské PDF a úplná technická příloha.
- Ověření e-mailu a samostatný marketingový souhlas ve vývojovém toku. Ruční export sestaví podklady bez volání placeného AI API.

Funkce uvedené výše mají implementaci ve zdrojích. Doložené výsledky se vztahují k lokálním syntetickým testům uvedeným níže.

## Bezpečnost a soukromí

Ochrana proti SSRF kombinuje normalizaci URL, kontrolu IPv4 a IPv6, DNS pinning, ověření skutečné adresy protistrany, kontrolu přesměrování a omezení sítě crawleru. Browser a PDF renderer pracují odděleně od databáze a Redis. Privilegované výstupy vyžadují oprávnění ke konkrétnímu auditu a aktivní MFA. Stažení PDF navíc používá krátkodobý podepsaný odkaz.

Přístup končí s expirací reportu. Plánovač fyzicky uklízí privátní přílohy a rozpracované soubory a při výpadku disku ponechá evidenci pro další průchod. Integrační toky používají podpisy Ed25519 pro ruční přenos a HMAC pro oddělené rozhraní kontaktů. Testy pokrývají konkrétní scénáře v izolovaném prostředí. [Bezpečnostní model](docs/SECURITY.md)

## Testování

Při ověření fáze 10G dne **11. 12. 2026** prošlo 645 PHPUnit testů a 14 842 asercí. Doložené jsou také Pint, Larastan, izolované renderování a scénáře obnovení front a plánovače. Jde o výsledek tehdejší revize aplikačního kódu. Nové ověření veřejného kandidáta dne 11. 12. 2026 dokončilo 645 testů a 14 846 asercí, Pint a statickou analýzu Larastan. Testy používají syntetická data, samostatnou databázi, řízené lokální síťové podklady a falešnou poštu. [Rozsah a příkazy testů](docs/TESTOVANI.md)

## Lokální spuštění

Výchozí [skript pro inicializaci](scripts/dev-init.sh) je určený pro Linux nebo WSL2 s Dockerem a Docker Compose. Instalace závislostí vyžaduje dostupné registry a Docker obrazy. Ukázka používá vlastní lokální PostgreSQL, Redis a Mailpit. Postup a rozsah skutečného ověření popisují [lokální spuštění](docs/LOKALNI_SPUSTENI.md).

## Známá omezení

- Veřejné automatizované audity jsou vypnuté. Veřejný formulář po validaci požadavku audit nezařadí. Lokální ukázka používá připravené podklady.
- Deep Scan a ověřování domény pro rozsáhlý sken nejsou dokončené. PageSpeed Insights, Lighthouse a placené AI integrace nejsou aktivní.
- Produkční provoz a kapacita na cílovém hostiteli nejsou ověřené. Automatické kontroly přístupnosti pokrývají jen část požadavků WCAG.
- Část WordPress E2E testů vyžaduje samostatný zdroj pluginu Allimedia Leads, který v čistém klonu chybí.

## Autor a autorská práva

**Aleš Zita** · [Portfolio](https://aleszita.cz/) · [Allimedia](https://allimedia.cz/)

© 2026 Aleš Zita. Všechna práva vyhrazena. Vlastní zdrojový kód je zpřístupněn k prohlížení a není distribuován jako open source. Samostatně licencované komponenty třetích stran mají vlastní podmínky. [Autorská práva, licence a branding](NOTICE.md)
