# Testování

PHPUnit pokrývá pravidla, URL a IP politiku, autorizaci, expiraci, důkazy, podpisy a práci front. Rozšířené integrační sady používají lokální DNS, HTTP a TLS podklady, skutečný Redis, izolovaný Chromium a falešnou poštu. Playwright UI testuje vlastní aplikaci. Některé E2E scénáře WordPressu vyžadují samostatný plugin Allimedia Leads a cestu `LEADS_PLUGIN_SOURCE`.

## Základní příkazy

Sadu spouštějte nad vyhrazeným vývojovým projektem, jehož testovací databáze se jmenuje `allimedia_audit_test`. Položky níže očekávají sestavený frontend a běžící vývojové služby, pokud není uvedeno jinak.

```bash
docker compose exec -T app php vendor/bin/phpunit --do-not-cache-result --no-coverage
docker compose exec -T app php vendor/bin/pint --test
docker compose exec -T app php vendor/bin/phpstan analyse --memory-limit=512M --no-progress
```

Vybrané integrační scénáře mají vlastní testovací Compose konfigurace a skripty v [scripts](../scripts) a [tests/Integration](../tests/Integration). Sdílenou testovací databázi používejte sekvenčně. Test nasazovacího balíčku očekává externě připravený lokální testovací archiv v `RELEASE_ARCHIVE`.

## Doložené výsledky výchozí revize

| Ověření fáze 10G dne 11. 12. 2026 | Výsledek |
| --- | --- |
| Úplná sada PHPUnit, PHP 8.4.26 | 645 testů, 14 842 asercí |
| Pint a Larastan | Kontrola formátu prošla, 0 chyb statické analýzy |
| PDF v izolovaném Chromiu | 33 integračních kontrol, včetně obnovy chybějící zprávy z Redis a úklidu |
| Izolované browserové vykreslení a fronty | 21 kontrol vykreslení, 26 kontrol fronty |
| Skutečný restart testovacích konzumentů a plánovače | Uklizené rozpracované soubory a obnovená údržba |

Výsledky patří uvedené výchozí revizi. Lokální ověření se syntetickými daty nepředstavuje posouzení konkrétního webu, produkčního hostitele ani plnou certifikaci přístupnosti.

## Ověření veřejného kandidáta

Dne 11. 12. 2026 v čisté vývojové kopii prošla kompletní sada PHPUnit v PHP 8.4.26 (645 testů a 14 846 asercí), Pint (398 PHP souborů) a Larastan (0 chyb). Ověření použilo nově nainstalované závislosti z lockfile, samostatné prázdné svazky a Mailpit. HTTP ukázka dokončila přes Horizon syntetický report nad dvěma stránkami. Integrační výsledky pro izolovaný Chromium a jeho obnovu v předchozí tabulce patří fázi 10G.
