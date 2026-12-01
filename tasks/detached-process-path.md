# Task: Odpojené procesy a hledání nástrojů s pevným systémovým PATH

**Stav:** hotovo — 2026-12-01, #185 D64; ověření tlačítka Načíst nový snímek na dev serveru zbývá člověku (poslední bod „Hotovo když“)

**Issue:** #185 (D58, D64); týká se i #178 (Doplňky) a spawnerů pošty

**Cíl:** Úloha spuštěná tlačítkem „Načíst nový snímek“ na dev serveru
skončila chybou „Database client not found — install mariadb-client
(mariadb or mysql in PATH)“. Z konzole stejný `raw-fetch` projde.

**Příčina:**

- Pool PHP-FPM běží s výchozím `clear_env = yes`, takže request nemá
  `PATH`.
- `DetachedProcess::spawn()` předá prostředí odpojenému procesu beze
  změny.
- `ssh` a `rsync` se přesto našly, protože `execvp` bez `PATH` hledá ve
  výchozí cestě (`/bin:/usr/bin`).
- `DumpImporter::clientBinary()` ale hledá klienta databáze ručně
  v `getenv('PATH')`, a to bylo prázdné.

Stejné riziko mají všechny odpojené procesy z requestu: změna doplňků,
předzpracování a analýza pošty, úlohy dashboardu a úlohy převodu.

Vzor řešení už v kódu je. Aktualizace vývojového serveru
(`UpdateEnvironment`) i cron (`CronProvisioner`) dávají potomkům pevný
`PATH`. Chybí to jen u `DetachedProcess`. Ruční hledání nástrojů je
navíc na třech místech, každé s jinou záložní cestou.

## Před implementací přečti

- `src/Core/Process/DetachedProcess.php` a jeho volající:
  - `src/Core/Module/AddonChangeSpawner.php`,
  - `src/Core/DevJobs/JobLauncher.php`,
  - `src/Api/Controller/DevUpdatesController.php`,
  - `modules/core/mail/src/Preprocess/PreprocessSpawner.php`,
  - `modules/core/mail/src/Analysis/AnalysisSpawner.php`,
  - `modules/imports/core/src/Jobs/JobSpawner.php`
- `src/Core/DevUpdate/UpdateEnvironment.php` (`DEFAULT_PATH`, `findTool()`),
  `src/Core/Server/CronProvisioner.php` (PATH v `/etc/cron.d/shipard`)
- `src/Command/Server/DoctorCommand.php` (`findBinary()`),
  `modules/imports/core/src/Raw/Load/DumpImporter.php` (`clientBinary()`)
- `tasks/import-fetch-job.md` (U2) a jeho integrační test úlohy

## Rozhodnutí

- **D64 — Odpojený proces bez `PATH` dostane pevný systémový `PATH`.**
  Výchozí cesta je `/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin`,
  stejná jako u cronu a aktualizace vývojového serveru.
  - Proces spuštěný z requestu PHP-FPM tak najde stejné systémové
    nástroje jako z konzole.
  - Z konzole se neprázdný `PATH` dědí beze změny. Úlohy dashboardu
    spuštěné z terminálu můžou spoléhat na nástroje uživatele (Node z nvm).
  - Hledání nástrojů v PHP jde přes jedno místo s touto výchozí cestou.

## Upřesnění pro implementaci

- **U1 — `Core\Process\SystemPath`.**
  - Konstanta `DEFAULT`.
  - Metoda `findTool(string $name, ?string $path = null): ?string`:
    chybějící nebo prázdný `$path` znamená `getenv('PATH')`. Když je
    prázdný i ten, použije se `DEFAULT`. Vrací absolutní cestu
    spustitelného souboru, nebo `null`.
  - Používají ji:
    - `UpdateEnvironment` (`DEFAULT_PATH` zůstane jako alias na
      `SystemPath::DEFAULT`, `findTool()` deleguje),
    - `CronProvisioner` (konstanta),
    - `DoctorCommand::findBinary()`,
    - `DumpImporter::clientBinary()`.
- **U2 — `DetachedProcess::spawn()`** předá potomkovi zděděné proměnné
  prostředí. Když `PATH` chybí nebo je prázdný, nastaví
  `PATH = SystemPath::DEFAULT`. Jiné proměnné nepřidává ani neubírá.
  Volající se nemění.
  - **Jak** (zjištěno při implementaci na dočasném PHP-FPM s `clear_env`):
    `PATH` se doplní do prostředí rodiče jen na dobu spawnu (`putenv`,
    pak zpět) a `proc_open` dostane prostředí beze změny. Pole prostředí
    složené z `getenv()` použít nejde — v requestu `getenv()` vrací
    i parametry FastCGI, takže by hlavička `Authorization` skončila
    v prostředí odpojeného procesu.
  - `PATH` procesu se čte přes `getenv('PATH', true)`: bez druhého
    argumentu vrátí v requestu i parametr FastCGI, který proces nemá.
- **U3 — Dokumentace.** Jedna věta o pevném `PATH` odpojených procesů:
  - v docblocku `DetachedProcess`,
  - v `docs/modules.md` kap. 9 (Změna na pozadí),
  - v kapitole Přenos v `docs/raw-layer.md` (úlohy převodu).

## Testy

- **Unit `SystemPathTest`:** nalezení v zadané cestě, záložní cesta při
  prázdném `PATH`, nespustitelný soubor se ignoruje.
- **Unit `DetachedProcessTest`:** potomek zapíše svůj `PATH` do souboru.
  - Rodič bez `PATH` (`putenv('PATH')` v testu, pak obnovit) → potomek
    má `SystemPath::DEFAULT`.
  - Rodič s `PATH` → potomek ho zdědí.
- **Integrační test úlohy převodu** (`tasks/import-fetch-job.md`) nově
  spouští úlohu s rodičem **bez `PATH`**, jako PHP-FPM. Úloha skončí
  `done` a snímek se načte. Tenhle případ chyběl, a proto chyba prošla
  testy.
- **Strážní `SystemPathUsageTest`:** ve zdrojích `src/` a modulů žádné
  `getenv('PATH')`, `$_SERVER['PATH']` ani další pevný seznam cest mimo
  `Core\Process\`. Pomocníci `hasTool()` v testech hledají přes
  `SystemPath::findTool()`.

## Kroky (commit strategie)

1. `SystemPath`, `DetachedProcess` a přechod volajících (U1, U2) + testy
   + dokumentace (U3), `python3 scripts/tasks-index.py`, stav tasku.

## Hotovo když

- [x] odpojený proces z requestu má systémový `PATH`, z konzole se `PATH`
  dědí (test)
- [x] nástroje se v PHP hledají jen přes `SystemPath`
- [x] integrační test úlohy převodu běží s rodičem bez `PATH` a prochází
- [ ] ověření na dev serveru (dělá člověk): tlačítko Načíst nový snímek nad
  zdrojem převodu doběhne, další krok ani stavový řádek nehlásí chybu
