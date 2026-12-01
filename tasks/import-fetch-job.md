# Task: Převod — načtení snímku z aplikace jako úloha na pozadí

**Stav:** hotovo — 2026-12-01, #185 D57–D63 (etapa B z D56); ověřeno v aplikaci na dev serveru 2026-12-01 po opravě `tasks/detached-process-path.md` (D64): úloha z tlačítka `done`, nový snímek aktivní, přílohy `complete`, mapy obnovené po načtení

**Issue:** #185 (D37, D49–D63)

**Předpoklad:** hotové `tasks/raw-transport-core.md` (`raw-fetch`,
párování) a `tasks/import-overview.md` (přehled převodu).

**Cíl:** Správce zdroje dat načte nový snímek spárovaného zdroje převodu
**tlačítkem v detailu zdroje**, bez konzole:

- **Spuštění:** akce spustí na pozadí stejný `raw-fetch` jako konzole.
- **Průběh:** úloha zapisuje fázi a průběh do evidence úloh převodu,
  stavový řádek je ukazuje, dokud úloha běží.
- **Výsledek:** po novém snímku se mapy obnoví samy. Výsledek nebo chyba
  zůstane v detailu zdroje.

Evidence je obecná, aby ji později použila i přestavba a náhled (D37).

## Před implementací přečti

- issue #185: komentáře s D49–D56 a D57–D63
- `docs/raw-layer.md` (kapitoly Přenos a Protokol brány),
  `docs/import-converter.md` §7 (přehled převodu, další krok)
- `docs/modules.md`:
  - pole `recordActions` (akce záznamu, dialog, výsledek),
  - pole `statusItems` (stavový řádek, skupina `jobs`, `progress`),
  - kap. 9 → Stránka Doplňky (změna na pozadí, evidence, „Přerušeno“)
- `docs/frontend.md` → akce záznamu, stavový řádek
- kód — vzory:
  - `src/Core/Module/AddonChangeSpawner.php`, `ModuleChangeLog.php`,
    `ModuleChange.php` (`effectiveState()`, `isInterrupted()`)
  - `src/Core/Process/DetachedProcess.php`
- kód — imports.core:
  - `Command/RawFetchCommand.php`, `Transport/RawFetcher.php`,
    `Transport/ImportTransport.php`
  - `Transport/Ssh/GatewayClient.php`, `RelayedProcess.php`,
    `SshGatewayTransport.php`
  - `Transport/PairingResolver.php`, `ImportSourceSettings.php`,
    `Raw/RawSourceLock.php`
  - `Maps/MapRefresher.php`, `Actions/RefreshMapsAction.php`,
    `Actions/ImportActionBase.php`
  - `Status/ConversionStatusProvider.php`, `Ui/SourcesViewer.php`
    (`detailTabs()`, `overviewTab()`), `Overview/ConversionState.php`
    (`nextStep()`)
- frontend: `frontend/src/components/viewer/Viewer.svelte`
  (`handleRecordActionDone()`), `frontend/src/stores/statusItems.svelte.js`
  (`refresh`)
- testy: `tests/Integration/Imports/RawFetchCommandTest.php` (brána bez
  sshd, testovací konektor a přenos), `ImportOverviewTest.php`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D57** — Akce na zdroji převodu, jen pro správce:
  - **„Načíst nový snímek“**: dialog s volbou celý snímek / jen přílohy
    (jen přílohy jen s aktivním snímkem),
  - **„Ověřit spojení“**: synchronně, jako `raw-fetch --dry-run`.

  Dostupné jen u spárovaného zdroje s použitelným párováním, nezamčeného
  a bez běžící úlohy. Párování z UI nejde (D54).
- ✓ **D58** — Úloha na pozadí je odpojený
  `shpd-ds raw-fetch <kód> --job=<id>` (vzor Doplňků). Běh z konzole se
  do evidence zapíše také.
- ✓ **D59** — Obecná evidence úloh převodu `imports_core_jobs`
  (v `keepOnReset`). „Přerušeno“ se odvozuje. Na jeden zdroj nejvýš jedna
  běžící úloha.
- ✓ **D60** — Průběh je ve stavovém řádku (skupina `jobs`), jen pro
  správce. Po úspěšné akci záznamu frontend stavový řádek obnoví hned,
  obecně pro všechny akce.
- ✓ **D61** — Výsledek je v detailu zdroje: poslední úloha v Přehledu,
  historie v tabu Úlohy, selhání v „Dalším kroku“. Ve stavovém řádku chyba
  není.
- ✓ **D62** — Po novém snímku se mapy obnoví samy, z konzole i z aplikace.
  Neplatí pro „jen přílohy“.
- ✓ **D63** — Úlohu zatím nejde zrušit.

## Upřesnění pro implementaci

### U1 — Evidence úloh `imports_core_jobs`

`systemManaged`, `adminOnly`, v `keepOnReset` doplňku.

| Sloupec | Obsah |
|---|---|
| `kind` | `fetch`; další druhy přidá přestavba a náhled (D37). cfgItem `imports.core.jobKinds` |
| `source` | id zdroje převodu (`imports_core_sources`) |
| `mode` | u `fetch`: `snapshot` \| `attachments` |
| `state` | `running` \| `done` \| `failed` (cfgItem `imports.core.jobStates`) |
| `origin`, `user`, `os_user` | `app` (uživatel) \| `cli` (uživatel systému) |
| `started_at`, `taken_at`, `finished_at` | založení, převzetí procesem, konec |
| `phase` | `check` \| `package` \| `load` \| `attachments` \| `attachmentsCheck` \| `maps` (cfgItem `imports.core.jobPhases`) |
| `progress_done`, `progress_total`, `progress_at` | bajty ve fázi stahování; jinak prázdné |
| `snapshot`, `att_state` | výsledek: aktivní snímek a stav příloh |
| `message`, `output_tail` | hláška výsledku nebo chyby; u chyby konec výpisu (nejvýš 4 KB) |

**Jediný zápis** je `Jobs\JobLog` (vzor `ModuleChangeLog`):

```
start() ─ running ─ takeOver() ─ phase()/progress()… ─┬─ finish(done)
                                                     └─ finish(failed)
```

- **`start()`** založí řádek ve stavu `running`. Že na zdroj neběží jiná
  úloha, ověří atomicky v transakci se zámkem řádku zdroje.
- **`takeOver()`** volá proces. Úloha musí být `running`, nepřevzatá,
  stejného druhu, zdroje a režimu.
- **`progress()`** zapisuje nejvýš jednou za 5 s.

**Odvozený stav** `Jobs\Job::effectiveState()`:

- **Přerušeno** = `running`, zámek zdroje (`RawSourceLock`) nikdo nedrží
  a od založení uběhlo víc než 30 s.
- Úloha nepřevzatá do 30 s je tím také přerušená. Proces se nespustil
  nebo spadl před převzetím.
- Přerušená úloha nepřekáží nové úloze.

### U2 — Spuštění na pozadí

`Jobs\JobSpawner` (vzor `AddonChangeSpawner`):

- spustí odpojený
  `shpd-ds raw-fetch <kód> --job=<id> [--att] --no-ansi` v adresáři zdroje
  dat,
- výpis jde do `imports-jobs.log` vedle logu aplikace, ne do `tmp/`,
- když se spawn nepovede, úloha hned skončí `failed` s hláškou a akce
  vrátí chybu,
- prefix argv je šev pro testy.

Proces běží pod uživatelem PHP-FPM (shipard-user). Přečte SSH identitu
v `/etc/shipard/ssh/` i admin přístup ze `server.json` (0640 root :
shipard-user) a `sudo` nepotřebuje.

### U3 — `raw-fetch`: úloha, fáze, průběh

- **`--job=<id>`:** příkaz úlohu převezme (`takeOver`). Když převzít nejde,
  skončí exit 1 a nic nestahuje.
- **Bez `--job`:** z konzole si příkaz založí vlastní řádek s původem
  `cli`, pokud tabulka existuje. `--dry-run` řádek nezakládá.
- **Konec běhu:** zapíše výsledek (`done` / `failed`, snímek, stav příloh,
  hlášku, u chyby konec výpisu). Exit kódy se nemění.
- **Průběh:** `RawFetcher` a `ImportTransport` dostanou místo
  `callable $progress` objekt `Transport\FetchProgress` s metodami
  `message(string)`, `phase(string)` a `bytes(int $done, ?int $total)`.
  CLI z něj vypisuje řádky, úloha zapisuje do evidence. Rozhraní přenosu
  se tím mění podle D50.
- **`sshGateway`** pouští `rsync` s `--info=progress2`; u příloh navíc
  `--no-inc-recursive`, aby byl celek známý předem.
  - Řádky průběhu (oddělené `\r`) čte `RelayedProcess` a parser
    `Transport\Ssh\RsyncProgress`.
  - Celek u balíku dá `pack`, u příloh součet ze seznamu snímku.
  - Přesnost na procenta stačí.

### U4 — Automatická obnova map (D62)

- Po úspěšném načtení snímku (ne v režimu „jen přílohy“) obnoví
  `RawFetcher` mapy jako `import-maps-refresh` (`MapRefresher`). Je to
  fáze `maps`.
- **Bez konektoru** se obnova přeskočí s poznámkou.
- **Když obnova selže**, úloha i tak skončí `done` s varováním. Snímek už
  platí a „Další krok“ nabídne Obnovit mapy.
- CLI má `--no-maps-refresh`.

### U5 — Akce záznamu na `imports_core_sources`

Obě akce mají `admin: true` a texty v katalogu `imports.core.texts`.

**`fetchSnapshot`** („Načíst nový snímek“, `order` 80):

- **`available()`:** tabulka úloh existuje, zdroj je v `importSources`,
  párování je použitelné (`PairingResolver`, bez sítě), zdroj není
  zamčený a neběží pro něj úloha (efektivní stav).
- **`describe()`:**
  - dialog s polem `mode` (`select`): celý snímek s přílohami, nebo jen
    přílohy. Druhá volba je jen u aktivního snímku se seznamem příloh,
  - `notice`: běží na pozadí, může trvat desítky minut, průběh je ve
    stavovém řádku a mapy se po snímku obnoví,
  - varianta `primary`, když zdroj nemá aktivní snímek.
- **`execute()`:** znovu ověří podmínky, `JobLog::start()` (původ `app`,
  uživatel) a spawn. Vrátí `success`: „Načítání snímku běží na pozadí…“.
  Souběh dá `RecordActionValidationException::form` s textem, že úloha už
  běží.

**`checkConnection`** („Ověřit spojení“, `secondary`):

- stejná dostupnost bez podmínky „neběží úloha“,
- `execute()` synchronně zavolá `RawFetcher::fetch(dryRun: true)`.
  Úspěch vrátí `info` s řádky kontroly (verze brány a baliče, zdroj
  povolen). Neúspěch vrátí `RecordActionValidationException::form` se
  srozumitelnou hláškou,
- evidenci nezakládá.

### U6 — Stavový řádek

- Poskytovatel `Status\ImportJobsStatusProvider`, `id` `imports.core.jobs`,
  skupina `jobs`, tón `info`. Vrací položku jen správci a jen pro úlohy
  v efektivním stavu `running`.
- **Jedna úloha:** štítek „Načítání snímku“, v bublině zdroj, fáze, kdo
  a kdy úlohu spustil a průběh. `progress` `{done, total}` je jen ve fázi
  stahování se známým celkem.
- **Více úloh:** „Úlohy převodu (N)“.
- **Akce** `open_viewer` vede na detail zdroje, u víc úloh na seznam
  zdrojů.
- Texty jsou v `imports.core.statusTexts`.
- **Frontend** (D60, obecně): `handleRecordActionDone()` ve `Viewer.svelte`
  zavolá `statusItemsStore.refresh()`. Popsat v `docs/frontend.md`.

### U7 — Detail zdroje a další krok

- **Tab Přehled**, blok „Poslední úloha“: druh a režim, efektivní stav,
  kdo, začátek, trvání a výsledek (snímek, stav příloh), nebo hláška
  chyby.
- **Nový tab „Úlohy“:** posledních 50 úloh zdroje — začátek, druh a režim,
  stav, fáze u běžící, kdo, trvání a výsledek nebo chyba.
- **`ConversionState::nextStep()`**, nová pravidla na začátku pořadí:
  1. Úloha běží → `info` „Načítání snímku běží (fáze …)“.
  2. Poslední úloha `fetch` skončila `failed` nebo přerušená a od té
     doby žádná `done` → `warning` s hláškou a „spusť znovu Načíst nový
     snímek“.
- **Pravidlo „zdroj nemá aktivní snímek“:**
  - spárovaný zdroj → akce **Načíst nový snímek**,
  - nespárovaný → napojení nastavuje správce serveru (`raw-source set`)
    a do té doby jde snímek načíst ručně (`raw-load`).
- Texty jsou ve `viewerLabels`, cs i en.

### U8 — Dokumentace a nápověda

- `docs/raw-layer.md`: kapitola Přenos — úlohy, evidence, `--job`,
  `--no-maps-refresh`, fáze, průběh.
- `docs/import-converter.md` §7: akce, další krok a tab Úlohy.
- `docs/modules.md`: příklad položky skupiny `jobs`.
- `docs/frontend.md`, `docs/cli.md`, `modules/imports/core/README.md`.
- **Nápověda** `help/import-dat/nacteni-snimku.md` (hlavička
  `modules: [imports.core]`):
  - jak načíst nový snímek a co se pak děje,
  - kde je průběh,
  - co dělat při chybě,
  - že napojení nastavuje správce serveru.

  Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- zrušení úlohy (D63), plán / cron (etapa C), limit souběžných přenosů
  na serveru,
- přestavba a náhled jako úlohy (evidence je pro ně připravená),
- párování z UI.

## Kroky (commit strategie)

1. Evidence úloh: tabulka, `JobLog`, `Job`, cfgItemy a texty (U1) + unit
   testy.
2. `raw-fetch`:
   - `--job` a evidence z konzole (U3),
   - `FetchProgress`, průběh `rsync` a fáze,
   - automatická obnova map (U4),
   - testy.
3. Akce `fetchSnapshot` a `checkConnection`, `JobSpawner` (U2, U5)
   + integrační testy.
4. Stavový řádek: poskytovatel a obnova po akci ve frontendu (U6)
   + testy.
5. Detail zdroje a další krok (U7), dokumentace a nápověda (U8),
   `python3 scripts/tasks-index.py`, stav tasku.

## Testy

**Unit:**

- životní cyklus `JobLog` a odvozený stav: přerušeno, nepřevzato do 30 s,
  přerušená úloha nepřekáží nové,
- souběh `start()`, řídký zápis průběhu,
- parser `rsync --info=progress2`, včetně řádků oddělených `\r`,
- `available()` obou akcí: nespárovaný zdroj, neplatné párování, zamčený
  zdroj, běžící úloha,
- volba „jen přílohy“ jen s aktivním snímkem,
- poskytovatel stavového řádku: jen správce, jen běžící úloha, `progress`
  jen při stahování,
- nová pravidla `nextStep()`.

**Integrační** se zdrojem dat `free`, testovacím konektorem a bránou bez
sshd jako v `RawFetchCommandTest`. Spawn přes šev spustí skutečný
`shpd-ds raw-fetch --job` na pozadí a test počká na konec úlohy.

- akce založí úlohu a úloha skončí `done`: snímek je aktivní, přílohy
  kompletní, mapy obnovené (`refreshed_at` ≥ `loaded_at`),
- druhá akce během běhu se odmítne,
- selhání přenosu: úloha `failed` s hláškou, varování v dalším kroku,
  předchozí snímek zůstává,
- zabitý proces dá odvozený stav Přerušeno,
- `raw-fetch` z konzole založí úlohu s původem `cli`,
  `--no-maps-refresh` mapy nechá,
- `checkConnection`: úspěch i odmítnutý zdroj, evidence se nezaloží.

**Frontend:** po úspěšné akci záznamu se volá `statusItemsStore.refresh()`.

## Hotovo když

- [x] evidence `imports_core_jobs` s jediným zápisem a odvozeným stavem
  Přerušeno
- [x] `raw-fetch` zapisuje úlohu z aplikace i z konzole, fáze a průběh
- [x] po novém snímku se mapy obnoví samy; selhání obnovy úlohu neshodí
- [x] akce Načíst nový snímek a Ověřit spojení fungují jen za podmínek D57
- [x] stavový řádek ukazuje běžící úlohu správci a obnoví se hned po akci
- [x] detail zdroje ukazuje poslední úlohu a historii, další krok zohlední
  běžící a selhanou úlohu
- [x] testy procházejí, dokumentace a nápověda podle U8, hlavička tasku
  aktualizovaná
- [x] ověření v aplikaci na dev serveru (dělá člověk, mutace zdroje
  `realCopy`): akce na zdroji převodu, průběh ve stavovém řádku, výsledek
  v detailu, obnovené mapy
