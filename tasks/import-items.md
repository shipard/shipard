# Task: Převod — krok Položky (#185 D105, D106)

**Stav:** hotovo — 2026-12-04 (#185 D105, D106); ověřeno na `54dw-o…` ve způsobu Druhů „ze zdroje“ (Výsledek ověření) — nález: druhy převedené ze zdroje a systémové druhy z `ds-upgrade` po skončení převodu by se zdvojily, řeší D108 (`tasks/item-kinds-default.md`)

**Issue:** #185 (D84–D91, D99, D102–D107; komentář „Krok Položky a odkazy mezi mapami — rozhodnutí D102–D107“)

**Cíl:** Převod dostane krok **Položky** se třemi oblastmi — Jednotky,
Druhy položek a Položky. Cílový zdroj převodu dnes nemá jednotky ani druhy
(provisioning v režimu převodu neběží), takže položky bez nich založit
nejde. Druhy položek dostanou přirozený klíč `code` a původ záznamu, aby
šly mapovat a zakládat převodem; jednotky hledání podle systémového kódu,
aby na ně šlo odkázat.

**Předpoklad:** hotový `tasks/import-map-references.md` (odkazy v hodnotách
konektoru, `references` v plánu, nález nevyřešeného odkazu). Konektor
starého Shipardu doplní privátní task
`shipard_old_import:tasks/connector-items.md` (mapy druhů a položek).

## Před implementací přečti

- issue #185: D84–D91, D99, D102–D107
- `tasks/import-map-references.md`, `tasks/import-standard-mode.md`
  (plniče výchozích dat, Saldokonta jako oblast bez zdroje),
  `tasks/import-standard-create-pending.md` (D91, `StandardKeys`),
  `tasks/number-series-vat-registration-codes.md` (vzor kódu záznamu)
- `docs/import-converter.md` § 6a (plán, výchozí data, náhled oblasti)
- `docs/table-definitions.md` § 4 (`exchangeKey`, `exchangeLookupColumns`,
  `RecordCode`), § 9 (původ záznamu)
- `docs/exchange-format-items.md` § 5 (druh položky, `KindResolver`)
- tabulky a kód modulů:
  - `modules/economy/items/tables/economy_items_kinds.jsonc` + `.md`,
    `economy_items.md`, `src/ItemKindDocument.php`,
    `src/ItemKindsForm.php`, `src/ItemKindsViewer.php`,
    `src/ItemKindsProvisioner.php`, `config/itemKindsSeed.jsonc`
  - `modules/core/units/tables/core_units.jsonc` + `.md`,
    `src/UnitsProvisioner.php`, `config/unitsSeed.jsonc`
  - `modules/economy/codebooks/src/VatRegistrationCodeGenerator.php`,
    `VatRegistrationCodeBackfill.php`, `VatRegistrationDocument.php`,
    `VatRegistrationsForm.php` (vzor kódu), `src/Core/Database/RecordCode.php`,
    `RecordCodeBackfill.php`
  - `src/Command/DataSource/DsUpgradeCommand.php` (provisioning jednotek
    a druhů, doplnění kódů)
  - imports.core: `Areas/Standard/` (`StandardFills`, `BalancesFill`,
    `AccountChartFill` se `StandardKeys`), `Areas/Preview/PreviewKinds.php`,
    `Ui/Preview/` (`PersonsPreview`, `AreaPreviews`),
    `config/conversionPlan.jsonc`
  - `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `ExchangeKeyDefinitionsTest`

## Rozhodnutí k designu (potvrzená 2026-12-04, #185)

- **D105** — krok Položky po Účetním rozvrhu, souběžně s Číselníky
  a Osobami: Jednotky (zdroj je neplní — výchozí Shipardu, nebo ručně),
  Druhy položek (výchozí Shipardu s mapou typů zdroje, nový sloupec `code`
  jako přirozený klíč, původ záznamu), Položky (odkazují na Jednotky, Druhy
  položek a Účty).
- **D106** — mapa položek v konektoru: použité v převáděném období =
  „založit“, ostatní „nepoužito“; kandidát „stejný kód“ není; duplicitní
  kód = konflikt `keyTaken`; neznámá jednotka a další případy blokují
  (privátní task).
- D91 platí beze změny: ve „výchozí Shipardu“ je „založit“ dovolené, ne
  navrhované — vlastní typ zdroje jde k rozhodnutí.

## Upřesnění pro implementaci

### U1 — Kód druhu položky

`economy_items_kinds` dostane sloupec **`code`**:

- `varchar(25)`, `nullable` jen kvůli pořadí `ds-upgrade` (vzor kódu
  číselných řad a registrací DPH, #166 D17), unikátní index `unq_code`,
  skupina identity; povinnost a tvar hlídá `ItemKindDocument`
  (`RecordCode::isValid()`, délka, jedinečnost bez ohledu na velikost
  písmen),
- tabulka dostane `"exchangeKey": "code"`.

**Generátor** (`ItemKindCodeGenerator`, vzor
`VatRegistrationCodeGenerator`), jedno pravidlo pro formulář, dokument
a doplnění:

- **systémový druh** (`system_code` není prázdný): kód = `system_code`
  (`service`, `stock`, `accounting`, `other`),
- **ostatní druhy:** název přepsaný do ASCII (`iconv` `ASCII//TRANSLIT`,
  jako `PreprocessRuleDocument`), malými písmeny,
  `RecordCode::base()` → `RecordCode::unique()` proti všem kódům tabulky
  i v koši; prázdný základ → `kind`.

**Systémový druh má kód pevný:** `ItemKindDocument` odmítne kód jiný než
`system_code`, formulář ho ukáže jen ke čtení. U nového druhu formulář
kód předvyplní generátorem (vzor `VatRegistrationsForm`), prázdný kód při
uložení doplní dokument.

**Provisioner** zakládá systémové druhy i s kódem. **Doplnění** kódu
stávajícím druhům v `ds-upgrade` (`ItemKindCodeBackfill` nad
`RecordCodeBackfill`, vedle `VatRegistrationCodeBackfill`): živé před
košem, systémové `system_code`.

Viewer druhů ukazuje kód (řádek, detail); `.md` tabulky popíše kód
a generátor.

### U2 — Původ u druhů, hledání u jednotek

- `economy_items_kinds`: dvojice původu podle kontraktu (`source_kind`
  `enumString(40)` s cfgItem `core.system.sourceKinds`, `source_ref`
  `varchar(60)`, nullable, `system`, skupina `lineage`, index
  `idx_source`); tabulka do `WITH_LINEAGE` v
  `RecordLineageContractTest`.
- `core_units`: `"exchangeLookupColumns": ["system_code"]` — odkaz
  `@system_code:pcs` (D102). Přirozený klíč jednotky nedostávají: oblast
  Jednotky zdroj neplní a uživatelská jednotka systémový kód nemá.
- `.md` obou tabulek a `docs/table-definitions.md` § 4 (příklad hledání
  bez přirozeného klíče, pokud tam ještě není).

### U3 — Plniče výchozích dat Jednotky a Druhy položek

`Areas/Standard/StandardFills`: nové `units` (modul `core.units`)
a `itemKinds` (modul `economy.items`).

- **Provisionery** dostanou čtecí `plan()` (co by `provision()` založil,
  bez zápisu; vzor `BalancesProvisioner::plan()`); `provision()` zůstává,
  jak je, a `ds-upgrade` ho volá dál.
- **`UnitsFill`** a **`ItemKindsFill`** nad nimi (vzor `BalancesFill`):
  `missing()` z `plan()`, `fill()` z `provision()`, seed z modulu.
- **`ItemKindsFill` implementuje `StandardKeys`:** klíče = kódy systémových
  druhů ze seedu (D91 — „založit“ na kód systémového druhu se při vstupu
  do způsobu vrací na návrh a formulář položky mapy na něj upozorní).
- Řádky plničů nemají původ (D71) a existující řádek plnič nemění.

### U4 — Krok a oblasti (D105)

`config/conversionPlan.jsonc`:

- **Krok `items`** — „Položky“ / „Items“, `order: 50`,
  `requires: ["chart"]`. Souběžný s kroky Číselníky a Osoby.
- **Oblast `units`** — „Jednotky“ / „Units“, `table: core_units`,
  `fromSource: false`, `standard: "units"`, `requiresModules:
  ["core.units"]`; náhled `table` se sloupci `shortcut`, `name`,
  `quantity`.
- **Oblast `itemKinds`** — „Druhy položek“ / „Item kinds“,
  `table: economy_items_kinds`, `standard: "itemKinds"`,
  `requiresModules: ["economy.items"]`; náhled `table` (viewer
  `economy.items.kinds`) se sloupci `code`, `name`, `item_type`,
  `{origin: true}`. Způsoby „ze zdroje“ i „výchozí Shipardu“ jako u Účtů;
  hlavní scénář je „výchozí Shipardu“ s mapou typů zdroje (D86, D91).
- **Oblast `items`** — „Položky“ / „Items“, `table: economy_items`,
  `references: ["units", "itemKinds", "accounts"]`,
  `requiresModules: ["economy.items"]`, náhled `items` (U5). Není
  volitelná.

Převést nepotřebuje zvláštní kód: druhy a položky jsou běžné oblasti
s tabulkou, odkazy řeší `tasks/import-map-references.md`. Ověřit testem:

- položka vzniká cestou `ItemDocument` s původem, druh určuje `item_type`
  (konektor ho neposílá),
- účet v účetnictví u položky odkazem přes mapu účtů; položka, jejíž účet
  mapa účtů nepřevádí = nález `notConverted`,
- jednotka odkazem `@system_code:…` — bez převedené oblasti Jednotky nález
  `notFound`, po převedení vyřešeno,
- druh odkazem přes mapu druhů — „zmapovat“ na systémový druh i „založit“
  vlastního druhu,
- duplicitní kód dvou „založit“ = konflikt `keyTaken` u druhé položky,
  po „zmapovat“ na první je oblast vyrovnaná.

### U5 — Náhled oblasti Položky (D99)

Nový druh náhledu **`items`** (jen nad `economy_items`, `PreviewKinds` +
`TABLES`, třída `ItemsPreview` v `Ui/Preview/`, řádek v
`AreaPreviews::CLASSES`), vzor `PersonsPreview` — souhrn místo řádků,
katalog může mít statisíce položek:

- počty podle typu položky (služba, zásoba, účetní, ostatní), z toho
  s původem převodu,
- účetní položky bez účtu v účetnictví (počet, jen když nějaké jsou;
  sloupec z rozšíření účetnictví — bez něj řádek chybí),
- odkaz do agendy Položky.

Čte agregací, nejvýš dva dotazy.

### U6 — Dokumentace, nápověda

- `docs/import-converter.md` § 6a: krok Položky v tabulce kroků, oblasti
  Jednotky a Druhy položek, plniče `units` a `itemKinds`, náhled `items`;
  README doplňku.
- `docs/exchange-format-items.md` § 5: druh má kód — `KindResolver` se
  nemění (hledání podle kódu případně později).
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: krok Položky — co se
  převádí, Jednotky a Druhy položek jako výchozí data Shipardu, typy
  položek zdroje jako mapa (zmapovat na systémový druh, nebo založit
  vlastní), položky podle použití v období, blokované položky a nálezy
  odkazů. `help/polozky/zalozeni-polozky.md`: kód druhu. Pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- sazba DPH, ceníky a sklad na položce (položka je v Shipardu zatím nemá)
- kódy dodavatelů, EAN, sady položek, značky, nastavení kasy
- obraty položek jako historie (podklad přehledů a asistenta)
- hledání druhu podle kódu ve výměnném formátu položek
- náhradní kód položky při duplicitě ve zdroji (podle praxe)

## Kroky (commit strategie)

1. Kód druhu položky — sloupec, generátor, dokument, formulář, viewer,
   provisioner, doplnění v `ds-upgrade` (U1) + testy.
2. Původ u druhů, hledání jednotek podle systémového kódu (U2) + test
   kontraktu.
3. Plniče `units` a `itemKinds` s čtecím `plan()` provisionerů (U3)
   + testy.
4. Krok a oblasti, náhled `items`, testovací konektor s mapami druhů
   a položek (U4, U5) + integrační testy.
5. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- generátor kódu druhu: systémový druh, název s diakritikou a mezerami,
  obsazený kód (`-2`), kód v koši obsazený, prázdný základ,
- `ItemKindDocument`: neplatný tvar, duplicita bez ohledu na velikost
  písmen, systémový druh s jiným kódem, prázdný kód se doplní,
- doplnění kódu: systémové druhy `system_code`, uživatelské z názvu, živé
  před košem, druhý běh nic,
- `RecordLineageContractTest` s druhy položek; `ExchangeKeyDefinitionsTest`
  (kód má unikátní index),
- `plan()` provisionerů jednotek a druhů: prázdná tabulka, částečně
  naplněná, archivovaný systémový záznam se nepočítá jako chybějící
  (stejné pravidlo jako `provision()`),
- `ItemKindsFill::keys()` = kódy systémových druhů,
- `ConversionPlanRules` nad skutečným plánem (krok Položky, `references`),
- `ItemsPreview`: počty podle typu, s původem, účetní bez účtu.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor
s mapami `itemKinds` a `items`):

- **Jednotky** „výchozí Shipardu“: Převést založí systémové jednotky,
  oblast vyrovnaná, druhý běh nic,
- **Druhy** „výchozí Shipardu“: Převést založí systémové druhy, obnova
  mapy po doplnění dá návrh „stejný kód“; vlastní typ k rozhodnutí,
  „založit“ ho založí s kódem a původem,
- **Položky:** scénáře z U4,
- **Začít znovu:** jednotky, druhy i položky se postaví znovu,
- `ds-upgrade` mimo režim převodu: systémové druhy dostanou kód,
  datové sady (`dataset-seed`, očekávané výstupy) beze změny.

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po privátním tasku:

1. `ds-upgrade`, Obnovit mapy.
2. Krok Položky se otevře (Účetní rozvrh je hotový).
3. Jednotky „výchozí Shipardu“, Převést, Hotovo.
4. Druhy položek „výchozí Shipardu“, Převést → systémové druhy; tři typy
   zdroje s návrhem „stejný kód“, schválit, Hotovo.
5. Položky: návrhy „založit“ u položek použitých od 1. 1. 2025, schválit,
   Převést → položky s druhem, jednotkou a u účetních s účtem; bez nálezů,
   Hotovo.
6. `import-convert --dry-run` nemá co zapsat.

## Hotovo když

- [x] druhy položek mají kód (přirozený klíč) a původ; jednotky hledání
  podle systémového kódu
- [x] plniče `units` a `itemKinds` nad provisionery
- [x] krok Položky s oblastmi Jednotky, Druhy položek a Položky, náhled
  `items`
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek ověření (2026-12-04)

Člověk na `54dw-o…` po privátním tasku konektoru (`ds-upgrade`, obnova
map, Převést kroku Položky), kontrola čtením a cílenými testy;
agregovaně, bez názvů.

- **Testy:** unit testy kódu druhu, provisionerů a plničů
  (`ItemKindCodeGeneratorTest`, `ItemKindDocumentTest`,
  `ItemKindCodeBackfillTest`, `ItemKindsProvisionerTest`,
  `UnitsProvisionerTest`, `ItemsStandardFillsTest`,
  `RecordLineageContractTest`) a integrační `ItemsAreaTest`,
  `AreaPreviewsTest` procházejí.
- **Jednotky** „výchozí Shipardu“: 18 systémových jednotek, oblast
  převedená.
- **Druhy položek** byly převedené **„ze zdroje“**, ne hlavním scénářem
  „výchozí Shipardu“: 3 druhy s kódy typů zdroje a původem, systémové
  druhy v cíli nejsou.
- **Položky:** mapa 90 položek — 16 „založit“ (použité od 1. 1. 2025),
  74 „nepřevádět“ (návrh „nepoužito“), žádná blokovaná. V cíli 16 položek
  s původem: 2 služby, 2 zásoby, 12 účetních; kód a druh odpovídají
  zdroji, jednotka odpovídá jednotce zdroje (prázdná → kus), účet všech
  12 účetních položek odpovídá cíli „zmapovat“ jejich starého účtu v mapě
  účtů. Kódy bez duplicit.
- **Plán převodu:** všech 13 oblastí zamčených, převedené bez nálezů;
  `import-convert --dry-run` nemá v žádné oblasti co zapsat.

**Nález:** způsob „ze zdroje“ u Druhů položek nechává cíl bez
systémových druhů. Po skončení režimu převodu je `ds-upgrade` doplní
(`ItemKindsProvisioner` hledá podle `system_code`), takže vedle druhů
ze zdroje vzniknou systémové druhy stejného významu („Služba“ dvakrát).
U Účtů tomu brání parametr `economy.accountChartSeed`, u druhů nic
podobného není. Způsob „ze zdroje“ u Druhů povolilo až zadání tohoto
tasku (U4), D105 počítal jen s „výchozí Shipardu“. Způsob „ze zdroje“
zůstává (druhy na míru má řada zdrojů starého Shipardu); provisioning
podle typu položky a výchozí druh typu řeší D108,
`tasks/item-kinds-default.md`.
