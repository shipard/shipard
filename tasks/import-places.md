# Task: Převod — krok Místa a oblast se stromem (#185 D121–D123)

**Stav:** hotovo — 2026-12-05 (#185 D121–D123); ověřeno na `kb33-r…` s privátním `connector-places.md` (Výsledek ověření) — odchylky v kap. Výsledek implementace

**Issue:** #185 (D70, D82, D84, D99, D102–D104, D121–D124; komentář „Místa — rozhodnutí D121–D124“), #169 (D4, D6, D19)

**Cíl:** Převod dostane krok **Místa** se dvěma oblastmi — Druhy míst
a Místa. Místa dostanou přirozený klíč `code` a původ záznamu, druhy míst
hledání podle systémového kódu. Převodník se naučí **oblast se stromem**:
nadřazené místo je odkaz do mapy téže oblasti a Převést postaví celý
strom v jednom běhu — nadřazené před podřízenými.

**Předpoklad:** nic nečeká — odkazy v hodnotách konektoru
(`tasks/import-map-references.md`), plniče výchozích dat
(`tasks/import-standard-mode.md`) i hledání podle systémového kódu
(`tasks/import-items.md`, jednotky) jsou hotové. Konektor starého Shipardu
doplní privátní task `shipard_old_import:tasks/connector-places.md`
(mapa míst, D124).

## Před implementací přečti

- issue #185: D102–D104, D121–D124; issue #169: D4, D6, D7, D19
- `docs/import-converter.md` § 2 (odkazy v hodnotách), § 5 (pravidla
  odkazů), § 6 (původ v detailu záznamu), § 6a (plán převodu, Jednotky
  jako oblast bez zdroje, Plán převodu oblasti, Odkazy v hodnotách,
  Převést)
- `docs/places.md` (celý), `docs/table-definitions.md` § 4 (`exchangeKey`,
  `exchangeLookupColumns`, klíč bez unikátního indexu), § 9 (původ záznamu)
- `tasks/import-items.md` (vzor: hledání jednotek podle systémového kódu,
  plnič `units`, oblast bez zdroje, integrační test oblasti)
- kód:
  - `modules/base/places/tables/base_places_places.jsonc`,
    `base_places_kinds.jsonc`, `src/PlaceDocument.php`,
    `src/PlaceKindsProvisioner.php`, `src/PlaceTypes.php`
  - `src/Command/DataSource/DsUpgradeCommand.php`
    (`provisionPlaceKinds()` — seed druhů mimo `skipProvisioning`)
  - imports.core: `Areas/ValueReferences.php`, `AreaDiff.php`,
    `AreaDiffReader.php`, `AreaConverter.php` (`apply()`),
    `ConversionPlanRules.php`, `PlanArea.php`, `ConversionPlan.php`,
    `UnresolvedReference.php`, `ConvertTelling.php`,
    `Connector/SourceReferenceRules.php`, `Areas/Standard/UnitsFill.php`,
    `StandardFills.php`, `StandardContext.php`,
    `config/conversionPlan.jsonc`, `config/texts.jsonc`, `module.jsonc`
    (`detailExtensions` → `LineageDetailExtension`)
  - testy: `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `tests/Unit/Module/Core/Exchange/Resolve/ExchangeKeyDefinitionsTest.php`,
    `tests/Unit/Module/Imports/Core/Areas/AreaDiffTest.php`,
    `ConversionPlanTest.php`,
    `tests/Unit/Module/Imports/Core/Connector/SourceReferenceRulesTest.php`,
    `tests/Integration/Imports/ValueReferencesTest.php`,
    `AreaConverterTest.php`, `ItemsAreaTest.php` (vzor),
    `tests/Unit/Module/Base/Places/PlaceDocumentTest.php`,
    `PlaceKindsProvisionerTest.php`

## Rozhodnutí k designu (potvrzená 2026-12-05, #185)

- **D121** — krok Místa (`places`), `requires: ["setup"]`, v pořadí plánu
  za Položkami, před Přípravou dokladů. Oblast **Druhy míst** zdroj neplní
  (plnič = seed druhů), oblast **Místa** je volitelná s návrhem způsobu
  (D82). Částečně nahrazuje #169 D19 — seed druhů dál běží bezpodmínečně.
- **D122** — přirozený klíč místa je `code`, **bez unikátního indexu**
  (kód je jedinečný jen mezi sourozenci, #169 D4); místa nesou původ
  záznamu; druhy míst hledání `@system_code:<typ>`, přirozený klíč ne.
- **D123** — oblast se stromem: sloupec stromu smí odkazovat do mapy
  vlastní oblasti; Převést zakládá nadřazené před podřízenými v jednom
  běhu; nadřazená položka, která nevznikne, dělá z podřízené nevyřešený
  odkaz celým podstromem; cyklus je nevyřešený odkaz; obnova a založení od
  kořene, archivace od listů. Obecné v převodníku.
- **D124** — mapa míst v konektoru (privátní task); jádro z ní potřebuje
  jen to, že druh přijde jako `{"ref": "@system_code:<typ>"}` a nadřazené
  místo jako `{"map": "places", "key": "…"}`.

## Upřesnění pro implementaci

### U1 — Přirozený klíč a původ míst, hledání druhů (D122)

`base_places_places`:

- `"exchangeKey": "code"` — **bez unikátního indexu**; tabulka do
  `WITHOUT_UNIQUE_INDEX` v `ExchangeKeyDefinitionsTest` s důvodem „kód je
  jedinečný jen mezi sourozenci (#169 D4)“. Reference na kód, který nese
  víc živých míst, je `reference_ambiguous` — resolver se nemění.
- dvojice **původu** podle kontraktu (`source_kind` `enumString(40)`
  s cfgItem `core.system.sourceKinds`, `source_ref` `varchar(60)`,
  nullable, `system`, skupina `lineage`, index `idx_source`); tabulka do
  `WITH_LINEAGE` v `RecordLineageContractTest`.
- hlavičkový komentář definice („Záměrně tu NENÍ … `exchangeKey`“)
  přepsat: klíč je, unikátní index na kódu dál ne.

`base_places_kinds`: `"exchangeLookupColumns": ["system_code"]` (vzor
`core_units`). Přirozený klíč ani původ druhy nedostávají — zdroj převodu
je neplní.

`imports.core` `module.jsonc`: `LineageDetailExtension` i nad
`base_places_places` (štítek **Převzato převodem** a záložka Převod
v detailu místa). Detail místa už má rozšíření doplňku Budovy — obě musí
fungovat vedle sebe.

**Důsledek D122 k ověření testem:** převodník bere `code` jako klíč celé
tabulky. Dvě „založit“ se stejným kódem pod různými nadřazenými místy jsou
konflikt `keyTaken` u druhé a ručně založené místo se stejným kódem
kdekoli ve stromu také. Konektor proto dodává kódy jedinečné v celé mapě
(D124) — jádro se kvůli sourozencům nemění.

### U2 — Plnič `placeKinds`

- `PlaceKindsProvisioner` dostane čtecí **`plan()`** — systémové kódy,
  které by `provision()` založil, bez zápisu; stejné pravidlo jako
  `provision()` (řádek se stejným `system_code` v jakémkoli stavu = je).
  `provision()` a volání z `ds-upgrade` se nemění.
- **`PlaceKindsFill`** v `Areas/Standard/` (vzor `UnitsFill`): id
  `placeKinds`, modul `base.places` v `StandardFills::IDS`. Typy
  z kompilované konfigurace zdroje dat (`StandardContext::configuration()`,
  cfgItem `base.places.types`) — názvy druhů v jazyce zdroje dat jako
  v `ds-upgrade`; bez konfigurace `StandardMissing::blocked(…)`.
- Bez `StandardKeys` — oblast Druhy míst mapu nemá.
- Druhy ze seedu existují v každém zdroji dat (seed běží i pod
  `skipProvisioning`), takže plnič typicky nic nezakládá. Je tu kvůli
  pravidlu odkazů (odkaz smí mířit jen do tabulky oblasti z `references`)
  a aby zdroj dat se smazaným seedem šel doplnit.

### U3 — Oblast se stromem v převodníku (D123)

**Plán.** `PlanArea` dostane `?string $treeColumn` (v JSONC
`"treeColumn": "parent"`). `ConversionPlanRules`:

- jen oblast s tabulkou (ne `settings`, ne `records`) a `fromSource: true`,
- sloupec existuje v **základní** definici tabulky, má `reference` na
  **tutéž** tabulku, není `exchangeKey` a je nullable,
- pravidlo „oblast neodkazuje sama na sebe v `references`“ zůstává —
  sloupec stromu je jediný odkaz na vlastní oblast.

**Pravidla odkazů konektoru** (`SourceReferenceRules`): ve sloupci stromu
smí `createValues` nést `{"map": "<mapa vlastní oblasti>", "key": …}`
i `{"ref": "@…"}` do vlastní tabulky. V jiném sloupci je odkaz do vlastní
oblasti porušení jako dnes; závislé řádky (`createChildren`) sloupec stromu
nemají.

**Vyhodnocení odkazů** (`ValueReferences::resolve()` dostane sloupec stromu
a id vlastní mapy). Odkaz sloupce stromu do vlastní mapy, jehož položka má
schválené „založit“, je ve snímku a **živý řádek s jejím původem zatím
nemá** (dnes `notCreated`), není nevyřešený — je **čekající**: do hodnot
jde značka čekajícího odkazu s klíčem nadřazené položky (vlastní malý
value object, ne id), ne `UnresolvedReference`. Ostatní výsledky beze
změny (`undecided`, `notConverted`, `missing` … jsou nevyřešené hned).

**Plán převodu** (`AreaDiff::compute()`): nejdřív se spočítají skupiny
jako dnes, pak se dořeší čekající odkazy — opakovaně, dokud se něco mění
(přenos celým podstromem):

| Nadřazená položka je ve skupině | Podřízená položka |
|---|---|
| `create` | zůstává ve své skupině s čekajícím odkazem; u `update` je čekající odkaz vždy změna |
| `restore` | dostane id obnovovaného řádku (`targetId`) — dál se počítá jako běžná hodnota (`update` / `unchanged`) |
| `unresolved`, `blocked`, `conflict` | `unresolved`, nový důvod **`parentNotCreated`** („nadřazený záznam v tomto převodu nevznikne“) |
| řetěz čekajících odkazů se vrací do sebe (i místo samo sobě) | `unresolved`, nový důvod **`cycle`** |

Nevyřešená položka se nezakládá ani neaktualizuje, existující řádek
zůstává, jak je (D103). Texty `unresolved.parentNotCreated`
a `unresolved.cycle` v `imports.core.texts` (cs, en); `ConvertTelling`
jmenuje nadřazenou hodnotu jejím popiskem. Detail položky mapy (čtení bez
ohledu na rozhodnutí) ukáže čekající odkaz jako „založí se převodem“.

**Zápis** (`AreaConverter::apply()`) u oblasti se stromem:

1. **obnova** od kořene (nadřazený řádek se obnoví dřív, než pod něj
   přijde podřízený — `PlaceDocument` jinak odmítne nadřazené místo
   mimo živý stav),
2. **založení** od kořene; čekající odkaz se dosadí z `$createdIds`
   (mapa klíč položky → id založeného řádku už existuje pro závislé
   řádky). Mezi položkami, které jdou na řadu současně, rozhoduje
   **přirozené pořadí klíče** (`strnatcasecmp` nad hodnotou
   `exchangeKey`) — místa tak dostanou `order_pos` v pořadí kódů,
3. **aktualizace** od kořene (přesun pod místo založené v tomtéž běhu),
4. **archivace od listů** (`PlaceDocument` nedovolí archivovat místo se
   živým podřízeným, D7),
5. závislé řádky jako dnes.

Řádek, jehož nadřazený záznam se nepodařilo založit, se přeskočí — oblast
se stejně vrací (vzor `applyChildren()`). Pořadí počítá čistá funkce nad
položkami plánu (testovatelná bez databáze). Oblasti bez stromu zůstává
dnešní pořadí zápisu.

Po zápisu dál platí kontrola „plán oblasti je prázdný“ — čekající odkazy
už jsou skutečná id.

### U4 — Krok a oblasti (D121)

`config/conversionPlan.jsonc`, nový krok za `items`:

- **Krok `places`** — „Místa“ / „Places“, `order: 55`,
  `requires: ["setup"]`. Odemyká se po Úvodním nastavení, souběžně
  s Účetním rozvrhem a kroky za ním; rada „Další krok“ ho nabídne po
  Položkách.
- **Oblast `placeKinds`** — „Druhy míst“ / „Place kinds“,
  `table: base_places_kinds`, `fromSource: false`, `standard:
  "placeKinds"`, `requiresModules: ["base.places"]`; náhled `table`
  (viewer `base.places.kinds`) se sloupci `name`, `type`.
- **Oblast `places`** — „Místa“ / „Places“, `table: base_places_places`,
  `optional: true`, `treeColumn: "parent"`, `references: ["placeKinds"]`,
  `requiresModules: ["base.places"]`; náhled `table` (viewer
  `base.places.places`) se sloupci `code`, `name`, `kind`, `parent`,
  `{origin: true}` (odkazy se ukážou popiskem podle `displayPattern`).

Komentáře u kroku a oblastí v JSONC: proč krok stojí jen na Úvodním
nastavení, proč Druhy míst zdroj neplní, sloupec stromu (D123).

### U5 — Dokumentace, nápověda

- `docs/import-converter.md`: úvodní odstavec (task), § 2 (odkaz do
  vlastní mapy jen ve sloupci stromu), § 5 (pravidla odkazů), § 6
  (`LineageDetailExtension` i nad místy), § 6a (tabulka kroků, krok
  Místa, `treeColumn` a jeho pravidla, Odkazy v hodnotách — čekající
  odkaz a důvody `parentNotCreated` / `cycle`, Převést — pořadí zápisu
  oblasti se stromem), § 9 (testy); README doplňku `imports.core`.
- `docs/places.md`: § 1 (přirozený klíč `code` bez unikátního indexu,
  původ záznamu — D122 naplňuje D6), § 6 (věta „místa se ze starého
  Shipardu nepřevádějí“ → převádějí se, #185 D121; seed druhů dál
  bezpodmínečně), § 7 (vyškrtnout `exchangeKey` a import ze starého
  Shipardu; výměnný formát a datové sady míst zůstávají mimo).
- `docs/table-definitions.md` § 4: místo jako příklad klíče bez
  unikátního indexu (kód jedinečný jen mezi sourozenci).
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: krok Místa — druhy
  míst jako výchozí data Shipardu, místa ze zdroje i se stromem, místo
  v archivu zdroje s návrhem „nepoužito“, nálezy nadřazeného místa
  a cyklu; jemnější druhy (Pokoj, Byt, Kancelář…) se nastavují ručně
  **až po skončení převodu** — dřív je Převést vrátí.
  `help/mista/mista-a-druhy-mist.md`: místo převzaté převodem. Pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- jemnější druhy míst při převodu (starý Shipard je strukturovaně nemá —
  ručně po skončení převodu)
- převod místa v archivu zdroje rovnou do archivu (převod zakládá jen
  živé záznamy)
- výměnný formát a datové sady míst (klíč už je, formát ne)
- odkazy jiných oblastí na místa (majetek, LAN, IoT, rezervace) — se
  svými oblastmi
- hromadné „Nepřevádět“ celého podstromu v mapě

## Kroky (commit strategie)

1. Klíč a původ míst, hledání druhů podle systémového kódu, rozšíření
   detailu (U1) + testy kontraktu.
2. `plan()` provisioneru druhů míst a plnič `placeKinds` (U2) + testy.
3. Oblast se stromem: plán a pravidla, pravidla odkazů, čekající odkaz,
   plán převodu a pořadí zápisu (U3) + unit testy.
4. Krok Místa v plánu, náhledy, testovací konektor s mapou míst
   + integrační testy (U4).
5. Dokumentace a nápověda (U5), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `RecordLineageContractTest` s místy; `ExchangeKeyDefinitionsTest` —
  místa v seznamu bez unikátního indexu, druhy míst s hledáním podle
  systémového kódu,
- `PlaceKindsProvisioner::plan()`: prázdná tabulka, částečně naplněná,
  archivovaný i smazaný systémový druh se nepočítá jako chybějící;
  `PlaceKindsFill` `missing()` / `fill()`, bez konfigurace blokovaný,
- `ConversionPlanRules`: sloupec stromu neexistuje, nemá referenci,
  odkazuje na jinou tabulku, je `exchangeKey`, je u oblasti `settings`
  nebo `records`, u oblasti `fromSource: false`; skutečný plán (krok Místa,
  `references`, `treeColumn`) bez porušení,
- `SourceReferenceRules`: odkaz do vlastní mapy ve sloupci stromu
  v pořádku, v jiném sloupci porušení; `ref` do vlastní tabulky ve sloupci
  stromu v pořádku,
- `AreaDiff`: podřízená pod zakládanou nadřazenou → `create` s čekajícím
  odkazem; pod obnovovanou → id obnovovaného řádku; nadřazená
  nevyřešená / blokovaná / v konfliktu → `parentNotCreated`, přenos přes
  tři úrovně; cyklus dvou položek a místo samo sobě → `cycle`; existující
  řádek přesunutý pod zakládanou nadřazenou → `update`,
- pořadí zápisu (čistá funkce): nadřazené před podřízenými, sourozenci
  podle přirozeného pořadí klíče (`9` před `10`), archivace od listů.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor
s mapou `places`, vzor `ItemsAreaTest`):

- **Druhy míst** „výchozí Shipardu“: plnič nic nezaloží (seed je), oblast
  vyrovnaná; po smazání seedového druhu ho Převést doplní,
- **Místa:** jeden Převést postaví strom o třech úrovních (budova ›
  podlaží › místnost) s druhem odkazem `@system_code:…`, s původem,
  `order_pos` v pořadí kódů; druhý Převést nic nezapíše,
- změna nadřazeného místa ve zdroji → přesun pod místo založené v tomtéž
  běhu,
- nadřazené místo „nepřevádět“ před prvním Převést → podstrom nevznikne
  (nálezy `parentNotCreated`), zbytek stromu ano,
- nadřazené místo i jeho podstrom „nepřevádět“ po převodu → archivace od
  listů bez chyby,
- cyklus ve hodnotách konektoru → nálezy `cycle`,
- dvě místa se stejným kódem pod různými nadřazenými → konflikt
  `keyTaken` u druhého (D122),
- **Začít znovu** postaví druhy i strom znovu,
- `ds-upgrade` mimo režim převodu: seed druhů míst beze změny, datové sady
  (`dataset-seed`, očekávané výstupy) beze změny.

## Ověření na dev serveru

Dělá člověk se zdrojem `kb33-r…` (`realCopy`), po privátním tasku:

1. `ds-upgrade` (sloupce původu míst), Obnovit mapy.
2. Úvodní nastavení hotové (Fiskální roky a Vlastní firma zamčené) — krok
   Místa se otevře, i když Účetní rozvrh hotový není.
3. Druhy míst „výchozí Shipardu“, Převést (nic k doplnění), Hotovo.
4. Místa: návrh způsobu „ze zdroje“; návrhy 255 „založit“ a 2
   „nepoužito“; schválit, Převést → 255 míst v jednom běhu, strom o třech
   úrovních (budova › podlaží › místnost nebo ostatní), bez nálezů;
   Hotovo.
5. `import-convert --dry-run` nemá co zapsat; strom v Nastavení → Místa
   i v sekci Budovy odpovídá zdroji.

## Hotovo když

- [x] místa mají přirozený klíč `code` a původ záznamu, druhy míst
  hledání podle systémového kódu, detail místa původ ukazuje
- [x] plnič `placeKinds` nad provisionerem s čtecím `plan()`
- [x] oblast se stromem: plán, pravidla, čekající odkaz, nálezy
  `parentNotCreated` a `cycle`, pořadí zápisu
- [x] krok Místa s oblastmi Druhy míst a Místa, náhledy
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek implementace (2026-12-05)

Pět commitů podle kroků. Unit sada a integrační testy
`tests/Integration/Imports/` (volný zdroj dat v režimu převodu, konektor
`testSystem` s mapou míst) procházejí; nový `PlacesAreaTest` staví strom
budova › podlaží › místnost nad vlastními typy míst testu.

**Odchylky a upřesnění proti zadání:**

- **Závislost doplňku na místech** — rozšíření detailu místa (původ
  záznamu) smí deklarovat jen modul, který na modulu tabulky závisí
  (`ModuleUiExtensionRules`). Doplněk `imports.core` proto nově závisí na
  `base.places`; místa jsou součástí základní instalace, zdroj dat se tím
  nemění.
- **Co plán nepředvídá** (rozhodnuto při plánování) — zápis, který odmítne
  až dokument místa, zůstává nález `failed` a oblast se vrátí celá:
  archivace nadřazeného místa, jehož podřízená místa zůstávají „založit“,
  a cyklus mezi už převedenými místy. Řeší ho rozhodnutí celého podstromu;
  popsané v `docs/import-converter.md` § 6a a v nápovědě, pokryté testem.
- **Obnova místa** jde přes dva přechody stavu a dokument místa při prvním
  kontroluje uložené nadřazené místo — u oblasti se stromem jde proto
  sloupec stromu už s prvním přechodem, ostatní hodnoty s posledním.
- **Obnovované místo pod právě zakládaným** se zapisuje až za svým
  nadřazeným místem, i když fáze obnovy běží před zakládáním
  (`Areas\TreeOrder`).
- **Přímé podřízené místa „nepřevádět“** má nález `notConverted` (odkaz
  vede na položku, která se nepřevádí), `parentNotCreated` nesou až místa
  hlouběji v podstromu.
- **Jazyk druhů míst** — plnič zakládá druhy v jazyce zdroje dat jako
  `ds-upgrade` (`StandardContext::$dataSourceLanguage`), ne vždy česky.
- **`ds-upgrade` mimo režim převodu a datové sady** — beze změny chování
  hlídají dosavadní unit testy provisioneru a sad; nový integrační test
  k nim nevznikl.

## Výsledek ověření (2026-12-05)

Člověk na `kb33-r…` po privátním tasku konektoru (`ds-upgrade`, obnova
map, Převést oblasti Místa); kontrola čtením a cílenými testy,
agregovaně, bez názvů.

- **Testy:** cílené unit testy jádra (`TreeOrderTest`, `AreaDiffTest`,
  `ConversionPlanTest`, `SourceReferenceRulesTest`,
  `PlaceKindsProvisionerTest`, `PlaceKindsFillTest`,
  `RecordLineageContractTest`, `ExchangeKeyDefinitionsTest`,
  `PlaceDocumentTest`) a unit testy mapy míst konektoru procházejí.
  Integrační testy (`PlacesAreaTest`, testy konektoru) pouštěl Claude Code
  při implementaci.
- **Mapa míst:** 257 položek — 255 schválené „založit“ (návrh „založit“),
  2 schválené „nepřevádět“ (návrh „nepoužito“ — místa v archivu zdroje).
  Žádná blokovaná ani nerozhodnutá. Oblast Místa měla návrh způsobu „ze
  zdroje“.
- **Cíl:** 255 míst v jednom běhu Převést, všechna V pořádku, s původem
  `import.oldShipard`, bez adresy i poznámky. Proti snímku sedí u všech
  kód, název, zkrácený název, druh podle typu (1 budova, 5 podlaží,
  196 místností, 53 ostatních) i nadřazené místo. Druhy míst: jen 8
  seedových, žádný nový.
- **Strom:** 54 míst nejvyšší úrovně, 201 pod nadřazeným místem; ve všech
  7 skupinách sourozenců jde `order_pos` v přirozeném pořadí kódů, bez
  opakování.
- **Plán převodu:** `import-convert --dry-run` nemá v oblasti Místa co
  zapsat. Oblast Druhy míst je ve způsobu „ručně“ (seedové druhy už
  zdroj dat má), takže ji Převést neplní — plnič `placeKinds` se nad
  skutečným zdrojem dat nespouštěl. Úvodní nastavení zamčené, Druhy míst
  a Místa v době ověření ještě bez Hotovo.

**Pro praxi:** archivace nadřazeného místa, jehož podřízená místa
zůstávají „založit“, skončí nálezem `failed` a vrátí celou oblast
(Výsledek implementace) — rozhoduje se celý podstrom najednou.
