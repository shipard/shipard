# Task: Převod — režim převodu zdroje dat a „Začít znovu“ z aplikace

**Stav:** hotovo — 2026-12-01, #185 D65, D71, D72 (etapa 1); ověřeno na dev serveru 2026-12-01 nad zdrojem převodu `54dw-o…` (`realCopy`): `ds-conversion on`, Začít znovu z aplikace — úloha `restart` `done` za 22 s, 72 tabulek smazáno, výchozí data i záznamy založené převodníkem pryč (0 řádků), uživatelé, nastavení, snímky a mapy s rozhodnutími zůstaly, mapy obnovené; `ds-upgrade` uvnitř úlohy v režimu převodu nic nezaložil

**Issue:** #185 (D29, D59–D62, D65, D71, D72)

**Cíl:** Cílový zdroj dat převodu přestane dostávat výchozí data Shipardu
neřízeně a správce ho umí jedním tlačítkem vrátit do čistého stavu.

- **Režim převodu** (D65): příznak `conversion` v `config/main.json`.
  `ds-upgrade` v něm zakládá jen schéma a systémové věci. Referenční data
  (jednotky, druhy položek, rozvrh včetně systémových účtů, saldokonta,
  fiskální roky, období DPH, číselné řady…) nezakládá. V dalších etapách
  je založí oblasti převodu (D67, D69).
- **Začít znovu** (D72): akce na zdroji převodu spustí na pozadí reset
  zdroje dat. Zachová, co je v `keepOnReset`: uživatele, nastavení, AI
  a evidenci převodu se snímky, mapami a rozhodnutími. Pak obnoví mapy.
  Jde jen v režimu převodu, a proto i na produkci.

Je to etapa 1 z #185. Oblasti, Převést a Převést znovu přijdou v etapě 3.
Do té doby po Začít znovu zůstanou cíle rozhodnutých položek map
nezaložené a seznam položek je ukáže červeně (`docs/import-converter.md`
§8).

Dnešní `skipProvisioning` zůstává beze změny pro import 1:1 (runner
starého Shipardu).

## Před implementací přečti

- issue #185: komentář s D65–D76; dále D29 a D57–D64 kvůli evidenci úloh
- `docs/cli.md`:
  - `ds-upgrade` (odstavec Vypnutí provisioningu),
  - `ds-reset` (produkční pojistka, `keepOnReset`, `clearSettingsOnReset`),
  - `ds-create`,
  - kap. 7 Opakovaný test importu
- `docs/ds-setup.md` §5.2, §7.1, §7.2
- `docs/import-converter.md` §3, §7 (načtení snímku z aplikace, stavový
  řádek), §8
- `docs/raw-layer.md` kap. 13.7 (úlohy na pozadí)
- `docs/modules.md`: `keepOnReset`, `commands`, `recordActions`,
  `statusItems`
- `tasks/import-fetch-job.md` — vzor pro evidenci úloh, spawn, převzetí,
  zámek zdroje, stavový řádek a další krok
- kód — jádro:
  - `src/Core/Config/DataSourceConfig.php` (`CORE_KEYS`,
    `shouldSkipProvisioning()`, `allowsReset()`), `MainConfigFile::patch()`
  - `src/Command/DataSource/DsUpgradeCommand.php` (`execute()`:
    bezpodmínečné kroky a větev `shouldSkipProvisioning()`)
  - `src/Command/DataSource/DsResetCommand.php`, `DsClassCommand.php`
    (vzor zápisu `main.json` a potvrzení na produkci)
  - `src/Command/Server/DsCreateCommand.php`, `DsListCommand.php`,
    `DoctorCommand.php` (`enableReset`)
  - `src/Api/Controller/SetupController.php` (`runProvisioners()`)
- kód — imports.core:
  - `Jobs/` (`Job`, `JobLog`, `JobSpawner`, `FetchJobRun` — od tohoto tasku `JobRun`)
  - `Actions/ImportActionBase.php`, `FetchActionBase.php`,
    `FetchSnapshotAction.php`
  - `Command/RawFetchCommand.php`, `Maps/MapRefresher.php`,
    `Raw/RawSourceLock.php`
  - `Status/ConversionStatusProvider.php`, `ImportJobsStatusProvider.php`
  - `Overview/ConversionState.php`, `Ui/SourcesViewer.php`
  - `config/jobKinds.jsonc`, `jobPhases.jsonc`, `statusTexts.jsonc`
- testy: `tests/Unit/Command/DataSource/DsUpgradeCommandTest.php`,
  `DsResetCommandTest.php`, `tests/Unit/Core/Config/DataSourceConfigTest.php`,
  `tests/Unit/Api/Controller/SetupControllerTest.php`,
  `tests/Integration/Imports/FetchJobTest.php`, `ImportOverviewTest.php`,
  `ConversionStatusItemTest.php`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D65** — Režim převodu. `ds-create --conversion` založí cílový zdroj
  dat v režimu převodu.
  - `ds-upgrade` v něm vytváří jen schéma a systémové věci.
  - Referenční data, včetně systémových účtů a saldokont, zakládají
    oblasti převodu.
  - Saldokonta ve variantě legacy ani natvrdo zakládané účty v tomto
    režimu nevznikají.
  - Po dokončení převodu režim skončí a dál běží běžný provisioning.
- ✓ **D71** — Přežití přestavby je vlastnost řádku: řádek s původem patří
  převodníku, řádek bez původu lidem. Nahrazuje rozdělení „nastavení ×
  převedená data“ a `--keep` z D29. Řádky s původem přijdou v etapách 2
  a 3. Pro tento task to znamená jen to, že text stavového řádku už
  neslibuje, že nastavení zůstává (U8).
- ✓ **D72** — Nástroje: Převést znovu, Reset oblasti a **Začít znovu**.
  Tento task dělá jen poslední nástroj: `ds-reset`, při kterém rozhodnutí
  a mapy zůstanou. Jde jen v režimu převodu, i na produkci.
- ✓ **D59–D62** (platí dál) — obecná evidence úloh, na zdroj nejvýš jedna
  běžící úloha, průběh ve stavovém řádku jen pro správce, výsledek
  v detailu zdroje, obnova map po změně podkladu.

## Upřesnění pro implementaci

### U1 — Příznak režimu převodu

- **Klíč** `conversion` (bool) v `config/main.json`, v
  `DataSourceConfig::CORE_KEYS`, getter `isConversion()`.
- **Jedno místo pro rozhodnutí:**
  `DataSourceConfig::provisioningMode(): ProvisioningMode`, enum
  `standard` / `legacyImport` (`skipProvisioning`) / `conversion`.
  - Když jsou nastavené oba příznaky, platí režim převodu a `ds-upgrade`
    vypíše `[WARN]`, že `skipProvisioning` je bez účinku.
  - `shouldSkipProvisioning()` zůstává a vrací `true` pro `legacyImport`
    i `conversion`. Rozlišení podle režimu potřebuje jen `ds-upgrade` (U2).
- **Produkční pojistka `ds-reset`:** reset na produkci projde i v režimu
  převodu, ne jen s `enableReset`. Výpis řekne, proč je reset povolený
  (`conversion mode` / `enableReset`).

### U2 — `ds-upgrade` v režimu převodu

**Běží jako dnes:**

- schéma,
- údržba existujících dat (`doc_state_changed_at`, zaokrouhlení),
- AI funkce, AI pošta a dokončení převodu ladění backendů,
- pravidla předzpracování pošty,
- druhy míst,
- provisionery modulů (`provisioners`),
- doplnění kódů řad a registrací DPH,
- uzavření osiřelých alertů,
- výpis `[TODO]` nerozhodnutých parametrů vrstvy C.

**Neběží:**

- nic z dnešní větve `skipProvisioning`: jednotky, druhy položek, rozvrh,
  účetní skupiny majetku, saldokonta, fiskální roky, období DPH, číselné
  řady, řada Majetek, mail router,
- **ani výjimky importu 1:1**, které pod `skipProvisioning` běží
  bezpodmínečně:
  - clearing 261200/261300 se skupinou Nespárované platby,
  - tranzitní účty 261100/261400,
  - podrozvahové účty 756100/799100 s opravou povahy 75–79,
  - vázané řady pokladen a skladů,
  - saldokonta ve variantě legacy.

**Výpis:** řádek `[CONVERSION]` místo `[SKIP]`. Řekne, že zdroj dat je
v režimu převodu, referenční data založí převod a co se proto nezaložilo.

Ověřit, že bez výjimek nic nespadne na prázdném zdroji dat: založení
dokladu není cíl, jde o `ds-upgrade`, přihlášení, dashboard, Nastavení
a sekci Import dat. Nálezy zapsat do Upřesnění při implementaci.

### U3 — Nastavení zdroje dat v režimu převodu

`SetupController::runProvisioners()` v režimu převodu provisionery
nespouští, stejně jako dnes pod `skipProvisioning`. Varování v panelu
řekne, že referenční data založí převod, ne že je provisioning vypnutý.

### U4 — Příkazy

- **`shpd-server ds-create --conversion`** zapíše `"conversion": true`.
  Kombinuje se s `--real-copy --no-cron`.
- **`shpd-ds ds-conversion show | on | off`** (vzor `ds-class`):
  - `show`: stav režimu a jestli jde zdroj dat na tomto serveru resetovat
    z aplikace,
  - `on`: zapíše příznak přes `MainConfigFile::patch()`. **Na produkci**
    se zeptá na potvrzení, protože od té chvíle jde zdroj dat smazat
    z aplikace. Bez terminálu skončí chybou, pokud nedostane `--yes`,
  - `off`: klíč odebere a nic dalšího nespouští. Vypíše, že další
    `ds-upgrade` doplní výchozí data Shipardu (provisionery jsou
    idempotentní a doplní jen to, co chybí).
- **`ds-list`** (i `--json`) ukáže režim převodu.
- **`doctor`** na produkci vypíše zdroje dat v režimu převodu jako
  resetovatelné, stejně jako u `enableReset`.

### U5 — Služba resetu v jádře

Plán a provedení resetu se vytáhnou z `DsResetCommand` do služby
`Core\DataSource\DataSourceReset`:

- **`plan()`**: tabulky k zachování (`keepOnReset` aktivních modulů
  a `--keep`), tabulky ke smazání, nastavení ke smazání
  (`clearSettingsOnReset`) a jestli se čistí přílohy. Odhad řádků ke
  smazání z `information_schema.TABLES`, jen pro dialog.
- **`execute(plan)`**: `DROP TABLE`, smazání nastavení a vyčištění `att/`
  a `cache/thumbnails/`.

`ds-upgrade` spouští volající ve stejném procesu přes aplikaci, jako to
dnes dělá `ds-reset`. Chování `ds-reset` se nemění (výpis, dotaz, `--keep`,
`--dry-run`), kromě pojistky z U1.

### U6 — Úloha `restart` a příkaz `import-restart`

**Evidence:**

- nový druh `restart` („Začít znovu“, cfgItem `jobKinds`, `Job::KINDS`)
  s jediným režimem `all`,
- nové fáze `reset` („Mazání dat“) a `upgrade` („Zakládání schématu“)
  vedle existující `maps`,
- úloha patří zdroji převodu, ze kterého ji správce spustil, protože
  evidence je po zdrojích (D59). Reset se ale týká celého zdroje dat.

**Příkaz** `shpd-ds import-restart <kód> [--job=<id>] [--yes]` v
imports.core (`commands`):

1. Mimo režim převodu odmítne s exit 1 a hláškou. Úlohu nezaloží ani
   nepřevezme.
2. S `--job` úlohu převezme. Bez něj si z konzole založí vlastní úlohu
   s původem `cli`. Bez `--job` se zeptá na potvrzení jako `ds-reset`,
   dotaz přeskočí jen `--yes`.
3. Drží zámek zdroje (`RawSourceLock`) od převzetí po zápis výsledku
   (vzor `FetchJobRun`). Odvozený stav Přerušeno pak funguje stejně
   a souběžně nejde spustit načtení snímku.
4. Fáze `reset`: `DataSourceReset::plan()` a `execute()`. Tabulky
   `imports_core_*` jsou v `keepOnReset`, takže evidence úloh přežije
   a dál se do ní zapisuje.
5. Fáze `upgrade`: `ds-upgrade` ve stejném procesu.
6. Fáze `maps`: obnova map jako po snímku (D62).
   - Bez aktivního snímku nebo konektoru se přeskočí s poznámkou.
   - Když obnova selže, úloha i tak skončí `done` s varováním a „Další
     krok“ nabídne Obnovit mapy.
7. Výsledek:
   - `done` se souhrnem: počet smazaných tabulek a výsledek obnovy map,
   - `failed` s hláškou a koncem výpisu. Selhání ve fázi `reset` nebo
     `upgrade` nechá zdroj dat neúplný. Hláška to řekne a doporučí
     spustit Začít znovu ještě jednou, nebo `ds-upgrade`.

**Spawn:** `JobSpawner::spawnRestart($code, $jobId)` spustí odpojený
`shpd-ds import-restart <kód> --job=<id> --no-ansi` v adresáři zdroje dat.
Výpis jde do `imports-jobs.log` jako u načtení snímku.

### U7 — Akce „Začít znovu“

Akce `restart` na `imports_core_sources`: `admin: true`, varianta
`danger`, pořadí za Načíst nový snímek, texty v `imports.core.texts`.

- **`available()`**:
  - zdroj dat je v režimu převodu,
  - zdroj převodu není zamčený,
  - zdroj dat má evidenci úloh,
  - pro zdroj neběží úloha (efektivní stav).
- **`describe()`**, dialog:
  - **`notice`** s tím, co se stane:
    - smaže se N tabulek (přibližně M řádků), tedy všechna data zdroje
      dat,
    - zůstanou uživatelé, nastavení zdroje dat, AI a evidence převodu
      (snímky, mapy s rozhodnutími, úlohy),
    - schéma se založí znovu bez výchozích dat a mapy se obnoví,
    - cíle rozhodnutých položek map zaniknou a seznam položek je ukáže
      červeně, dokud je převod znovu nezaloží,
    - akce běží na pozadí a zdroj dat je mezitím krátce nepoužitelný.
  - **povinný `checkbox`** „Rozumím, že se data zdroje dat smažou“,
  - počty z `DataSourceReset::plan()`.
- **`execute()`**:
  1. znovu ověří podmínky a zaškrtnutí,
  2. `JobLog::start(restart, …)` s původem `app` a uživatelem,
  3. spawn,
  4. vrátí `success`: „Začít znovu běží na pozadí. Průběh je ve stavovém
     řádku, výsledek v detailu zdroje.“

  Souběh nebo nepovedený spawn se řeší stejně jako u Načíst nový snímek.

Zdroje dat třídy `realCopy` nedostávají žádnou pojistku navíc. Třída dat
neříká, jestli smí aplikace mazat — to rozhoduje režim převodu.

### U8 — Stavový řádek, detail a další krok

- **`ImportJobsStatusProvider`**: štítek podle druhu úlohy
  (`jobs.label.restart` „Začíná se znovu“ / „Starting over“), fáze
  z `jobPhases`.
- **`ConversionState::nextStep()`**:
  - pravidlo „běží úloha“ platí pro všechny druhy úloh a použije název
    druhu,
  - nové pravidlo: poslední úloha `restart` skončila `failed` nebo
    přerušená a od té doby žádná `restart` neskončila `done` → `warning`
    „Začít znovu se nedokončilo — zdroj dat může být neúplný. Spusť akci
    znovu.“
- **Tab Úlohy a Poslední úloha**: ověřit, že ukazují výsledek `restart`
  (počet tabulek, obnova map).
- **Položka „Převod dat“**: text v bublině přepsat podle D71, věta
  „Nastavení … zůstává“ už neplatí.
  - Text řekne, že data zdroje dat se při převodu přestavují a ruční
    změny v nich se ztratí.
  - V režimu převodu přidá, že správce může zdroj dat začít znovu
    a zůstanou jen uživatelé, nastavení zdroje dat a rozhodnutí převodu.
  - Platí pro varianty `one` i `many`, cs i en.

### U9 — Dokumentace a nápověda

- `docs/cli.md`:
  - `ds-upgrade`: režim převodu vedle `skipProvisioning` (to je import
    1:1),
  - `ds-reset`: pojistka,
  - `ds-create --conversion`, `ds-conversion`, `import-restart`,
  - kap. 7 přepsat na postup převodu; postup se `skipProvisioning`
    nechat jako import 1:1.
- `docs/ds-setup.md` §7.2: v režimu převodu se provisionery nespouští
  a parametry vrstvy C rozhodne převod (etapa 3).
- `docs/import-converter.md`:
  - nový oddíl Režim převodu a Začít znovu,
  - §8 Vztah k přestavbě přepsat podle D71 a D72,
  - text stavového řádku.
- `docs/raw-layer.md` 13.7: druh úlohy `restart`.
- `docs/architecture.md`: volitelná pole `DataSourceConfig`.
- `modules/imports/core/README.md`.
- Nápověda `help/import-dat/zacit-znovu.md` (hlavička
  `modules: [imports.core]`): kdy akci použít, co zůstane a co se smaže,
  kde je průběh a co dělat při chybě. Pak `python3 scripts/help-index.py`.

## Upřesnění při implementaci

- **U1 — mock konfigurace výčet nevrací.** PHPUnit pro metodu s návratovým
  typem výčtu výchozí hodnotu nevyrobí. Testy, které mockují
  `DataSourceConfig` a pouštějí `ds-upgrade`, proto `provisioningMode()`
  stubují výslovně. Proč smí `ds-reset` na produkci, říká jedno místo
  `DataSourceConfig::productionResetReason()` (`conversion mode` /
  `enableReset` / `null`) — čte ho `ds-reset`, `doctor` i `ds-conversion show`.
- **U2 — nález na prázdném zdroji dat: žádný.** Ověřeno 2026-12-01 na
  dočasném volném zdroji dat `96n3-e` (`ds-create --conversion`, po ověření
  smazaný): `ds-upgrade` doběhl s řádkem `[CONVERSION]`, přihlášení,
  dashboard, Přehled firmy, stavový řádek, checklist nastavení, všechny
  stránky Nastavení a všech 63 viewerů hlavní navigace a Nastavení (meta
  i řádky, včetně sekce Import dat) vracejí 200; v logu serveru žádná chyba.
- **U4 — `ds-list`:** sloupec `Conversion` je poslední (za `Server AI`),
  většinou prázdný; v `--json` klíč `conversion`. `ds-conversion show`
  doplněk nejmenuje (jádro o doplňku neví).
- **U5 — `DataSourceReset`:** odhad řádků je zvlášť (`estimateRows()`), aby
  ho `ds-reset` nevolal. Mazání souborů příloh nově **nesestupuje do
  symbolických odkazů** — odkaz smaže, jeho cíl nechá (dřív by smazalo
  obsah cíle). Jinak se chování `ds-reset` nemění.
- **U6 — `FetchJobRun` → `JobRun`:** běh úlohy v evidenci je obecný
  (parametr druhu), `raw-fetch` i `import-restart` ho sdílejí.
- **U6 — zámek upgradu zdroje dat** (nad rámec zadání): fáze `reset`
  a `upgrade` běží pod `DataSourceUpgradeLock`. Cron zdroj dat po tu dobu
  přeskočí a s resetem se nepotká změna modulů; `ds-upgrade` v něm běží
  znovuvstupně.
- **U6 — mapy po resetu:** `MapStore::markStale()` smaže čas obnovy map
  **všech** zdrojů převodu (reset se týká celého zdroje dat). Nepovedená
  obnova tak sama dává „Další krok: obnovit mapy“ — bez zvláštního pravidla.
- **U6 — souhrn úlohy je v `message`, anglicky** (počet tabulek, výsledek
  map) — stejně jako poznámky načtení snímku. Evidence má strukturovaný
  výsledek jen pro snímek; schéma se neměnilo. Nápověda to říká.
- **U6 — `import-restart` navíc odmítne** zamčený zdroj, zdroj mimo
  evidenci a zdroj dat bez evidence úloh. Odmítnutý dotaz končí `Aborted.`
  a exit 0 jako u `ds-reset`; úloha se zakládá až po potvrzení.
- **U7 — zaškrtnutí ověřuje provedení akce.** Dialog akcí povinný checkbox
  neumí a chybu u checkboxu nekreslí; nezaškrtnuto = chyba formuláře.
  Jádro se kvůli doplňku neměnilo. Dialog má tři upozornění (co se smaže
  a co zůstane; co bude potom; běh na pozadí), ne jedno.
- **U8 — další krok:** `NextStep::FetchRunning` → `JobRunning` („Běží
  úloha: <druh>“), nový `RestartFailed` hned za ním — před selhaným
  načtením snímku. Text nedokončeného Začít znovu je bez hlášky chyby; ta
  je ve skupině Poslední úloha.
- **Ověření naostro na volném zdroji dat** (2026-12-01, `96n3-e`): akce
  Začít znovu v procesu se skutečným odpojeným `shpd-ds import-restart` —
  dialog s počty z plánu (72 tabulek), bez zaškrtnutí chyba, úloha prošla
  fázemi `reset` → `upgrade` → `maps` a skončila `done`; datové tabulky se
  založily znovu, uživatelé a evidence převodu zůstaly; detail zdroje přes
  HTTP ukázal Poslední úlohu a tab Úlohy. `ds-conversion off` + `ds-upgrade`
  doplnily výchozí data.

## Mimo rozsah

- oblasti, Převést, Převést znovu, Reset oblasti a Naplnit automaticky
  (etapa 3: D67–D69, D72),
- původ záznamu (etapa 2: D70),
- vynucení nejvýš jednoho otevřeného zdroje převodu (D75) — etapa 3,
- **Dokončit převod**: ukončení režimu a zámek z aplikace. Do té doby
  `ds-conversion off`,
- založení zdroje dat v režimu převodu z hostingu („Zahájit přechod na
  nový Shipard“),
- co doplní běžný provisioning po skončení režimu (např. standardní
  rozvrh do rozvrhu převzatého ze zdroje). Řeší oblasti v etapě 3 přes
  parametry vrstvy C,
- údržbový režim zdroje dat během resetu.

## Kroky (commit strategie)

1. Režim převodu: `DataSourceConfig`, `ds-upgrade`, `SetupController`
   a pojistka `ds-reset` (U1–U3) + unit testy.
2. Příkazy `ds-create --conversion`, `ds-conversion`, `ds-list`
   a `doctor` (U4) + testy.
3. `DataSourceReset` vytažený z `DsResetCommand` (U5) + testy. Chování
   `ds-reset` se nemění.
4. Úloha `restart`, příkaz `import-restart` a spawn (U6) + testy.
5. Akce Začít znovu, stavový řádek, detail a další krok (U7, U8) + testy.
6. Dokumentace a nápověda (U9), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `DataSourceConfig`: `conversion`, `provisioningMode()`, souběh se
  `skipProvisioning`,
- `DsUpgradeCommandTest`:
  - v režimu převodu neběží výjimky importu 1:1 ani provisionery
    z větve `skipProvisioning`,
  - běží AI, pošta, druhy míst, provisionery modulů a doplnění kódů,
- `DsResetCommandTest`: pojistka na produkci s `enableReset`, s režimem
  převodu a bez obojího; beze změny výstupu na vývojovém serveru,
- `DataSourceReset::plan()`: zachované, mazané, nastavení, přílohy,
- `ds-conversion`: `show` / `on` / `off`, potvrzení na produkci, bez
  terminálu,
- `SetupControllerTest`: v režimu převodu se provisionery nespouští,
- akce `restart`:
  - `available()` mimo režim, se zamčeným zdrojem, s běžící úlohou
    a bez evidence,
  - povinné zaškrtnutí,
- `nextStep()` s neúspěšnou úlohou `restart`, štítek stavového řádku
  podle druhu, text položky „Převod dat“ v režimu převodu i mimo něj.

**Integrační** (zdroj dat `free`, testovací konektor):

- **Skutečný reset v testech neběží**, smazal by sdílený zdroj dat testů
  (stejně jako u `DsResetCommandTest`). Příkaz `import-restart` dostane
  šev pro `DataSourceReset` a spuštění `ds-upgrade`. Test s falešným
  resetem ověří:
  - převzetí úlohy,
  - pořadí fází,
  - držení zámku zdroje,
  - obnovu map,
  - výsledek `done`,
  - a při chybě ve fázi `reset` výsledek `failed` s hláškou.
- `import-restart` mimo režim převodu skončí exit 1 a úlohu nezaloží.
- Akce založí úlohu a spustí proces přes šev spawneru (vzor
  `FetchJobTest`). Druhá akce během běhu se odmítne.

## Ověření na dev serveru

Dělá člověk, protože jde o mutaci zdroje `realCopy`:

1. Ve zdroji dat převodu `sudo shpd-ds ds-conversion on`.
2. V detailu zdroje převodu **Začít znovu**: dialog s počty, průběh ve
   stavovém řádku, výsledek v detailu.
3. Po dokončení:
   - chybí výchozí data (jednotky, druhy položek, řady, saldokonta, účty
     včetně systémových) i záznamy založené převodníkem,
   - zůstali uživatelé, nastavení, snímky a mapy s rozhodnutími,
   - mapy jsou obnovené.
4. `shpd-ds ds-upgrade` výchozí data nedoplní (řádek `[CONVERSION]`).

## Hotovo když

- [x] režim převodu v `main.json`, `ds-upgrade` v něm nezakládá
  referenční data ani výjimky importu 1:1, Nastavení provisionery
  nespouští
- [x] `ds-create --conversion` a `ds-conversion show/on/off`, `ds-list`
  a `doctor` režim ukazují
- [x] `ds-reset` jde na produkci v režimu převodu, jinak se jeho chování
  nemění
- [x] Začít znovu z aplikace jako úloha `restart`: reset, `ds-upgrade`,
  obnova map, průběh ve stavovém řádku, výsledek v detailu, selhání
  v dalším kroku
- [x] text položky „Převod dat“ odpovídá D71
- [x] testy prochází, dokumentace, nápověda a hlavička tasku
  aktualizované
- [x] ověření na dev serveru (člověk)
