# Task: Převod — „Začít znovu“ jako Přestavět z rozhodnutí a nová akce Začít od začátku (#196 D146–D150)

**Stav:** hotovo — 2026-12-08 (commity kroků 1–4; rozhodnutí D146–D150 potvrzená 2026-12-08, #196); ověřeno na dev serveru (kap. Výsledek ověření)

**Issue:** #196 (D146–D150), #185 (D41, D67, D72, D73, D84, D88), #195 (důvod pořadí)

**Cíl:** Dnešní akce **Začít znovu** (D72) smaže data zdroje dat, ale
všechna rozhodnutí převodu nechá a cíl z nich postaví znovu. Název slibuje
návrat na začátek, a tak to uživatelé chápou. Po tomto tasku:

- dnešní akce se jmenuje **Přestavět z rozhodnutí** — v aplikaci, v CLI,
  v evidenci úloh i v nápovědě — a dialog nejdřív říká, co zůstane;
- nová akce **Začít od začátku** vrátí převod do stavu hned po načtení
  snímku: smaže data, zahodí rozhodnutí map, způsoby a zámky oblastí,
  první převáděný rok i parametry Nastavení z oblastí nastavení. Snímky
  a přílohy zůstanou.

**Předpoklad:** nic nečeká. Task jde **před** opravou #195 — oprava se pak
ověří na čistém převodu bez ručního proklikávání.

**Původ:** rozbor #195 — po Začít znovu zůstala schválená „zmapovat“ na
výchozí osnovu, kterou přestavba už nezaložila; uživatel čekal, že Začít
znovu zahodí i rozhodnutí.

## Před implementací přečti

- issue #196 (komentář „Rozhodnutí D146–D150“), #185: D41, D67, D72, D73,
  D84, D88; #195
- `docs/import-converter.md` § 7 (Další krok, úlohy na pozadí), § 6a
  (oblasti, způsob, Hotovo, Reset oblasti, `settings`, `modeParameters`),
  § 8 (Režim převodu, Co přežije přestavbu, Začít znovu)
- `docs/raw-layer.md` kap. 13.7 (evidence úloh, `JobRun`, `JobSpawner`)
- `tasks/import-conversion-mode.md` U5–U7 (vznik Začít znovu)
- kód (`modules/imports/core/`):
  - `src/Actions/RestartAction.php`, `ImportActionBase.php`,
    `ResetAreaAction.php` (vzor dialogu)
  - `src/Command/ImportRestartCommand.php`, `RawCommand.php`
  - `src/Jobs/Job.php`, `JobLog.php`, `JobRun.php`, `JobSpawner.php`
  - `src/Overview/NextStep.php`, `ConversionState.php`,
    `ConversionStatus.php`, `AreaAdvice.php`
  - `src/Status/ConversionStatusProvider.php`, `ImportJobsStatusProvider.php`
  - `src/Ui/ConversionPage.php`, `Ui/Page/NextStepNotice.php`, `StepCards.php`
  - `src/Maps/MapStore.php`, `src/Areas/AreaStore.php`,
    `AreasProvisioner.php`, `ConversionPlan.php`, `PlanArea.php`
    (`$parameters`, `$modeParameters`), `src/Raw/RawRegistry.php`
    (`setFirstYear()`)
  - `config/texts.jsonc` (`restart.*`), `pageTexts.jsonc`
    (`next.restart*`, `advice.restart`), `statusTexts.jsonc`
    (`conversion.text.restart`, `jobs.label.restart`), `jobKinds.jsonc`,
    `jobPhases.jsonc`, `module.jsonc` (`commands`, `recordActions`),
    `tables/imports_core_jobs.jsonc`, `README.md`
  - jádro: `src/Core/DataSource/DataSourceReset.php` (`clearSettings` —
    vzor mazání klíče), `src/Core/Settings/SettingsStore.php` (`delete()`)
- testy: `tests/Unit/Module/Imports/Core/Actions/RestartActionTest.php`,
  `tests/Integration/Imports/RestartJobTest.php`,
  `tests/Fixtures/raw/import-restart-job.php`,
  `tests/Unit/Module/Imports/Core/Overview/NextStepTest.php`,
  `…/Status/ImportJobsStatusProviderTest.php`, `…/Ui/Page/PageActionsTest.php`,
  `…/ImportsCoreModuleTest.php`, `…/Jobs/JobLogTest.php`
- nápověda: `help/import-dat/zacit-znovu.md` a odkazy na ni

## Rozhodnutí k designu (potvrzená 2026-12-08, #196)

- ✓ **D146 Názvy.** Dnešní akce je **Přestavět z rozhodnutí**, nová
  **Začít od začátku**. Přejmenuje se všechno, nejen texty: akce, druh
  úlohy a CLI (`rebuild` / `import-rebuild`, nová `startOver` /
  `import-start-over`). Převod běží jen na dev a testovacím serveru —
  alias `import-restart` se nezavádí. Staré záznamy úloh druhu `restart`
  převede upgrade na `rebuild`.
- ✓ **D147 Dvě samostatné akce**, ne jedna s volbou v dialogu. Obě
  varianta `danger`, povinné zaškrtnutí, stejné podmínky nabídky jako
  dnes (režim převodu, nezamčený zdroj, žádná běžící úloha, evidence úloh).
- ✓ **D148 Začít od začátku** vrátí zdroj do stavu **hned po načtení
  snímku**, před Úvodním nastavením:
  - smaže data zdroje dat a pustí `ds-upgrade` (jako přestavba);
  - smaže **mapy a položky map** zdroje — rozhodnutí, ruční cíle, návrhy
    AI, `firstYear` i politiky map; při další obnově vzniknou znovu
    s výchozí politikou konektoru;
  - **oblasti** vrátí na „nerozhodnuto“ — bez zámků a výsledků převodu;
  - smaže **první převáděný rok** zdroje — „Další krok“ vede na Úvodní
    nastavení;
  - smaže **parametry Nastavení** z oblastí nastavení a parametry podle
    způsobu (`modeParameters`); ostatní nastavení zdroje dat zůstane;
  - **nechá** snímky a přílohy, párování zdroje, historii úloh, uživatele
    a AI;
  - mapy neobnovuje a nic nepřevádí.
- ✓ **D149 Návrhy AI** se zahodí také; dialog řekne kolik — jejich
  vytvoření stálo peníze.
- ✓ **D150 Dialogy obou akcí** začínají tím, co zůstane a co se zahodí,
  s počty (schválená rozhodnutí, návrhy AI, zamčené oblasti). Přestavba
  výslovně řekne, že cíl postaví z dosavadních rozhodnutí — i v oblastech
  označených Hotovo.

## Upřesnění pro implementaci

### U1 — Přejmenování přestavby (D146)

Jedno přejmenování napříč vrstvami; význam se nemění.

| Dnes | Nově |
|------|------|
| akce `restart`, `Actions\RestartAction` | `rebuild`, `Actions\RebuildAction` |
| `Job::KIND_RESTART = 'restart'` | `Job::KIND_REBUILD = 'rebuild'` |
| `import-restart`, `Command\ImportRestartCommand` | `import-rebuild`, `Command\ImportRebuildCommand` |
| `JobSpawner::spawnRestart()` | `spawnRebuild()` |
| `NextStep::RestartFailed`, `RestartForMode` | `RebuildFailed`, `RebuildForMode` |
| `AreaAdvice::Restart`, `ACTION_RESTART = 'imports.core.restart'` | `Rebuild`, `ACTION_REBUILD = 'imports.core.rebuild'` |
| `ConversionState::$restartFailed` | `$rebuildFailed` |
| texty `restart.*`, `next.restart*`, `advice.restart`, `jobs.label.restart`, `conversion.text.restart` | `rebuild.*`, `next.rebuild*`, `advice.rebuild`, `jobs.label.rebuild`, `conversion.text.rebuild` |

Texty (cs / en):

- akce „Přestavět z rozhodnutí“ / „Rebuild from decisions“, titulek
  dialogu „Přestavět převod z rozhodnutí“ / „Rebuild the conversion from
  the decisions“, tlačítko „Přestavět“ / „Rebuild“;
- druh úlohy „Přestavba z rozhodnutí“ / „Rebuild from decisions“, štítek
  stavového řádku „Přestavuji z rozhodnutí“ / „Rebuilding from decisions“;
- rada oblasti ve stavu Data z jiného způsobu a „Další krok“
  `RebuildForMode`: „… — Přestavět z rozhodnutí“ (rada se týká
  přestavby, ne Začít od začátku).

**Staré úlohy.** Idempotentní krok v `ds-upgrade` převede řádky
`imports_core_jobs.kind = 'restart'` na `rebuild` (vzor
`AreasProvisioner` — provisionery modulů běží i v režimu převodu). Jediný
zápis do evidence úloh zůstává `Jobs\JobLog` — přidej do něj metodu
(např. `renameKind()`) a volej ji z provisioneru. `restart` z
`jobKinds.jsonc` zmizí.

Komentáře a docblocky, které „Začít znovu“ myslí jako přestavbu
(`DataSourceReset`, `DsConversionCommand`, `RawCommand`, `AreaConverter`,
`AreaConvertRules`, `AreaFocus`, `AreaState`, `PlanArea`,
`Records\RecordConverter`, `RecordStore`, `Standard\StandardContext`,
`MapStore`, `PlanActionBase`, `ResetAreaAction`, tabulky
`imports_core_*.jsonc`), přepiš na Přestavět z rozhodnutí. Najdeš je
`grep -rn -i "začít znovu\|restart" --include='*.php' --include='*.jsonc'
modules/imports src`.

### U2 — Dialog přestavby (D150)

Pořadí poznámek v dialogu `RebuildAction`:

1. **Co zůstane** (nové, první): „Zůstanou rozhodnutí převodu — {decisions}
   rozhodnutí v mapách, způsoby oblastí, {locked} oblastí označených
   Hotovo a první převáděný rok. Z nich se cíl postaví znovu — i v
   oblastech označených Hotovo.“
2. **Co se smaže** — dnešní `restart.notice.delete*` s počty tabulek
   a řádků.
3. „Chceš zahodit i rozhodnutí? Použij Začít od začátku.“
4. Běh na pozadí; zaškrtnutí jako dnes.

`{decisions}` = položky map zdroje ve stavu `approved` (všech akcí),
`{locked}` = zamčené oblasti. Počty dává `ConversionDiscard::plan()`
(U3) — oba dialogy čtou totéž. Když plán sestavit nejde, poznámka se
obejde bez čísel (vzor `resetCounts()`).

### U3 — Zahození rozhodnutí: `Areas\ConversionDiscard` (D148, D149)

Jediné místo, které ví, **co jsou rozhodnutí převodu** a jak se
zahazují. Čistý plán + provedení (vzor `DataSourceReset::plan()` /
`execute()`).

```php
final class ConversionDiscard
{
    public function plan(int $sourceId): DiscardPlan;
    /** @throws \RuntimeException zdroj neexistuje nebo je zamčený */
    public function execute(int $sourceId, DiscardPlan $plan): DiscardResult;
}
```

`DiscardPlan` (readonly): `maps` (počet map zdroje), `entries`,
`approved` (stav `approved`), `aiProposals` (`proposed_by = 'ai'` bez
ohledu na stav), `decidedAreas` (způsob ≠ `undecided`), `lockedAreas`,
`firstYear` (klíč roku, nebo `null`), `settings` (klíče, které se smažou
**a ve zdroji dat mají hodnotu**). Počty jedním dotazem na tabulku
(`MapStore`, `AreaStore` — nové čtecí metody).

`execute()` v **jedné transakci** (`NestedTransaction`):

| Co | Kudy (jediný zápis) |
|----|----|
| položky map a mapy zdroje — **jen tohoto zdroje**; mapy zamčených (uzavřených) zdrojů zůstávají | nové `MapStore::deleteMapsOf(int $sourceId)` — nejdřív položky, pak mapy |
| všechny řádky `imports_core_areas`: `mode = undecided`, `proposed_mode`, `proposed_reason`, `mode_by`, `mode_at`, `locked_by`, `locked_at`, `converted_at`, `convert_findings` = `NULL`, `locked = 0` | nové `AreaStore::resetAll()` |
| `first_fiscal_year`, `convert_from` zdroje = `NULL` | nové `RawRegistry::clearFirstYear(int $sourceId)` |
| parametry Nastavení: klíče `PlanArea::$parameters` všech oblastí druhu `settings` ∪ klíče `PlanArea::$modeParameters` všech způsobů všech oblastí, z plánu `ConversionPlan::forDataSource()` | `SettingsStore::delete()` (vzor `DataSourceReset` → `clearSettings`) |

Oblasti jsou evidence zdroje dat, ne zdroje převodu; zdroj dat má nejvýš
jeden otevřený zdroj převodu (D75), proto `resetAll()` bez filtru.

`DiscardResult` nese skutečné počty pro souhrn úlohy.

### U4 — Úloha a příkaz Začít od začátku (D146–D148)

- `Job::KIND_START_OVER = 'startOver'`, režim `MODE_ALL`;
  `jobKinds.jsonc` „Začít od začátku“ / „Start from the beginning“.
- **Sloupec `imports_core_jobs.kind` má délku 8** — `startOver` má 9
  znaků. Rozšiř na 12 a ověř, že `ds-upgrade` sloupec opravdu změní
  (`SqlGenerator`).
- Nová fáze `discard` (`jobPhases.jsonc`: „Zahození rozhodnutí“ /
  „Discarding the decisions“).
- **Pořadí fází: `discard` → `reset` → `upgrade`.** Zahození je
  transakce nad evidencí převodu a Nastavením — selže-li reset nebo
  upgrade po něm, opakované Začít od začátku doběhne bez ztráty.
  Fáze `maps`, `convert` a `records` úloha nemá.
- `shpd-ds import-start-over <kód> [--job=<id>] [--yes]` — stejné
  podmínky a potvrzení jako přestavba; výpis plánu říká, co se zahodí
  (počty z `DiscardPlan`) a co reset smaže (`ResetPlan`), a že převod
  pak začne Úvodním nastavením. Souhrn úlohy:
  „Discarded: {maps} map(s) with {entries} entries ({aiProposals} AI
  proposals), {areas} area(s) reset, first year cleared, {settings}
  setting(s) cleared. Dropped {tables} table(s).“
- **Společný kód s přestavbou se neduplikuje:** kontroly (režim převodu,
  evidence úloh, zdroj, zámek), potvrzení, `JobRun` a fáze `reset` +
  `upgrade` pod zámkem upgradu se švy pro testy (`createReset()`,
  `runUpgrade()`, `createUpgradeLock()`, `lockTimeoutSeconds()`) vytáhni
  do společného základu (např. abstraktní `Command\ConversionResetCommand`),
  `ImportRebuildCommand` a `ImportStartOverCommand` z něj dědí.
- `JobSpawner::spawnStartOver()`.

### U5 — Akce Začít od začátku (D147, D149, D150)

`Actions\StartOverAction`, id `startOver`, tabulka `imports_core_sources`,
`admin: true`, `order` hned za přestavbou. Varianta `DANGER`. Podmínky
nabídky a provedení sdílí s `RebuildAction` (dnešní `restartable()` →
společná metoda v základu, např. `resettable()`).

Dialog:

1. **Co se zahodí**: „Zahodí se všechna rozhodnutí převodu: {approved}
   schválených položek map, {aiProposals} návrhů AI, způsoby {decidedAreas}
   oblastí, {lockedAreas} označení Hotovo, první převáděný rok a {settings}
   parametrů Nastavení z oblastí nastavení.“ Návrhy AI dostanou vlastní
   větu, když jich je víc než nula: „Návrhy AI se zahodí také — jejich
   vytvoření stálo peníze.“
2. **Co se smaže** — počty tabulek a řádků jako u přestavby.
3. **Co zůstane**: „Zůstanou snímky a přílohy (nic se znovu nestahuje),
   párování zdroje, historie úloh, uživatelé, ostatní nastavení zdroje dat
   a AI.“
4. „Převod pak začne Úvodním nastavením.“ + běh na pozadí.
5. Zaškrtnutí „Rozumím, že se data zdroje dat i rozhodnutí převodu
   smažou“, tlačítko „Začít od začátku“.

Stránka Převod dat a detail zdroje nabízejí obě akce; přestavba zůstává
na svých místech (rady, „Další krok“), Začít od začátku jen jako akce
zdroje.

### U6 — Další krok a stavový řádek

- **Nedokončené Začít od začátku:** `NextStep::StartOverFailed` (úroveň
  `warning`, akce `startOver`) — „Začít od začátku se nedokončilo —
  zdroj dat může být neúplný. Spusť akci znovu.“
- Rozhoduje **poslední** úloha z druhů `rebuild` a `startOver`: jen ta
  nedokončená dá `RebuildFailed`, resp. `StartOverFailed` (starší selhaná
  úloha druhého druhu se nepočítá). `ConversionStatus` čte poslední úlohu
  obou druhů jedním dotazem (`JobLog`).
- Po úspěšném Začít od začátku vede „Další krok“ na **Úvodní nastavení**
  (`!yearChosen → NextStep::Setup`) — nic dalšího netřeba, jen ověřit
  testem.
- `ImportJobsStatusProvider`: štítek `jobs.label.startOver` „Začínám
  převod od začátku“ / „Starting from the beginning“ (ikona jako
  přestavba).
- `conversion.text.rebuild` (položka stavového řádku Převod dat):
  „Správce může převod přestavět z rozhodnutí, nebo začít od začátku —
  data zdroje dat se tím smažou.“ Neslibuje, že nastavení zůstane (D71).

### U7 — Dokumentace a nápověda

- `docs/import-converter.md` § 8: oddíl **Přestavět z rozhodnutí (D72,
  D146)** (dnešní Začít znovu, přejmenované) a nový **Začít od začátku
  (D146–D150)** s tabulkou fází a tabulkou „co se zahodí / co zůstane“;
  odkazy v úvodu dokumentu a v § 7; `ConversionDiscard` jako jediné místo
  zahození.
- `modules/imports/core/README.md` (příkazy, třídy, testy), `docs/cli.md`,
  `docs/raw-layer.md` kap. 13.7, zmínky v `docs/architecture.md`,
  `docs/ds-setup.md`, `docs/dev/claude-code-intro.md`.
- Nápověda: `help/import-dat/zacit-znovu.md` →
  `help/import-dat/prestavet-z-rozhodnuti.md` (obsah přestavby, nahoře
  odkaz „Chceš začít úplně od začátku?“) a nový
  `help/import-dat/zacit-od-zacatku.md`. Klíčová slova „začít znovu“,
  „převod od začátku“, „začít od nuly“ musí najít **oba** články (každý
  s jasnou první větou, čím se liší). Oprav `related` a odkazy
  (`help/README.md`, `co-shipard-umi.md`, `co-dnes-nejde.md`,
  `import-dat/kroky-a-oblasti.md`, `import-dat/nacteni-snimku.md`),
  `scripts/help-index.py`.
- Řádek tasku v `tasks/README.md` (sekce Import z jiných systémů).

## Testy

PHPUnit jen s úzkým `--filter`. Integrační testy jen na zdroji dat
`free` (`SHIPARD_INTEGRATION_DS_PATH`).

- **Unit `RebuildActionTest`** (z `RestartActionTest`): id, texty,
  dialog začíná poznámkou „co zůstane“ s počty; bez plánu bez čísel;
  podmínky nabídky beze změny.
- **Unit `StartOverActionTest`**: podmínky nabídky (režim převodu,
  zamčený zdroj, běžící úloha, chybějící evidence); dialog s počty,
  věta o AI jen při `aiProposals > 0`; bez zaškrtnutí chyba; založí
  úlohu `startOver` / `all` a spustí `spawnStartOver()`; selhání
  spuštění úlohu ukončí `failed`.
- **`ConversionDiscardTest`** (integrační nad `free`): plán počítá
  správně (approved, AI, oblasti, rok, jen klíče s hodnotou); provedení
  smaže mapy a položky **jen** zdroje (mapy jiného, zamčeného zdroje
  zůstanou), vrátí všechny sloupce oblastí, vymaže rok, smaže jen
  klíče z plánu (jiný parametr vrstvy C zůstane); chyba uprostřed vrátí
  vše (transakce).
- **`NextStepTest`** / `ConversionStatus`: `RebuildFailed`,
  `StartOverFailed`, rozhoduje poslední úloha obou druhů.
- **`JobLogTest`**: druh `startOver` se do `kind` vejde; přejmenování
  `restart` → `rebuild` je idempotentní (druhý běh nic nezmění).
- **`ImportJobsStatusProviderTest`**, **`PageActionsTest`**,
  **`ImportsCoreModuleTest`**: nové id akcí, příkazy, štítky.
- **Integrační `RebuildJobTest`** (z `RestartJobTest`, spouštěč
  `tests/Fixtures/raw/import-rebuild-job.php`): beze změny chování.
- **Integrační `StartOverJobTest`** (spouštěč
  `import-start-over-job.php`): po běhu jsou datové tabulky po resetu,
  mapy zdroje pryč, oblasti nerozhodnuté a odemčené, rok `NULL`, klíče
  Nastavení z plánu smazané; snímky, párování (`importSources`) a
  evidence úloh zůstaly; „Další krok“ = `Setup`; následné Úvodní
  nastavení mapy založí znovu s výchozí politikou a návrhy nad prázdným
  cílem (žádné `sameCode` na data, která reset smazal). Akce z aplikace
  i běh z konzole (`--yes`).

## Kroky (commit strategie)

1. `refactor(imports): Začít znovu jako Přestavět z rozhodnutí (#196 D146)` —
   U1, U2 (bez počtů z U3, dočasně jen poznámka „co zůstane“ bez čísel),
   přejmenování starých úloh, testy U1.
2. `feat(imports): zahození rozhodnutí převodu (#196 D148, D149)` — U3,
   počty v dialogu přestavby, `ConversionDiscardTest`.
3. `feat(imports): akce a úloha Začít od začátku (#196 D146–D150)` — U4–U6,
   testy.
4. `docs(imports): přestavba a Začít od začátku, nápověda (#196)` — U7,
   hlavička tasku, `tasks-index.py --check`, `help-index.py --check`,
   `check-sensitive.py`.

Commit a push dělá člověk.

## Hotovo když

- [x] V aplikaci, CLI, evidenci úloh, stavovém řádku a nápovědě není
      „Začít znovu“ ve smyslu přestavby — jen Přestavět z rozhodnutí;
      `grep -rn -i "import-restart\|KIND_RESTART\|RestartAction"` nic
      nenajde (mimo historické tasky).
- [x] Staré úlohy `restart` jsou po `ds-upgrade` `rebuild`, opakovaný
      upgrade nic nemění.
- [x] Dialog přestavby začíná tím, co zůstane, s počty.
- [x] Začít od začátku z aplikace i z konzole vrátí zdroj do stavu po
      načtení snímku (D148) a „Další krok“ vede na Úvodní nastavení.
- [x] Dialog Začít od začátku ukazuje počty včetně návrhů AI.
- [x] Nedokončená úloha kteréhokoli druhu má svůj „Další krok“.
- [x] Testy výše zelené (úzké filtry), `tasks-index.py --check`,
      `help-index.py --check`, `check-sensitive.py` projdou.
- [x] `docs/import-converter.md` § 8, README modulu, `docs/cli.md`
      a nápověda odpovídají kódu; hlavička tasku aktualizovaná.

## Pasti

- **`kind` má 8 znaků** — bez rozšíření sloupce se `startOver` uřízne
  nebo zápis selže. Rozšíření ověř na skutečném `ds-upgrade`, ne jen
  v JSONC.
- **Zahodit před resetem, ne po něm.** Po resetu by `ds-upgrade`
  (`AreasProvisioner`) jen doplnil chybějící řádky oblastí a selhání
  mezi fázemi by nechalo rozhodnutí na půl cesty.
- **Začít od začátku mapy neobnovuje** — bez prvního roku není období
  a obnova by neměla nad čím počítat. Mapy založí Úvodní nastavení
  (`SourceSetup`).
- **Mapy zamčených zdrojů nechat.** Mazat jen mapy zdroje, ze kterého
  se akce spouští.
- **Parametry Nastavení jen z plánu.** Klíče `clearSettings` resetu jsou
  jiná věc (ukazují na smazané řádky) — obojí se smaže, ale každé svým
  pravidlem. Ostatní nastavení zdroje dat zůstává.
- **Rada a „Další krok“ pro oblast ve stavu Data z jiného způsobu
  zůstávají u přestavby** — Začít od začátku by zahodilo rozhodnutí,
  které tam uživatel chce zachovat.
- **Jediné zápisy:** mapy jen přes `MapStore`, oblasti přes `AreaStore`,
  zdroj přes `RawRegistry`, úlohy přes `JobLog` — žádné SQL v příkazu ani
  v akci.
- **Nápověda:** po přejmenování článku musí hledání „začít znovu“ dál
  najít přestavbu i Začít od začátku — uživatelé budou hledat starý název.
- Testy nikdy nad sdíleným zdrojem dat s reálnými daty; reset jen přes
  švy (`createReset()`), jako dnes `RestartJobTest`.

## Výsledek ověření (2026-12-08)

Ověřeno na dev serveru na zdroji dat v režimu převodu (reálná kopie,
převod ze starého Shipardu — tentýž zdroj, na kterém vznikl #195):
ruční proklikání správcem a kontrola dat čtením.

- **Upgrade:** `imports_core_jobs.kind` rozšířený na 12 znaků, dřívější
  úloha `restart` převedená na `rebuild` a v tabu Úlohy pojmenovaná
  Přestavba z rozhodnutí.
- **Bez změny dat:** stránka Převod dat i detail zdroje nabízejí
  Přestavět z rozhodnutí a Začít od začátku, „Začít znovu“ nikde;
  dialog přestavby začíná tím, co zůstane (počet rozhodnutí v mapách
  a oblastí Hotovo); dialog Začít od začátku ukazuje, co se zahodí,
  bez věty o AI (návrhy AI zdroj neměl) a bez zaškrtnutí akci odmítne;
  text položky stavového řádku Převod dat zmiňuje obě akce.
- **Začít od začátku z aplikace:** úloha `startOver` doběhla `done`
  (fáze `discard` → `reset` → `upgrade`, necelých 20 s), stavový řádek
  ukazoval průběh. Souhrn: zahozeno 13 map se 4 472 položkami (0 návrhů
  AI), vráceno 20 oblastí, smazán první rok, 5 parametrů Nastavení,
  80 tabulek. Zůstal snímek (nic se nestahovalo), párování zdroje
  v `main.json`, historie úloh a systémový klíč upgradu v Nastavení.
- **Pokračování:** „Další krok“ = Úvodní nastavení, všechny oblasti
  nerozhodnuté bez Hotovo. Po Úvodním nastavení vznikly mapy znovu
  s výchozí politikou konektoru (oblast, která se dřív nepřeváděla, má
  zase `block` místo `skip`) a návrhy nad prázdným cílem — žádný
  „stejný kód“. Účet, na kterém se ukázal #195, má návrh „založit v
  cíli“.
- **Nápověda:** oba články nesou klíčové slovo „začít znovu“, v úvodu
  říkají, čím se liší, a odkazují na sebe; odkaz na starý článek nikde
  nezůstal, `help-index.py --check` projde.

#195 tím vyřešený není — Začít od začátku jen vyčistilo stav zdroje;
schválené „zmapovat“ na cíl, který zmizí, dál projde plánem oblasti
i zámkem Hotovo.
