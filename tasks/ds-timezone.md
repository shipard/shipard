# Časová zóna zdroje dat — ukládání času, „dnešek“ a zobrazení

**Stav:** hotovo — 2026-12-14 (#179 D1–D9); dokumentace `docs/time-zone.md`

> Task pro Claude Code (5 commitů). Issue #179, rozhodnutí D1–D9
> (komentář v issue 2026-12-14). Má přednost před ostrými zdroji dat
> hostingu (#191) — výchozí datum vystavení dokladu po půlnoci je dnes
> o den zpět.

## Problém

- Nový Shipard časovou zónu neřeší: `date.timezone` není nastavené, aplikace
  nevolá `date_default_timezone_set()`, PHP i MariaDB (`time_zone = SYSTEM`)
  běží na serveru v UTC. Na Macu vývojáře s `date.timezone` v `php.ini` běží
  v jiné zóně — výsledek závisí na stroji.
- Doklad vystavený mezi 0:00 a 1:00 (v létě do 2:00) místního času dostane
  výchozí datum vystavení včera (`DocHeadDefaults`: `date('Y-m-d')`) — jiný
  den, měsíc, na přelomu roku jiné období a sazba DPH k datu. Prodejka
  1. 1. 2027 v 0:30 by do evidence tržeb nevstoupila (#171 D8d).
- Časy v aplikaci (vytvořeno, změna stavu, odeslaná pošta, upozornění,
  pokusy EET) jsou o 1–2 h posunuté; denní úlohy cronu počítají „dnešek“
  v UTC.
- Druhý, nezávislý zdroj času: SQL `NOW()` / `CURDATE()` (seznam v kroku 2).
- Tabulky mají jen typy `date` a `datetime`, žádný `timestamp` — zóna session
  MariaDB ovlivňuje jen SQL funkce času.
- Kód, který čas převádí, převádí do „zóny serveru“
  (`date_default_timezone_get()`: `SentMessageImportService::created()`,
  evidence tržeb — `SaleSync`, `SaleQueue`, `PaymentTime`,
  `ContactPaymentPolicy` —, `RawRegistry` `snapshot_at`, `RouterCheck`).
  S nastavenou zónou zdroje dat bude správně bez úprav.

## Rozhodnutí (potvrzená 2026-12-14, #179)

- ✓ **D1** — v databázi je **místní čas zóny zdroje dat** ve všech sloupcích
  `datetime`, bez výjimek. Dvojznačná hodina při přechodu na zimní čas se
  přijímá (tržba EET v té hodině jde do zprávy s letním posunem).
- ✓ **D2** — zóna je klíč `timeZone` (jméno IANA) v `config/main.json`.
  `ds-create` ho vyplní podle země; výchozí zóna země je v datech zemí
  `world.base` (`cz` → `Europe/Prague`); chybějící klíč = výchozí zóna země.
  Neplatné jméno = zdroj dat se nenačte (fail-closed). V aplikaci nastavení
  není; změna jen CLI s potvrzením, bez převodu uložených časů.
- ✓ **D3** — zóna se uplatní na jednom místě: po určení zdroje dat v API
  a při startu `shpd-ds` uvnitř zdroje dat. Procesy mimo zdroj dat běží
  výslovně v UTC (`php.ini` nerozhoduje). `date()` / `new \DateTimeImmutable()`
  se nemění.
- ✓ **D4** — žádné SQL funkce času; čas a dnešek parametrem z PHP, hlídá
  test. Tabulky zón MariaDB ani `SET time_zone` nejsou potřeba.
- ✓ **D5** — stávající data se nepřevádějí.
- ✓ **D6** — REST a UI posílají čas bez posunu (= místní čas zdroje dat).
  Pole výměnného formátu `date-time` se zapisují s posunem zóny zdroje dat;
  vstup s posunem se převede do zóny zdroje dat, vstup bez posunu je místní.
  Jedna sdílená třída.
- ✓ **D7** — frontend zobrazuje hodnoty bez převodu (už platí); výchozí
  „dnes“ a „teď“ počítá v zóně zdroje dat z `/_app/info`. Zóna per uživatel
  mimo rozsah.
- ✓ **D8** — `ds-list` a `doctor` ukážou zónu a odkud je; `doctor` hlásí
  neplatnou zónu. Logy beze změny (ISO 8601 s posunem). Denní slot cronu
  (3:17 UTC) zůstává.
- ✓ **D9** — doplněk evidence tržeb se nemění; test prodejky 1. 1. v 0:30.

## Před implementací přečti

- `CLAUDE.md` — Konfigurace na serveru (klíče `main.json`, `CORE_KEYS`,
  `MainConfigFile::patch()`), Soubory zapisované z CLI, CLI příkazy
- `docs/ds-state.md` — fail-closed načtení zdroje dat, 503 `DS_UNAVAILABLE`
- `docs/cli.md` — `ds-create`, `ds-list`, `doctor`
- `docs/exchange-format.md` § 5 (blok `source`), `docs/mail/sent.md` (import)
- `docs/frontend.md` → Datum a čas, `frontend/src/utils/formatDateCore.js`
- `modules/economy/salesRegistration/docs/sales-registration.md` (čas tržby,
  Kontaktní platba)

## 1. Zóna zdroje dat a její uplatnění (D2, D3, D8)

**Data zemí.** Pole `timeZone` v `modules/world/base/config/countries.jsonc`
u zemí s jedinou zónou podle `DateTimeZone::listIdentifiers(PER_COUNTRY, …)`
a s hlavní zónou u evropských zemí s víc zónami (`de` → `Europe/Berlin`,
`es` → `Europe/Madrid`, `pt` → `Europe/Lisbon`, …); ostatní pole nemají.
Hodnoty vygeneruj skriptem a výsledek zkontroluj; test, že každá hodnota je
platná zóna PHP a `cz` / `sk` mají `Europe/Prague` / `Europe/Bratislava`.

**Jedno místo** — nová třída v `src/Core/Time/` (např. `DataSourceTimeZone`):
- `resolve(DataSourceConfig, ModulePathResolver)` → `{zóna, zdroj}`:
  klíč `timeZone` z `main.json` (`DataSourceConfig::getTimeZone()`, klíč
  přidat do `CORE_KEYS`), jinak `timeZone` země zdroje dat z dat zemí
  (soubor číst jen, když klíč chybí). Neplatné jméno, nebo chybějící klíč
  u země bez výchozí zóny = výjimka.
- `apply(...)` = `date_default_timezone_set()` s výsledkem `resolve()`.
- `server()` = `date_default_timezone_set('UTC')` pro procesy mimo zdroj dat.

**Kde se volá:**
- `public/index.php` — UTC hned na začátku (před dashboardem a určením
  zdroje dat), zóna zdroje dat hned po `DataSourceResolver::resolve()`.
  Výjimka z `resolve()` = 503 `DS_UNAVAILABLE` stejnou cestou jako
  nečitelný `state.json`, chyba do logu.
- `bin/shpd-server` — UTC.
- `bin/shpd-ds` / `DsApplicationFactory` — uvnitř zdroje dat (`config/main.json`
  v cwd) zóna zdroje dat, jinak UTC. Neplatná zóna: každý příkaz skončí
  chybou s vysvětlením, kromě `ds-timezone`, `version`, `help` a `list`
  (cesta k nápravě).
- Ověř, že odpojené procesy (`JobSpawner`, `AddonChangeSpawner`, runner
  `mail-analyze`, cron `shpd-ds` podprocesy) startují `shpd-ds` s cwd ve
  zdroji dat — pak zónu dostanou samy. Výsledek ověření napiš do commitu.
- `tests/bootstrap.php` — výslovně UTC (výsledek testů nesmí záviset na
  `php.ini` stroje); test, který zónu mění, ji v `tearDown()` vrátí.

**CLI:**
- `ds-create --time-zone=<zóna>`: bez volby výchozí zóna země; země bez
  výchozí zóny → volba povinná. Klíč se do `main.json` zapíše vždy.
- Nový `shpd-ds ds-timezone [show | set <zóna> [--yes]]` (příkaz jádra):
  `show` zónu a zdroj; `set` ověří jméno, upozorní, že uložené časy se
  nepřevádějí a jejich význam se posune, zeptá se (bez terminálu jen
  s `--yes`) a zapíše přes `MainConfigFile::patch()` (vlastník zdroje dat).
- `shpd-server ds-list` — sloupec / pole `timeZone` a `timeZoneSource`
  (`config` / `country`); `--json` obojí.
- `doctor` — zóna každého zdroje dat; neplatná zóna nebo chybějící zóna
  u země bez výchozí = chyba.

Testy: `resolve()` (klíč, země, neplatná, země bez zóny), bootstrap API
(503), `ds-create`, `ds-timezone`, `ds-list`, `doctor`.

**Commit:** `feat(core): časová zóna zdroje dat (#179 D2, D3, D8)`

## 2. SQL bez funkcí času (D4, D5)

Nahraď SQL funkce času parametrem z PHP (`date('Y-m-d H:i:s')` /
`date('Y-m-d')`, nebo čas, který volající už má) — vzor
`MailOutboxService`, `SaleQueue`:

- `src/Api/Middleware/AuthMiddleware.php` (`last_used_at`)
- `src/Api/Controller/DsAboutController.php` (`CURDATE()`)
- `src/Command/DataSource/DsUpgradeCommand.php` (backfill `doc_state_changed_at`)
- `src/Core/Settings/SettingsStore.php`, `UserSettingsStore.php`
- `modules/base/persons/src/AddressesLookup.php`, `BankAccountsLookup.php`
- `modules/base/registry/src/Mcp/RegistrySearchTool.php`
- `modules/docs/core/src/PersonSnapshotBuilder.php`,
  `modules/docs/core/src/Mcp/DocumentsSearchTool.php`
- `modules/core/mail/src/SupplierCodeCaptureHandler.php`
- `modules/core/exchange/src/Person/PersonResolver.php`,
  `Enrich/ContentTagRuleCaptureHandler.php`,
  `Document/Interpret/SupplierCodeLearning.php`, `Item/ItemApplier.php`

Seznam je z grepu 2026-12-14 — před prací ho zopakuj
(`--include=*.php`, bez testů).

**Test proti návratu** (vzor `ViewerSourceTextsTest`): projde PHP zdroje
`src/` a `modules/*/*/src/` tokenizerem a v řetězcových literálech (i heredoc)
hledá volání `NOW`, `CURDATE`, `CURTIME`, `CURRENT_DATE`, `CURRENT_TIME`,
`CURRENT_TIMESTAMP`, `SYSDATE`, `UTC_DATE`, `UTC_TIME`, `UTC_TIMESTAMP`,
`LOCALTIME`, `LOCALTIMESTAMP`, `UNIX_TIMESTAMP` (bez rozlišení velikosti
písmen). Komentáře se nepočítají. Totéž pro výchozí hodnoty sloupců
v definicích tabulek, pokud je `SqlGenerator` umí (dnes ne — test jen ověří,
že je nevyrábí).

D5: žádný převod stávajících dat, žádný krok `ds-upgrade`.

**Commit:** `refactor(core): čas do SQL jen parametrem z PHP (#179 D4)`

## 3. Výměnný formát a API (D6)

Sdílená třída v `src/Core/Time/` (např. `LocalDateTime`), statické funkce
nad výchozí zónou procesu (= zóna zdroje dat po kroku 1):
- `fromInput(string): string` — ISO 8601 s posunem → převod do zóny
  zdroje dat; bez posunu = místní čas; výsledek `Y-m-d H:i:s`. Neplatná
  hodnota = výjimka (volající ji převede na svůj nález).
- `toIso(?string): ?string` — hodnota z databáze → ISO 8601 s posunem
  zóny zdroje dat pro ten okamžik (`2026-07-01T10:00:00+02:00`).

Použití:
- `DocumentApplier::mapExtractedAt()` — dnes posun zahazuje bez převodu.
- `SentMessageImportService::created()` — na sdílenou třídu.
- Zápis `source.extractedAt` / `fetchedAt` při vzniku
  (`AnalysisResultWriter`, `IsdocReader` — dnes `date(DATE_ATOM)`, to už
  posun nese; sjednoť na sdílenou třídu) a export
  (`DocumentExporter` — `ValueNormalizer::dateTime()` posun nepíše).
- `ValueNormalizer::dateTime()` sdílí i datové sady — **datové sady
  zůstávají bez posunu** (místní čas, sada je přenosná mezi zdroji dat);
  posun píše jen exporter formátu. Ověř, že se tím nemění schválené snímky
  sad; když ano, zastav se a napiš proč.
- REST, UI a MCP beze změny (hodnota z databáze bez posunu).

Dokumentace formátu: `docs/exchange-format.md` (pravidlo pro `date-time`),
`docs/mail/sent.md` (pole `created`).

Testy: `LocalDateTime` (zimní a letní čas, posun `Z`, `+02:00`, bez posunu,
neplatné), applier s `extractedAt` s posunem, import odeslané pošty, export.

**Commit:** `feat(exchange): čas ve výměnném formátu s posunem zóny zdroje dat (#179 D6)`

## 4. Frontend (D7)

- `AppController::info()` (`GET /_app/info`) vrací `timeZone` zdroje dat;
  store `appInfo` ho nese.
- Čisté funkce v `frontend/src/utils/` (např. `dsClock.js`):
  `todayIn(zone, now)` → `YYYY-MM-DD`, `nowLocalIn(zone, now)` →
  `YYYY-MM-DDTHH:MM` přes `Intl.DateTimeFormat(…, {timeZone}).formatToParts`;
  bez zóny zóna prohlížeče. Výpočet, ne zobrazení — výjimku
  v `dateFormatUsage.test.mjs` doplň s důvodem.
- Použití: výchozí období reportů (`api/reports.js` `defaultPeriod`,
  `defaultVatPeriod`, `ReportsPage.svelte`) a výchozí hodnota `now` polí
  akce záznamu (`components/viewer/recordActionRequest.js`
  `initialValues`). Ostatní výskyty `new Date()` / `Intl` (seznam
  `grep -rn "new Date(\|Intl\." frontend/src`) projdi a v commitu napiš,
  proč zůstávají.
- Testy čistých funkcí v `npm test` (zóna jiná než zóna stroje, přelom dne).

**Commit:** `feat(frontend): dnešek a teď v zóně zdroje dat (#179 D7)`

## 5. Testy chování, dokumentace (D1, D9)

- Integrační test: zdroj dat v `Europe/Prague`, systémový čas
  `2027-01-01T00:30` místního času (= `2026-12-31T23:30Z`) → nový doklad
  má výchozí `issue_date` `2027-01-01`; prodejka s hotovostní úhradou
  vstoupí do evidence tržeb (#171 D8d) a čas tržby v agendě odpovídá
  místnímu času. Potřebuje-li test pevný čas, přidej do `DocHeadDefaults`
  (a tam, kde je to nutné) parametr času s výchozím systémovým — ne
  globální hodiny.
- Nový dokument `docs/time-zone.md`: D1–D9 jako pravidla (co je v databázi,
  kde je zóna, kde se uplatní, SQL bez funkcí času, výměnný formát,
  frontend, známá mez dvojznačné hodiny, procesy v UTC). Řádek do tabulky
  dokumentů a krátká konvence do `CLAUDE.md` (sekce Databáze: SQL bez
  funkcí času; Konfigurace na serveru: `timeZone`).
- `docs/cli.md` (`ds-create --time-zone`, `ds-timezone`, `ds-list`,
  `doctor`), `docs/ds-state.md` (fail-closed při neplatné zóně),
  `docs/frontend.md` (Datum a čas — výchozí dnešek).
- `modules/economy/salesRegistration/docs/sales-registration.md` — poznámka,
  že zóna serveru = zóna zdroje dat (#179) a doplněk nic nepřevádí kvůli
  zobrazení.
- Nápověda `help/` se nemění (zóna se v aplikaci nenastavuje).
- `**Stav:**` tohoto tasku + `python3 scripts/tasks-index.py`.

**Commit:** `docs(core): časová zóna zdroje dat (#179)` (stav tasku v témže
commitu, nebo v posledním commitu kódu)

## Ověření

Na vývojovém serveru jen na zdroji dat s třídou `free`:

1. `shpd-server ds-list --json` — zóna `Europe/Prague`, zdroj `country`;
   `shpd-ds ds-timezone set Europe/Prague --yes` → zdroj `config`.
2. Nový doklad v aplikaci — Vytvořeno v detailu odpovídá místnímu času;
   API `GET /_app/info` nese `timeZone`.
3. Neplatná zóna v `main.json` (ručně) → API 503, `shpd-ds ds-upgrade`
   odmítne, `doctor` chyba, `ds-timezone set` opraví.
4. `doctor` na serveru bez chyb.

## Hotovo když

- [x] zdroj dat má zónu z `main.json` nebo země, API i `shpd-ds` ji
      uplatní, procesy mimo zdroj dat běží v UTC, testy v UTC
- [x] `ds-create --time-zone`, `ds-timezone`, `ds-list`, `doctor`
- [x] žádná SQL funkce času ve zdrojích, test proti návratu
- [x] výměnný formát přes sdílenou třídu, datové sady beze změny
- [x] frontend: `timeZone` v `/_app/info`, dnešek a teď v zóně zdroje dat
- [x] test dokladu a prodejky 1. 1. v 0:30
- [x] dokumentace, `CLAUDE.md`, stav tasku, `tasks-index.py`
- [x] `vendor/bin/phpunit`, `npm test`, `npm run build`

## Jak to dopadlo (2026-12-14)

Šest commitů (krok 2 jako první, krok 5 ve dvou — kód s testy a dokumentace).
Odchylky a poznatky:

- **Dvojznačná hodina se čte jako zimní čas**, ne letní (D1 uvádí letní
  posun). PHP hodnotu `02:30` bez posunu v den přechodu vykládá jako
  `+01:00`; tržba z prvního průchodu té hodiny jde do zprávy s okamžikem
  o hodinu pozdějším. Zapsáno v `docs/time-zone.md` § 8.
- **Spojení Dibi** nastavuje zónu session MariaDB podle posunu PHP v okamžiku
  připojení — v API je to UTC (spojení vzniká před uplatněním zóny),
  v `shpd-ds` zóna zdroje dat. Bez SQL funkcí času a sloupců `timestamp` na
  tom nezáleží; `docs/time-zone.md` § 4.
- **Pevný čas pro test** jde parametrem: `LocalDateTime::at()`, třetí
  parametr `DocHeadDefaults`, `TableGateway::setNow()` →
  `Document::currentTime()` (čas změny stavu dokladu).
- **Výchozí zóna země**: 175 zemí (země s jednou zónou a `de`, `es`, `pt`,
  `cy`, `ua`, `xk`); bez ní zůstávají země s více zónami.
- `DocumentExporter` píše `source.extractedAt` s posunem i v sekci `docs/`
  datových sad (je to exporter formátu); schválené snímky sad se nemění —
  pole nesou jen sekce `mail/`, a tam už posun byl.
- `defaultVatPeriod` počítal dnešek v UTC — opraveno s krokem 4.
- **Nedělá**: formuláře, které zakládají zdroj dat (hosting, vývojářský
  dashboard), `--time-zone` nepředávají — země bez výchozí zóny z nich
  založit nejde. Stávající zdroje dat bez klíče `timeZone` běží na výchozí
  zóně země; klíč doplní `shpd-ds ds-timezone set`.
- Ověřeno na vývojovém serveru nad ukázkovým zdrojem dat (`4l3j-z`):
  přehled, `/_app/info`, neplatná zóna → 503 / odmítnutý `ds-upgrade` /
  chyba v `doctor`, oprava `ds-timezone set`. Integrační test přelomu roku
  běží nad zdrojem dat s doplňkem evidence tržeb.

## Mimo rozsah

- zóna per uživatel (#179 Mimo rozsah)
- převod stávajících dat (D5)
- výjimky z D1 (ukládání v UTC u jednotlivých sloupců)
