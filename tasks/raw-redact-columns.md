# Task: Surová vrstva — vymazání sloupců s tajemstvím při načtení snímku

**Stav:** hotovo — #185 D39, 2026-11-29

**Issue:** #185 (D17, D18, D21, D39)

**Cíl:** Surová vrstva je úplná kopie cizího systému, takže nese i jeho
tajemství. U starého Shipardu to jsou API tokeny bankovních účtů, heslo
certifikátu EET a klíče webových serverů. Čtení surové databáze má uživatel
zdroje dat i čtecí účet vývojáře.

Profil zdroje proto dostane seznam sloupců s tajemstvím. Balič ho zapíše do
manifestu a `raw-load` ty sloupce po nahrání dumpu vynuluje **dřív, než
komukoli přidělí čtení**. Obojí navíc upozorní na sloupce, které podle názvu
vypadají jako tajemství a v profilu chybí.

## Před implementací přečti

- issue #185: komentář s D39
- `docs/raw-layer.md` (balík, manifest, načtení, bezpečnost),
  `scripts/raw-pack/README.md` (profil)
- `scripts/raw-pack/raw-pack-mysql.py`: `load_profile()`, výběr tabulek, manifest
- `modules/imports/core/src/Raw/Package/PackageManifest.php`, `PackageValidator.php`
- `modules/imports/core/src/Raw/Load/RawLoader.php`: pořadí kroků, `discard()`
- `modules/imports/core/tables/imports_core_snapshots.jsonc`,
  `modules/imports/core/src/Command/RawListCommand.php`
- testy surové vrstvy: `tests/Integration/Imports/RawLayerTestCase.php`,
  `RawLoadCommandTest.php`, `RawPackScriptTest.php`, fixtury `tests/Fixtures/raw/`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D21** — Co do balíku patří, určuje profil zdroje. Čisté tabulky tajemství (hesla, sessions) profil vynechává celé.
- ✓ **D39** — Sloupce s tajemstvím jmenuje profil (`redactColumns`) a balič je zapíše do manifestu. `raw-load` je po nahrání vynuluje dřív, než přidělí čtení, a evidence zaznamená, co se vymazalo. Balič i loader upozorní na podezřelé sloupce, které v profilu chybí. Vymazání už při balení se nedělá, protože `mysqldump` sloupec vynechat neumí.

## Upřesnění pro implementaci

- **U1 — Profil.** Nové nepovinné pole:

  ```json
  "redactColumns": {
      "bank_accounts": ["api_token", "api_token_uploads"],
      "registrations": ["cert_password"]
  }
  ```

  - Klíč je přesný název tabulky, hodnota neprázdný seznam přesných názvů sloupců.
  - Chybný tvar je chyba profilu.
  - Profil se používá napříč zdroji s různou sadou modulů. Proto tabulka, která ve zdroji není, nebo ve výběru dumpu chybí (vynechaná profilem), se přeskočí s varováním. Sloupec, který v existující tabulce není, taky s varováním.
  - Upravit `profile.example.json` a README baliče.

- **U2 — Manifest.** Do bloku `database` přibudou:
  - `redactColumns`: jen tabulky a sloupce, které v dumpu opravdu jsou. Tvar jako v profilu, prázdný objekt, když není co mazat.
  - `secretLikeColumns`: sloupce dumpovaných tabulek, které vypadají jako tajemství (U4) a v `redactColumns` nejsou. Jen informace.

  Validace manifestu v PHP: tvar, každá tabulka z `redactColumns` je v `tables`. Manifest bez obou polí (balík ze staršího baliče) je platný a znamená prázdné objekty.

- **U3 — Vymazání v `raw-load`.** Nový krok po nahrání dumpu (U5 krok 5 tasku `raw-layer-core.md`) a **před** kontrolou tabulek, měřením a právy:
  - pro každou tabulku a sloupec z `redactColumns` jeden `UPDATE` přes admin spojení, identifikátory escapované (`%n`). Hodnota je `NULL`, pokud sloupec `NULL` připouští, jinak prázdný řetězec,
  - sloupec, který v načtené databázi není, nebo není textového typu (`char`, `varchar`, `text` a příbuzné, `binary`, `varbinary`, `blob` a příbuzné), je chyba načtení,
  - **kontrola:** po vymazání `COUNT(*)` řádků, kde sloupec není `NULL` ani prázdný, musí dát 0. Jinak chyba načtení,
  - chyba v tomto kroku jde stejnou cestou jako ostatní chyby po založení databáze: databáze se smaže, snímek je `failed` a předchozí aktivní zůstává,
  - do evidence snímku nový JSON sloupec `redacted` (tabulka → sloupec → počet vymazaných řádků) a `secret_like_columns` (U4). Obojí jde i do výstupu příkazu a do `--json`.

- **U4 — Podezřelé sloupce.** Jedno pravidlo podle názvu sloupce, bez ohledu na velikost písmen: obsahuje `passw`, `pwd`, `token`, `secret`, `apikey`, `api_key`, `privatekey`, `private_key`, `salt` nebo `loginhash`.
  - Balič ho uplatní na dumpované tabulky a výsledek (bez sloupců z `redactColumns`) dá do manifestu a do varování.
  - Loader ho uplatní znovu na načtenou databázi (`information_schema`) a výsledek uloží do evidence. Rozhodující je loader, manifest je jen předběžná informace.
  - Pravidlo má být na jednom místě v každém jazyce: Python v baliči, PHP v jádru. Test hlídá, že obě strany dávají nad stejnými názvy stejný výsledek.
  - Podezřelý sloupec je **varování, ne chyba**.

- **U5 — `raw-list`** u aktivního snímku ukáže řádek „Tajemství: vymazáno N sloupců v M tabulkách“. Když je `secret_like_columns` neprázdný, přidá varování se seznamem `tabulka.sloupec`. Totéž v `--json`.

- **U6 — Starší snímky.** Snímek načtený před tímto taskem nemá `redacted`. `raw-list` u něj ukáže „vymazání tajemství neproběhlo“. Zpětný příkaz se nedělá. Snímek se nahradí novým balíkem a nový snímek starý smaže (D20).

- **U7 — Dokumentace:** `docs/raw-layer.md` (nový oddíl „Tajemství“: profil, manifest, krok načtení, kontrola, pravidlo podezřelých sloupců, výčet sloupců místo `SELECT *` u konektorů), `scripts/raw-pack/README.md`, `docs/cli.md`.

## Mimo rozsah

- Vymazání už při balení (bez tajemství v balíku).
- Zpětné vymazání v existujícím snímku.
- Obsah profilu starého Shipardu: je v privátním repu a doplní se po dokončení tohoto tasku.

## Kroky (commit strategie)

1. Profil a balič: `redactColumns`, pravidlo podezřelých sloupců, manifest, varování + Python testy.
2. Validace manifestu a krok vymazání v `raw-load` + evidence (U2–U4) + integrační testy.
3. `raw-list` (U5, U6), dokumentace (U7), `python3 scripts/tasks-index.py`, stav tasku.

## Testy

- **Python:**
  - profil s `redactColumns` (platný a chybný tvar),
  - přeskočení chybějící tabulky a sloupce s varováním,
  - manifest obsahuje jen existující sloupce,
  - pravidlo podezřelých sloupců.
- **Unit (PHP):**
  - validace manifestu, včetně starého manifestu bez polí,
  - pravidlo podezřelých sloupců nad stejnou sadou názvů jako Python test.
- **Integrační** (syntetická zdrojová databáze s vymyšlenými „tajemstvími“):
  - po načtení jsou sloupce z `redactColumns` prázdné (`NULL` / prázdný řetězec u `NOT NULL`) a ostatní sloupce stejných řádků beze změny,
  - evidence má počty vymazaných řádků,
  - nepokrytý podezřelý sloupec je ve varování a v evidenci,
  - manifest se sloupcem, který v databázi není → načtení selže, nová databáze zmizí, předchozí snímek zůstane,
  - sloupec netextového typu v `redactColumns` → chyba,
  - uživatel zdroje dat i ostatní čtecí účty dostanou práva až po vymazání: v okamžiku `GRANT` už žádná tajemství nejsou (ověřit pořadím kroků v testu).

## Hotovo když

- [x] profil přijímá `redactColumns` a balič je přenese do manifestu, jen existující sloupce
- [x] `raw-load` vymaže sloupce před přidělením práv a ověří, že jsou prázdné
- [x] chyba vymazání nechá předchozí snímek beze změny
- [x] podezřelé sloupce hlásí balič i loader a jsou v evidenci
- [x] `raw-list` ukazuje stav vymazání i u starších snímků
- [x] dokumentace podle U7, cílené testy prochází, hlavička tasku aktualizovaná

## Odchylky od zadání

- **`--json` u `raw-load` (U3).** Příkaz `raw-load` žádné `--json` nemá
  a nepřidává se. Vymazané sloupce a podezřelé sloupce jdou do jeho
  textového výstupu a do `raw-list --json` (blok `secrets` aktivního
  snímku).
- **Mění se jen řádky s hodnotou (U3).** `UPDATE` má podmínku „sloupec není
  `NULL` ani prázdný“. Počet v evidenci tak říká, kolik řádků tajemství
  opravdu neslo, a prázdný řetězec se nemění na `NULL`.
- **`binary(n)` (U3).** Prázdný řetězec se do sloupce pevné délky uloží
  jako n nulových bajtů. Prázdnou hodnotou sloupce `binary` jsou proto
  nulové bajty — při mazání i při kontrole.
- **Texty příkazů anglicky (U5).** Řádek o tajemství je v `raw-load`
  i `raw-list` anglicky (`Secrets: redacted N columns in M tables`) jako
  zbytek jejich výstupu.
- **Přesné názvy.** Názvy tabulek a sloupců se v profilu, manifestu i při
  načtení berou přesně, včetně velikosti písmen.
- **Co vymazat nejde.** Sloupec `NOT NULL` s unikátním indexem nebo
  s kontrolou `CHECK` (v MariaDB i typ `JSON`) vyprázdnit nejde. Načtení
  skončí chybou se jménem sloupce; tabulku je potřeba z dumpu vynechat.
- **Viewer Zdroje převodu** stav vymazání neukazuje — U5 mluví jen
  o `raw-list`.
