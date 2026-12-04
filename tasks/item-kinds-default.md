# Task: Druhy položek — systémové druhy podle typu, výchozí druh typu (#185 D108)

**Stav:** hotovo — 2026-12-04: provisioning druhů podle typu, plnič převodu podle kódu, výchozí druh typu položky, `kind.code` v přirozeném klíči; ověřeno na jednorázovém zdroji dat `free` (Výsledek ověření). #185 D108

**Issue:** #185 (D84, D91, D105, D108; komentář „Krok Položky — ověřeno; D108“)

**Cíl:** Druhy položek převedené „ze zdroje“ jsou platný způsob převodu —
řada zdrojů starého Shipardu má druhy na míru. Dnes ale nechávají cíl bez
systémových druhů a to má dva důsledky:

- po skončení režimu převodu je `ds-upgrade` doplní podle `system_code`
  a druhy stejného významu se zdvojí („Služba“ dvakrát),
- kód, který systémový druh používá jako kotvu (druh podle typu ve
  výměnném formátu, druh účetních položek), ho nenajde a potichu selže.

Task mění pravidlo provisioningu druhů na „systémový druh jen pro typ
položky bez druhu“ (vzor číselných řad), zavádí **výchozí druh typu
položky** na jednom místě a sjednocuje kód druhu ve výměnném formátu
s přirozeným klíčem `code`.

## Před implementací přečti

- issue #185: D84, D91, D105, D108
- `tasks/import-items.md` (U1, U3, Výsledek ověření — nález)
- `modules/economy/items/tables/economy_items_kinds.md`,
  `modules/economy/items/README.md` (Seedovaná data, Účetní položky)
- `docs/exchange-format-items.md` § 5 (`KindResolver`, warning
  `kind_inferred_from_itemType`)
- kód:
  - `modules/economy/items/src/ItemKindsProvisioner.php` (`plan()`,
    `provision()`, `codes()`), `config/itemKindsSeed.jsonc`
  - `modules/docs/core/src/NumberSeriesProvisioner.php` (vzor: řada jen
    pro typ dokladu bez řady mimo koš)
  - `src/Command/DataSource/DsUpgradeCommand.php` (provisioning druhů)
  - `modules/imports/core/src/Areas/Standard/ItemKindsFill.php`
  - `modules/core/exchange/src/Resolve/KindResolver.php`,
    `Item/ItemFlowResolver.php`, `Export/ItemExporter.php`
  - `modules/economy/items/src/AccountingItemMaterializer.php`
    (`itemKindId()`, `missingPrerequisite()`), `AccountingItemsGenerator.php`,
    `AccountingItemsOffer.php`, `Dataset/AccountingItemsSeeder.php`
    (`describe()`), `src/Api/Controller/SetupController.php`,
    `src/Api/Controller/ContentTagsController.php` (texty
    `ITEM_KIND_MISSING`)

## Rozhodnutí k designu (potvrzená 2026-12-04, #185)

- **D108** — provisioning druhů v `ds-upgrade` založí systémový druh jen pro
  typ položky, který nemá žádný druh mimo koš; dnešní pravidlo (kód nebo
  systémový kód drží řádek v jakémkoli stavu) zůstává navíc. Plnič
  „výchozí Shipardu“ v převodu se nemění. Výchozí druh typu položky =
  živý systémový druh typu, jinak živý druh typu s nejnižším id — jedno
  místo pro výměnný formát i účetní položky. `kind.code` se hledá i
  v `code`, export položek vypisuje `code` druhu.

## Upřesnění pro implementaci

### U1 — Provisioning podle typu položky

`ItemKindsProvisioner` dostane dva režimy pravidla „chybí“:

| Režim | Kdo ho volá | Systémový druh seedu chybí, když… |
|---|---|---|
| **podle typu** (výchozí) | `ds-upgrade` | v tabulce není řádek s jeho `system_code` ani kódem (v jakémkoli stavu) **a zároveň** tabulka nemá žádný druh jeho `item_type` mimo koš (stav 90) |
| **podle kódu** | plnič `itemKinds` (`ItemKindsFill`, způsob „výchozí Shipardu“ v převodu) | v tabulce není řádek s jeho `system_code` ani kódem — dnešní pravidlo beze změny |

- Obě metody (`plan()` i `provision()`) dostanou režim stejně; `plan()`
  zůstává čtecí a levný (jeden dotaz navíc na typy s druhem, ne dotaz na
  záznam seedu). Co hlásí `plan()`, to `provision()` založí.
- Archivovaný druh typ **obsazuje** (jako u číselných řad); druh v koši
  ne. Systémový druh v koši se dál nezakládá znovu (dnešní pravidlo).
- Seed má jeden druh na typ; pravidlo přesto počítá s tím, že druh
  založený v témže běhu typ obsadí.
- `ItemKindsFill` výslovně volá režim „podle kódu“ — ve „výchozí
  Shipardu“ musí systémové druhy vzniknout vždy, vedou na ně návrhy
  „stejný kód“ a klíče D91 (`codes()` beze změny).
- Výpis `ds-upgrade` (`logProvisioningResult`) beze změny tvaru; typ
  obsazený jiným druhem se počítá jako `existing`.

### U2 — Výchozí druh typu položky

Jedno místo v modulu `economy.items` (např. `ItemKinds::defaultFor(int
$itemType): ?int` nad spojením zdroje dat):

1. **živý systémový druh typu** — řádek se `system_code` ze seedu pro
   tento typ (mapování typ → systémový kód je v seedu; konstanta
   `KindResolver::FALLBACK_KIND_BY_ITEM_TYPE` zmizí nebo se přesune sem),
2. jinak **živý druh typu s nejnižším id**,
3. jinak `null`.

- **Živý** = stavy, které dnes bere `KindResolver` a `ItemFlowResolver`
  (`ACTIVE_STATES` 10, 40, 80) — sjednotit na jednom místě, ne kopírovat.
- Jeden dotaz na volání; volající, které ho potřebují opakovaně
  (`AccountingItemMaterializer`), si výsledek pamatují jako dnes.

**Použití:**

- `KindResolver`, strategie 4 (druh podle typu, když položka nemá název
  druhu) → `defaultFor()`. Warning `kind_inferred_from_itemType` beze
  změny.
- `AccountingItemMaterializer::itemKindId()` → `defaultFor(2)` — startovní
  sada účetních položek, nabídka podle obsahových štítků i seeder
  datových sad jdou přes něj. Dnes hledá `system_code = 'accounting'`
  v jakémkoli stavu; nově jen živý druh.
- Texty chyby `ITEM_KIND_MISSING` (`SetupController`,
  `ContentTagsController`, `AccountingItemsSeeder::describe()`) nejmenují
  `system_code 'accounting'`: „Chybí druh pro účetní položky — spusť
  ds-upgrade“ (cs), obdobně en.

### U3 — Kód druhu ve výměnném formátu

- `KindResolver`, strategie 1: `kind.code` přesná shoda nejdřív v `code`
  (přirozený klíč druhu, #185 D105), pak v `system_code` (zpětná
  kompatibilita; u systémového druhu jsou stejné). Jen živé druhy.
- `ItemExporter`: `kind.code` = `code` druhu (dnes `system_code`).
- **Datové sady:** u systémových druhů se export nemění (kód = systémový
  kód). Export položky s vlastním druhem teď kód nese — ověřit dopad na
  očekávané výstupy a snapshoty, upravit jen tam, kde se změna týká.
- `docs/exchange-format-items.md` § 5 a 5.1 (pořadí strategií, `code`
  i `system_code`, výchozí druh typu ve strategii 4).

### U4 — Dokumentace, nápověda

- `economy_items_kinds.md` a README modulu: provisioning podle typu
  (proč — druhy převedené ze zdroje), výchozí druh typu a kdo ho používá.
- `docs/import-converter.md` (§ 6a, oblast Druhy položek): „ze zdroje“ je
  platný způsob; po skončení režimu převodu se systémový druh doplní jen
  typům, které druh nemají.
- **Nápověda** `help/import-dat/kroky-a-oblasti.md` (Druhy položek): oba
  způsoby a co se stane se systémovými druhy; pak
  `python3 scripts/help-index.py`.

## Výsledek implementace (2026-12-04)

Podle zadání, s třemi doplňky potvrzenými při plánování:

- **Kód nového druhu z payloadu.** `KindResolver` při zakládání druhu
  z `kind.name` převezme i `kind.code`, když má platný tvar a nedrží ho
  žádný druh v jakémkoli stavu — export a seed vlastního druhu kód
  zachovají. Jinak kód doplní generátor z názvu jako dřív.
- **Předvyplněný druh nové položky** (`ItemsForm::applyNewRecordDefaults`)
  jde přes `ItemKinds::defaultFor(3)` — dřív hledal `system_code = 'other'`
  a ve zdroji dat s vlastním druhem typu Ostatní pole zůstalo prázdné.
- **Systémový druh se změněným typem** není výchozím druhem typu, který mu
  dává seed: `defaultFor()` vyžaduje i shodu `item_type` (účetní položka
  v druhu jiného typu by se nezaúčtovala).

Další poznámky:

- Čtení seedu je v nové třídě `ItemKindsSeed` (provisioner i výchozí druh),
  režim provisioneru je enum `ItemKindsRule` (`ByType` výchozí, `ByCode`).
- `matchedBy` strategie 1 je nově `"code"` (shoda v `code`) nebo
  `"system_code"` (jen zpětně kompatibilní shoda); systémový druh hlásí
  `"code"`. Hodnotu nevyhodnocuje applier ani frontend.
- `ItemFlowResolver::ACTIVE_STATES` se týká položek (kontrola
  `code_conflict`), ne druhů — zůstal beze změny. Živé stavy druhu jsou
  jednou v `ItemKinds::LIVE_STATES`.
- Datové sady (`demo/datasets/it-servis`, generátor `invoicegen`) nesou jen
  systémové druhy — očekávané výstupy ani snímky se nezměnily.
- Integrační testy (`ItemsAreaTest`, zdroj dat `free` s převodníkem):
  provisioning podle typu nad druhy „ze zdroje“ běží uvnitř transakce,
  která se vrátí — sdílený zdroj dat testů systémové druhy má. Skutečný
  `ds-conversion off` + `ds-upgrade` zůstává v ručním ověření (bod 2).

## Mimo rozsah

- výslovný příznak „výchozí druh“ na druhu (podle praxe)
- změna seedu systémových druhů
- slučování zdvojených druhů v existujících zdrojích dat (žádný ostrý
  zdroj dat je zatím nemá)

## Kroky (commit strategie)

1. Provisioning podle typu a režim plniče (U1) + testy.
2. Výchozí druh typu a jeho použití, texty chyb (U2) + testy.
3. Kód druhu ve výměnném formátu (U3) + testy, případné úpravy
   očekávaných výstupů.
4. Dokumentace a nápověda (U4), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- provisioner podle typu: prázdná tabulka → čtyři systémové druhy; druhy
  typů 0, 1, 2 (bez systémového kódu) → jen `other`; druh typu
  v archivu typ obsazuje; druh v koši ne; systémový druh v koši se
  nezakládá znovu; `plan()` hlásí přesně to, co `provision()` založí,
- provisioner podle kódu: chování beze změny (stávající testy),
- `ItemKindsFill` volá režim podle kódu — nad druhy ze zdroje hlásí
  chybějící systémové druhy,
- výchozí druh typu: živý systémový; systémový archivovaný → živý druh
  typu s nejnižším id; jen vlastní druhy → nejnižší id; žádný živý →
  `null`,
- `KindResolver`: `kind.code` vlastního druhu (shoda v `code`),
  systémový kód, druh podle typu bez systémových druhů (výchozí druh),
  druh v koši se nenajde,
- `AccountingItemMaterializer`: účetní položka do vlastního druhu typu
  účetní, když systémový druh není; bez živého druhu typu chyba
  `ITEM_KIND_MISSING`,
- `ItemExporter`: kód vlastního druhu.

**Integrační** (zdroj dat `free`):

- `ds-upgrade` nad zdrojem dat s vlastními druhy typů 0–2 a bez
  systémových: založí jen `other`, druhý běh nic,
- režim převodu: Druhy položek „ze zdroje“, pak konec režimu převodu
  (`ds-conversion off`) a `ds-upgrade` → bez zdvojení,
- datové sady: `dataset-seed` a očekávané výstupy beze změny (nebo
  s popsanou změnou kódu vlastního druhu).

## Ověření na dev serveru

Na `54dw-o…` se nic nemění, dokud běží režim převodu (provisioning
v něm neběží). Ověření dělá člověk na zdroji dat `free`:

1. `ds-upgrade` stávajícího zdroje dat se systémovými druhy — beze změny.
2. Zdroj dat se třemi vlastními druhy typů služba, zásoba, účetní
   a bez systémových: `ds-upgrade` založí jen „Ostatní“.
3. Startovní sada účetních položek v Nastavení zdroje dat ve zdroji dat
   z bodu 2 založí položky do vlastního druhu typu účetní.

## Hotovo když

- [x] provisioning druhů podle typu v `ds-upgrade`, plnič převodu podle
  kódu
- [x] výchozí druh typu na jednom místě, výměnný formát a účetní položky
  ho používají
- [x] `kind.code` hledá i v `code`, export vypisuje `code`
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek ověření (2026-12-04)

Claude na nově založeném jednorázovém zdroji dat `free` (`ds-create
--conversion --no-cron`), bez vlastních skriptů — CLI a REST API
s krátkodobým klíčem, který se hned zneplatnil; kontrola čtením.

- **Testy:** unit testy druhů, provisioneru, `KindResolver`, exportu,
  účetních položek, formuláře a plníčů (216) a integrační `ItemsAreaTest`,
  `StandardModeTest`, `ItemsApplyE2ETest`, `DatasetProvisionSeedTest`
  procházejí. `DatasetRoundTripTest` selžává na validaci dokladů
  syntetické sady (neplatné IČO a číslo účtu, zdroj dat testů bez
  registrace DPH) — s druhy položek nesouvisí, chyba u položky ani druhu
  v ní není.
- **Bod 2 — druhy na míru:** v režimu převodu (žádné druhy) tři vlastní
  druhy typů služba, zásoba, účetní bez systémového kódu; po
  `ds-conversion off` a `ds-upgrade`: „item kinds — created: 1, existing:
  3“ — vznikl jen systémový druh `other`, vlastní druhy dostaly kódy
  z názvu (doplnění kódu). Jednotky 18.
- **Bod 1 — opakovaný `ds-upgrade`:** „item kinds — created: 0, existing: 4“,
  druhy beze změny.
- **Bod 3 — startovní sada účetních položek** (Nastavení zdroje dat,
  `/_setup/accounting-items` s celou nabídkou výchozí osnovy): 58 položek,
  všechny ve vlastním druhu typu účetní a s účtem.
- **Poznámka:** druh založený přes generické CRUD REST API (bez dokumentu)
  kód nemá, doplní ho až `ds-upgrade` — známé chování CRUD, stejně jako
  u číselných řad a registrací DPH (`RecordCodeBackfill`).
