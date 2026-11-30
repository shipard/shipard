# Task: Převodník — převodní můstek účtů jako report

**Stav:** hotovo — 2026-11-30, #185 D43

**Issue:** #185 (D8, D23, D34, D43)

**Cíl:** Účetní schvaluje mapu účtů nad **převodním můstkem**: obraty
starých účtů ve zvoleném období, seskupené podle **nového** účtu, na který
je mapa posílá. K tomu obraty, které nikam nevedou (nezmapované, nebo
„nepřevádět“), a kontrola, že součty sedí se zdrojem.

Je to report doplňku `imports.core`, takže dostane panel s parametry, export
do XLSX i čtení AI asistentem (MCP) bez vlastního UI. Čte surovou vrstvu
a mapy, ne deník, a je to tedy výjimka „report nad vlastní evidencí“ jako
u majetku (#83 D65). Data o obratech dodá konektor.

## Před implementací přečti

- issue #185: D8, D23, D34, D43
- `docs/reports.md`:
  - §3 `ReportResult`: řádky `detail` / `subtotal` / `total`, hodnoty `md` / `d` / `balance` (D6), zprávy a stav (D15),
  - §4 deklarace,
  - §6: výjimka pro report nad vlastní evidencí,
  - §14: sloupce `text`,
  - §15: export,
  - §16: parametry deklarace, akce na buňce
- vzor reportu nad vlastní evidencí: `modules/economy/assets/config/reports.jsonc`, `modules/economy/assets/src/Reports/`
- `docs/import-converter.md`, `modules/imports/core/src/Connector/` (rozhraní konektoru), `modules/imports/core/src/Maps/` (`MapStore`, stavy a akce položek)
- testovací konektor `tests/Fixtures/modules/test/importConnector/` a jeho SQL `tests/Fixtures/raw/converter*.sql`

## Rozhodnutí k designu (potvrzená, #185)

- ✓ **D43** — Převodní můstek je report doplňku. Výjimka „report nad vlastní evidencí“. Konektor dodá obraty účtů.
- ✓ **D8** — Odchylky se neopravují potichu. Kontrola součtů je součástí výstupu.
- ✓ **D23** — Cíl účtu je položka mapy (`target_ref` přirozeným klíčem), nic se kvůli reportu nezapisuje.

## Upřesnění pro implementaci

- **U1 — Volitelné rozhraní konektoru** `AccountTurnoverSource` (konektor ho implementuje vedle `ImportConnector`, když můstek podporuje):
  - `accountsMapId(): string`: id mapy, jejíž klíče jsou účty obratů (`accounts`),
  - `accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable<AccountTurnover>`: obraty po účtech zdroje v intervalu dat. `AccountTurnover` nese `key` (klíč položky mapy účtů), `debit`, `credit` a `count` (počet řádků).
  - Konektor bez rozhraní: report u zdroje vypíše zprávu „konektor můstek nepodporuje“.
  - Testovací konektor rozhraní implementuje (doplnit deník do fixtury, pokud chybí).
  - Popsat v `docs/import-converter.md`.

- **U2 — Deklarace reportu** `imports.core.accountBridge`:
  - `config/reports.jsonc`, registrace přes `reports` v `module.jsonc`,
  - `navSection` `imports` (sekce Import dat), název „Převodní můstek účtů“ / „Account bridge“,
  - období `fiscal`, granularity `year`, `quarter`, `month`,
  - parametr `show` (`enum`): `all` (výchozí) / `issues` (jen nezmapované, „nepřevádět“ a navržené, tedy ne schválené).

  Období je období nového zdroje dat. Builder z něj vezme první a poslední den
  a obraty zdroje filtruje podle data. Bez fiskálních roků v novém zdroji dat
  období zvolit nejde. To je v pořádku, protože fiskální roky jsou první mapa
  ke schválení. Do „Dalšího kroku“ v přehledu převodu se report nepřidává,
  je to jen nástroj nad mapou.

- **U3 — Výpočet.** Pro každý **otevřený** zdroj převodu s aktivním snímkem a konektorem s `AccountTurnoverSource`:
  1. načte obraty v období,
  2. ke každému klíči najde položku mapy účtů:
     - **cíl**: `action = map` → `target_ref` (číslo nového účtu). `create` → přirozený klíč z `create_values` (založí se pod ním). `skip` → skupina „Nepřevádí se“. Bez položky nebo `unmapped` → skupina „Nezmapováno“,
     - **stav**: schváleno / navrženo / nezmapováno,
  3. seskupí podle cíle.

  **Řádky:**
  - `subtotal` za každý nový účet: `account` = číslo nového účtu, `label` = název z cílové tabulky, a u `create` z `create_values`,
  - pod ním `detail` za každý starý účet: `account` = číslo starého účtu, `label` = název ze zdroje (`source_label`),
  - na konci skupiny „Nepřevádí se“ a „Nezmapováno“ (`subtotal` bez čísla, s detaily),
  - `total`.

  **Sloupce:**
  - `turnover` (`money`, hodnoty `md` / `d` / `balance`),
  - `state` (`text`): stav položky mapy,
  - `proposedBy` (`text`): druh návrhu (stejný kód, nepoužito, založit, AI, ručně).

  Při **více zdrojích převodu** (vzácné) začíná každý zdroj nadpisovým řádkem a má vlastní `total`.

- **U4 — Kontroly a zprávy** (D8, `docs/reports.md` §3.3):
  - obrat ve skupině „Nezmapováno“ > 0 → `warning` s počtem účtů a částkou,
  - obrat ve skupině „Nepřevádí se“ > 0 → `warning`. Účet s obratem v období nemá být „nepřevádět“, nejspíš jde o chybu mapy,
  - součet MD ≠ součet D zdroje v období → `warning`. Jde o vadu zdrojových dat a protokol převodu (D8) ji bude chtít vidět,
  - zdroj bez snímku, konektoru nebo rozhraní → `info` a zdroj se přeskočí.

  Report nikdy nespadne kvůli jednomu zdroji.

- **U5 — Akce na buňce** (§16, pokud to rozhraní reportu umí): u `detail` řádku otevře položku mapy (`open_viewer` na položky map s `recordId`). Když akce na buňce nejde, zapsat do „Upřesnění při implementaci“ a nedělat.

- **U6 — Výkon.** Obraty konektor sčítá v databázi (jeden agregační dotaz na interval). Položky mapy účtů se načtou jedním dotazem. Na větším zdroji změřit čas za rok a zapsat do README modulu.

- **U7 — Testy:**
  - unit: seskupení podle cíle pro všechny akce a stavy, skupiny „Nezmapováno“ a „Nepřevádí se“, zprávy U4, parametr `show`,
  - integrační (testovací konektor, syntetický snímek): report přes `ReportRunner` za rok s očekávanými součty; po schválení „založit“ se název nového účtu bere z cílové tabulky; export XLSX projde (stávající exportér),
  - test deklarace (katalog reportů ho vidí jen se zapnutým doplňkem).

- **U8 — Dokumentace:**
  - `docs/import-converter.md`: můstek, rozhraní `AccountTurnoverSource`,
  - `docs/reports.md` §6: další výjimka „report nad vlastní evidencí“,
  - README modulu,
  - nápověda agendy Import dat.

## Upřesnění při implementaci

- **Jádro reportů dostalo dvě obecná rozšíření** (krok 0, vlastní commit):
  - `ReportRequest::$dsConfig` — builder potřebuje konfiguraci zdroje dat
    pro čtení surové databáze (`RawSnapshotReader`) a pro definice cílových
    tabulek. Plní ji `ReportRunner` na všech místech vzniku
    (`docs/reports.md` §16.2).
  - `adminOnly` v deklaraci reportu — sekce Import dat i tabulky map jsou
    jen pro správce, reporty ale žádné omezení neměly. REST katalog report
    ne-správci nevypíše a spuštění i export končí 403, navigace ho
    nezařadí, MCP ho nevrací a nespustí (`docs/reports.md` §4).
- **Doplněk závisí na `economy.codebooks`** — první a poslední den období
  čte builder z fiskálních měsíců.
- **U1:** `MapDefinitionRules` hlídá, že `accountsMapId()` jmenuje některou
  z map konektoru. Testovací konektor dostal třetí mapu `accounts`
  a fixtura účty s deníkem; testy přehledu, obnovy a hromadných schválení
  počítají se třemi mapami.
- **U3 — název starého účtu:** popis ze zdroje bývá `číslo — název`; číslo
  má řádek ve vlastním sloupci, takže se z názvu vypouští. Účet, který mapa
  nezná vůbec, má název „V mapě účtů chybí“.
- **U3 — název nového účtu** je sloupec `name` cílové tabulky
  (`TargetTables::names()`), ne popisek podle `displayPattern` — ten by
  číslo opakoval. U „založit“ je to název z `create_values` s dovětkem
  „(založí se)“.
- **U3 — více zdrojů:** nadpis zdroje je řádek `subtotal` úrovně 0 bez
  hodnot, celkem se jmenuje „Celkem <kód zdroje>“ a zprávy nesou kód
  zdroje. U jediného zdroje nadpis není.
- **U2 — `show=issues`:** k řešení je všechno kromě schváleného převodu na
  existující cíl; skupina „Nepřevádí se“ zůstává celá (účet s obratem se
  převádět má). Řádek celkem sčítá, co je vidět; kontroly se počítají vždy
  z úplných obratů.
- **U4 — navíc:** varování `imports.bridge.targetMissing` (převod na cíl,
  který ve zdroji dat není), info `mapMissing` (mapa účtů ještě nebyla
  obnovena) a `noSources`. Výjimka při čtení obratů jednoho zdroje je
  zpráva závažnosti **chyba** (`sourceFailed`) — report doběhne, ale čísla
  nejsou úplná; „obrat > 0“ ve skupinách znamená MD nebo D různé od nuly.
- **U5:** rozhraní reportu akci umí — řádek starého účtu má `link`
  (`open_viewer` na `imports.core.mapEntries` s `recordId`). Účet bez
  položky mapy odkaz nemá.
- **U6:** změřeno na syntetickém zdroji (1 500 účtů, 900 000 řádků deníku,
  300 000 ve zvoleném roce): rok 0,7 s. Měření na skutečném zdroji patří
  ke konektoru starého Shipardu.
- **U8:** nápověda je nová stránka `help/import-dat/prevodni-mustek.md`
  (nová oblast rozcestníku).
- **Ověření v prohlížeči:** headless Chromium nad skutečnou aplikací
  s odpověďmi API zachycenými v procesu ze skutečných controllerů nad
  syntetickým snímkem (navigace, katalog, běh reportu, položky map) —
  rok, zobrazení „Jen k řešení“, nevyrovnaný rok, dva zdroje, telefon,
  odkaz z řádku na položku mapy; bez chyb stránky. Průchod s přihlášenou
  relací naostro zbývá na ruční proklik.

## Mimo rozsah

- Implementace v konektoru starého Shipardu: task v privátním repu.
- Pravidla a výjimky map (rozpad účtu podle obsahu).
- Počáteční stavy a rozvahová kontinuita (etapa 3).

## Kroky (commit strategie)

1. Rozhraní `AccountTurnoverSource` + testovací konektor (U1).
2. Builder, deklarace a kontroly (U2–U4) + testy.
3. Akce na buňce (U5), výkon (U6).
4. Dokumentace (U8), `python3 scripts/tasks-index.py`, stav tasku.

## Hotovo když

- [x] report „Převodní můstek účtů“ je v sekci Import dat a v katalogu reportů jen se zapnutým doplňkem
- [x] řádky seskupené podle nového účtu, se skupinami „Nepřevádí se“ a „Nezmapováno“ a celkem
- [x] stav a druh návrhu ve sloupcích, parametr `show` filtruje
- [x] zprávy U4 a odolnost vůči zdroji bez snímku, konektoru nebo rozhraní
- [x] export XLSX funguje, testy prochází, dokumentace a hlavička tasku aktualizované
