# Task: Převod — vlastní záznamy k výchozím datům a akce Rozhodnout položky (D91)

**Stav:** hotovo — 2026-12-03 (#185 D91, etapa 3d, nálezy z ověření); ověřeno testy nad volným zdrojem dat s konektorem `testSystem` (`vlm9-y…`) a na dev serveru se zdrojem `54dw-o…` (viz „Výsledek ověření“)

**Issue:** #185 (D84, D86, D89, D91; komentář „Etapa 3d hotová (D84–D90) a D91“)

**Cíl:** Dva nálezy z ověření etapy 3d na dev serveru:

1. **Vlastní záznamy k výchozím datům (D91).** Ve způsobu „výchozí
   Shipardu“ smí položka mapy dostat „založit“. Typicky vlastní analytický
   účet, který výchozí osnova nemá: vznikne s původem a Začít znovu ho
   postaví znovu. Dnes jde položku bez protějšku jen zmapovat nebo
   nepřevádět a ručně založený účet nemá původ — Začít znovu ho smaže.
2. **Akce Rozhodnout položky.** Z oblasti ani z Dalšího kroku se nedá
   dostat přímo k položkám mapy, které čekají na rozhodnutí. Detail
   oblasti jen hlásí jejich počet, Otevřít položky ukáže celou mapu (u účtů
   stovky položek).

## Před implementací přečti

- issue #185: D84, D86, D88, D89, D91 a komentáře k 3d
- `tasks/import-standard-mode.md` (U3–U6 a Odchylky od zadání — hlavně
  „Změna způsobu řídí nový způsob“ a `mismatch`)
- `docs/import-converter.md` § 5 (návrhy), § 6 (rozhodnutí), § 6a
  (způsoby, plán převodu oblasti, Převést, stav), § 7 (další krok)
- kód imports.core:
  - `Areas/PlanArea.php` (`createsFromMap()`), `AreaModes.php` (vracení
    „založit“ při změně způsobu), `PlanStatus.php`, `AreaState.php`
    (`watchesLineage()`, `mismatch`), `AreaDiffReader.php`
    (`lineageRows()`), `AreaDiff.php`, `AreaConverter.php`,
    `Standard/StandardFill.php` a plniče
  - `Maps/EntryDecisions.php`, `MapEntryDocument.php`, `MapRefresher.php`,
    `MapStore.php` (`createsFromMap()`, `revertApprovedCreates()`),
    `Overview/MapCounts.php` (`toDecideWithoutCreate()`)
  - `Ui/AreasViewer.php` (`detailActions()`, upozornění `area.mapPending`),
    `Ui/SourcesViewer.php` (Další krok `DecideArea`), `Ui/MapEntriesViewer.php`
    (filtry), `Ui/MapEntryForm.php`
- testy: `tests/Integration/Imports/StandardModeTest.php`, testovací konektor

## Rozhodnutí k designu (potvrzené 2026-12-03, #185)

- **D91** — ve způsobu „výchozí Shipardu“ smí položka mapy dostat
  „založit“; záznam vznikne s původem a přežije Začít znovu. Návrh
  „založit“ se tam nedělá — rozhoduje člověk. Při vstupu do způsobu se na
  návrh vracejí jen „založit“ s klíčem, který mají výchozí data. D89 platí
  jen pro řádky s původem, které nepatří schválenému „založit“. Ve způsobu
  „ručně“ D86 beze změny.

## Upřesnění pro implementaci

### U1 — Dvě otázky místo `createsFromMap()`

`PlanArea::createsFromMap()` dnes odpovídá na dvě různé otázky. Rozdělit:

| Metoda | „ze zdroje“ | „výchozí Shipardu“ | „ručně“ | Kdo se ptá |
|---|---|---|---|---|
| `allowsCreate(mode)` — smí se schválit „založit“ | ano | **ano** | ne | `EntryDecisions` (schválení), `MapEntryDocument` (ruční cíl), `MapEntryForm` (nabídka akcí), `AreaConverter`, `PlanStatus` (`mapPending`) |
| `proposesCreate(mode)` — navrhuje obnova map „založit“ | ano | ne | ne | `MapRefresher`, `EntryDecisions::reset()` |

Oblast s odvozenými rozhodnutími zůstává výjimkou (obojí ano), nerozhodnutá
oblast jako dnes. `MapStore::createsFromMap()` se rozdělí stejně.

### U2 — Převést ve způsobu „výchozí Shipardu“

V jedné transakci oblasti:

1. plnič oblasti (`fill()`, beze změny),
2. **plán převodu oblasti nad položkami se schváleným „založit“** — týž
   `AreaDiff` jako ve způsobu „ze zdroje“ (založit, aktualizovat,
   archivovat, obnovit, konflikt) a týž zápis cestou Document třídy
   s původem; položky „zmapovat“ a „nepřevádět“ se jen počítají jako
   rozhodnuté,
3. plniče `ensure` a `modeParameters` (beze změny).

- Pořadí je důležité: výchozí řádky vzniknou dřív, takže „založit“ na
  klíč, který mají výchozí data, je **konflikt `keyTaken`** (řádek bez
  původu této položky) — nález radí položku zmapovat.
- **Stav oblasti** = chybějící výchozí řádky + plán převodu oblasti nad
  „založit“ + nerozhodnuté položky. „Výchozí Shipardu: nejdřív Převést,
  pak rozhodovat“ (odchylka 3d) platí dál.
- Začít znovu a Převést vše beze změny: fáze `convert` postaví výchozí
  data i vlastní záznamy.

### U3 — Vstup do způsobu „výchozí Shipardu“

`AreaModes::change()` dnes při vstupu do „ručně“ i „výchozí Shipardu“
vrací všechna schválená „založit“ na návrh. Nově:

- **„ručně“:** beze změny — všechna schválená „založit“ zpět.
- **„výchozí Shipardu“:** zpět jen „založit“, jehož klíč (`create_values`
  sloupce `exchangeKey`) **mají výchozí data** — po Převést by na něj byl
  konflikt a obnova map ho navrhne jako „stejný kód“. Ostatní „založit“
  (vlastní analytiky) zůstávají, i po Resetu oblasti a novém vstupu.
- **Klíče výchozích dat** dá plnič: nová čtecí metoda (např.
  `StandardFill::keys()`) — všechny klíče, které výchozí data mají (seed),
  bez ohledu na cíl; levně (seed jednou za požadavek). Plnič, který
  doplnit nemůže (chybí druh osnovy), vrací prázdný seznam — „založit“
  zůstanou a případnou kolizi ukáže až Převést jako konflikt.

### U4 — D89 jen pro řádky, které nepatří „založit“

- `AreaDiffReader::lineageRows()` počítá ve způsobu „výchozí Shipardu“
  jen řádky s původem, jejichž položka **nemá schválené „založit“**;
  ve způsobu „ručně“ a „nepřevádí se“ dál všechny.
- Text stavu `mismatch` a rady se nemění.

### U5 — Akce Rozhodnout položky

- **Filtr položek mapy** `pending` v `MapEntriesViewer` (např. filtr
  „K rozhodnutí: ano“): položky ve snímku (`present = 1`) bez platného
  rozhodnutí v aktuálním způsobu oblasti — stejné pravidlo jako počet
  v `MapCounts` (`toDecide…`), ne vlastní SQL podmínka navíc.
- **Detail oblasti** (`AreasViewer::detailActions()`): má-li oblast
  položky k rozhodnutí, je první akcí **Rozhodnout položky (N)**
  (varianta `primary`) — otevře položky mapy oblasti s filtrem `pending`.
  Otevřít položky zůstává jako druhá akce.
- **Upozornění** `area.mapPending` a `area.mapPendingAfterConvert` zmíní
  akci („… — akce Rozhodnout položky je ukáže“).
- **Další krok** `DecideArea` u oblasti s mapou: hlavní tlačítko na zdroji
  převodu otevře rovnou položky s filtrem `pending` (místo Otevřít
  oblast). U oblasti `settings` beze změny.
- **Tab Kroky:** buňka s počtem k rozhodnutí odkazuje na totéž (pokud to
  tabulka obsahu umí; jinak beze změny).
- **Formulář položky** (`MapEntryForm`): ve způsobu „výchozí Shipardu“
  nabízí akci „založit“ (U1); u položky, jejíž klíč mají výchozí data,
  nápověda „Výchozí data tento klíč mají — zmapuj ho.“

### U6 — Dokumentace a nápověda

- `docs/import-converter.md` § 6a: D91 (způsob „výchozí Shipardu“ +
  „založit“), rozdělení `allowsCreate` / `proposesCreate`, vstup do
  způsobu, upřesnění D89; § 7: akce Rozhodnout položky a Další krok.
- README doplňku.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: Účetní rozvrh —
  vlastní analytiky k výchozí osnově („založit“), Rozhodnout položky.
  Pak `python3 scripts/help-index.py`.

## Mimo rozsah

- účet v účetnictví u bankovních účtů a obecně odkaz z jedné mapy do
  druhé (nález 3 v #185 — příprava dokladů)
- návrh „založit“ ve způsobu „výchozí Shipardu“ (rozhoduje člověk)
- hromadné „založit chybějící“

## Kroky (commit strategie)

1. `allowsCreate` / `proposesCreate` (U1) + unit testy.
2. Převést ve způsobu „výchozí Shipardu“ s vlastními záznamy (U2),
   vstup do způsobu (U3), D89 (U4) + integrační testy.
3. Filtr `pending`, akce Rozhodnout položky, Další krok, formulář (U5)
   + testy.
4. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `allowsCreate` / `proposesCreate` pro všechny způsoby a oblast
  s odvozenými rozhodnutími,
- `MapCounts`: „založit“ ve způsobu „výchozí Shipardu“ je rozhodnuté,
  ve způsobu „ručně“ k rozhodnutí.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor
a plnič nad fixture seedem jako v `StandardModeTest`):

- **vlastní záznam:** Účty „výchozí Shipardu“ → Převést → položka bez
  protějšku „založit“ → Převést založí účet s původem; druhý běh nic;
  Začít znovu postaví výchozí data i vlastní účet; stav oblasti není
  `mismatch`,
- **kolize:** „založit“ na klíč výchozích dat → konflikt `keyTaken`,
  výchozí řádek se nemění,
- **vstup do způsobu:** ze „ze zdroje“ se vrátí jen „založit“ s klíčem
  výchozích dat; po Resetu a novém vstupu vlastní „založit“ zůstávají;
  vstup do „ručně“ vrátí všechna,
- **D89:** ve „výchozí Shipardu“ řádek s původem ze „založit“ stav
  `mismatch` nedává, řádek s původem bez „založit“ ano,
- **Rozhodnout položky:** filtr `pending` vrátí přesně položky, které
  počítá stav oblasti; akce je v detailu oblasti jen při nenulovém počtu;
  Další krok `DecideArea` míří na položky.

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`):

1. Odemknout oblast Účty (a navazující), u položky `602102` změnit
   rozhodnutí na „založit“ → Převést → účet `602102` s původem.
2. Začít znovu → výchozí osnova i `602102` jsou zpátky, oblast vyrovnaná.
3. Nerozhodnutá položka ukáže v detailu oblasti akci Rozhodnout položky
   s filtrem jen na ni.

## Hotovo když

- [x] „založit“ jde ve způsobu „výchozí Shipardu“ schválit a Převést
  záznam založí s původem
- [x] vstup do způsobu vrací jen „založit“ s klíčem výchozích dat
- [x] D89 nevidí řádky schválených „založit“
- [x] akce Rozhodnout položky v detailu oblasti a v Dalším kroku
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk, 2026-12-03)

## Výsledek ověření (2026-12-03)

Dev server, zdroj dat převodu `54dw-o…` (`realCopy`); rozhodnutí, Převést,
Začít znovu a zámky dělal člověk, kontrola čtením a `import-convert
--dry-run`.

- Položka `602102` (použitý účet bez protějšku ve výchozí osnově) dostala
  ve způsobu „výchozí Shipardu“ rozhodnutí „založit“; Převést založil účet
  s původem `import.oldShipard` + `602102`, V pořádku.
- **Začít znovu** postavilo výchozí osnovu (677 účtů bez původu) i vlastní
  účet `602102` — v cíli 678 účtů, jediný s původem. Oblast Účty není
  `mismatch`.
- Všech devět oblastí je zamčených, žádná mapa nemá položky k rozhodnutí
  a suchý běh Převést vše nemá co zapsat.
- Filtr „K rozhodnutí“ a akci Rozhodnout položky na dev serveru nikdo
  nezkoušel (volitelný bod 5 — mapa neměla nerozhodnuté položky); kryjí je
  integrační testy.

## Odchylky od zadání (implementace 2026-12-03)

- **Zrušené „založit“ po Převést je `mismatch`** (U2 × U4, potvrzeno
  v chatu). Položka přepnutá ze „založit“ na zmapovat nebo nepřevádět
  nechá v cíli řádek s původem, který oblasti už nepatří — podle U4 jsou
  to data z jiného způsobu a srovná je Začít znovu. Archivace ve způsobu
  „výchozí Shipardu“ tak zbývá jen pro schválené „založit“ položky, která
  zmizela ze snímku. S řádky `mismatch` se plán převodu oblasti nečte.
- **Klíče výchozích dat = jen vlastní plnič oblasti** (U3, potvrzeno
  v chatu). Plniče `ensure` (systémové účty) se neptá: běží až po plánu
  z mapy, takže „založit“ na jejich klíč konflikt nedá — účet ze zdroje má
  před systémovým přednost jako ve způsobu „ze zdroje“.
- **Klíče jako volitelné rozhraní** (U3). Místo nové povinné metody
  `StandardFill::keys()` má plnič volitelné rozhraní
  `Standard\StandardKeys` — dnes jen `AccountChartFill` (nad novou
  `AccountChartProvisioner::numbers()`). Plnič, který nikdy není vlastním
  plničem oblasti s mapou, by vracel seznam, který nic neznamená. Čte je
  `StandardReader::keysOf(PlanArea)`.
- **Neaktuální mapa způsob „výchozí Shipardu“ nezastaví** (U2). Plán
  z mapy se počítá z položek, jak jsou; stav `stale` zůstává jen způsobu
  „ze zdroje“ (jako před D91).
- **Zamčená oblast „výchozí Shipardu“ hlásí nové hodnoty snímku** (U2) —
  důsledek toho, že má plán z mapy (`AreaStatus::hasNewValues()`).
- **Pravidlo „čeká na rozhodnutí“ jako třída** (U5). `Maps\PendingEntries`
  je predikát (počty `MapCounts::toDecide(bool)`, skupina `ToDecide` plánu)
  i podmínka SQL filtru; `MapCounts::toDecideWithoutCreate()` zanikla.
  Filtr navíc vynechává mapy s politikou `skip` — do rozhodnutí se
  nepočítají.
- **Rozhodnout položky je hlavní akcí jen ve stavu „K rozhodnutí“** (U5).
  U zamčené oblasti (položky jdou jen číst) a u výchozích dat před
  doplněním řádků (nejdřív Převést) je akce vedlejší. Na zdroji převodu
  zůstává Otevřít oblast jako druhé tlačítko.
- **Tab Kroky beze změny** (U5). Tabulka obsahu umí jednu akci na řádek
  a ta vede na oblast.
- **Třetí text upozornění** (U5). Ve způsobu „výchozí Shipardu“ po
  doplnění řádků říká detail oblasti, že položku jde i založit
  (`area.standardPending`); nápověda dialogu Způsob (`mode.standard`)
  mluví o vlastním záznamu navíc.
- **Testy, které počítaly se starým vstupem do způsobu** (`AreaLocksTest`,
  `RestartJobTest`, `StandardModeTest`): přechod ze „ze zdroje“ na
  „výchozí Shipardu“ už nedává `mismatch` u všech převedených účtů, jen
  u těch s klíčem výchozích dat. „Začít znovu“ v testu zastupuje smazání
  rozvrhu a Převést nad zamčenou oblastí (`StandardModeTest`), celou
  úlohu `restart` s vlastními účty kryje `RestartJobTest`.
