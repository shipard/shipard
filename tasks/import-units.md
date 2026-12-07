# Task: Převod — vlastní jednotky: kód a původ jednotek, mapa v oblasti Jednotky (#185 D137–D139)

**Stav:** hotovo — 2026-12-07 (#185 D137–D139); odchylky v kap. Výsledek implementace; zbývá konektor v privátním `connector-units.md` (D140) a ověření na dev serveru s ním

**Issue:** #185 (D85, D86, D91, D102–D106, D113, D125, D128, D137–D140; komentář „Vlastní jednotky — rozhodnutí D137–D140“), #166 D60

**Cíl:** Jednotky zdroje, které Nový Shipard nemá (vlastní jednotky
starého Shipardu, starší systémové jednotky bez protějšku), jdou převést.
Jednotka dostane přirozený klíč a původ záznamu, oblast Jednotky mapu
vedle výchozích dat a pokyny dokladů a smluv smějí nést jednotku odkazem
do mapy. Dnes takovou jednotku konektor blokuje — a s ní položku, doklad
i smlouvu.

**Předpoklad:** nic nečeká. Privátní
`shipard_old_import:tasks/connector-units.md` (mapa Jednotky, odkazy)
stojí na tomto tasku.

## Před implementací přečti

- issue #185: D85, D86, D91, D102–D106, D125, D128, D137–D140; #166 D60
- `docs/import-converter.md` § 2 (`MapDefinition`, odkazy), § 5
  (návrhy, stejný kód), § 6a (plán: `fromSource`, `standard`, plniče,
  Krok Položky, Výchozí data Shipardu, Data z jiného způsobu, Převést),
  § 6b (oblast záznamů, `references`)
- `docs/exchange-format.md` § 8 Jednotka (id jednotky bez systémového
  kódu), § Zakázky, oddíl Smlouvy Budov
- `docs/table-definitions.md` § 4 (`exchangeKey`, `exchangeLookupColumns`),
  § 9 (původ záznamu)
- `tasks/import-items.md` U1 (vzor kódu druhu položky — generátor,
  doplnění v `ds-upgrade`), U2, U3 (plnič `units`)
- kód:
  - `modules/core/units/` — `tables/core_units.jsonc` (+ `.md`),
    `src/UnitDocument.php`, `UnitsForm.php`, `UnitsViewer.php`,
    `UnitsProvisioner.php` (`plan()`, `provision()`), `config/unitsSeed.jsonc`,
    `README.md`
  - vzor kódu: `modules/economy/items/src/ItemKindCodeGenerator.php`,
    `ItemKindCodeBackfill.php`, `src/Core/Database/RecordCode.php`,
    `RecordCodeBackfill.php`, `src/Command/DataSource/DsUpgradeCommand.php`
    (doplnění kódů)
  - imports.core: `config/conversionPlan.jsonc` (oblast `units`,
    oblast `documents`), `Areas/PlanArea.php`, `ConversionPlan.php`,
    `ConversionPlanRules.php`, `AreaModeRules.php`, `AreaRuleException.php`,
    `Areas/Standard/UnitsFill.php`, `ItemKindsFill.php` (vzor
    `StandardKeys`), `module.jsonc` (`detailExtensions` →
    `LineageDetailExtension`)
  - `modules/core/exchange/src/Resolve/UnitResolver.php` (`resolve()`,
    `resolveId()`)
  - formáty s řádky předpisu:
    `modules/economy/periodicInvoicing/src/Rows/PrescriptionRowImportChecks.php`
    (`resolveUnit()`), `modules/core/exchange/schemas/shpd.workOrders.workOrder.v1.jsonc`,
    `modules/facility/buildings/schemas/shpd.buildings.contract.v1.jsonc`,
    `modules/economy/workOrders/src/Import/WorkOrderImportVerifier.php`,
    `modules/facility/buildings/src/Import/ContractImportVerifier.php`,
    `modules/facility/buildings/module.jsonc` (`importPlanSteps`)
  - testy: `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `tests/Unit/Module/Core/Exchange/Resolve/ExchangeKeyDefinitionsTest.php`,
    testy jednotek, `ConversionPlanTest.php`, `ItemsAreaTest.php`,
    testy importu zakázek a smluv

## Rozhodnutí k designu (potvrzená 2026-12-07, #185)

- **D137** — oblast Jednotky dostane mapu. Výchozí jednotky dál doplňuje
  plnič `units`; mapa nese jen jednotky zdroje, které Nový Shipard nemá
  („založit“ = vlastní jednotka s původem, přežije Začít znovu, D91;
  „zmapovat“; „nepřevádět“). Způsob „ze zdroje“ oblast nemá — nová
  vlastnost plánu „mapa bez způsobu ze zdroje“. Ve „výchozí Shipardu“
  o „založit“ rozhoduje člověk (D91).
- **D138** — přirozený klíč jednotky `code` a původ záznamu (vzor D106):
  systémová jednotka kód = systémový kód, ostatní z generátoru (zkratka
  přepsaná do ASCII, jedinečná), stávajícím doplní `ds-upgrade`. Plnič
  `units` umí říct klíče výchozích dat.
- **D139** — jednotka z mapy jde v řádcích dokladů a smluv odkazem do
  mapy, převodník ji vyhodnotí na id. Formát smlouvy a formát zakázky
  přijmou id jednotky jako formát dokladu (#166 D60). Oblasti Doklady
  a Smlouvy dostanou Jednotky do `references`.

## Upřesnění pro implementaci

### U1 — Kód jednotky (D138)

`core_units` dostane sloupec **`code`** (vzor `economy_items_kinds`,
`tasks/import-items.md` U1):

- `varchar(25)`, `nullable` jen kvůli pořadí `ds-upgrade`, unikátní
  index `unq_code`, skupina identity; povinnost a tvar hlídá
  `UnitDocument` (`RecordCode::isValid()`, délka, jedinečnost bez ohledu
  na velikost písmen),
- tabulka dostane `"exchangeKey": "code"`; `exchangeLookupColumns`
  (`system_code`) zůstává — reference `@system_code:pcs` platí dál.

**Generátor** (`UnitCodeGenerator`, vzor `ItemKindCodeGenerator`), jedno
pravidlo pro formulář, dokument, provisioner a doplnění:

- **systémová jednotka** (`system_code` neprázdný): kód = `system_code`,
- **ostatní:** zkratka (prázdná → název) přepsaná do ASCII (`iconv`
  `ASCII//TRANSLIT`), malými písmeny, `RecordCode::base()` →
  `RecordCode::unique()` proti všem kódům tabulky i v koši; prázdný
  základ → `unit`.

Systémová jednotka má kód pevný: `UnitDocument` odmítne jiný kód než
`system_code`, formulář ho ukáže jen ke čtení. U nové jednotky formulář
kód předvyplní generátorem, prázdný kód doplní dokument při uložení.
`UnitsProvisioner` zakládá výchozí jednotky s kódem. **Doplnění** kódu
stávajícím jednotkám v `ds-upgrade` (`UnitCodeBackfill` nad
`RecordCodeBackfill`, vedle `ItemKindCodeBackfill`): živé před košem,
systémové `system_code`. Viewer jednotek ukazuje kód; `core_units.md`
popíše kód a generátor.

**Původ záznamu:** dvojice `source_kind` / `source_ref` podle kontraktu
(`enumString(40)` s cfgItem `core.system.sourceKinds`, `varchar(60)`,
nullable, `system`, skupina `lineage`, index `idx_source`); tabulka do
`WITH_LINEAGE` v `RecordLineageContractTest`. `imports.core` zaregistruje
`LineageDetailExtension` i nad `core_units` (štítek „Převzato převodem“).

### U2 — Mapa v oblasti Jednotky (D137)

**Nová vlastnost oblasti plánu `sourceMode`** (`PlanArea::$sourceMode`,
výchozí `true`): `false` = oblast má mapu, ale **nemá způsob „ze
zdroje“**. Mapa pak žije ve způsobech „výchozí Shipardu“ (zmapovat,
nepřevádět a „založit“ podle D91) a „ručně“ (zmapovat, nepřevádět).

- `AreaModeRules::violation()`: `Source` u oblasti se `sourceMode: false`
  → nový kód `AreaRuleException::NO_SOURCE_MODE` s textem v
  `config/texts.jsonc` („Oblast <název> ze zdroje převést nejde — zdroj
  dodává jen hodnoty navíc k výchozím datům.“); dialog Způsob ji nenabídne.
- `ConversionPlanRules`: `sourceMode: false` jen u oblasti s tabulkou,
  `fromSource: true` a s `standard` (jinak porušení); `settings`
  a `records` ho mít nesmějí.
- Návrh způsobu od konektoru (`AreaModeProposal`) „ze zdroje“ u takové
  oblasti je porušení pravidel (`AreaModeSourceRules`).
- `docs/import-converter.md` § 6a: vlastnost v seznamu polí oblasti
  a pravidlech; věta o oblasti, kterou zdroj neplní (D85), se týká už jen
  Saldokont.

**Oblast `units`** v `config/conversionPlan.jsonc`: místo
`"fromSource": false` → `"sourceMode": false`; `standard` zůstává
`units`; komentář oblasti přepsat (vlastní jednotky zdroje mapou,
výchozí plničem, pevný překlad shodných jednotek je věc konektoru).
Náhled přidá sloupec `code` a původ (`{ "origin": true }`).

**Plnič `units`** (`UnitsFill`) implementuje `StandardKeys`: klíče =
kódy jednotek seedu (= systémové kódy) — „založit“ na kód výchozí
jednotky je pak konflikt hlášený už ve formuláři položky (D91).

**Zdroje dat, kde je oblast už převedená** (dnes ve způsobu „výchozí
Shipardu“ a Hotovo): po obnově map dostane oblast položky k rozhodnutí;
oblast se nemění, dokud člověk nerozhodne (zamčenou oblast odemkne).
Žádná migrace stavu oblasti není potřeba — ověřit integračním testem, že
oblast „výchozí Shipardu“ bez mapy po přibytí mapy jen čeká na rozhodnutí
a nic nepřevádí sama.

### U3 — Jednotka z mapy v pokynech (D139)

- **Plán:** oblast `documents` dostane do `references` `units`; krok
  Smlouvy doplňku Budovy (`modules/facility/buildings/module.jsonc`,
  `importPlanSteps`) také. Obě oblasti stojí za krokem Položky, pravidlo
  pořadí odkazů platí.
- **Formát dokladu** jednotku jako id už bere (#166 D60) — beze změny;
  test, že pokyn s odkazem `{map: units}` po vyhodnocení projde aplikátorem
  s id vlastní jednotky.
- **Formát smlouvy a formát zakázky:** `rows[].unit` smí být kromě textu
  i **celé číslo** — id aktivní jednotky (`UnitResolver::resolveId()`):
  schémata (`type: ["string", "integer", "null"]`, `.json` přegenerovat,
  drift test), `PrescriptionRowImportChecks::resolveUnit()` přijme
  `string|int` (číslo → `resolveId()`, text beze změny), oba verifikátory
  ho tak volají; neaktivní nebo neexistující id = `unit_not_found`.
  `docs/exchange-format.md` § Zakázky a oddíl Smlouvy Budov: jednotka
  textem, nebo id jako u dokladu.

## Testy

- jednotky: `UnitDocument` (kód povinný, tvar, jedinečnost bez ohledu na
  velikost písmen, systémová jednotka s pevným kódem), generátor (zkratka
  s diakritikou a tečkou, prázdná zkratka → název, kolize → `RecordCode::unique()`),
  provisioner s kódem, doplnění v `ds-upgrade`, formulář (předvyplnění,
  jen ke čtení u systémové),
- kontrakty: `RecordLineageContractTest`, `ExchangeKeyDefinitionsTest`,
- plán: `sourceMode` (pravidla, dostupné způsoby, odmítnutý způsob „ze
  zdroje“, návrh konektoru „ze zdroje“ jako porušení), `references`
  oblastí Doklady a Smlouvy,
- `UnitsFill` jako `StandardKeys`,
- formáty: smlouva a zakázka s id jednotky (aktivní, neaktivní,
  neexistující), text beze změny,
- integračně (testovací konektor s mapou jednotek): oblast Jednotky ve
  „výchozí Shipardu“ — výchozí jednotky z plniče, vlastní jednotka
  „založit“ s kódem a původem, „zmapovat“ na výchozí jednotku,
  „založit“ na kód výchozí jednotky jako konflikt; položka s odkazem na
  jednotku z mapy; doklad z oblasti záznamů s jednotkou z mapy; oblast
  převedená bez mapy po přibytí mapy čeká na rozhodnutí.

## Kroky (commit strategie)

1. Kód jednotky — sloupec, generátor, dokument, formulář, viewer,
   provisioner, doplnění v `ds-upgrade` + testy (U1).
2. Původ záznamu u jednotek a `LineageDetailExtension` + testy kontraktů (U1).
3. `sourceMode` v plánu, oblast Jednotky s mapou, `UnitsFill` jako
   `StandardKeys` + testy (U2).
4. Jednotka z mapy v pokynech — `references`, formáty smlouvy a zakázky
   s id jednotky + testy (U3).
5. Dokumentace: `modules/core/units/README.md` a `core_units.md`,
   `docs/import-converter.md` (§ 6a), `docs/exchange-format.md`
   (§ Zakázky, Smlouvy Budov), README doplňku Budovy (krok převodu);
   stav tasku, `tasks/README.md`, komentář do #185.

## Hotovo když

- [x] jednotka má přirozený klíč `code` (generátor, systémová = systémový
  kód, doplnění v `ds-upgrade`) a původ záznamu
- [x] oblast Jednotky má mapu bez způsobu „ze zdroje“, plnič `units` dává
  klíče výchozích dat
- [x] Doklady a Smlouvy smějí odkazovat na Jednotky; formáty smlouvy
  a zakázky přijmou id jednotky
- [x] cílené unit a integrační testy procházejí
- [x] dokumentace, stav tasku a `tasks/README.md` aktualizované

## Výsledek implementace (2026-12-07)

Pět commitů podle kroků. Unit sada a integrační testy
`tests/Integration/Imports/` (volný zdroj dat v režimu převodu) procházejí;
mapu jednotek dodává varianta testovacího konektoru `WithUnits` — statické
jednotky navíc k jednotkám položek snímku, položky a řádky dokladů
s jednotkou odkazem `{map: units}`.

**Odchylky a upřesnění proti zadání:**

- **Převod zkratky na kód** — `RecordCode::asciiFold()` je sdílená
  s generátorem kódu druhu položky (místo třetí kopie). Kód jednotky navíc
  ořezává okrajové oddělovače: `měs.` → `mes`, `Os / hod` → `os-hod`,
  `m²` → `m2`; tečka a podtržítko uvnitř zůstávají (`bal.10`).
- **Jedinečnost kódu i proti systémovým kódům** — vlastní jednotka nesmí
  zabrat kód ani systémový kód jiné jednotky (včetně koše). Opačný případ
  — seedová jednotka, jejíž kód už nese vlastní jednotka — provisioner
  nezakládá a bere ji jako existující (`core_units.md` → Kód jednotky).
- **Jedno čtení `sourceMode`** — `PlanArea::allowsSourceMode()`
  (`fromSource` a `sourceMode` zároveň) čtou pravidla způsobu, pravidla
  návrhů konektoru, `modeParameters` i `treeColumn`. Detail nerozhodnuté
  oblasti k tomu píše hlášku, že zdroj dodává jen hodnoty navíc.
- **Zamčená oblast po přibytí mapy** zůstává ve stavu Hotovo (nové
  položky snímku zamčenou oblast neotevírají, jako u ostatních oblastí);
  na rozhodnutí čeká po odemčení. Převést z nerozhodnutých položek nic
  nezakládá ani v jednom stavu.
- **Text nálezu `unit_not_found`** má pro id vlastní znění („Jednotka #N
  v tomto zdroji dat neexistuje nebo není aktivní“) a je na jednom místě
  (`PrescriptionRowImportChecks::unitNotFoundMessage()`); číslo zapsané
  textem zůstává kódem.
- **Beze změny** podle zadání: `shpd.dataset.workOrder.v1` (jednotka jen
  textem) a `UnitResolver::resolve()`.

**Neověřeno:** proklik stránky Převod dat a formuláře jednotky v prohlížeči;
chování nad skutečným konektorem (čeká na `connector-units.md`).
