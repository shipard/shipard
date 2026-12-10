# Task: Převod — oblast Druhy dokladů a pravidla účtování jako závislé záznamy druhů (#185 D156–D161, #197 etapa 3)

**Stav:** částečně — implementace hotová 2026-12-09 (U1–U7); ověřeno 2026-12-10 kódem, cílenými testy a převodem v `kb33-r…` (kap. Výsledek ověření): od 2024 rozpad 602 po analytikách přesně, starší roky jen součty (známé omezení D11, varianta A); zbývá ověření na dalších zdrojích dat — #185 D156–D161 (#197 D11, etapa 3)

**Issue:** #185 (D67, D79, D86, D91, D102–D104, D113–D115, D125, D142, D156–D161; komentář „Účetní skupiny a druhy dokladů — rozhodnutí D156–D161“), #197 (D1–D11, U9–U16 — pravidla účtování, druh dokladu)

**Cíl:** Převod přenese, jak starý Shipard skládal účet z **účetních skupin
položek** a z **druhů dokladů** — jádro to umí od #197 etap 1 a 2 (druh
dokladu, pravidla účtování). Tento task připraví plán převodu:

- krok Příprava dokladů dostane oblast **Druhy dokladů** (`docKinds`),
- **pravidla účtování** se zakládají jako **závislé záznamy** druhu
  položky a druhu dokladu — patří k druhu, který převod zakládá (D157),
- závislá tabulka smí jmenovat **moduly**, bez kterých se nepoužije
  (pravidla jen s účetnictvím),
- číselné řady a doklady smějí odkazovat na druhy dokladů,
- odkaz z hodnoty mapy do **volitelné oblasti, která se nepřevádí**, je
  prázdná hodnota — stejně jako u záznamů (D115).

Co je dvojice typ × skupina, která pravidla nese a jak se skládají,
je věc konektoru (privátní task). Jádro nic o účetních skupinách neví.

**Předpoklad:** #197 etapy 1 a 2 (hotovo — `tasks/doc-kinds.md`,
`tasks/accounting-rules-core.md`, `tasks/accounting-rules-surroundings.md`).
Privátní `shipard_old_import:tasks/connector-accounting-rules.md` (dvojice
typ × skupina, mapa Druhy dokladů, řady, druh v dokladech) stojí na tomto
tasku.

## Před implementací přečti

- issue #185: D102–D104, D113–D115, D125, D142, D156–D161; #197: D1–D11,
  U9–U16, U26
- `docs/import-converter.md` § 2 (`SourceValue` — závislé záznamy, odkazy
  v hodnotách), § 5 (Obnova map), § 6a (Plán převodu, Kroky z modulů,
  Krok Položky, Krok Příprava dokladů, Náhled oblasti, Plán převodu
  oblasti — Odkazy v hodnotách, Převést), § 6b (Vyhodnocení pokynu)
- `docs/accounting.md` § 5a (pravidla účtování)
- `modules/economy/accounting/tables/economy_accounting_rules.md`,
  `modules/docs/core/tables/docs_core_kinds.md`,
  `modules/docs/core/tables/docs_core_number_series.md` (druh na řadě —
  `doc_kind`, `doc_kind_mode`; pevný režim vyžaduje druh)
- `tasks/import-area-children.md` (závislé záznamy), `tasks/import-map-references.md`
  (odkazy), `tasks/import-cash-desks.md` (vzor nové oblasti v hotovém kroku)
- kód:
  - imports.core: `config/conversionPlan.jsonc`, `module.jsonc`
    (`detailExtensions`), `src/Areas/ConversionPlan.php` (`children()`,
    `visibleFor()`), `PlanChild.php`, `PlanArea.php`,
    `ConversionPlanRules.php` (`childViolations()`,
    `previewTableViolations()`), `AreaDiffReader.php` (`childRows()`),
    `AreaConverter.php` (`applyChildren()`), `ValueReferences.php`,
    `Records/RecordReferences.php` (`outcome()` — volitelná oblast),
    `src/Connector/PlanScope.php`, `SourceChildrenRules.php`,
    `src/Maps/MapRefresher.php` (`checkChildren()`)
  - economy.accounting: `src/AccountingRuleDocument.php` (validace
    pravidla — syntetika, cíl, podmínky, duplicita)
  - docs.core: `src/DocKindDocument.php`, `src/NumberSeriesDocument.php`
  - testy: `tests/Unit/Module/Imports/Core/Areas/ConversionPlanTest.php`,
    `tests/Integration/Imports/AreaChildrenTest.php`,
    `NumberSeriesAreaTest.php`, `CashDesksAreaTest.php`,
    `MapReferencesTest.php`, `RecordConverterTest.php`,
    `MapRefreshTest.php`, testovací konektor
    `tests/Fixtures/modules/test/importConnector/src/` (vzor
    `WithCashDesks`)

## Rozhodnutí k designu (potvrzená 2026-12-09, #185)

- **D156** — druhy položek ze dvojic typ × účetní skupina jen tam, kde
  skupina účtování mění; klíče mapy typů zůstávají. Celé v konektoru.
- **D157** — pravidla účtování jako **závislé záznamy druhu**, který
  převod zakládá: druh položky z dvojice nese pravidla s podmínkou druh
  položky, druh dokladu s účtem pravidlo s podmínkou druh dokladu; cíl
  odkazem přes mapu účtů, nevyřešený odkaz je nález. Zmapovaný druh
  pravidla nedostane. Závislá tabulka smí jmenovat moduly, bez kterých se
  nepoužije.
- **D158** — které syntetiky pravidla dvojice nesou (konektor).
- **D159** — oblast **Druhy dokladů** (`docKinds`) v Přípravě dokladů
  před Číselnými řadami, **volitelná**, bez výchozích dat; druh v archivu
  se zakládá v archivu (D142); pravidlo jen u faktur (311, 321).
- **D160** — řada nese režim a výchozí druh odkazem do mapy Druhy
  dokladů.
- **D161** — doklad nese druh odkazem do mapy Druhy dokladů; nepřevedená
  oblast = doklad bez druhu (D115). Blokace dokladů je v konektoru.

## Upřesnění pro implementaci

### U1 — Závislá tabulka s moduly (D157)

- **Plán:** položka `children` dostane nepovinné `requiresModules`
  (seznam id modulů, tvar jako u oblasti). `PlanChild` ho nese.
  `ConversionPlan::visibleFor()` závislou tabulku, které chybí modul,
  z oblasti vypustí — oblast sama zůstává. Stejně se vypustí sloupce
  náhledu `{count, …}` a `{list, …}` nad touto tabulkou.
- **Obnova map:** konektor neví, které moduly zdroj dat má (vzor
  `PlanScope`, D125). Závislé řádky tabulky, kterou plán **se všemi
  moduly** u oblasti má, ale plán zdroje dat ji kvůli modulu vypustil,
  obnova map **zahodí** (neuloží do `create_children`) — není to chyba
  konektoru. Tabulka, kterou nezná ani plán se všemi moduly, je dál
  porušení `SourceChildrenRules` (`LogicException`). Pravidlo patří na
  jedno místo (`PlanScope`); `MapRefresher::checkChildren()` ho volá před
  kontrolou.
- **Pravidla plánu** (`ConversionPlanRules`): `requiresModules` závislé
  tabulky je seznam identifikátorů. Kontroly závislé tabulky (původ,
  Document třída, sloupec odkazu) běží nad plánem se všemi moduly jako
  dosud.

### U2 — Pravidla účtování jako závislé záznamy druhů (D157)

`config/conversionPlan.jsonc`:

- oblast `itemKinds` dostane
  `children: [{ "table": "economy_accounting_rules", "foreignKey": "item_kind", "requiresModules": ["economy.accounting"] }]`
  a `references: ["accounts"]` (cíl pravidla). Krok Položky stojí na
  Účetním rozvrhu — odkaz je dovolený (D104),
- oblast `docKinds` (U3) totéž s `foreignKey: "doc_kind"`,
- náhled obou oblastí: sloupec
  `{ "list": "economy_accounting_rules", "foreignKey": …, "column": "account", "label": "Accounts from rules", "label:cs": "Účty z pravidel", "label:en": "Accounts from rules" }`
  (u Druhů položek za `item_type`),
- komentáře v plánu: pravidlo patří k druhu, který převod zakládá
  (zmapovaný druh pravidla nedostane), cíl přes mapu účtů.

Převodník pro pravidla nic zvláštního nemá — závislé záznamy jdou cestou
`AccountingRuleDocument` (validace syntetiky, cíle, podmínek a duplicity
jako při uložení formuláře). Selhaná validace je nález závislého záznamu
(jako dnes u adres osob). Odkaz na účet, který vyřešit nejde, je nález
`ChildUnresolved` (D103).

Pravidlo založené převodem má původ (`source_kind`, `source_ref` = klíč
řádku z konektoru). `imports.core` zaregistruje `LineageDetailExtension`
nad `economy_accounting_rules` i `docs_core_kinds` (štítek „Převzato
převodem“).

### U3 — Oblast Druhy dokladů (D159)

`config/conversionPlan.jsonc`, krok `docsPrep`, **první oblast** (před
`numberSeries`):

- `id` `docKinds`, „Druhy dokladů“ / „Document kinds“, `table`
  `docs_core_kinds` (přirozený klíč `code` a původ záznamu tabulka má),
  `optional: true`, bez `standard` (Nový Shipard výchozí druhy nemá),
  `children` a `references` podle U2, `requiresModules: ["docs.core"]`,
- náhled `table` s viewerem `docs.core.kinds` a sloupci `code`, `name`,
  `doc_type`, seznam účtů z pravidel (U2), `{ "origin": true }`,
- komentář oblasti: mapa druhů zdroje 1:1, druh v archivu se zakládá
  v archivu (D142), pravidlo jen u druhu s účtem.

Druh v archivu: tabulka má stavy s archivem
(`core.system.docStatesArchive`), takže `createArchived` funguje beze
změny (`SourceArchiveRules`). Ověřit testem.

### U4 — Řady a doklady odkazují na druhy (D160, D161)

- oblast `numberSeries`: `references: ["docKinds"]` (stejný krok, dřív —
  D104); náhled navíc sloupce `doc_kind_mode` a `doc_kind`,
- oblast `documents`: `docKinds` do `references` (komentář: druh dokladu,
  D161). Nic dalšího není potřeba — `RecordReferences` vyhodnocuje odkaz
  kdekoli v pokynu a `kind` je reference formátu.

### U5 — Odkaz z mapy do volitelné oblasti, která se nepřevádí (D159, D160)

Dnes oblast **záznamů** dostane prázdnou hodnotu, když odkaz vede do
volitelné oblasti a položka nebo celá oblast se nepřevádí
(`RecordReferences::outcome()`, D115). Oblast **s tabulkou** dostane
nález `notConverted` — žádná taková oblast zatím na volitelnou oblast
neodkazovala. Řady (D160) jsou první.

- Pravidlo se sjednotí: **odkaz z hodnoty mapy nebo závislého řádku do
  volitelné oblasti** (`optional`), jehož výsledek je `notConverted`
  (oblast se nepřevádí, nebo položka „Nepřevádět“), je **prázdná
  hodnota** sloupce, ne nález. Jedno pravidlo pro záznamy i oblasti
  s tabulkou — jedno místo (např. `ValueReferences`), `RecordReferences`
  ho použije místo vlastní podmínky; `requiredReferences` a
  `skipWhenNotConverted` záznamů zůstávají, jak jsou.
- Co prázdná hodnota znamená pro cíl, hlídá dál dokument cílové tabulky:
  řada s pevným druhem bez druhu neprojde (`NumberSeriesDocument` — pevný
  režim vyžaduje výchozí druh) a je to nález `failed` s textem validace
  řady — řešením je převést druh dokladu. Integrační test.
- Ostatní výsledky (`undecided`, `notCreated`, `missing`, …) zůstávají
  nálezem i u volitelné oblasti.

### U6 — Zdroje dat s hotovými kroky

Nic se nemigruje. V `54dw-o…` a `kb33-r…` je Příprava dokladů (a v prvním
i Doklady) hotová a zamčená:

- nová oblast Druhy dokladů je nerozhodnutá; rozhodnout, převést a označit
  Hotovo ji jde i při zamčených navazujících oblastech (`AreaLockRules` —
  zamyká se rozhodnutí, ne krok; vzor Pokladen, `tasks/import-cash-desks.md`
  U2),
- po obnově map nesou Druhy položek, Číselné řady a Doklady nové hodnoty
  — zamčené oblasti jsou `lockedToConvert` a Převést je doplní, nové
  položky map k rozhodnutí čekají jako dosud (Odemknout).

Ověřit integračním testem: zdroj dat s hotovou Přípravou dokladů →
přibude oblast `docKinds` → převést ji jde bez odemykání ostatních.

### U7 — Dokumentace

- `docs/import-converter.md`:
  - § 6a tabulka kroků (`docsPrep` s `docKinds`; `itemKinds`
    s pravidly), odstavec Plán převodu — závislé tabulky
    s `requiresModules` (U1) a pravidla účtování jako závislé záznamy,
  - Krok Položky — druhy položek nesou pravidla jako závislé záznamy
    (zmapovaný druh pravidla nemá; co je dvojice, říká konektor),
  - Krok Příprava dokladů — oblast Druhy dokladů (U3), řady s druhem (U4),
  - Odkazy v hodnotách — volitelná oblast (U5),
  - § 6b — doklad nese druh,
  - § 9 Testy;
- `modules/economy/accounting/tables/economy_accounting_rules.md` —
  převod: závislé záznamy druhů (místo „#197 D11 přes původ záznamu“),
- `modules/docs/core/tables/docs_core_kinds.md` — Původ záznamu: oblast
  převodu `docKinds`,
- `modules/imports/core/README.md` — tabulka tříd, pokud se mění
  odpovědnosti (`PlanScope`, `ValueReferences`).

## Testy

- **Unit** `ConversionPlanTest`: `requiresModules` závislé tabulky —
  načtení, `visibleFor()` vypustí tabulku i sloupce náhledu nad ní,
  oblast zůstane; plán ze souboru projde pravidly (oblast `docKinds` před
  `numberSeries`, odkazy `docKinds`, `accounts`).
- **Integrační** (testovací konektor, nová varianta např. `WithDocKinds`):
  - mapa Druhy dokladů: založit, „založit v archivu“, závislé pravidlo
    s odkazem na položku mapy účtů → druh, pravidlo s `doc_kind`, cílem
    a původem; nevyřešený účet = nález závislého řádku, druh vznikne,
  - druh položky s pravidlem — „založit“ dá pravidlo s `item_kind`;
    „zmapovat“ na existující druh pravidlo nezaloží,
  - pravidlo, které neprojde validací (duplicita, cíl jiné povahy) =
    nález, oblast není vyrovnaná,
  - řada s `doc_kind` odkazem: druh převedený → řada s druhem; oblast
    Druhy dokladů „nepřevádí se“ nebo položka „Nepřevádět“ → režim
    výběr dostane prázdný druh bez nálezu, pevný režim nález `failed`
    (U5),
  - doklad s `kind` odkazem → hlavička s druhem; nepřevedený druh →
    doklad bez druhu,
  - závislá tabulka s modulem, který zdroj dat nemá (krok testovacího
    modulu přes `importPlanSteps`): obnova map řádky zahodí bez chyby,
    náhled sloupec nemá; neznámá tabulka je dál chyba konektoru,
  - U6: hotová Příprava dokladů + nová oblast — převést jde bez odemčení.
- Dosavadní `AreaChildrenTest`, `NumberSeriesAreaTest`,
  `MapReferencesTest`, `RecordConverterTest`, `CashDesksAreaTest`
  procházejí.

## Kroky (commit strategie)

1. `feat(imports): závislá tabulka plánu s moduly (#185 D157)` — U1
   + unit a integrační testy.
2. `feat(imports): odkaz do volitelné oblasti, která se nepřevádí, je prázdná hodnota (#185 D159)` — U5 + testy.
3. `feat(imports): oblast Druhy dokladů a pravidla účtování jako závislé záznamy druhů (#185 D157, D159–D161)` — U2–U4, U6, `LineageDetailExtension` + testy.
4. `docs(imports): druhy dokladů a pravidla účtování v převodu (#185 D156–D161)` — U7, stav tasku, `python3 scripts/tasks-index.py`.

## Hotovo když

- [x] `children[].requiresModules` — plán, `visibleFor()`, náhled,
      obnova map zahazuje řádky vypuštěné tabulky (U1) — vypuštěné tabulky
      nese oblast plánu zdroje dat v `PlanArea::$hiddenChildren`, obnova map
      proto druhý plán „se všemi moduly“ nepotřebuje
- [x] `itemKinds` a `docKinds` mají pravidla účtování jako závislou
      tabulku s modulem `economy.accounting` a odkaz na `accounts` (U2) —
      sloupec náhledu `list` nad sloupcem s referencí ukazuje odkazovaný
      záznam (číslo a název účtu), ne id
- [x] oblast `docKinds` v Přípravě dokladů před řadami, volitelná,
      s náhledem; `LineageDetailExtension` nad druhy dokladů a pravidly (U2, U3)
- [x] `numberSeries` a `documents` odkazují na `docKinds` (U4)
- [x] odkaz do volitelné nepřevedené oblasti je prázdná hodnota i v oblasti
      s tabulkou, jedno pravidlo se záznamy (U5) —
      `ValueReferences::emptiesValue()`; výjimka je sloupec stromu do vlastní
      mapy (místo s nadřazeným „Nepřevádět“ je dál nález, D123), detail
      položky mapy říká „nepřevádí se, hodnota zůstane prázdná“
- [x] hotové kroky: novou oblast jde převést bez odemykání (U6)
- [x] testy podle kapitoly Testy, `php -l`, cílené PHPUnit, celá sada —
      `DocKindsAreaTest` nad konektorem `WithDocKinds` (pravidlo, které odmítne
      dokument, je duplicita — oblast se pak nezapíše celá)
- [x] dokumentace podle U7, stav tasku, `tasks/README.md` — navíc
      `docs/accounting.md`, `CLAUDE.md` a `Connector\PlanScope` v tabulce tříd README

## Výsledek ověření (2026-12-10)

**Kód a testy:** commity `0b88b222`…`26f8d6a3` prošlé read-only; cíleně
`ConversionPlanTest`, `PlanScopeTest` (46 testů), integračně
`DocKindsAreaTest` (10), `AreaChildrenTest`, `ValueReferencesTest`,
`MapReferencesTest` (18) nad `vlm9` — vše prochází. Odchylky z kapitoly
Hotovo když jsou v pořádku (vypuštěné závislé tabulky v
`PlanArea::$hiddenChildren`, `ValueReferences::emptiesValue()` s výjimkou
sloupce stromu do vlastní mapy).

**Převod v `kb33-r…`** (člověk obnovil mapy a převedl, období od 2020;
kontrola čtením, agregovaně):

- pravidla s původem převodu: 14 dvojic na 602 (13 použitých v deníku),
  1 dvojice zásob na 504 (nepoužitá), 2 druhy přijatých faktur na 321
  (cíle 321… a 325…);
- 13 druhů dokladů — 11 interních s kódem z činnosti, 2 přijaté faktury;
  řady přijatých faktur s pevným druhem, interní s výběrem;
- doklady s druhem: většina přijatých faktur a zhruba dvě třetiny
  interních dokladů; každá přijatá faktura s řádkem saldokonta 321 / 325
  jde přes pravidlo druhu;
- **deník po účtech proti starému deníku** (převedené doklady): od 2024
  se každá analytika 602 shoduje — rozpad tržeb podle skupin je přenesený.
  V letech 2020–2023 sedí součet 602 v každém roce, rozpad na analytiky
  ne: dnešní nastavení skupin neodpovídá tehdejšímu — archivovaná skupina
  má dnes jinou analytiku, než na jakou se tehdy účtovalo (bez důkazu
  v deníku pravidlo nevzniklo a řádky jdou na první analytiku), a část
  analytik byla přečíslovaná. Sloučení v mapě účtů (D11) to nevyřeší,
  protože původní analytiky dnes používají jiné skupiny.
  **Rozhodnutí 2026-12-10 (#185): varianta A** — v historických
  (zamčených) letech se přijímá shoda součtů po syntetikách, přesný
  rozpad drží materializace starých výkazů; kde na rozpadu záleží,
  převádět od roku, odkdy platí dnešní skupiny. Pravidla s platností
  odvozenou z deníku ani explicitní účet řádku se zatím nedělají.
- mimo tento task: několik vydaných faktur 2023–2025 s prodejem majetku
  a ostatními výnosy jde na 604 místo 641 / 648 (převod pohybu řádku);
  zápočty na interních dokladech jdou maskou 321 (#197 D10, úhrady mimo
  banku); selhané a nevyřešené doklady mají jiné důvody (duplicitní
  pořadí v řadě, položky a osoby „nepřevádět“).

**Zbývá:** ověření na dalších zdrojích dat (`54dw-o…` po Začít znovu —
faktury se službou dvojice na 602102; další snímky), pak kontrola deníku
přes převodní můstek (etapa 3 dokladů, #185).
