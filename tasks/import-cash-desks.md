# Task: Převod — oblast Pokladny, záznam založený v archivu, faktura hotově s pokladnou (#185 D141–D144)

**Stav:** hotovo — 2026-12-08 (#185 D141–D144); odchylky v kap. Výsledek implementace; ověřeno s konektorem (`shipard_old_import:tasks/connector-cash-desks.md`) a převodem pokladen na dev serveru (kap. Výsledek ověření); převod faktur hotově v datech čeká na Převést dokladů

**Issue:** #185 (D70, D72, D89, D102–D107, D110, D111, D113–D115, D120, D141–D145; komentář „Pokladny — rozhodnutí D141–D145“), #59 (pokladny, řady vázané na pokladnu)

**Cíl:** Pokladny jdou převést jako číselník a doklady na ně smějí
odkazovat. Dnes je převod obchází úplně (D120): řady pokladních typů
jsou v mapě řad blokované, pokladní doklady a prodejky se nepřevádějí
a faktura placená hotově je blokovaná. Po tomto tasku:

- krok Číselníky má oblast **Pokladny** s původem záznamu a účtem
  v účetnictví přes mapu účtů,
- pokladnu, kterou zdroj vede v archivu, Převést založí a nechá
  **v archivu** (nová obecná vlastnost hodnoty konektoru),
- pokladna dostane při založení řady pokladního dokladu a prodejky,
  číslování po přechodu pokračuje,
- oblast Doklady smí odkazovat na pokladny — faktura hotově se převede
  s pokladnou a zaúčtuje na účet pokladny.

Pokladní doklady a prodejky převádí až další kolo (D145).

**Předpoklad:** nic nečeká. Privátní
`shipard_old_import:tasks/connector-cash-desks.md` (mapa Pokladny,
faktury hotově) stojí na tomto tasku.

## Před implementací přečti

- issue #185: D70, D72, D89, D102–D107, D110, D111, D113–D115, D120,
  D141–D145 včetně upřesnění k D142
- `docs/import-converter.md` § 2 (Rozhraní — `SourceValue`, odkazy
  v hodnotách), § 5 (Obnova map, Návrhy), § 6a (Plán převodu, Krok
  Příprava dokladů, Náhled oblasti, Stav oblasti a kroku, Plán převodu
  oblasti, Převést, Hotovo a Odemknout), § 6b (Vyhodnocení pokynu)
- `docs/table-definitions.md` § 9 (původ záznamu)
- `docs/exchange-format.md` — pokladna dokladu (`cashDesk`), způsob
  úhrady (`payment.method`)
- `tasks/import-units.md` U1 (vzor původu záznamu), `tasks/import-docs-prep.md`
  (řady), `tasks/economy-cash-and-bank.md` (pokladny)
- kód:
  - economy.codebooks: `tables/economy_codebooks_cash_desks.jsonc`
    (+ `.md`), `src/CashDeskDocument.php` (validace — měna, účet
    v řadě 211, `is_default` jedinečný v měně), `module.jsonc` (viewer
    `economy.codebooks.cashDesks`); economy.accounting
    `extensions/economy_codebooks_cash_desks.jsonc`
  - docs.core: `src/BoundNumberSeriesProvisioner.php`,
    `src/CashDeskSeriesEventHandler.php`, `config/docTypes.jsonc`
    (`cash`, `cashreg` — `series_binding`, `doc_number_pattern_default`)
  - core.exchange: `src/Document/DocumentApplier.php`
    (`resolveSaveTargets()` — pokladna faktury jen při hotovosti, řada
    vázaná na pokladnu, archivovaná pokladna v importu)
  - economy.accounting: `config/accountingRules.cz.jsonc` (faktury:
    `accountSrc: cashDesk` při `payment_method` 0)
  - imports.core: `config/conversionPlan.jsonc` (oblasti `bankAccounts`,
    `numberSeries`, `documents`), `module.jsonc` (`detailExtensions`),
    `tables/imports_core_map_entries.jsonc`, `src/Connector/SourceValue.php`,
    `src/Maps/MapRefresher.php`, `src/Areas/AreaDiffReader.php`,
    `AreaDiff.php` (`rowItem()`), `AreaConverter.php` (`Create`,
    `move()`), `StatePath.php`, `src/Ui/MapEntriesViewer.php` a detail
    položky mapy
  - testy: `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `ConversionPlanTest`, `tests/Integration/Imports/AreaConverterTest.php`,
    `NumberSeriesAreaTest.php`, `RecordConverterTest.php`,
    `MapRefreshTest.php`, testovací konektor
    `tests/Fixtures/modules/test/importConnector/src/` (vzor `WithUnits`)

## Rozhodnutí k designu (potvrzená 2026-12-08, #185)

- **D141** — oblast Pokladny (`cashDesks`, `economy_codebooks_cash_desks`)
  v kroku Číselníky za Bankovními účty, volitelná. Tabulka dostane původ
  záznamu (D70), přirozený klíč `code` už má. Účet v účetnictví jde
  odkazem přes mapu účtů (`references: ["accounts"]`, jako D107).
  Oblast Doklady dostane Pokladny do `references`.
- **D142** — mapa Pokladny v konektoru: platná pokladna se převede
  V pořádku, pokladna v archivu **V archívu**, smazaná v mapě není;
  výchozí pokladna měny, použití z dokladů v období, návrh způsobu
  oblasti (detail v privátním tasku).
  **Upřesnění k D142 (jádro):** Převést dnes zakládá vždy V pořádku
  a archivovaný řádek se schváleným „založit“ obnoví. Hodnota konektoru
  proto dostane příznak **založit v archivu** — viz U3.
- **D143** — řady vázané na pokladnu vznikají s pokladnou, v mapě řad
  se nepřevádějí. Výchozí vzorec `%D%C%y%5` s kódem pokladny dá přesně
  staré číslo (`%D%B%y%5`, `%B` = kód pokladny), takže pořadí se
  převezme (D111) a číslování po přechodu pokračuje.
- **D144** — faktura hotově nese pokladnu odkazem do mapy Pokladen
  a `payment.method: cash`; pokladna „nepřevádět“ je nevyřešený odkaz
  (D115). Formát i aplikátor to umějí — jádro přidává jen odkaz
  v plánu a testy.
- **D145** — pokladní doklady a prodejky jsou další kolo; mimo tento
  task.

## Upřesnění pro implementaci

### U1 — Původ záznamu u pokladen (D141)

`economy_codebooks_cash_desks` dostane dvojici `source_kind` /
`source_ref` podle kontraktu (vzor `core_units`, `tasks/import-units.md`
U1): `enumString(40)` s cfgItem `core.system.sourceKinds`, `varchar(60)`,
nullable, `system`, skupina `lineage`, index `idx_source`. Tabulka do
`WITH_LINEAGE` v `RecordLineageContractTest`. `imports.core` zaregistruje
`LineageDetailExtension` i nad pokladnami (štítek „Převzato převodem“).
`economy_codebooks_cash_desks.md` popíše původ.

### U2 — Oblast Pokladny v plánu (D141)

`config/conversionPlan.jsonc`, krok `codebooks`, za `bankAccounts`:

- oblast `cashDesks` („Pokladny“ / „Cash desks“), `table`
  `economy_codebooks_cash_desks`, `optional: true`,
  `references: ["accounts"]`, `requiresModules: ["economy.codebooks"]`,
- náhled `table` s viewerem `economy.codebooks.cashDesks` a sloupci
  `code`, `name`, `currency`, `accounting_account` (`optional`, popisek
  „Účet v účetnictví“ jako u bankovních účtů), `is_default`,
  `{ "origin": true }`,
- komentář oblasti: platná / v archivu (U3), řady s pokladnou (U4),
  účet přes mapu účtů.

Oblast `documents`: `cashDesks` do `references` (komentář: pokladna
faktury hotově, později pokladních dokladů a prodejek). Oblast
`numberSeries`: komentář „Řady vázané na pokladnu přijdou s oblastí
pokladen“ nahradit D143 (vznikají s pokladnou, oblast je nepřevádí ani
nedoplňuje).

**Zdroje dat, kde je krok Číselníky už hotový:** nová oblast je
nerozhodnutá, nic se nemigruje. Rozhodnout, převést a označit Hotovo ji
jde i při zamčených navazujících krocích — zamyká se rozhodnutí, ne
krok (`AreaLockRules`). Ověřit integračním testem.

### U3 — Záznam založený v archivu (upřesnění D142)

Obecná vlastnost hodnoty konektoru — dnes ji použijí jen Pokladny.

- **`SourceValue`:** nový parametr `createArchived: bool = false` —
  „zdroj vede hodnotu v archivu, Převést ji založí a drží v archivu“.
  Smí jen s `createValues`; s `createBlocked` je to chyba konstrukce
  (`InvalidArgumentException`, jako ostatní pravidla).
- **Položka mapy:** nový sloupec `imports_core_map_entries.create_archived`
  (`boolean`, výchozí 0) vedle `create_values`. `MapRefresher` ho zapíše
  při obnově map; změna příznaku je změna hodnoty jako změna
  `create_values`. Mapa nad tabulkou bez stavu archivu (sada stavů bez
  skupiny `archive`) s takovou hodnotou = chyba obnovy map (stejně jako
  porušení pravidel odkazů).
- **Rozdíl** (`AreaDiff::rowItem()`, položka se schváleným „založit“,
  které nic nebrání) s příznakem:
  - bez řádku v cíli → `Create`, po založení přesunout do archivu,
  - řádek v archivu → `Update` / `Unchanged` (**ne** `Restore`),
  - živý řádek → `Archive` i se změnami hodnot.

  Bez příznaku beze změny (archivovaný řádek → `Restore`).
- **Převést** (`AreaConverter`): `Create` s příznakem založí záznam
  V pořádku — `afterSave` handlery cílové tabulky běží jako u každého
  založení (U4) — a hned ho `move()` přesune do prvního stavu skupiny
  `archive` povolenou cestou. Nepovedený přesun je nález založení
  (`failed`); záznam už existuje a další Převést ho dorovná (živý řádek
  → `Archive`). `Archive` se změnami předá hodnoty do `move()`
  (parametr `$values`).
- **Stav oblasti:** archivovaný řádek s příznakem je vyrovnaný —
  oblast jde označit Hotovo a Začít znovu ji postaví stejně.
- **UI:** detail položky mapy u hodnoty s příznakem řekne „Ve zdroji
  v archivu — Převést ji založí v archivu“ (texty v `config/texts.jsonc`).
  Náhled oblasti `table` ukazuje dál jen živé řádky.
- `docs/import-converter.md` § 2 (`SourceValue`), § 6a Převést
  (skupiny rozdílu s příznakem).

### U4 — Řady pokladen (D143)

Nový kód není potřeba — kontrakt pokrýt testy:

- pokladna založená Převést má po Převést řadu typu `cash` i `cashreg`
  (`CashDeskSeriesEventHandler` → `BoundNumberSeriesProvisioner`;
  `AreaConverter` dostává dispatcher událostí v `import-convert` i ve
  fázi `convert` úlohy Začít znovu): kód řady `<typ>-<kód pokladny>`,
  `doc_number_code` = kód pokladny, vzorec `%D%C%y%5`,
- totéž pokladna s příznakem archivu: řady vzniknou při založení
  V pořádku a zůstanou aktivní, jako když pokladnu archivuje člověk
  v aplikaci — historické doklady import přijme,
- řady vzniklé s pokladnou původ nemají a oblast Číselné řady je
  nepočítá — ve způsobu „ze zdroje“ ani „výchozí Shipardu“ nevzniká
  rozdíl ani stav Data z jiného způsobu.

`docs/import-converter.md` § Krok Příprava dokladů: věta „přijdou
s oblastí pokladen (D120)“ → D143.

### U5 — Faktura hotově s pokladnou (D144)

Formát (`cashDesk`, `payment.method: cash`) ani aplikátor se nemění.
Testovací konektor dostane variantu `WithCashDesks` (mapa Pokladny
s platnou a archivní hodnotou, faktura hotově s odkazem
`{map: cashDesks, key}`) a testy ověří:

- pokyn faktury vydané i přijaté s odkazem na pokladnu „založit“ → po
  vyhodnocení id pokladny, hlavička `cash_desk`, deník na účet pokladny
  (ne 311 / 321), saldokonto nevzniká,
- pokladna „nepřevádět“ → nález `notConverted`, nerozhodnutá →
  `undecided` (D115),
- faktura s odkazem na archivovanou pokladnu projde (import).

## Testy

- `SourceValue` (`createArchived` s `createValues`, s `createBlocked`
  chyba), obnova map (zápis příznaku, změna příznaku, tabulka bez
  archivu jako chyba),
- `AreaDiff` s příznakem (bez řádku, řádek v archivu, živý řádek, se
  změnami a beze změn) i bez něj (beze změny proti dnešku),
- kontrakty: `RecordLineageContractTest`, pravidla plánu (`cashDesks`
  v `references` Dokladů, oblast Pokladny v kroku Číselníky),
- integračně (`WithCashDesks`, volný zdroj dat v režimu převodu):
  Převést oblasti Pokladny — platná V pořádku, archivní V archívu,
  obě s řadami `cash` a `cashreg`; druhé Převést archivní pokladnu
  neobnoví a nic nezapíše; Začít znovu postaví stejný stav; oblast jde
  rozhodnout a převést i při zamčených navazujících krocích; faktura
  hotově podle U5.

## Kroky (commit strategie)

1. Původ záznamu u pokladen, `LineageDetailExtension`, kontrakt (U1).
2. Založit v archivu — `SourceValue`, sloupec položky mapy, obnova map,
   rozdíl a Převést, detail položky + testy (U3).
3. Oblast Pokladny v plánu, Doklady odkazují na Pokladny, testovací
   konektor `WithCashDesks` + testy oblasti, řad a faktury hotově
   (U2, U4, U5).
4. Dokumentace: `docs/import-converter.md` (§ 2, § 6a — tabulka kroků,
   Krok Příprava dokladů, Převést; § 6b), `economy_codebooks_cash_desks.md`,
   `help/import-dat/kroky-a-oblasti.md` (Číselníky: Pokladny, pokladna
   v archivu, řady pokladen, faktury hotově; `python3 scripts/help-index.py`);
   stav tasku, `tasks/README.md`, komentář do #185.

## Hotovo když

- [x] pokladny mají původ záznamu a štítek Převzato převodem
- [x] hodnota konektoru smí nést „založit v archivu“ — Převést záznam
  založí v archivu a archivovaný neobnovuje
- [x] krok Číselníky má oblast Pokladny s účtem přes mapu účtů; Doklady
  smějí odkazovat na pokladny
- [x] převedená pokladna (platná i archivní) má řady pokladního dokladu
  a prodejky
- [x] faktura hotově s pokladnou z mapy se převede a zaúčtuje na účet
  pokladny
- [x] cílené unit a integrační testy procházejí
- [x] dokumentace, uživatelská nápověda, stav tasku a `tasks/README.md`
  aktualizované

## Výsledek implementace (2026-12-08)

Čtyři commity podle kroků. Unit sada a integrační testy
`tests/Integration/Imports/` (volný zdroj dat v režimu převodu) procházejí;
mapu pokladen dodává varianta testovacího konektoru `WithCashDesks` — tři
pokladny (platná výchozí, v archivu, nepoužitá) s účtem odkazem do mapy
účtů a tři faktury fixtury přepsané na úhradu hotově s pokladnou odkazem
`{map: cashDesks}`.

**Odchylky a upřesnění proti zadání:**

- **Nová vlastnost oblasti záznamů `requiredReferences`** (D144). Zadání
  počítalo jen s odkazem v plánu. Pokladny jsou ale volitelná oblast
  a odkaz na „nepřevádět“ položku volitelné oblasti je podle D115 `null`
  — faktura hotově by vznikla bez pokladny a s chybou účtování. Oblast
  Doklady proto Pokladny jmenuje v `requiredReferences`: u takové oblasti
  je „nepřevádět“ (i celá oblast ve způsobu „nepřevádí se“) nevyřešený
  odkaz. Pravidla v `ConversionPlanRules` (jen oblast záznamů, podmnožina
  `references`, ne zároveň ve `skipWhenNotConverted`).
- **Nepovedený přesun do archivu vrací celou oblast.** Věta zadání „záznam
  už existuje a další Převést ho dorovná“ neplatí: oblast je jedna
  transakce a selhaný zápis ji vrátí — v cíli nezůstane nic. Větev
  „živý řádek → `Archive`“ platí pro řádek, který z archivu obnovil
  člověk.
- **Řádek držený v archivu, který je v koši**, se obnovuje **do archivu**
  (`restore`), ne do stavu V pořádku — zadání koš nezmiňovalo.
- **Odkaz na položku drženou v archivu** vyřeší `ValueReferences` i na
  řádek v archivu (ne v koši); bez toho by faktura hotově ze staré
  pokladny skončila nálezem `notCreated`.
- **Pravidlo „tabulka bez archivu“** je vlastní třída
  `Connector\SourceArchiveRules`; obnova map čte sadu stavů z konfigurace
  zdroje dat jen u mapy, která hodnotu s příznakem má. Všechny tabulky
  dnešního plánu archiv mají, chybu obnovy proto pokrývá jen unit test.
- **Text detailu položky** je v katalogu `viewerLabels.jsonc`
  (`create.archived`), kde jsou ostatní texty viewerů doplňku, ne
  v `texts.jsonc`.
- **Faktura vydaná hotově potřebuje vlastní bankovní účet** — validace
  dokladu ho chce i při hotovosti a importní mód výjimky nemá. Fixtura ho
  v pokynu nechává; totéž musí udělat konektor (`connector-cash-desks.md`).
- **Zdroje dat s hotovým krokem Číselníky:** po `ds-upgrade` je oblast
  Pokladny nerozhodnutá a krok Číselníky přestane být hotový — navazující
  kroky, které hotové nejsou, čekají na její způsob a Hotovo. Rozhodnout,
  převést a zamknout ji při zamčených navazujících krocích jde (test).

**Neověřeno:** proklik stránky Převod dat a detailu položky mapy
v prohlížeči; chování nad skutečným konektorem (čeká na
`connector-cash-desks.md`).

## Výsledek ověření (2026-12-08)

- **Kód:** čtyři commity proti zadání; odchylky výše (`requiredReferences`,
  nepovedený přesun do archivu vrací oblast, koš → archiv, odkaz na
  položku drženou v archivu) jsou věcně správné — bez `requiredReferences`
  by faktura hotově s pokladnou „nepřevádět“ vznikla bez pokladny.
- **Testy:** unit `AreaDiffTest`, `ConversionPlanTest`,
  `SourceArchiveRulesTest`, `SourceValueTest`, `RecordReferencesTest`,
  `RecordLineageContractTest`, `ImportConnectorsTest` (121 testů)
  a integrační `CashDesksAreaTest` (8 testů, volný zdroj dat) procházejí;
  volné zdroje dat testů po běhu nemají pokladnu s původem ani řadu bez
  pokladny.
- **Převod nad snímkem se třemi pokladnami** (obnova map a Převést dělal
  člověk, kontrola čtením): oblast Pokladny ve způsobu „ze zdroje“
  (návrh konektoru), Hotovo, bez nálezů. Dvě platné pokladny V pořádku,
  pokladna v archivu V archívu; všechny s původem, účtem v řadě 211
  přes mapu účtů, výchozí je jedna. Každá má řadu pokladního dokladu
  i prodejky (`<typ>-<kód>`, kód v čísle = kód pokladny, vzorec
  `%D%C%y%5`); řady archivní pokladny jsou aktivní (U4).
- **Neověřeno v datech:** převod faktur hotově (D144) — oblast Doklady
  v ověřovaném zdroji dat zatím není rozhodnutá; pokrývají ho integrační
  testy a čtení konektoru nad snímky (privátní task).
