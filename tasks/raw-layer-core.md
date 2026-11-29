# Task: Surová vrstva — balík, načtení snímku, evidence a práva (`imports.core`)

**Stav:** hotovo — #185 etapa 1 (D17–D24, D26–D28), 2026-11-29

**Issue:** #185

**Cíl:** Do zdroje dat půjde nahrát kompletní snímek databáze cizího systému
jako **surová vrstva**, ze které budou číst převody (#185 D2). K tomu patří
přílohy zdroje, které se synchronizují boční cestou. Na straně zdroje se nic
nevyvíjí. Balík (dump + seznam příloh) vyrobí obecný balič ze standardních
nástrojů. Nový Shipard ho ověří, nahraje do samostatné databáze jen ke čtení
a snímek zaeviduje. Přílohy se přenesou samostatně (rsync) přímo do surové
vrstvy a jejich úplnost se zkontroluje proti seznamu. Převody samotné
(číselníky, osoby, doklady) jsou mimo rozsah.

## Před implementací přečti

- issue #185: popis (D1–D14) a komentáře s D15–D28
- `docs/modules.md`: kap. 9 Doplňky (`kind: addon`, `commands`,
  `keepOnReset`, `disableChecks`); kap. 10 jen pro orientaci (konektor
  starého Shipardu bude privátní modul, D26)
- `docs/table-definitions.md`: definice tabulek, `tableId`
- `docs/attachments.md` § 3: úložiště příloh `att/`, vedle něj vznikne `raw/`
- `docs/cli.md`: tvar popisu příkazů `shpd-ds`
- `src/Core/Database/DatabaseManager.php`: admin spojení, `CREATE DATABASE`,
  granty, `listDatabaseGrants()`, `revokeDatabasePrivileges()`, `dropDatabase()`
- `src/Command/Server/DsDeleteCommand.php`: mazání databáze a grantů
  ostatních účtů
- `src/Command/DataSource/DsResetCommand.php`: `keepOnReset`, čištění `att/`
- `src/Core/Config/DataSourceConfig.php`: název databáze, uživatel,
  `getDataClass()`
- `src/Core/Process/CapturedProcess.php`: spouštění externích nástrojů
- `modules/economy/salesRegistration/module.jsonc`: vzor doplňku
  s příkazy a kontrolou před vypnutím

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D2** — Tři vrstvy. Surová data jsou kompletní data zdroje, oddělená
  od živého modelu a needitovatelná.
- ✓ **D10** — Ze zdroje jen transport. Logika je výhradně v Novém Shipardu.
- ✓ **D11** — Surová vrstva = databáze + přílohy. Její smazání nesmí smazat
  nic, na co nový zdroj dat odkazuje.
- ✓ **D17** — Balík = `manifest.json` + dump databáze, vyrobený
  standardními nástroji. Co do balíku patří, určuje profil zdroje. Strom
  příloh v balíku nahradila D28.
- ✓ **D18** — Každý snímek má samostatnou databázi `<db zdroje dat>__raw_<n>`
  na stejném serveru. Uživatel zdroje dat na ni má jen `SELECT`, zapisuje
  jen loader. `ds-delete` maže i surové databáze.
- ✓ **D19** — Přílohy jsou v `data-sources/{id}/raw/<zdroj>/att/` ve
  struktuře zdroje, na stejném filesystému jako `att/`, a doplňují se
  přírůstkově. Způsob přenosu a kontroly upravila D28.
- ✓ **D20** — Výměna snímku je atomická. Převody čtou jen aktivní snímek.
  Zamčený zdroj další snímek nepřijme.
- ✓ **D21** — Profil zdroje: výchozí vynechá balast (logy, cache), zbytek
  vezme celý.
- ✓ **D22** — Surová data jsou vždy reálná. Do zdroje dat s třídou `free`
  se nenahrají.
- ✓ **D24** — Zálohy. Tady jen dokumentace pravidla.
- ✓ **D26** — Jádro je ve veřejném repu jako doplněk. Specifika starého
  Shipardu (profil, popis struktury, převody) patří do privátního modulu.
- ✓ **D27** — Balík se v první etapě vyrábí a přenáší ručně.
- ✓ **D28** — Přílohy mimo balík. Balík nese jen seznam příloh (relativní
  cesta, velikost). Soubory se synchronizují samostatně (typicky `rsync`)
  přímo do `raw/<zdroj>/att/`, a to až po dumpu: přílohy jen přibývají,
  takže pak existuje každý soubor, na který snímek odkazuje. Úplnost
  ověřuje `raw-att-check` proti seznamu, integritu přenosu nástroj přenosu.

## Upřesnění pro implementaci

- **U1 — Modul.** Doplněk `imports.core` (`modules/imports/core/`,
  `"kind": "addon"`), nová skupina `imports`, závislost `core.system`.
  Zapíná se `shpd-ds ds-module enable imports.core`. Příkazy `raw-*`
  patří jen tomuto modulu (`commands` v `module.jsonc`). Modul má README.

- **U2 — Kód zdroje převodu.** Kód má tvar `<kind>-<id>`. `kind` odpovídá
  `[a-z][A-Za-z0-9]{1,30}` (např. `oldShipard`), `id` odpovídá
  `[A-Za-z0-9-]{1,40}` (ID v cizím systému). Kód je klíčem zdroje
  v evidenci a zároveň názvem adresáře `raw/<kód>/`. V názvu databáze se
  neobjevuje, ta nese jen id snímku (U6).

- **U3 — Balík** je adresář:

  ```
  <balík>/
  ├── manifest.json
  ├── database.sql.gz
  └── attachments.tsv      # jen se seznamem příloh: <relativní cesta>\t<bajty>
  ```

  `manifest.json`:

  ```jsonc
  {
      "format": "shpd.raw.package.v1",
      "source": { "kind": "oldShipard", "id": "11111111111111",
                  "name": "…", "version": "…" },   // name a version nepovinné
      "snapshotAt": "2026-11-29T10:15:00+01:00",
      "synthetic": false,                           // true = vygenerovaná testovací data
      "profile": "default",
      "database": {
          "file": "database.sql.gz", "bytes": 0, "sha256": "…",
          "tables": ["…"],                          // BASE TABLE v dumpu
          "excludedTables": ["…"],                  // vynechané profilem
          "nonTransactionalTables": ["…"]           // mimo InnoDB, viz U4
      },
      "attachments": { "list": "attachments.tsv",
                       "files": 0, "bytes": 0 }     // celý blok nepovinný
  }
  ```

  Manifest nenese počty řádků. Počty spočítané baličem by nebyly ze
  stejného okamžiku jako dump, takže je změří až loader po načtení (U5
  krok 6). Validaci manifestu a seznamu příloh drží jedna třída na straně
  PHP, kterou používají `raw-load` i `--dry-run`.

- **U4 — Balič `scripts/raw-pack/raw-pack-mysql.py`.** Samostatný Python 3,
  jen standardní knihovna. Běží na zdrojovém serveru, kde Nový Shipard
  není.
  - **Parametry:** `--defaults-file <option file s přístupem k DB>` (heslo
    nikdy v argumentu ani v proměnné prostředí), `--database`,
    `--source-kind`, `--source-id`, `[--source-name]`,
    `[--source-version]`, `--profile <soubor.json>`,
    `[--attachments-dir <adresář>]`, `--out <adresář balíku>`
    (nesmí existovat), `[--synthetic]`.
  - **Výběr tabulek:** jen `BASE TABLE` podle `information_schema`, minus
    profil (`excludeTables` přesné názvy, `excludeTablePatterns` jako SQL
    `LIKE`).
  - **Dump:** `mysqldump` nebo `mariadb-dump`, podle toho, co je na
    serveru. Bez `--databases` (dump nesmí obsahovat `USE` ani
    `CREATE DATABASE`), bez triggerů, rutin a událostí. Přepínače
    `--single-transaction --quick --skip-lock-tables --hex-blob
    --default-character-set=utf8mb4`. Výstup proudem do gzip, z něj
    sha256.
  - **Kontrola dumpu:** dump musí skončit řádkem `-- Dump completed`,
    jinak balič skončí chybou a balík smaže.
  - **Tabulky mimo InnoDB** se zapíšou do `nonTransactionalTables`
    a balič je vypíše jako varování. Jejich snímek nemusí být konzistentní
    se zbytkem, u živého zdroje je to informace, ne chyba.
  - **Seznam příloh** (D28): s `--attachments-dir` projde balič adresář
    a zapíše každý běžný soubor do `attachments.tsv` (cesta relativní ke
    kořeni příloh, velikost ze `stat`). Soubory **nekopíruje a nehešuje**,
    stejně jako jiné typy souborů. Symlinky do seznamu nejdou, balič je
    jen spočítá a vypíše jako varování. Seznam se dělá po dumpu.
  - **Profil:** `{"name": "…", "excludeTables": [], "excludeTablePatterns": []}`.
    Ukázka s obecnými vzory je v `scripts/raw-pack/profile.example.json`.
    Profil starého Shipardu je v privátním repu (D26), sem nepatří.
  - **README u skriptu:**
    - jak vytvořit option file s právy 0600,
    - jak balík přenést,
    - pořadí kroků: balič → přenos balíku → `raw-load` → synchronizace
      příloh → `raw-att-check`,
    - vzorový `rsync` příloh s pravidly: `rsync -a --safe-links`, **bez
      `--inplace` a bez `--delete`**, vlastník přes `--chown` nebo
      následný `shpd-server fix-permissions`. Bez `--inplace` rsync zapíše
      do dočasného souboru a přejmenuje ho, takže vznikne nový inode
      a hardlinky převzatých příloh zůstanou nedotčené (D11). Bez
      `--delete` se v surové vrstvě nic nesmaže.
    - Před `raw-drop` a po `raw-lock` je potřeba naplánovanou
      synchronizaci zastavit.

- **U5 — `shpd-ds raw-load <balík> [--dry-run]`.** Pořadí:
  1. **Třída dat (D22).** Zdroj dat `free` a manifest bez
     `synthetic: true` → odmítnout s vysvětlením. Syntetický balík smí
     do kterékoli třídy.
  2. **Manifest** podle U3. Soubor dumpu existuje, sha256 a velikost
     sedí, dump končí `-- Dump completed`. **Seznam příloh**: každý řádek
     má relativní cestu bez `..`, bez úvodního `/` a bez duplicit
     a celočíselnou velikost. Počet a součet velikostí sedí s manifestem.
     Soubory se v tomto kroku nekontrolují (U8).
  3. **Zdroj převodu** se dohledá v evidenci podle `source.kind`
     + `source.id`, případně se založí. Zamčený zdroj → odmítnout.
  4. **Zámek** per zdroj: `flock` na `raw/<kód>/.lock`. Souběžné načtení
     téhož zdroje se odmítne a nečeká se.
  5. **Databáze.** Snímek se zaeviduje ve stavu `loading`. Admin spojení
     založí `<db zdroje dat>__raw_<id snímku>` a **dočasný účet** s `ALL`
     jen na tuto databázi (náhodné heslo). Dump se nahraje klientem
     `mysql`/`mariadb` pod dočasným účtem, rozbalený proudem.
     Přihlašovací údaje jdou přes dočasný option file s právy 0600, nikdy
     přes argument nebo proměnnou prostředí. Klient běží
     s `--max-allowed-packet=1G`. Dočasný účet se smaže vždy, i při
     chybě. Proč dočasný účet: kdyby dump obsahoval `USE` nebo
     `CREATE DATABASE`, nezasáhne nic mimo surovou databázi, protože na
     nic jiného nemá práva. SQL mód se bere z hlavičky dumpu. Starší
     zdroje mají nulová data (`0000-00-00`) a ta se musí nahrát (test).
  6. **Kontrola po načtení.** Seznam tabulek v databázi = `database.tables`
     z manifestu. Počty řádků per tabulka (`COUNT(*)`) a velikost
     databáze se uloží do evidence.
  7. **Práva.** Uživatel zdroje dat dostane na surovou databázi jen
     `SELECT`. Účty, které mají práva na databázi zdroje dat (podle
     `listDatabaseGrants()`, kromě uživatele zdroje dat), dostanou taky
     jen `SELECT`, typicky čtecí účet vývojáře.
  8. **Seznam příloh** snímku se uloží do `raw/<kód>/lists/<id snímku>.tsv`
     a založí se `raw/<kód>/att/`, pokud chybí (vlastník a práva jako
     u `att/`). Do `att/` surové vrstvy loader nikdy nezapisuje ani z něj
     nemaže, to dělá jen synchronizace příloh a `raw-drop`. Stav příloh
     nového snímku je `unchecked`.
  9. **Přepnutí (D20).** Nový snímek přejde do stavu `active`, předchozí
     aktivní snímek zdroje se smaže (`DROP DATABASE`, jeho seznam
     z `lists/`, stav `dropped`). Při chybě v krocích 5–8 se nová databáze
     i seznam smažou, snímek přejde do stavu `failed` s důvodem
     a předchozí aktivní snímek zůstane beze změny.

  `--dry-run` udělá jen kroky 1–3 a nic nezapíše. Načtení i chyba se
  zapíšou do logu zdroje dat. Příkaz vypisuje průběh (tabulky), protože
  načtení velkého zdroje trvá minuty. Na konci vypíše cílovou cestu pro
  synchronizaci příloh (`raw/<kód>/att/`) a připomene `raw-att-check`.

- **U6 — Evidence** (tabulky modulu, **obě v `keepOnReset`**, aby evidence
  přežila `ds-reset` stejně jako surové databáze):
  - `imports_core_sources`: `code` (unikátní, U2), `source_kind`,
    `source_ext_id`, `name`, `state` (`open` / `locked`), `locked_at`,
    `locked_by`, časy vzniku a změny.
  - `imports_core_snapshots`: `source` (vazba), `db_name`, `state`
    (`loading` / `active` / `failed` / `dropped`), `snapshot_at`
    (z manifestu), `loaded_at`, `manifest` (JSON), `tables_count`,
    `rows_total`, `table_rows` (JSON tabulka → počet), `db_bytes`,
    `att_files`, `att_bytes` (ze seznamu), `att_state` (`none` bez
    seznamu / `unchecked` / `complete` / `incomplete`), `att_checked_at`,
    `att_missing`, `att_size_mismatch`, `error_text`.

  UI v této etapě nevzniká, evidenci ukazuje `raw-list`.

- **U7 — `shpd-ds raw-list [--json]`.** Zdroje převodu a jejich snímky:
  - kód a stav zdroje,
  - aktivní snímek: čas snímku, čas načtení, tabulky, řádky, velikost DB,
  - přílohy: počet a velikost podle seznamu, stav, čas poslední kontroly
    a cesta `raw/<kód>/att/`,
  - neúspěšné pokusy s důvodem.

- **U8 — `shpd-ds raw-att-check <kód> [--json] [--show=<N>]`** (D28).
  Porovná seznam aktivního snímku se soubory v `raw/<kód>/att/`:
  - soubor ze seznamu chybí → `missing`,
  - soubor má jinou velikost → `sizeMismatch`,
  - soubor navíc → jen počet, není chyba (přílohy novější než snímek,
    dočasné soubory rsync).

  Výsledek (počty, `att_state`, `att_checked_at`) se uloží do evidence
  snímku. Výpis ukáže počty a prvních N cest u každé kategorie
  (výchozí 20). Exit 0 = kompletní, 1 = nálezy, 2 = bez aktivního snímku
  nebo bez seznamu. Příkaz jen čte a smí běžet souběžně se
  synchronizací, ale výsledek pak platí jen k okamžiku kontroly.
  Kontrolní součty se tu neověřují. Hlubší kontrolu proti součtům zdroje
  může dělat konektor.

- **U9 — `shpd-ds raw-lock <kód>`.** Zamkne zdroj po rozhodném dni (D20),
  další `raw-load` ho odmítne. Odemčení v této etapě není (Otevřené
  otázky).

- **U10 — `shpd-ds raw-drop <kód> [--yes] [--force]`.** Smaže všechny surové
  databáze zdroje i adresář `raw/<kód>/` a snímky přejdou do stavu
  `dropped`. Záznamy evidence zůstávají jako historie. Zamčený zdroj jen
  s `--force`. Neinteraktivně bez `--yes` nic nemaže. Převzaté přílohy
  (hardlinky v `att/`) smazání přežijí samy.

- **U11 — Vazby na zbytek systému.**
  - `ds-delete` najde surové databáze **podle vzoru názvu**
    `<db zdroje dat>__raw_%` (`information_schema`, admin), ne podle
    evidence, která už nemusí existovat. Odebere jejich granty a smaže je
    stejným postupem jako hlavní databázi. Výpis plánu je ukáže.
  - `ds-reset` surovou vrstvu nemaže: evidence je v `keepOnReset`,
    surové databáze nejsou tabulkami zdroje dat a `raw/` se nečistí.
    Ověřit testem.
  - `ds-list --json` u zdroje dat přidá počet surových databází (podle
    vzoru názvu).
  - Kontrola před vypnutím doplňku (`disableChecks`) zablokuje vypnutí,
    dokud existuje aktivní snímek. Nejdřív je potřeba `raw-drop`.
  - `shpd-server fix-permissions --dry-run` musí pokrýt `raw/` stejně
    jako `att/`.

- **U12 — Čtení pro převody.** Služba `RawSnapshotReader`:
  - `forSource(<kód>)` vrátí spojení na aktivní surovou databázi pod
    uživatelem zdroje dat (jen `SELECT`). Bez aktivního snímku vyhodí
    srozumitelnou výjimku.
  - `attachmentPath(<relativní cesta>)` vrátí absolutní cestu
    v `raw/<kód>/att/` a odmítne cestu, která z adresáře vyleze (`..`,
    absolutní cesta, symlink ven).
  - `attachmentState()` vrátí stav příloh aktivního snímku (U6).

  Zápis služba nenabízí. Převody, které přílohy potřebují (doklady), budou
  vyžadovat stav `complete`. Převody číselníků a osob přílohy nepotřebují.

- **U13 — Dokumentace.** `docs/raw-layer.md`:
  - balík, manifest a seznam příloh,
  - balič a profil,
  - postup jednoho snímku a pořadí kroků (D28) s pravidly pro `rsync`
    z U4,
  - příkazy a práva,
  - životní cyklus snímku a stav příloh,
  - pravidlo záloh D24: dokud zdroj běží, surové databáze a `raw/` do
    běžných záloh nemusí; po vypnutí zdroje musí, včetně hardlinků.

  Dál `docs/cli.md`, README modulu a řádek v tabulce Dokumentace
  a v přehledu příkazů `shpd-ds` v `CLAUDE.md`.

## Mimo rozsah

- Převody (fiskální roky, číselníky, osoby, doklady) a převodní tabulky:
  další etapy #185.
- Převzetí příloh hardlinkem do `att/`: patří k převodu dokladů.
- UI evidence surové vrstvy.
- Automatický transport balíku a automatická synchronizace příloh
  (D27, D28).
- Kontrola příloh proti kontrolním součtům zdroje: konektor.
- Profil, popis struktury a převody starého Shipardu: privátní modul
  (D26), samostatný task v privátním repu.
- Rozdílový převod (D25), detekce osiřelých surových databází v `doctor`.
- Samotné nastavení záloh (D24 jen v dokumentaci).

## Kroky (commit strategie)

1. Doplněk `imports.core`: `module.jsonc`, tabulky evidence (U6)
   s `keepOnReset`, README.
2. Balič `scripts/raw-pack/` (U4) + ukázkový profil a README; třída
   validace manifestu a seznamu příloh (U3, U5 krok 2) s unit testy.
3. `raw-load` (U5) včetně práv, seznamu příloh a přepnutí; integrační
   testy.
4. `raw-att-check` (U8), `raw-list`, `raw-lock`, `raw-drop` (U7, U9, U10),
   `RawSnapshotReader` (U12), kontrola před vypnutím doplňku.
5. `ds-delete`, `ds-reset`, `ds-list`, `fix-permissions` (U11).
6. Dokumentace (U13), `python3 scripts/tasks-index.py`, stav tasku.

## Testy

- **Unit:**
  - validace manifestu (chybějící pole, špatný formát, `synthetic`),
  - validace seznamu příloh (`..`, absolutní cesta, duplicita,
    nečíselná velikost, nesoulad počtu nebo součtu s manifestem),
  - kód zdroje (U2), název databáze, přechody stavů snímku,
  - `attachmentPath` (odmítne `..`, absolutní cestu, symlink ven).
- **Integrační** (dev, zdroj dat `free`, admin přístup k DB ze
  `server.json`): malá testovací databáze se založí přes admin spojení,
  balič z ní vyrobí balík a `raw-load` ho načte. Fixtury v
  `tests/Fixtures/raw/`, všechno syntetické (`synthetic: true`). Testovací
  databáze a surové databáze se po testu smažou. Pokrýt:
  - načtení a přepnutí druhého snímku (první databáze i seznam zmizí),
  - chyba při načtení nechá předchozí aktivní snímek,
  - nesyntetický balík do `free` je odmítnut,
  - špatný sha256 a nedokončený dump jsou odmítnuty,
  - dump s `USE` jiné databáze nebo s `CREATE DATABASE` selže, jiná
    databáze zůstane nedotčená a dočasný účet je pryč,
  - řádek s datem `0000-00-00` se nahraje,
  - uživatel zdroje dat má na surovou databázi jen `SELECT` (`INSERT` selže),
  - balič zapíše seznam příloh bez kopírování, symlink do seznamu nepřijde,
  - `raw-att-check`: test sám zkopíruje soubory do `raw/<kód>/att/`
    (simulace synchronizace) a ověří stavy `incomplete` (chybějící
    soubor, jiná velikost) a `complete`; soubor navíc je jen počet,
  - nový snímek se soubory v `raw/<kód>/att/` nic neudělá,
  - `ds-reset` surovou vrstvu zachová, `raw-drop` ji smaže.
- PHPUnit vždy s úzkým `--filter`.

## Hotovo když

- [x] `shpd-ds ds-module enable imports.core` doplněk zapne, příkazy `raw-*`
      existují jen se zapnutým doplňkem
- [x] balič vyrobí balík z databáze MariaDB podle profilu, s kontrolou
      dokončení dumpu a se seznamem příloh bez kopírování souborů
- [x] `raw-load` načte balík do samostatné databáze, změří řádky, nastaví
      práva jen `SELECT`, uloží seznam příloh a atomicky přepne snímek
- [x] `raw-att-check` ověří úplnost příloh proti seznamu a výsledek uloží
- [x] všechna odmítnutí a chybové cesty z Testů projdou
- [x] `raw-list`, `raw-lock`, `raw-drop` fungují podle U7, U9, U10
- [x] `ds-delete` smaže surové databáze i jejich granty, `ds-reset` je
      zachová, `ds-list --json` je ukáže, vypnutí doplňku s aktivním
      snímkem je zablokované
- [x] `RawSnapshotReader` čte aktivní snímek, přílohy a jejich stav jen
      pro čtení
- [x] README baliče popisuje postup snímku a pravidla `rsync`,
      dokumentace podle U13
- [x] cílené PHPUnit testy prochází, hlavička tasku aktualizovaná

Načtení reálného balíku ze starého Shipardu do zdroje dat `realCopy`
a první synchronizaci příloh pouští po dokončení člověk ručně (D27, D28).

## Odchylky od zadání

- **`ds-reset` je ověřený unit testem**, ne integračně
  (`DsResetCommandTest::testRawLayerDirectorySurvivesTheReset` + deklarace
  `keepOnReset` v `ImportsCoreModuleTest`). Skutečný `ds-reset` by smazal
  data sdíleného zdroje dat pro integrační testy.
- **`ds-list --json` poprvé sahá do databáze** — jeden dotaz přes admin
  spojení pro celý server. `rawDatabases` je `null`, když server neodpoví.
- **`ds-delete` maže i zapomenuté dočasné účty** nahrávání
  (`<db uživatel>_r<n>`). Účet s `ALL` na smazanou databázi by jinak po
  zabitém `raw-load` zůstal.
- **`RawSnapshotReader` je vázaný na zdroj**: `forSource()` vrací čtenáře
  a spojení dává `connection()`. Bez vazby by `attachmentPath()` neměla kód
  zdroje.
- **Klient běží s `--binary-mode` a čte jen dočasný option file**
  (`--defaults-file`). Zadání to neříká; bez toho by dump mohl spouštět
  příkazy klienta (`system`) a cizí `~/.my.cnf` podstrčit jiný účet.
- **Grant na surovou databázi má escapovaný název** (`a\_b`). Bez escapu
  je `_` v `GRANT` zástupný znak.
- **Zbytek po zabitém načtení** (snímek `loading`) uklidí další `raw-load`
  téhož zdroje pod zámkem.

## Otevřené otázky

- **Odemčení zamčeného zdroje** (chybné zamčení po rozhodném dni) v této
  etapě není. Když bude potřeba, přidá se s výslovným potvrzením
  a záznamem v logu.
