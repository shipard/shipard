# Modul: Importy — surová vrstva (imports.core)

**Doplněk** (`"kind": "addon"`, #170) — surová vrstva importu z cizích
systémů (#185 D2): kompletní snímek databáze zdroje nahraný do samostatné
databáze jen ke čtení, evidence snímků a kontrola úplnosti příloh. Zapíná ho
správce serveru z konzole:

```bash
shpd-ds ds-module enable imports.core
```

Vypnutí hlídá kontrola `Addon\ActiveSnapshotDisableCheck` (`disableChecks`,
`docs/modules.md` kap. 5): dokud existuje aktivní snímek, vypnutí je
**zablokované** (v konzoli přebije `--force`). Bez doplňku by surové
databáze a `raw/` zůstaly bez příkazů, které je umí smazat — nejdřív
`shpd-ds raw-drop <kód>`.

Design: issue #185 (D17–D24, D26–D28). Zadání: `tasks/raw-layer-core.md`.
Specifikace: [docs/raw-layer.md](../../../docs/raw-layer.md). Postup jednoho
snímku pro člověka: [scripts/raw-pack/README.md](../../../scripts/raw-pack/README.md).

Převody (číselníky, osoby, doklady) sem nepatří — čtou surovou vrstvu a jsou
další etapy #185. Specifika konkrétního zdroje (profil baliče, popis
struktury, převody starého Shipardu) žijí v privátním modulu (D26).

## Závislosti

- `core.system`

Jádro o doplňku neví (`ModuleKindRules`). Surové databáze zná jen podle
vzoru názvu `<db zdroje dat>__raw_<n>` (`Core\Database\RawDatabaseNames`) —
tak je najde `ds-delete` i `ds-list`, i když evidence už neexistuje.

## Tabulky

| Tabulka | Popis |
|---------|-------|
| `imports_core_sources` | Zdroj převodu — kód `<kind>-<id>`, stav `open` / `locked` |
| `imports_core_snapshots` | Snímek — surová databáze, stav, změřené počty řádků, stav příloh |

Obě tabulky jsou `systemManaged` a v `keepOnReset`: evidence přežívá
`ds-reset` stejně jako surové databáze a adresář `raw/`, které popisuje.
Zapisuje jen `Raw\RawRegistry`.

## Příkazy

Všechny v `shpd-ds`, jen se zapnutým doplňkem. Popis v
[docs/cli.md](../../../docs/cli.md).

| Příkaz | Popis |
|--------|-------|
| `raw-load <balík> [--dry-run]` | Načte snímek do samostatné databáze jen ke čtení a přepne ho jako aktivní |
| `raw-list [--json]` | Zdroje převodu, aktivní snímky, stav příloh, neúspěšné pokusy |
| `raw-att-check <kód> [--json] [--show=<N>]` | Úplnost příloh aktivního snímku proti seznamu (exit 0 / 1 / 2) |
| `raw-lock <kód>` | Zamkne zdroj — další snímek nepřijme |
| `raw-drop <kód> [--yes] [--force]` | Smaže surové databáze zdroje i `raw/<kód>/`; evidence zůstává |

`raw-load` a `raw-drop` potřebují admin přístup k databázi (`server.json`)
— jsou to první příkazy `shpd-ds` s admin spojením. Admin SQL nepíše
doplněk sám; jde jen přes `Core\Database\DatabaseManager`.

## Třídy

| Třída | Role |
|-------|------|
| `Raw\SourceCode` | Jediné místo tvaru kódu zdroje `<kind>-<id>` |
| `Raw\Package\PackageManifest`, `AttachmentList`, `PackageValidator` | Balík `shpd.raw.package.v1`; `PackageValidator` je jediná validace pro `raw-load` i `--dry-run` |
| `Raw\RawRegistry` | Jediný zápis evidence, podmíněné přechody stavů |
| `Raw\SnapshotState`, `AttState`, `SourceState` | Stavy a povolené přechody snímku |
| `Raw\RawPaths` | Adresáře `raw/<kód>/{att,lists}`, vlastník zdroje dat, bezpečná cesta přílohy |
| `Raw\RawSourceLock` | Neblokující `flock` zdroje převodu |
| `Raw\Load\LoadPreflight` | Třída dat a stav zdroje — sdílí `raw-load` i `--dry-run` |
| `Raw\Load\RawLoader` | Kroky načtení: databáze, dočasný účet, kontrola, práva, přepnutí, úklid po chybě |
| `Raw\Load\DumpImporter` | Dump proudem do klienta `mariadb` / `mysql` (option file 0600, `--binary-mode`) |
| `Raw\AttachmentCheck` | Seznam snímku × soubory v `raw/<kód>/att/` |
| `Raw\RawDropper` | Smazání surové vrstvy zdroje |
| `Raw\RawSnapshotReader` | **Čtení pro převody**: spojení jen pro `SELECT`, cesty příloh, stav příloh |
| `Addon\ActiveSnapshotDisableCheck` | Kontrola před vypnutím doplňku |

Převody z jiných modulů čtou surovou vrstvu jen přes `RawSnapshotReader`
(modul převodu na `imports.core` závisí).

## Adresáře ve zdroji dat

```
raw/<kód>/att/            přílohy zdroje ve struktuře zdroje (plní rsync)
raw/<kód>/lists/<n>.tsv   seznam příloh snímku n
raw/<kód>/.lock           zámek zdroje převodu
```

`raw/` leží vedle `att/` na stejném filesystému (převzetí přílohy může být
hardlink) a hlídá ho `doctor` i `fix-permissions` (`PermissionSpec`).

## Konfigurace

| cfgItem | Obsah |
|---------|-------|
| `imports.core.sourceStates` | Stav zdroje převodu (`Raw\SourceState`) |
| `imports.core.snapshotStates` | Stav snímku a jeho přechody (`Raw\SnapshotState`) |
| `imports.core.attStates` | Stav příloh snímku (`Raw\AttState`) |
| `imports.core.texts` | Texty mimo viewer a formulář (kontrola před vypnutím) |

## Testy

- `tests/Unit/Module/Imports/Core/` — deklarace doplňku, kód zdroje,
  manifest, seznam příloh, validace balíku, přechody stavů, cesty a kontrola
  příloh.
- `tests/Integration/Imports/` — balič proti skutečné databázi, `raw-load`
  a ostatní příkazy. Potřebují zdroj dat třídy `free` se zapnutým doplňkem
  a admin přístup k databázi (`tests/Integration/README.md`).
- `scripts/raw-pack/tests/` — čisté funkce baliče (`python3 -m unittest
  discover -s tests`).

## Co přijde

Převody (fiskální roky, číselníky, osoby, doklady) a převodní tabulky,
převzetí příloh hardlinkem do `att/`, UI evidence, automatický transport
balíku a synchronizace příloh, odemčení zamčeného zdroje — další etapy #185.
