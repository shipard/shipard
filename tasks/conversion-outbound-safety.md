# Režim převodu nic neodešle ven — pojistka pošty na zdroji dat a evidence tržeb (#191 D32–D34)

**Stav:** hotovo — 2026-12-18; #191 D32–D34 (pojistka pošty na zdroji dat, režim převodu = `drop`, `ds-mail-safety`, evidence tržeb v režimu převodu neposílá) a předpony `new-` / `old-` ve `web_id` jen pro samoobsluhu portálu (#191 D9, D18); odchylky v kapitole Výsledek

> Zadání pro jednu session Claude Code. Design: #191 D10, D18, D32–D34.
> Když se zadání a kód nebo dokumentace rozcházejí, zastav se a řekni to.

## Kontext

Převodní zdroje dat v betě nesou reálná data starých zdrojů dat (adresy
partnerů, certifikáty evidence tržeb by k nim mohly přibýt). Běží na
produkčním serveru, kde je pojistka pošty ve výchozím stavu `off`
(`MailSafetyConfig::fromServerData()`) a pojistka evidence tržeb taky.
Převodní zdroj dat by tak mohl poslat poštu partnerům starého zdroje dat
nebo tržbu do ostré evidence.

Ze zdroje dat jde ke třetím stranám dnes jen **fronta odchozí pošty**
(`MailOutboxService`) a **evidence tržeb** (`SalesRegistrationSender`).
Ostatní odchozí volání (AI, registr osob, kurzy, render, OIDC) nikomu nic
nedoručují. Evidence tržeb převzaté doklady už přeskakuje
(`DocFacts::imported`), riziko tvoří doklady založené ve zkušebním zdroji
dat ručně.

Pojistka pošty je dnes jen v `server.json` a zdroj dat ji „přepsat
nemůže“ (`docs/mail/outbound.md` → Pojistka). D32 to mění tak, že zdroj
dat ji smí jen **zpřísnit** — kopie zdroje dat si tak pořád nemůže
přinést volnější pojistku.

Druhá, malá věc: D9 vyhradil předpony `new-` a `old-` ve `web_id` pro
adresy převodu a D29 je dal do pravidel tvaru, která platí pro portál
i pro administraci hostingu. Admin, který podle D18 zakládá převodní
zdroje dat ručně, tak `new-<web id>` použít nemůže.

## Cíl

1. `mail.safety` i v `main.json` zdroje dat, výsledná pojistka zdroje
   dat jedním místem (D32).
2. Režim převodu bez sekce = `drop` (D33).
3. `shpd-ds ds-mail-safety show|set|unset` jako jediný zápis sekce (D32).
4. Evidence tržeb v režimu převodu jako pojistka `drop` (D34).
5. Předpony `new-` / `old-` hlídá jen samoobsluha portálu.

## Před implementací přečti

- `docs/mail/outbound.md` → Pojistka odchozí pošty (výchozí stav, kde se
  uplatní, stopa, viditelnost)
- `src/Core/Mail/MailSafetyConfig.php`, `MailSafetyGuard.php`,
  `MailServiceFactory.php`, `src/Core/Config/ServerConfig.php::getMailSafety()`
- `src/Core/Config/DataSourceConfig.php` — `CORE_KEYS` (klíč `mail`),
  `getMailRelay()` (vzor čtení sekce `mail` z `main.json`),
  `isConversion()`; `MainConfigFile::patch()` (zápis `main.json`)
- všechna místa, která pojistku pošty čtou:
  `modules/core/system/src/Status/DataSourceStatusProvider.php`,
  `src/Api/Controller/AppController.php` (`/_app/info` → `mailSafety`)
  a jeho skládání v `public/index.php`, `modules/core/mail/src/Command/PrintSendCommand.php`,
  `mail-send-test`, `RecordSendService` / `SentMessageTransportInfo`
  (najdi je `grep --include=*.php -rn "getMailSafety\|MailSafetyConfig::forServer"`)
- `src/Command/Server/DoctorCommand.php::checkMailSafety()`
- `src/Command/DataSource/DsConversionCommand.php`, `docs/cli.md`
  → `ds-conversion`
- `modules/economy/salesRegistration/docs/sales-registration.md` kap. 5,
  `Safety/SalesRegistrationServerConfig.php`, `Safety/MessageRouteResolver.php`
  a jeho volající (`SalesRegistrationSender`, `RegistrationsViewer`,
  `VerifyConnectionAction`), `Safety/MessageRoute.php` (důvody `DROP_*`)
- `modules/hosting/core/src/AddressKeys/AddressKeyShape.php::checkWebId()`,
  `HostingDataSourceDocument::validate()`,
  `src/Api/Controller/HostingPortalController.php` (`check-web-id`,
  `create-datasource`), `docs/hosting.md` §5.3c (pravidla tvaru) a §6.1

## Pravidla

- Zkoušky jen na zdrojích dat se třídou `free` vývojového serveru. Na
  vývojovém serveru je pojistka serveru `drop` nebo `redirect`, takže
  zpřísnění z D32 se tam projeví jen v kombinacích, které si test
  nastaví sám (`ServerConfig` z pole, ne `/etc/shipard/server.json`).
- `/etc/shipard/server.json` neměň.
- Testy jen s úzkým `--filter`, celá sada až na konci.

## Upřesnění

- **U1 — Výsledná pojistka zdroje dat na jednom místě.** Např.
  `MailSafetyConfig::forDataSource(MailSafetyConfig $server,
  DataSourceConfig $ds): MailSafetyConfig`. Pravidlo:
  1. pojistka serveru není `off` → platí server (i `invalid`);
  2. server `off` a `main.json` má `mail.safety` → platí sekce zdroje
     dat, týmž parserem jako `server.json` (chybná sekce = `drop`,
     `source: invalid`, fail-closed);
  3. server `off`, sekce chybí a zdroj dat je v režimu převodu → `drop`
     s novým `source: conversion`;
  4. jinak `off` ze serveru.

  Výsledek nese, odkud se vzal (`source` + nové pole, např. `scope`
  `server` / `dataSource`), aby to doctor a CLI uměly říct. Sekce
  zdroje dat, kterou pravidlo 1 přebije, se jen ignoruje — pojistka
  nikdy nepovolí víc, než povolí server.
- **U2 — Všichni čtenáři berou výslednou pojistku.** `MailServiceFactory`
  (fronta), `DataSourceStatusProvider` (štítek „Pojistka pošty“
  a věta v bublině — doplň větu pro `source: conversion`, třeba „Zdroj
  dat je v režimu převodu, pošta se zachytává“), `/_app/info`
  (`mailSafety.mode`, tím i `MailSafetyNotice` v dialogu Odeslat),
  `print-send`, `mail-send-test`. Kde je jen `ServerConfig` a ne
  `DataSourceConfig`, zastav se a řekni to — nepočítej pojistku zdroje
  dat jinde než přes U1. Texty v katalogu modulu / i18n podle vzoru
  stávajících vět.
- **U3 — `shpd-ds ds-mail-safety`.** Příkaz jádra (`src/Command/DataSource/`):
  - `show [--json]` — pojistka serveru, sekce zdroje dat, výsledná
    pojistka a odkud se vzala; ignorovaná sekce = řádek s varováním.
  - `set <režim> [--redirect-to=<adresa>] [--allow=<adresa|@doména>]…`
    — ověří sekci týmž parserem jako U1 (neplatná = exit 1, nic se
    nezapíše) a zapíše `mail.safety` přes `MainConfigFile::patch()`
    (vlastník souboru podle `FileOwnership`). `off` zapsat nejde
    (zdroj dat nesmí pojistku vypnout — to je chybějící sekce).
  - `unset` — sekci odebere; v režimu převodu vypíše, že dál platí
    `drop` z režimu převodu.

  `mail.relay` v `main.json` se nesmí změnit (patch jen klíče
  `mail.safety`).
- **U4 — `ds-conversion off`.** Vypíše, že s režimem převodu končí
  výchozí `drop` pošty i evidence tržeb, a když zdroj dat má vlastní
  `mail.safety`, vypíše ho (zůstává).
- **U5 — `doctor`.** V sekci zdroje dat (najdi, kde `doctor` prochází
  zdroje dat): sekce `mail.safety` zdroje dat chybná = chyba; ignorovaná
  (server není `off`) = varování; zdroj dat v režimu převodu na
  produkčním serveru = informační řádek „pošta zachycená režimem
  převodu“. Celkový řádek `Mail safety` serveru beze změny.
- **U6 — Evidence tržeb (D34).** `MessageRouteResolver::resolve()`
  dostane údaj o režimu převodu (parametr, nebo výslednou pojistku
  zdroje dat podle vzoru U1 — vyber jedno a drž jediné místo
  rozhodnutí). Režim převodu = `drop` s novým důvodem
  `MessageRoute::DROP_CONVERSION` bez ohledu na pojistku serveru
  a režim registrace. Všichni volající předávají
  `DataSourceConfig::isConversion()`. Akce Ověřit spojení a detail
  registrace ukážou důvod slovy (katalog `economy.salesRegistration.texts`).
  Tržba zachycená pojistkou se chová jako u dnešního `drop` — ověř, co
  to dnes znamená pro stav tržby a frontu, a popiš to v kap. 5 docs.
- **U7 — Předpony jen pro samoobsluhu.** `AddressKeyShape::checkWebId()`
  rozdělit: pravidla pro každého (rezervovaná jména, tvar, ne jen
  číslice) a navíc pravidlo samoobsluhy (předpony `new-` / `old-` =
  `reserved`). Dokument tabulky DS (formulář administrace, import,
  hosting-sync) bere jen první; portál (`check-web-id`,
  `create-datasource`) obě. Test: admin uloží DS s `web_id`
  `new-example`, portál ho odmítne s důvodem `reserved`.

## Dokumentace

- `docs/mail/outbound.md` → Pojistka: věta „nastavuje se jen na úrovni
  serveru“ nahradit pravidlem U1 (zdroj dat jen zpřísňuje, proč
  nemůže povolit), tabulka výchozích stavů o řádek režimu převodu,
  Viditelnost o `ds-mail-safety` a řádky doctoru.
- `docs/cli.md`: `ds-mail-safety`, doplnit `ds-conversion` (U4).
- `docs/import-converter.md` § 8 (režim převodu): odstavec, že zdroj
  dat v režimu převodu nic neodešle ven (pošta, evidence tržeb), odkaz
  na D32–D34.
- `modules/economy/salesRegistration/docs/sales-registration.md` kap. 5.
- `docs/hosting.md` §5.3c (pravidla tvaru) a §6.1: předpony jen pro
  samoobsluhu.
- `help/`: ověř `help/posta/odeslana-posta.md`
  a `help/evidence-trzeb/trzby-z-dokladu.md` — kde se mluví o pojistce
  „serveru“, doplň, že ji může mít i zdroj dat a že ji drží režim
  převodu (bez názvů tříd a klíčů). `python3 scripts/help-index.py`.

## Testy

- U1: všechny čtyři větve, chybná sekce zdroje dat, ignorovaná sekce,
  kopie `main.json` s `mail.safety.mode: off` nic nepovolí.
- U2: fronta převodního zdroje dat na serveru `off` zprávu zachytí
  (`safety_action = dropped`), `/_app/info` vrací `drop`, štítek stavového
  řádku nese větu režimu převodu.
- U3: `set` / `unset` / `show`, neplatná sekce nic nezapíše, `off` nejde,
  `mail.relay` zůstane.
- U6: resolver v režimu převodu `drop` i s pojistkou `off` a registrací
  `production`; bez režimu převodu beze změny (stávající tabulka
  v docblocku resolveru).
- U7: admin vs portál.

## Ověření (vývojový server)

1. Zdroj dat `free` v režimu převodu (`ds-conversion on`), `ds-mail-safety
   show` → server, sekce, výsledek.
2. `ds-mail-safety set redirect --redirect-to=<tvoje adresa>` →
   `mail-send-test` dojde přesměrovaný; `unset` → výsledek podle serveru.
3. Na zdroji dat `free` mimo režim převodu se nic nezměnilo (fronta,
   štítek, `/_app/info`).
4. `ds-conversion off` vypíše U4.
5. Evidence tržeb: zdroj dat s doplňkem a registrací v režimu
   `playground` v režimu převodu — Ověřit spojení ukáže důvod
   `DROP_CONVERSION`, nic se neodešle.
6. `doctor` ukáže řádky U5.

## Hotovo když

- Testy U1–U7 zelené, celá sada projde, `php -l`, frontend build
  a `npm test`, pokud se měnil frontend.
- Ověření 1–6 prošlo, odchylky zapsané v dotčených docs.
- `**Stav:**` aktualizovaný a `python3 scripts/tasks-index.py` ve
  stejném commitu.

## Výsledek (2026-12-18)

Hotovo podle U1–U7. Rozhodnutí u bodů, které zadání nechávalo otevřené,
a odchylky od kroků ověření:

- **`mode: off` v sekci zdroje dat se bere jako chybějící sekce** — platí
  další pravidlo (režim převodu = `drop`, jinak pojistka serveru).
  `ds-mail-safety set off` se odmítne; `doctor` a `ds-mail-safety show`
  sekci `off` hlásí varováním.
- **Ověření 2 (přesměrování přes `mail-send-test`) na vývojovém serveru
  nejde**: pojistka serveru tam není `off`, takže sekce zdroje dat se
  nepoužije (`set` to hned řekne varováním, `mail-send-test` zachytí
  pojistka serveru) a `/etc/shipard/server.json` se neměnil. Pravidla 2
  a 3 ověřena skriptem v procesu s vlastním souborem místo `server.json`:
  sekce `redirect` přepsala obálku na cílovou adresu s `[TEST]`, režim
  převodu bez sekce skončil ve frontě jako `sent` / `dropped` /
  `safety:drop`. Zapsáno v `docs/mail/outbound.md` § Pojistka zdroje dat.
- **Ověření 5**: registrace zkušebního zdroje dat nemá vlastní certifikát,
  a akce Ověřit spojení se u takové v režimu převodu nenabízí (bez
  certifikátu jen pod testovací identitou — stejně jako při pojistce
  `drop`). Provedená přímo vrátila „Zdroj dat je v režimu převodu — nic se
  neodešle.“ a nevznikl žádný pokus; důvod `conversion` potvrdil resolver.
  Zapsáno v dokumentaci doplňku kap. 5.2.
- **Ověření 6**: řádek `doctor` „mail held by the conversion mode“ je jen
  na produkčním serveru — na vývojovém ho pokrývají jen testy; řádek
  nepoužité sekce ověřen živě.
- **Zahozená tržba je konečná**: Odeslat znovu ji nenabízí, po
  `ds-conversion off` zůstává Zahozeno (dokumentace doplňku kap. 5.2,
  nápověda).
- **Doplněk starých zdrojů dat** (`hosting.legacy`) bere jen obecná
  pravidla `web_id` — import `webId` s předponou `old-` nově uloží jako
  `web_id`, ne jako alias.
- **Texty**: tři hlášky dialogu Odeslat a `send.resultHeldNote` neříkají
  „na tomto serveru“; stavový řádek má vlastní věty pro pojistku zdroje dat
  a pro režim převodu; texty evidence tržeb říkají „pojistka“ bez „serveru“.
