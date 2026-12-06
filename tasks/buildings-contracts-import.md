# Task: Doplněk Budovy — výchozí místo druhu, formát smlouvy a krok Smlouvy v převodu (#185 D128–D130)

**Stav:** hotovo — 2026-12-06 (#185 D128–D130): výchozí místo druhu, původ a přirozený klíč, formát `shpd.buildings.contract.v1` s kontrolou a aplikátorem, formát záznamů a krok Smlouvy v plánu převodu; odchylky v kap. Odchylky od zadání; navazuje konektor v privátním `connector-contracts.md`

**Issue:** #185 (D70, D104, D113, D116, D125–D136; komentář „Smlouvy doplňku Budovy — rozhodnutí D125–D136“), #174 (D12, D13, D17, D32, D36), #188 bod 8

**Cíl:** Doplněk Budovy se připraví na převod smluv ze starého Shipardu:

1. **výchozí místo druhu** — druh smlouvy nese místo, které dostane nová
   smlouva bez míst (D129); funkce pro uživatele, ne jen pro převod,
2. druhy a smlouvy nesou **původ záznamu**, druh přirozený klíč (D128),
3. výměnný formát **`shpd.buildings.contract.v1`** s aplikátorem a formátem
   záznamů pro převod (D130),
4. **krok Smlouvy** v plánu převodu z `importPlanSteps` doplňku (D128).

**Předpoklad:** `tasks/import-module-areas.md` — bod rozšíření
`importPlanSteps`, rozhraní formátu záznamů v `core.exchange` a registr
`importRecordFormats`, vstupy založení (druh smlouvy se zakládá se vstupy
typ a výchozí místo). Krok 1 tohoto tasku (výchozí místo) na něm nezávisí.
Konektor starého Shipardu doplní privátní
`shipard_old_import:tasks/connector-contracts.md` (D131–D136).

**Pravidlo, které hlídá test:** doplněk nesmí jmenovat převodník
(`imports.core`, `Imports\Core`) a převodník ani jádro nesmí jmenovat
doplněk (`testCoreDoesNotNameTheAddon` obou doplňků). Formát záznamů proto
implementuje rozhraní z `core.exchange` a krok přichází z `module.jsonc`
doplňku.

## Před implementací přečti

- issue #185: D113, D116, D125–D136; issue #174: D4, D13, D17, D20–D22,
  D29–D37, D40, D41
- `modules/facility/buildings/README.md` (celý)
- `docs/exchange-format.md` § 14 Zakázky (vzor formátu a aplikátoru),
  `docs/work-orders.md` § 6
- `docs/import-converter.md` § 6a (plán převodu a pravidla, odkazy),
  § 6b (oblast záznamů, formát, výsledky po záznamech); po
  `tasks/import-module-areas.md` i kroky z modulů a vstupy založení
- `docs/places.md` (typy a druhy míst, `PlacesLookup::typesFilter()`),
  `docs/table-definitions.md` § 4 (`exchangeKey`, klíč bez unikátního
  indexu), § 9 (původ záznamu)
- kód:
  - doplněk: `src/ContractDocument.php` (`validate()`, `beforeSave()`,
    `afterPersist()` — D32, `assignNumber()`), `ContractKindDocument.php`,
    `ContractsForm.php` (`recalculate()`, pole Místa), `ContractKindsForm.php`,
    `ContractKindsViewer.php`, `ContractTypes.php`, `ContractRowDocument.php`,
    `ContractRowLockProvider.php`, `tables/*.jsonc`, `module.jsonc`,
    `config/formTexts.jsonc`
  - vzor importu: `modules/economy/workOrders/src/Import/`
    (`WorkOrderImportVerifier`, `WorkOrderImportApplier`,
    `WorkOrderImportCheck`, `WorkOrderImportResult`),
    `modules/core/exchange/schemas/shpd.workOrders.workOrder.v1.jsonc`,
    `modules/core/exchange/src/Schema/SchemaLoader.php`
  - formát dokladů jako formát záznamů:
    `modules/imports/core/src/Areas/Records/Format/DocumentRecordFormat.php`
    (po `tasks/import-module-areas.md` implementuje rozhraní z `core.exchange`)
  - `modules/base/places/src/PlacesLookup.php`, `PlaceDocument.php`
  - testy: `tests/Unit/Module/Facility/Buildings/*`,
    `tests/Integration/Facility/ContractGatewayTest.php`,
    `ContractInvoicingGatewayTest.php`,
    `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `tests/Unit/Module/Core/Exchange/Resolve/ExchangeKeyDefinitionsTest.php`,
    `tests/Unit/Module/Core/Exchange/Schema/SchemaDriftTest.php`,
    testy zakázek `tests/**/WorkOrderImport*`

## Rozhodnutí k designu (potvrzená 2026-12-06, #185)

- **D128** — krok Smlouvy (`contracts`) z `importPlanSteps` doplňku,
  `requires: ["docsPrep", "items", "places"]`. Oblast **Druhy smluv**
  (`contractKinds`) je volitelná s mapou („nepřevádí se“ = smlouvy se
  nepřevádějí), odkazuje na číselné řady, bankovní účty a místa. Oblast
  **Smlouvy** (`contracts`) je oblast záznamů formátu
  `shpd.buildings.contract.v1` se `skipWhenNotConverted: ["contractKinds"]`;
  Převést jen zakládá (D116). Druhy dostanou přirozený klíč `number_code`
  a původ záznamu, smlouvy původ záznamu.
- **D129** — výchozí místo druhu: nepovinné místo povoleného typu (podle
  typu druhu). Smlouva bez míst ho dostane při vložení nebo změně druhu
  konceptu — jako šablonu řádků (#174 D32); formulář ho po výběru druhu
  předvyplní.
- **D130** — formát `shpd.buildings.contract.v1` a aplikátor (vzor
  zakázek): hlavička, místa, plné efektivní hodnoty fakturace, řádky,
  cílový stav, původ; jedna transakce Koncept s místy → řádky → cílový
  stav (Ukončená a Zrušená přes V pořádku). Šablonu řádků druhu import
  nekopíruje, výchozí místo druhu ano. Přepis hodnoty druhu jen tam, kde
  se liší od druhu v cíli. Číslo přidělí potvrzení podle druhu v cíli.
  REST endpoint a datová sada až s demo daty Budov (#188).

## Upřesnění pro implementaci

### U1 — Výchozí místo druhu (D129)

**Tabulka** `facility_buildings_contract_kinds`: sloupec `default_place`
(`int`, nullable, `reference` `base_places_places`, popisek „Výchozí
místo“ / „Default place“).

**`ContractKindDocument::validate()`:**

- místo existuje a není Smazané (`PlaceDocument::STATE_DELETED`) —
  `not_found` / `invalid_state`,
- typ místa (typ jeho druhu) patří mezi povolené typy typu druhu
  (`ContractTypes::placeTypes()`, `null` = libovolné) — `place_type`
  „Místo typu <typ> druh typu <typ> mít nemůže.“,
- typ druhu s místy `none` výchozí místo mít nesmí — `not_allowed`,
- pravidla platí i při změně typu druhu (koncept): výchozí místo, které
  novému typu nevyhovuje, je stejná chyba — místo nezmizí potichu.

**`ContractKindsForm`:** pole Výchozí místo jako `lookup` přes
`PlacesLookup` s filtrem `types` podle typu druhu (stejně jako pole Místa
ve formuláři smlouvy, `PlacesLookup::typesFilter()`); u typu s místy
`none` skryté; nápověda „Nová smlouva bez míst ho dostane.“. Přepočet po
změně typu formulář přestaví (filtr), hodnotu nemění — nesoulad řekne
validace. Detail druhu (`ContractKindsViewer`) výchozí místo ukáže.

**`ContractDocument`** — doplnění místa, když:

- jde o **vložení**, nebo o **změnu druhu konceptu**,
- smlouva nemá místa (klíč `places` chybí nebo je prázdný a u změny
  druhu nejsou ani uložená),
- druh má výchozí místo.

Pak `places` = jedno místo (`order_pos` 0). Doplnění je ve `validate()`
před kontrolou míst — validace běží dřív než `beforeSave()` (stejný důvod
jako u `inv_from`, README → Předpis), takže pravidla typu a potvrzení
vidí doplněné místo. Smlouva s místy, jiný stav než Koncept při změně
druhu a úprava bez klíče `places` se nemění. Podmínka „smlouva nemá
místa“ je stejná jako „nemá řádky“ u D32 — uživatel, který místo smaže
a smlouvu uloží, ho znovu nedostane (není to vložení ani změna druhu).

**`ContractsForm::recalculate()`** po změně `kind`: prázdná Místa
předvyplní výchozím místem druhu (hodnota ve tvaru, který čte prvek
`multilookup`); neprázdná nechá být.

**Testy:** `ContractKindDocumentTest` (typ místa, smazané místo, typ
`none`, změna typu), `ContractDocumentTest` (vložení bez míst / s místy,
změna druhu konceptu, změna druhu mimo koncept, úprava bez klíče `places`,
potvrzení typu s povinnými místy jen s výchozím místem), formuláře (filtr
lookupu podle typu, předvyplnění po výběru druhu), integračně
`ContractGatewayTest` (vložení bez míst přes `TableGateway` uloží vazbu
místa z druhu). Nápověda `help/budovy/nastaveni.md` (druhy smluv)
a `help/budovy/smlouvy.md` (místa).

### U2 — Původ a přirozený klíč (D128)

- `facility_buildings_contract_kinds`: `"exchangeKey": "number_code"` **bez
  unikátního indexu** — tabulka do `WITHOUT_UNIQUE_INDEX`
  v `ExchangeKeyDefinitionsTest` s důvodem „kód je jedinečný mezi druhy
  mimo koš — hlídá `ContractKindDocument` (#174 D18)“. Druh bez kódu
  klíč nemá; zmapovat na něj nejde, dokud kód nedostane.
- `facility_buildings_contract_kinds` i `facility_buildings_contracts`:
  dvojice **původu** podle kontraktu (`source_kind` `enumString(40)`
  s cfgItem `core.system.sourceKinds`, `source_ref` `varchar(60)`,
  nullable, `system`, skupina `lineage`, index `idx_source`); obě tabulky
  do `WITH_LINEAGE` v `RecordLineageContractTest`. Původ se zapisuje jen
  při založení (#185 D92).
- Šablona řádků druhu (`facility_buildings_contract_kind_rows`) původ
  nedostává — převod ji v prvním kole nenese (druh vzniká rovnou
  V pořádku a šablonu zamyká `ContractKindRowLockProvider`).
- **Důsledek k ověření testem:** typ druhu založeného převodem (V pořádku)
  měnit nejde (`typeLocked`) — změna vstupu Typ u převedeného druhu skončí
  v převodu nálezem, cesta je Reset oblasti nebo Začít znovu. Dokument se
  kvůli tomu nemění.
- Štítek „Převzato převodem“ v detailu smlouvy a druhu je mimo rozsah
  (#185 Mimo první kolo) — registraci `LineageDetailExtension` by musel
  udělat převodník nad tabulkami doplňku.

### U3 — Formát `shpd.buildings.contract.v1` (D130)

**Schéma** v doplňku: `modules/facility/buildings/schemas/shpd.buildings.contract.v1.jsonc`
a zkompilovaný `.json` (stejný režim jako schémata `core.exchange`;
`SchemaDriftTest` nebo jeho obdoba hlídá, že se neliší), načítané
`new SchemaLoader(<adresář schémat doplňku>)`.

```jsonc
{
  "format": "shpd.buildings.contract.v1",
  "source": { "kind": "import.oldShipard", "ref": "1234" },  // původ; páruje se podle něj
  "contract": {
    "kind": 3,                      // id druhu v cíli
    "title": "Pronájem kanceláře",
    "state": "confirmed",           // draft | confirmed | finished | cancelled
    "customer": 41,                 // id osoby — povinné mimo draft
    "dateStart": "2025-01-01",      // povinné mimo draft
    "dateEnd": null,                // finished / cancelled: povinné, ≥ dateStart
    "internalNote": null,
    "costCenter": null,
    "currency": "czk",
    "paymentReference": null,
    "invoicing": {                  // null = smlouva se nefakturuje (bez periodicity)
      "periodicity": "month",       // month | quarter | halfyear | year
      "invoiceFrom": "2027-01-01",
      "docText": "Pronájem kanceláře",
      // plné efektivní hodnoty — formát sám rozhodne, co je přepis druhu
      "docType": "invno", "numberSeries": 3, "dueDays": 14, "timing": "start",
      "vatMode": "fromTotal", "paymentMethod": "bankTransfer", "bankAccount": null
    }
  },
  "places": [12, 15],               // id míst v pořadí; [] = výchozí místo druhu (U1)
  "rows": [
    { "item": 15, "description": "Nájemné", "quantity": 1, "unit": "mnth",
      "unitPrice": 4500, "vatCode": "cz-110", "operation": null,
      "validFrom": null, "validTo": null }
  ]
}
```

Reference a kódy jako u zakázek (`docs/exchange-format.md` § Zakázky):
`kind`, `customer`, `places`, `item`, `costCenter`, `numberSeries`,
`bankAccount` jsou **id cíle** (v převodu je dosadí vyhodnocení odkazů);
kódy měna, `vatCode`, `operation`, jednotka (`system_code`, zkratka nebo
název přes `UnitResolver`), periodicita, okamžik, `vatMode`
(`none` / `fromBase` / `fromTotal`), `paymentMethod` ve stejných kódech
jako `shpd.docs.document.v1`. Číslo formát nenese (D130); `number`
a `sequenceNumber` přijdou s datovou sadou Budov.

**Kontrola** (`Import\ContractImportVerifier`, vzor `WorkOrderImportVerifier`):
schéma; existence referencí (druh živý, osoba, místa, položky, středisko,
bankovní účet, řada dokladů typu efektivního dokladu); kódy; pravidla
stavu (mimo `draft` nájemce a zahájení; `finished` a `cancelled` ukončení
≥ zahájení; s periodicitou mimo `draft` aspoň jeden řádek); kódy DPH proti
kódům země výchozí registrace pro výstup (jako zakázky). Nálezy s cestou
do payloadu (`rows.2.vatCode`, `places.1`). Co ověřit nejde bez zápisu
(typ místa, překryv, řádky v platnosti smlouvy), hlídá `ContractDocument`
a aplikátor jeho chyby překládá na cesty payloadu (`inv_periodicity` →
`contract.invoicing.periodicity`, `places.N.place` → `places.N`, `_form`
→ `contract`).

**Zápis** (`Import\ContractImportApplier`), jedna transakce
(`NestedTransaction`):

1. Smlouva se stejným původem (`source_kind`, `source_ref`) mimo Smazanou
   → `skipped` s varováním `contract_exists`, nic se nemění.
2. **Hlavička v Konceptu** cestou `ContractDocument` (`TableGateway`) s místy
   a původem. Prázdná místa → výchozí místo druhu (U1) a poznámka
   `places_from_kind`. **Šablona řádků se nekopíruje** — virtuální klíč
   `ContractDocument::IMPORT_KEY` (`_import`) v `beforeSave()` vypne D32;
   jinak se dokument nemění.
3. **Přepisy druhu:** u sedmi sloupců s hodnotou na druhu (`inv_doc_type`,
   `inv_number_series`, `inv_due_days`, `inv_timing`, `inv_vat_mode`,
   `inv_payment_method`, `inv_bank_account`) zapíše `null`, když se
   hodnota pokynu rovná hodnotě **druhu v cíli**, jinak hodnotu. Sloupce
   jen smlouvy (`inv_periodicity`, `inv_from`, `inv_doc_text`, `currency`,
   `payment_reference`, `cost_center`) jdou, jak jsou.
4. **Řádky předpisu** cestou `ContractRowDocument` v pořadí pokynu
   (`order_pos`) — v Konceptu je zámek řádků nehlídá.
5. **Cílový stav** uložením hlavičky: `confirmed` → V pořádku (číslo
   přidělí potvrzení — čítač druhu a roku zahájení); `finished` → V pořádku
   → Ukončená; `cancelled` → V pořádku → Zrušená; ukončení z pokynu.
   `draft` zůstává.

Varování dokumentu (překryv míst, D7) jdou do výsledku jako poznámky,
uložení nezastaví. Odpověď: `created` / `skipped`, `contractId`, `number`,
varování a poznámky `{code, path, message}`.

**Kontrola bez zápisu:** tentýž průběh v transakci s rollbackem (vzor
`validate` zakázek) — pravidla potvrzení závisejí na uložené hlavičce
a řádcích. Čítač čísel se nevyčerpá.

**Formát záznamů pro převod** (`Import\ContractRecordFormat`, implementuje
rozhraní formátu záznamů z `core.exchange`), registrace v `module.jsonc`:

```jsonc
"importRecordFormats": [
    { "id": "shpd.buildings.contract.v1", "class": "Shipard\\Module\\Facility\\Buildings\\Import\\ContractRecordFormat" }
]
```

- `existing(lineageKind)` — smlouvy s tímto druhem původu mimo Smazanou:
  klíč → `{id, label: "<číslo> — <název>", date: date_start}`; víc živých =
  nejnovější,
- `finish(payload)` — místa, která vyhodnocení odkazů dalo `null` (místo
  „nepřevádět“ volitelné oblasti Místa, D115), ze seznamu vypustí
  s poznámkou `places.notConverted`; jinak pokyn nemění,
- `apply()` / `check()` → aplikátor; výsledek do výsledku formátu (id,
  nálezy, poznámky včetně varování),
- `release()` zahodí aplikátor.

**Testy:** schéma (drift), verifier (reference, kódy, stavy, cesty),
aplikátor integračně nad volným zdrojem dat se zapnutým doplňkem — potvrzená
smlouva s místy, řádky a číslem podle druhu; prázdná místa → výchozí místo
druhu a poznámka; šablona řádků druhu se nezkopírovala; Ukončená
a Zrušená s ukončením; přepisy jen u hodnot odlišných od druhu; existující
původ = `skipped`; kontrola bez zápisu nechá tabulky i čítač beze změny;
chyba typu místa jako nález s cestou. Formát záznamů: `existing()`,
`finish()` s vypuštěným místem.

### U4 — Krok Smlouvy v plánu převodu (D128)

`module.jsonc` doplňku:

```jsonc
"importPlanSteps": [
    {
        // Smlouvy doplňku Budovy (#185 D128) — po Přípravě dokladů,
        // Položkách a Místech; na Doklady nečeká.
        "id": "contracts",
        "order": 80,
        "name": "Contracts", "name:cs": "Smlouvy", "name:en": "Contracts",
        "requires": ["docsPrep", "items", "places"],
        "areas": [
            {
                "id": "contractKinds",
                "name": "Contract kinds", "name:cs": "Druhy smluv", "name:en": "Contract kinds",
                "table": "facility_buildings_contract_kinds",
                "optional": true,
                "references": ["numberSeries", "bankAccounts", "places"],
                "preview": {
                    "kind": "table",
                    "viewer": "facility.buildings.contractKinds",
                    "columns": [
                        { "column": "name" }, { "column": "type" },
                        { "column": "number_code" }, { "column": "default_place" },
                        { "origin": true }
                    ]
                }
            },
            {
                "id": "contracts",
                "name": "Contracts", "name:cs": "Smlouvy", "name:en": "Contracts",
                "kind": "records",
                "format": "shpd.buildings.contract.v1",
                "table": "facility_buildings_contracts",
                "references": [
                    "persons", "items", "places", "costCenters",
                    "bankAccounts", "numberSeries", "contractKinds"
                ],
                "skipWhenNotConverted": ["contractKinds"],
                "preview": { "kind": "records", "viewer": "facility.buildings.contracts" }
            }
        ]
    }
]
```

Komentáře v JSONC podle zvyku plánu převodníku (proč krok stojí, kde stojí).
Plán se zapnutým doplňkem musí projít všemi pravidly plánu — test doplňku
zkompiluje konfiguraci s doplňkem a převodníkem a ověří složený plán
(testy nejsou kořenem `testCoreDoesNotNameTheAddon`). Bez doplňku krok
v plánu není.

## Kroky (commit strategie)

1. Výchozí místo druhu — sloupec, validace, formuláře, doplnění
   v `ContractDocument`, nápověda + testy (U1). Nezávisí na
   `tasks/import-module-areas.md`. **Hotovo 2026-12-06.**
2. Původ a přirozený klíč druhů a smluv + testy kontraktů (U2).
   **Hotovo 2026-12-06.**
3. Formát `shpd.buildings.contract.v1` — schéma, verifier, aplikátor,
   `IMPORT_KEY` v `ContractDocument` + testy (U3). **Hotovo 2026-12-06**
   (předchází mu společná třída kontrol řádku předpisu, viz Odchylky).
4. Formát záznamů, registrace `importRecordFormats` a krok v
   `importPlanSteps` + testy (U3 formát záznamů, U4). **Hotovo 2026-12-06**
   — s nápovědou kroku (`help/import-dat/kroky-a-oblasti.md` → Smlouvy,
   `help/co-dnes-nejde.md`).
5. Dokumentace: README doplňku (výchozí místo, původ, formát, krok
   převodu, tabulka zdrojových souborů), `docs/exchange-format.md` § 14
   (nový oddíl Smlouvy Budov), `docs/import-converter.md` § 6a (tabulka
   kroků — krok Smlouvy z doplňku); stav tasku, `tasks/README.md`,
   komentář do #185. **Hotovo 2026-12-06** (komentář do #185 odesílá
   člověk).

## Hotovo když

- [x] druh smlouvy má výchozí místo s pravidly typu, formulář ho nabízí
  podle typu a nová smlouva bez míst ho dostane (i přes formulář po výběru
  druhu)
- [x] druhy mají přirozený klíč `number_code` a původ, smlouvy původ
- [x] formát `shpd.buildings.contract.v1` se schématem, kontrolou
  a aplikátorem: Koncept → místa a řádky → cílový stav, bez šablony
  řádků, přepisy jen odlišné od druhu, číslo podle druhu, kontrola bez
  zápisu
- [x] formát záznamů registrovaný `importRecordFormats` a krok Smlouvy
  v plánu převodu přes `importPlanSteps`, složený plán projde pravidly
- [x] cílené unit a integrační testy procházejí, `testCoreDoesNotNameTheAddon`
  obou doplňků také
- [x] README doplňku, nápověda, dokumentace, stav tasku a
  `tasks/README.md` aktualizované

## Odchylky od zadání

1. **Existující původ se hledá před kontrolou** (hned po schématu), ne až
   v transakci zápisu: opakovaný pokyn skončí `skipped`, i když by mezitím
   kontrolou neprošel (zmizelý odkazovaný záznam) — stejně jako
   `source.ref` u dokladů.
2. **Prázdná hodnota `invoicing` proti vyplněné hodnotě druhu** přepsat
   nejde (sloupec `null` = dědí): platí hodnota druhu a výsledek nese
   poznámku `kind_value_applies` s cestou. Zadání případ neřeší.
3. **Kontroly řádku předpisu jsou ve společné třídě** enginu periodické
   fakturace (`Rows\PrescriptionRowImportChecks`: jednotka, kódy DPH,
   pohyb) — import zakázek je z ní bere také (`WorkOrderImportVerifier`
   deleguje, chování beze změny). Zásah do modulu zakázek zadání nejmenuje;
   pravidlo je tak na jednom místě místo kopie v doplňku.
4. **Doplněk závisí výslovně na `core.exchange`** (dřív jen tranzitivně
   přes engine fakturace) — používá jeho schémata, gateway bez vlastní
   transakce a rozhraní formátu záznamů.
5. **Test složeného plánu kompiluje konfiguraci celého zdroje dat**
   (`install.base` + převodník + doplněk přes `ModuleResolver`), ne jen
   doplněk a převodník: kompilace doplňku bez instalačního modulu neprojde
   (vlastní sekce navigace).
6. **Místo `null` vypouští formát záznamů, ne aplikátor** — schéma formátu
   `null` mezi místy nepřipouští (pokyn mimo převod ho nést nemá).

## Ověření

- Unit: celá sada `tests/Unit` (15 916 testů) prochází.
- Integračně nad volným zdrojem dat se zapnutým doplňkem (`4l3j-z`):
  `tests/Integration/Facility` — 15 testů, z toho 7 nových
  (`ContractImportApplierTest`).
- Naživo na jednorázovém volném zdroji dat v režimu převodu s převodníkem
  i doplňkem (po ověření smazaný): složený plán má krok `contracts`
  s modulem doplňku za `documents`, pravidla plánu bez porušení, registr
  formátů nese oba formáty, evidence oblastí má `contractKinds`
  a `contracts` (nerozhodnuto) a formát záznamů se z registru postaví
  a kontroluje pokyn.
- Neověřeno: převod smluv konektorem (navazující práce) a krok Smlouvy na
  stránce Převod dat — ta potřebuje otevřený zdroj převodu se snímkem.
