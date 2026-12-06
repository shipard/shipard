# Task: Převod — kroky a formáty záznamů z modulů, vstupy založení (#185 D125–D127)

**Stav:** hotovo — 2026-12-06 (#185 D125–D127): kroky plánu a formáty záznamů z modulů, vstupy založení včetně obrazovek; odchylky v kap. Odchylky od zadání; navazuje `tasks/buildings-contracts-import.md` (D128–D130) a privátní `connector-contracts.md`

**Issue:** #185 (D66, D82, D102–D104, D113, D125–D127; komentář „Smlouvy doplňku Budovy — rozhodnutí D125–D136“), #174 D12, #188 bod 8

**Cíl:** Převodník se otevře modulům a naučí se rozhodnutí s parametrem —
tři obecné věci, které potřebuje krok Smlouvy doplňku Budovy, ale samy
o doplňku nic nevědí:

1. **kroky plánu z modulů** — modul přidá do plánu převodu vlastní krok
   bodem rozšíření `importPlanSteps` (D125),
2. **formáty záznamů z modulů** — rozhraní formátu oblasti záznamů je
   v jádře (`core.exchange`) a formáty se registrují bodem rozšíření
   `importRecordFormats` (D126),
3. **vstupy založení** — položka mapy s akcí „založit“ nese hodnoty, které
   doplnil člověk (D127).

**Proč přes body rozšíření:** doplněk nejmenuje nikdo jiný — jádro, frontend
ani jiný modul (`testCoreDoesNotNameTheAddon` v testech `facility.buildings`
i `imports.core`). Plán převodníku proto tabulky doplňku jmenovat nesmí
a třída doplňku nesmí implementovat rozhraní převodníku.

**Předpoklad:** nic nečeká. Na tento task navazuje
`tasks/buildings-contracts-import.md` (krok Smlouvy, formát smlouvy)
a privátní `shipard_old_import:tasks/connector-contracts.md`.

## Před implementací přečti

- issue #185: D66, D82, D102–D104, D113, D116, D125–D127
- `docs/import-converter.md` § 2 (rozhraní konektoru, `MapDefinition`,
  odkazy v hodnotách), § 3 (tabulky), § 5 (obnova map), § 6 (rozhodnutí
  člověka, Založit v cíli), § 6a (plán převodu a jeho pravidla, Odkazy
  v hodnotách, Převést), § 6b (oblast záznamů, formát, `RecordFormats`)
- `docs/modules.md` kap. 5 — Pole `importConnectors` (vzor nových polí)
- kód:
  - jádro: `src/Core/Module/ModuleDefinition.php` (`importConnectors`),
    `src/Core/Config/ConfigCompiler.php` (`IMPORT_CONNECTORS_ITEM`)
  - `modules/core/exchange/src/` (sem přijde rozhraní formátu záznamů)
  - imports.core: `Areas/ConversionPlan.php` (`fromConfig()`,
    `forDataSource()`, `visibleFor()`), `Areas/ConversionPlanRules.php`
    (`structure()`, `recordsViolations()`), `Areas/PlanArea.php`,
    `Areas/Records/RecordFormats.php`, `Areas/Records/Format/*`
    (`RecordFormat`, `RecordOutcome`, `RecordFormatContext`,
    `DocumentRecordFormat`), `Areas/Records/RecordConverter.php`,
    `Connector/MapDefinition.php`, `Connector/MapDefinitionRules.php`,
    `Connector/RecordSourceRules.php`, `Connector/AreaModeSourceRules.php`,
    `Connector/SourceReferenceRules.php`, `Connector/SourceValue.php`,
    `Maps/MapRefresher.php`, `Maps/SourceSetup.php`, `Maps/RefreshResult.php`,
    `Maps/EntryDecisions.php`, `Maps/MapEntryDocument.php`
    (`checkTarget()`), `Areas/AreaDiffReader.php`, `Areas/AreaDiff.php`,
    `Areas/ValueReferences.php`, `Ui/MapEntryForm.php`,
    `Ui/MapEntriesViewer.php`, `Actions/ApproveProposalsAction.php`,
    `Actions/ApproveCreateAction.php`, `Actions/ResetEntryAction.php`,
    `tables/imports_core_map_entries.jsonc`, `module.jsonc`,
    `config/conversionPlan.jsonc`, `config/texts.jsonc`
  - testy: `tests/Unit/Core/Module/ModuleDefinitionTest.php`,
    `tests/Unit/Core/Config/ConfigCompilerTest.php`,
    `tests/Unit/Module/Imports/Core/Areas/ConversionPlanTest.php`,
    `tests/Unit/Module/Imports/Core/Connector/*RulesTest.php`,
    `tests/Integration/Imports/MapDecisionsTest.php`, `MapRefreshTest.php`,
    `AreaConverterTest.php`, `RecordConverterTest.php`, `RecordsTestCase.php`,
    testovací konektory `tests/Fixtures/modules/test/importConnector/`

## Rozhodnutí k designu (potvrzená 2026-12-06, #185)

- **D125** — bod rozšíření `importPlanSteps` (vzor `importConnectors`):
  jádro složí kroky aktivních modulů do cfgItem, převodník je přidá ke
  svému plánu, nad složeným plánem platí všechna pravidla. Upravuje § 6a
  („moduly ani konektory kroky nepřidávají“): krok smí přidat modul,
  konektor dál ne. Mapu nebo záznamy konektoru pro oblast, kterou plán
  zdroje dat nemá, obnova přeskočí — není to chyba konektoru.
- **D126** — rozhraní formátu oblasti záznamů se přesune do `core.exchange`;
  registr formátů je bod rozšíření `importRecordFormats` (`{id, class}`)
  a formát dokladů se registruje stejnou cestou. `RecordFormats::IDS` končí.
- **D127** — vstupy založení: mapa jmenuje sloupce cílové tabulky, které při
  „založit“ doplní člověk (`createInputs`, povinný / nepovinný) — enum podle
  cfgItem sloupce, nebo odkaz na záznam cíle přirozeným klíčem (`@klíč`).
  Hodnoty jsou součást rozhodnutí položky (obnova je nemění, Reset položky
  je smaže); „založit“ bez povinného vstupu nejde schválit, hromadná
  schválení takové položky přeskočí s počtem; Převést přidá vstupy
  k hodnotám konektoru (sloupec vstupu konektor dodat nesmí); změna vstupu
  u převedeného záznamu je aktualizace. Návrh vstupu konektorem až podle
  praxe.

## Upřesnění pro implementaci

### U1 — Bod rozšíření `importPlanSteps` (D125)

**Jádro.** `ModuleDefinition` dostane pole `importPlanSteps`: seznam kroků
ve **stejném tvaru jako kroky** `modules/imports/core/config/conversionPlan.jsonc`
(`id`, `order`, `name` + jazykové varianty, `requires`, `areas`). Jádro
kontroluje jen obálku: JSON pole objektů, `id` identifikátor
(`[a-z][a-zA-Z0-9]*`), `areas` pole; duplicitní `id` v modulu je chyba při
načtení. Význam polí kroků a oblastí jádro nezná — patří převodníku.

`ConfigCompiler` složí kroky aktivních modulů do cfgItem
**`core.imports.planSteps`** (seznam v pořadí modulů; každý krok nese navíc
`module` = id modulu, ze kterého přišel — kvůli hláškám). Stejné `id` kroku
ve dvou modulech je chyba kompilace; cfgItem téhož id z `config[]` také
(vzor `IMPORT_CONNECTORS_ITEM`). Jazykové varianty názvů jako u ostatních
cfgItemů.

**Převodník.** `ConversionPlan::fromConfig()` vezme kroky vlastního plánu
(cfgItem `imports.core.conversionPlan`) a přidá kroky z
`core.imports.planSteps`; pravidla `ConversionPlanRules::structure()` běží
nad **složeným** plánem. Hláška porušení u kroku z modulu jmenuje modul
(„… step 'contracts' of module 'x.y' …“). Kolize `id` kroku nebo oblasti
s plánem převodníku je porušení jako jakákoli jiná duplicita. Záložní
cesta bez konfigurace (soubor doplňku) kroky modulů nemá.

- `requiresModules` v oblastech kroku z modulu není potřeba — cfgItem nese
  jen kroky **aktivních** modulů. Pole platí, když ho modul uvede.
- Krok z modulu smí v `requires` a `references` jmenovat kroky a oblasti
  plánu převodníku (to je kontrakt plánu); převodník kroky modulů
  nejmenuje.
- Plniče výchozích dat (`standard`, `ensure`) zůstávají registrem
  převodníku (`StandardFills::IDS`) — krok z modulu je smí použít jen
  existující. Plnič z modulu tento task nepřidává.

**Přeskočení map a záznamů mimo plán.** Konektor neví, které moduly zdroj
dat má. Mapa (`MapDefinition::areaId()`), záznamy (`RecordDefinition::$area`)
a návrh způsobu (`AreaModeProposal`) pro oblast, kterou plán **zdroje dat**
nemá, nejsou porušení pravidel:

- `MapDefinitionRules::violations()`, `RecordSourceRules::definitionViolations()`
  a `AreaModeSourceRules::violations()` je vynechají (ostatní pravidla
  takové mapy — id, tabulka — dál platí; chybějící tabulka porušení není,
  viz Odchylky od zadání),
- `MapRefresher` a `SourceSetup` takovou mapu neobnovují a nezakládají;
  `RefreshResult` nese seznam přeskočených map a souhrn obnovy (konzole
  i akce) řekne „Přeskočeno: mapa <id> — oblast <id> plán zdroje dat nemá“,
- uložené položky mapy, která dřív obnovená byla (modul se vypnul), se
  nemažou ani nemění.

Překlep v id oblasti konektoru tak chybou není — hlídají ho testy
konektoru proti plánu se zapnutými moduly a řádek souhrnu.

**Testy:** `ModuleDefinitionTest` (obálka, chyby), `ConfigCompilerTest`
(složení, `module`, duplicita mezi moduly, rezervovaný cfgItem),
`ConversionPlanTest` (složený plán, porušení u kroku z modulu, kolize id,
`visibleFor()` nad krokem z modulu), pravidla konektoru (mapa, záznamy
a návrh způsobu oblasti mimo plán), integračně obnova map s testovacím
konektorem, jehož mapa míří do oblasti mimo plán (přeskočeno, souhrn,
žádné položky). Testovací modul s krokem v
`tests/Fixtures/modules/test/` (vzor `importConnector`).

### U2 — Formáty záznamů z modulů (D126)

**Rozhraní do jádra.** `RecordFormat`, `RecordOutcome` a
`RecordFormatContext` se přesunou z
`Shipard\Module\Imports\Core\Areas\Records\Format` do `core.exchange`
(`Shipard\Module\Core\Exchange\Records\`) beze změny chování. Odkazy
v převodníku se upraví; `DocumentRecordFormat` zůstává v převodníku
a implementuje rozhraní z jádra. Docblock rozhraní popíše kontrakt pro
autora formátu: `existing()` podle původu, `finish()`, `apply()` ve vlastní
transakci, `check()` bez zápisu, `release()`, nálezy a poznámky
`{code, path, message}`.

**Bod rozšíření.** `ModuleDefinition` dostane `importRecordFormats`
(`{id, class}`): `id` = id výměnného formátu (`shpd.<oblast>.<název>.v<N>`,
kontrola tvaru), `class` neprázdná; duplicita v modulu je chyba při
načtení. `ConfigCompiler` → cfgItem **`core.imports.recordFormats`**
(id → `{class}`); stejné id ve dvou modulech i cfgItem z `config[]` je
chyba kompilace.

**Registr.** `RecordFormats` čte registr z cfgItem:

- `has(format)` a `create(format, context)` — třída vzniká s jediným
  argumentem `RecordFormatContext`; neexistující třída nebo třída bez
  rozhraní = `LogicException` (vzor `ImportConnectors::fromConfig`),
- `imports.core` `module.jsonc` zaregistruje
  `{"id": "shpd.docs.document.v1", "class": "…\\DocumentRecordFormat"}`,
- konstanta `IDS` a `match` v `create()` zmizí,
- pravidlo plánu „neznámý formát“ (`ConversionPlanRules`) čte registr ze
  zkompilované konfigurace; plán bez konfigurace (záložní soubor) formáty
  nekontroluje.

`RecordSourceRules` a `RecordConverter` se mění jen v tom, že formát berou
z registru.

**Testy:** přesun beze změny chování (stávající testy oblasti záznamů
a Doklady prochází), `ModuleDefinitionTest` a `ConfigCompilerTest` pro nové
pole, `RecordFormats` (registrace, chybějící třída, třída bez rozhraní),
integračně oblast záznamů s testovacím formátem z testovacího modulu
(vedle `RecordsTestCase`).

### U3 — Vstupy založení (D127)

**Definice.** `Connector\CreateInput` (`column`, `required`) a
`MapDefinition::$createInputs` (výchozí `[]`). Pravidla
(`MapDefinitionRules`, porušení = chyba konektoru):

- vstupy jen u mapy s `canCreate`,
- sloupec existuje v cílové tabulce, je nejvýš jednou a není `id`,
  přirozený klíč, sloupec původu ani sloupec stromu oblasti,
- sloupec je **enum** (`enumString` / `enumInt` s `cfgItem`), nebo
  **odkaz** (`reference` na tabulku s `exchangeKey`); jiný typ je chyba,
- tabulka odkazu musí patřit oblasti z `references` oblasti mapy (D104) —
  stejné pravidlo jako u odkazů v hodnotách.

Hodnoty konektoru (`SourceValue::$createValues`) sloupec vstupu nést
nesmí — porušení pravidel obnovy (`SourceReferenceRules` nebo vedle).

**Uložení.** `imports_core_map_entries` dostane sloupec `create_inputs`
(`longtext`, JSON objekt sloupec → hodnota, nullable): enum klíčem
z cfgItem (jak ho nese sloupec cílové tabulky), odkaz řetězcem `"@klíč"`
ve stejné gramatice jako `target_ref`. Položky map jsou v `keepOnReset` —
vstupy přežijí Začít znovu.

- **Obnova map** sloupec nikdy nemění (je to rozhodnutí, ne hodnota zdroje).
- **Reset položky** (`EntryDecisions::reset()`, akce Reset) vstupy smaže.
- Změna akce z „založit“ na jinou vstupy smaže.

**Rozhodnutí.** `MapEntryDocument::validate()` u akce „založit“ (vedle
`createProblem()`): definice mapy z konektoru zdroje převodu; chybějící
povinný vstup = chyba „Doplň <název sloupce cílové tabulky>.“ (kód
`input_required`) na poli vstupu; enum mimo cfgItem = `input_invalid`;
odkaz kontroluje `checkTarget()` jako `target_ref`; vstup, který definice
nezná, = `input_unknown`. Bez konektoru (`ConnectorMissing`) vstupy
nejdou ověřit — chyba jako u „založit“ bez hodnot.

- `EntryDecisions::approve()` a `createProblem()` hlásí chybějící povinný
  vstup (`create.inputMissing`), takže ho uvidí i hromadné akce.
- **Hromadná schválení** (`ApproveProposalsAction`, `ApproveCreateAction`,
  i jejich verze napříč mapami zdroje) položku s chybějícím povinným
  vstupem přeskočí a souhrn řekne „Přeskočeno <N> — chybí <sloupec>“.

**Převést.** `AreaDiffReader` přidá vstupy k `create_values` položky: enum
jako skalár, odkaz jako `{"ref": "@klíč"}` — dál běží beze změny
(vyhodnocení odkazů `ValueReferences`, nevyřešený odkaz = nález
`Unresolved`). Srovnání převedeného záznamu bere vstupy jako ostatní
hodnoty: změněný vstup = aktualizace sloupce; odmítne-li ji dokument cíle,
je to nález `convert.invalidUpdate` jako jinde. Schválené „založit“, kterému
chybí povinný vstup (definice vstup přidala později), se nezakládá —
nález `create.inputMissing` s radou doplnit vstup.

**Obrazovky.**

- `MapEntryForm`: pod `target_ref` pole pro každý vstup definice — enum
  jako `select` s volbami cfgItem, odkaz jako `select` s volbami cílové
  tabulky odkazu a `allowCustom` (stejně jako `target_ref`, hodnota
  `@klíč`); popisek = popisek sloupce cílové tabulky, nápověda „Vyplň
  u akce Založit.“ Pole formuláře jsou virtuální (`_input_<sloupec>`) —
  dokument je složí do `create_inputs`, načtení formuláře je rozloží.
  Povinnost hlídá validace, ne formulář (akce se mění ve stejném
  formuláři).
- `MapEntriesViewer`: u položky s vyplněnými vstupy druhý řádek „Typ:
  Byt · Výchozí místo: B1“ — enum textem z cfgItem, odkaz klíčem (název
  záznamu, pokud ho cíl má). Položka „založit“ s chybějícím povinným
  vstupem nese štítek „Chybí vstup“ (styl jako nerozhodnutá položka)
  a filtr položek k rozhodnutí (akce Rozhodnout položky, D91) ji ukáže.
- Stránka Převod dat a rada Další krok: položky s chybějícím vstupem se
  počítají mezi položky k rozhodnutí.

**Testy:** pravidla definice (typy sloupců, `references`, sloupec v hodnotách
konektoru), validace položky (povinný, enum, odkaz, neznámý vstup), schválení
a hromadná schválení s počtem přeskočených, reset položky, obnova vstupy
nemění; integračně testovací konektor s mapou se dvěma vstupy (enum
povinný, odkaz nepovinný) — založení s oběma, aktualizace po změně vstupu,
nevyřešený odkaz vstupu jako nález, Začít znovu (reset tabulky cíle +
Převést) založí záznam se stejnými vstupy.

## Kroky (commit strategie)

1. `importPlanSteps` — jádro (pole, kompilace) a převodník (složený plán,
   pravidla, přeskočení map a záznamů mimo plán, souhrn obnovy) + testy (U1).
2. Rozhraní formátu záznamů do `core.exchange`, `importRecordFormats`,
   registr v převodníku, registrace formátu dokladů + testy (U2).
3. Vstupy založení — definice a pravidla, sloupec `create_inputs`,
   rozhodnutí a hromadná schválení, Převést + testy (U3, bez obrazovek).
4. Vstupy na obrazovkách — formulář a seznam položek, štítek, filtr
   a počty k rozhodnutí + testy formuláře a vieweru (U3).
5. Dokumentace: `docs/modules.md` kap. 5 (Pole `importPlanSteps`, Pole
   `importRecordFormats`), `docs/import-converter.md` (§ 2 vstupy
   v definici mapy, § 3 sloupec `create_inputs`, § 5 přeskočené mapy, § 6
   vstupy založení, § 6a kroky z modulů a úprava věty „moduly kroky
   nepřidávají“, § 6b registr formátů), `docs/exchange-format.md` (formát
   pro oblast záznamů = registrace `importRecordFormats`), `CLAUDE.md`
   tabulka dokumentů (řádek `import-converter.md` a `modules.md`); stav
   tasku, `tasks/README.md`, komentář do #185.

## Hotovo když

- [x] modul přidá krok do plánu převodu přes `importPlanSteps`, pravidla
  plánu platí nad složeným plánem a hlášky jmenují modul
- [x] mapa, záznamy a návrh způsobu konektoru pro oblast mimo plán zdroje
  dat se přeskočí se řádkem v souhrnu obnovy
- [x] rozhraní formátu záznamů je v `core.exchange`, formáty se registrují
  `importRecordFormats`, formát dokladů jede přes registr beze změny chování
- [x] mapa umí vstupy založení — definice s pravidly, uložení v rozhodnutí,
  validace, hromadná schválení s přeskočením, Převést s aktualizací
- [x] formulář a seznam položek mapy vstupy ukazují a chybějící vstup se
  počítá k rozhodnutí
- [x] cílené unit a integrační testy procházejí (testy obou
  `testCoreDoesNotNameTheAddon` také)
- [x] dokumentace, stav tasku a `tasks/README.md` aktualizované

## Odchylky od zadání

- **Virtuální pole formuláře jsou háček jádra** (`TableForm::virtualFields()`,
  `docs/edit-forms.md` kap. 28) — formulář položky dřív pole mimo sloupce
  tabulky neuměl načíst ani uložit. Samostatný commit jádra.
- **Sloupec `create_inputs` je typu `json`**, ne `longtext` — tak jsou
  deklarované ostatní JSON sloupce položky a podle typu je dekóduje
  `FormController` i `MapStore`.
- **Chybějící povinný vstup je konflikt plánu** s důvodem `inputMissing`
  (`AreaDiffItem::REASON_INPUT_MISSING`), ne nová skupina plánu — chová se
  jako ostatní konflikty (nález, řádek se nezakládá) a text je
  `create.inputMissing`.
- **Nevyplněný nepovinný vstup nullable sloupce je `null`** — vymazaný
  vstup hodnotu v cíli smaže (zadání to neřešilo).
- **„Založit“ potřebuje definici mapy od konektoru** i u mapy bez vstupů:
  bez konektoru schválení ani uložení neprojde (`create.noConnector`).
  Integrační testy, které „založit“ schvalují, proto dostávají konfiguraci
  s konektorem testu.
- **Plán je pro obnovu map povinný parametr** (`MapRefresher`,
  `SourceSetup`) — záložní soubor doplňku kroky modulů nemá a jejich mapy
  by se tiše přeskakovaly. `ConversionStatus::load()` plán dostává také:
  mapu mimo plán nepočítá do aktuálnosti ani k rozhodnutí.
- **Počty map (`MapCounts`) vstupy nepočítají**: čte je jen oblast, kde se
  z mapy nezakládá (tam čeká každé schválené „založit“). Kde se zakládá,
  jde stav oblasti z plánu převodu a filtr agendy z podmínky SQL s
  povinnými vstupy — shodu hlídá `CreateInputsTest`.
- **Seznam položek ukazuje vstupy u cíle** jedním textem (v tabulce ve
  sloupci Cíl, v seznamu na druhém řádku); štítek „chybí vstup“ nese
  i navržené „založit“, které hromadné schválení přeskočí.
- **Mapa mimo plán nemusí mít cílovou tabulku** (oprava 2026-12-06):
  zadání říkalo, že pravidlo tabulky platí i pro mapu, jejíž oblast plán
  zdroje dat nemá. Tabulku ale nese týž vypnutý modul jako krok plánu, takže
  obnova map zdroje dat bez modulu končila chybou „targets unknown table“
  místo přeskočení. `MapDefinitionRules::violations()` chybějící tabulku
  hlásí jen u mapy s oblastí v plánu; tabulku, která ve zdroji dat je,
  hlídají pravidla klíče a původu dál. Testy jádra to nezachytily — mapa
  fixtury míří do tabulky, která existuje vždy.
- **Názvy tabulek ve formulářích importu jsou v jazyce uživatele**
  (`TargetTables::forDataSource()` s jazykem) — popisek vstupu by jinak
  byl v jazyce zdroje dat.

## Mez ověření

Konektor `testSystem` je jen fixtura testů: formulář se vstupy v prohlížeči
nad živým zdrojem dat ověří až první konektor, který vstupy deklaruje
(`tasks/buildings-contracts-import.md` + privátní konektor).
