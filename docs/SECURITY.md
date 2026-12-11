# Bezpečnostní model

## Síť a nedůvěryhodný obsah

- Standardizovaný parser normalizuje hostitele a odmítá nejednoznačné URL, přihlašovací údaje v URL a nepovolená schémata nebo porty. Public Suffix List pomáhá určit registrovatelnou doménu. Každý audit má vlastní povolený rozsah.
- Izolovaný crawler používá omezené HTTP metody. Kontroluje DNS odpovědi, veřejnost IPv4 a IPv6, připnutou cílovou IP i adresu skutečného spojení. Každé přesměrování podléhá nové kontrole. Síťový firewall a kvóty doplňují kontroly aplikace.
- Renderer Chromia má vlastní sandbox, omezené prostředky a žádnou přímou síť. Broker u browserového měření filtruje typy a množství podzdrojů a používá izolovaný HTTP worker. PDF nepovoluje JavaScript ani externí zdroje.
- Cizí obsah se do šablon vkládá jako data. Ruční export do AI minimalizuje vstupy a označuje nedůvěryhodné části.

## Přístup a retence

- Privilegovaný přístup vyžaduje účet vlastníka, MFA v aktuální relaci a oprávnění ke konkrétnímu auditu. Administrativní operace mají CSRF ochranu a auditní evidenci. Výjimka pro sdílený obsah se týká nepřiřazené veřejné ukázky ze syntetických dat.
- Veřejný náhled používá omezený rozsah výsledků. Plný návštěvnický report vyžaduje samostatný přístup po ověření e-mailu. Marketingový souhlas je oddělený.
- Přílohy leží mimo veřejný kořen webu. Stažení PDF navíc vyžaduje krátkodobý podepsaný odkaz. Platnost neověřeného reportu je 48 hodin, po ověření nejvýše 14 dní. Úklid plánovače po výpadku disku pokračuje podle zachované evidence. Nedokončené práce a dočasné ZIP mají vlastní obnovu a úklid.
- Ruční WordPress přenos ověřuje podpis Ed25519, časy a vazby dat na spárovaný zdroj. Samostatné rozhraní pro kontakty používá HMAC, platnost v čase a ochranu před opakováním.

Lokální testy pokrývají konkrétní pozitivní a negativní scénáře. Úroveň ochrany závisí i na konfiguraci hostitele a dostupnosti údržby. Prototyp nemá ověřený produkční provoz. [Testování](TESTOVANI.md)

## Známé provozní hranice

Starší nebo neplatný snímek Public Suffix List je po uplynutí 30denní lhůty odmítnut. Aktuálnost vyžaduje ruční údržbu. V aplikační a základní Nginx konfiguraci chybí CSP a HSTS. Prověřený rozsah integrace se vztahuje k lokálnímu prototypu.
