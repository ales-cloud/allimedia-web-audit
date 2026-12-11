# Lokální spuštění

Kód slouží k místní ukázce. Je potřeba Docker, Docker Compose, pracovní adresář v linuxovém souborovém systému a přístup ke zdrojům závislostí, Node balíčků a Docker obrazů. Ve WSL2 použijte souborový systém distribuce.

Projektový postup je popsaný ve [skriptu inicializace](../scripts/dev-init.sh). Inicializace vytvoří lokální konfiguraci s náhodným aplikačním klíčem a heslem k databázi, sestaví závislosti a frontend, připraví databázi a nastartuje vývojové služby.

```bash
bash scripts/dev-init.sh
```

Výchozí adresa aplikace je [localhost:8080](http://localhost:8080). Ukázka pracuje s připravenými HTML podklady. Lokální Mailpit je na [localhost:8025](http://localhost:8025). Návštěvnická ukázka je dostupná bez účtu. Vlastníka lze v lokálním prostředí vytvořit příkazem `docker compose exec app php artisan app:create-owner` a při prvním přihlášení nastavit MFA.

Ve stejné posloupnosti byly dne 11. 12. 2026 v čisté kopii samostatně ověřeny sestavení vývojového obrazu, vytvoření lokální konfigurace, instalace z lockfile, Vite build, migrace, start služeb a ukázkový report nad dvěma stránkami. Běh služeb použil dostupný vývojový obraz a alternativní porty. Čistý klon obsahuje zdroje a lockfile. Testy ruční integrace potřebují dodatečný zdroj WordPress pluginu. [Testování](TESTOVANI.md)
