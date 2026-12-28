# Modul: Budovy (facility.buildings)

Doplněk pro správu budovy (#174). Fáze 1 je evidence **nájemních smluv
s místy**: druhy smluv s typem a číslováním, smlouva s nájemcem, dobou
platnosti a jedním nebo více místy z číselníku míst (`base.places`).
Fáze 2 je **fakturace smluv**: smlouvy jsou zdroj periodické fakturace
(`economy.periodicInvoicing`, #175) s předpisem na druhu a smlouvě, řádky
předpisu a šablonou řádků na druhu. Fáze 3 je **napojení na Místa**:
štítek obsazenosti u místa (strom, seznam, hlavička detailu), záložka
Smlouvy v detailu místa a Místa i v sekci Budovy.

Modul je **doplněk** (`"kind": "addon"`, `docs/modules.md` §9): není součástí
`install.base`, jádro o něm neví. Ve zdroji dat ho zapíná administrátor
v **Nastavení → Aplikace → Doplňky** (#178), nebo správce serveru z konzole:

```bash
shpd-ds ds-module enable facility.buildings
```

Vypnutí (stránka Doplňky, `ds-module disable`) skryje sekce a viewery;
tabulky i data zůstávají a po novém zapnutí jsou zpět. Před vypnutím běží
kontrola `ContractsDisableCheck` (`disableChecks`, `docs/modules.md`
kap. 5): smlouvy V pořádku s nastavenou fakturací jsou **varování** —
jejich faktury přestanou vznikat (podmínka sdílená se zdrojem fakturace,
`ContractInvoicingSource::INVOICED_WHERE`). Uživatelská nápověda:
[`help/budovy/`](../../../help/budovy/smlouvy.md).

## Závislosti

- `core.system`, `core.attachments`
- `base.persons` — nájemce
- `base.places` — místa smlouvy (`PlacesLookup` s filtrem `types`, `PlaceTree`)
- `economy.periodicInvoicing` — engine fakturace: rozhraní zdroje, společný
  základ řádku předpisu (`Rows\*`), záložka Fakturace, akce záznamu
- `docs.core`, `economy.codebooks` — řady dokladů, typy dokladů, střediska,
  bankovní účty
- `core.exchange` — výměnný formát smlouvy: schémata, gateway bez vlastní
  transakce, rozhraní formátu záznamů převodu

Doplněk tak předpokládá zdroj dat s účetními moduly (`install.base` je má).

## Tabulky

| Tabulka | Popis |
|---|---|
| [facility_buildings_contract_kinds](tables/facility_buildings_contract_kinds.jsonc) | Druhy smluv — typ, výchozí místo, kód, vzorec čísla, restart čítače; archivní stavy; `exchangeKey` = `number_code`, původ záznamu |
| [facility_buildings_number_counters](tables/facility_buildings_number_counters.jsonc) | Čítače čísel smluv per druh a rok (rok `NULL` = průběžně) |
| [facility_buildings_contracts](tables/facility_buildings_contracts.jsonc) | Smlouvy — druh, typ, číslo, název, nájemce, zahájení, ukončení; `exchangeKey` = `number`, původ záznamu |
| [facility_buildings_contract_places](tables/facility_buildings_contract_places.jsonc) | Místa smlouvy — child tabulka smlouvy (`dataKey` `places`), pořadí `order_pos` |
| [facility_buildings_contract_rows](tables/facility_buildings_contract_rows.jsonc) | Řádky předpisu smlouvy (tvar #175 U2) — **sub-tabulka**, ne child tabulka |
| [facility_buildings_contract_kind_rows](tables/facility_buildings_contract_kind_rows.jsonc) | Šablona řádků na druhu — tvar řádku předpisu bez platnosti |
| [facility_buildings_contract_periods](tables/facility_buildings_contract_periods.jsonc) | Evidence vyfakturovaných období smlouvy (tvar předepisuje engine), unikátní smlouva × začátek období |

Druh navíc nese výchozí hodnoty fakturace (`inv_doc_type`,
`inv_number_series`, `inv_due_days`, `inv_timing`, `inv_vat_mode`,
`inv_payment_method`, `inv_bank_account`), smlouva `inv_periodicity`,
`inv_from`, `inv_doc_text`, `currency`, `payment_reference`, `cost_center`
a přepisy těch sedmi (prázdné = z druhu). Definice sloupců jsou shodné se
Zakázkami — hlídá `ContractInvoicingModelTest`.

**Přirozený klíč a původ** (#185 D128): druh se mimo zdroj dat určuje
kódem `number_code` — bez unikátního indexu, kód je jedinečný mezi druhy
mimo koš (`ContractKindDocument`); smlouva číslem. Druhy i smlouvy nesou
**původ záznamu** (`source_kind` + `source_ref`, `docs/table-definitions.md`
§ 9) — zapisuje se jen při založení, řádek s původem z převodu patří
převodu. Šablona řádků druhu původ nemá (převod ji nenese). Druh založený
převodem vzniká rovnou V pořádku, jeho typ proto měnit nejde
(`typeLocked`).

## Typy smluv

Typ je systémový (cfgItem `facility.buildings.contractTypes`), druh je
uživatelský číselník, který typ nese. **Kód se nikdy neptá na klíč typu** —
jen na vlastnosti přes `ContractTypes`:

| Vlastnost | Význam |
|---|---|
| `icon` | ikona řádku seznamu a druhu (`frontend/src/icons.js`, klíče `contract-*`) |
| `places` | `required` (místa povinná při potvrzení) / `optional` / `none` (pole skryté, místa jsou chyba) |
| `placeTypes` | povolené typy míst (`base.places.types`); `null` = libovolné |
| `seedCode` | kód výchozího druhu; typ bez něj provisioner nezakládá |
| `occupiesPlaces` | smlouva typu svá místa obsazuje (D40, D41) — počítá se do obsazenosti místa a do překryvu; `false` jen u virtuální kanceláře; chybějící vlastnost i neznámý typ = `true` |
| `order` | pořadí v nabídce |

| Klíč | Název | Místa | Povolené typy míst | Kód | Obsazuje místo |
|---|---|---|---|---|---|
| `office` | Kancelář | povinná | místnost, část budovy | KA | ano |
| `flat` | Byt | povinná | část budovy, místnost | BY | ano |
| `retail` | Obchodní prostor | povinná | část budovy, místnost, venkovní plocha | OP | ano |
| `storage` | Sklad | povinná | místnost, část budovy, venkovní plocha | SK | ano |
| `parking` | Parkování | povinná | místo, venkovní plocha | PA | ano |
| `virtualOffice` | Virtuální kancelář | povinná | budova, areál | VK | ne |
| `other` | Ostatní | nepovinná | libovolné | OS | ano |

## Druh smlouvy a číslování

`ContractKindDocument`: název, typ, poznámka a číslování — kód (`%C`),
vzorec čísla a restart čítače (`continuous` / `yearly`).

- Vzorec hlídá `NumberPattern::validate()` (`%C` vyžaduje kód); pořadí
  `%3`–`%6` je povinné a roční restart vyžaduje rok (`%y` / `%Y`) — číslo
  smlouvy je unikátní v celém zdroji dat. Kód druhu je unikátní mezi druhy
  mimo koš.
- Typ jde měnit jen v Konceptu a jen dokud druh nepoužívá žádná smlouva.
- Druh, který má smlouvu mimo koš, nejde do koše; archivovat jde vždy.
- **Výchozí místo** (`default_place`, #185 D129) je nepovinné: nová smlouva
  bez míst ho dostane (viz Smlouva). Pravidla jsou stejná jako u místa na
  smlouvě — místo mimo koš (`not_found`, `invalid_state`), typ místa mezi
  povolenými typy typu druhu (`place_type`), typ s místy `none` ho mít
  nesmí (`not_allowed`). Platí i při změně typu druhu: místo, které novému
  typu nevyhovuje, je chyba — nezmizí potichu. Druh na cestě do koše se na
  místo neptá. Formulář místo nabízí lookupem s filtrem typů podle typu
  druhu, u typu `none` pole skrývá.
- **Výchozí druhy** zakládá `ContractKindsProvisioner` přes bod rozšíření
  `provisioners` (#174 D28): jeden druh na typ se `seedCode`, vzorec
  `%C-%Y-%4`, restart ročně. Druh pozná podle `system_code` (= klíč typu)
  v jakémkoli stavu — existující nepřepisuje ani nevrací. Běží v každém
  `ds-upgrade`, i pod `skipProvisioning` a po `ds-reset`.

Číslo přidělí smlouvě přechod z Konceptu do V pořádku: `SequenceCounter`
nad `facility_buildings_number_counters`, čítač per **druh a kalendářní rok
zahájení** (u `continuous` bez roku). `%y` / `%Y` je rok zahájení, ne rok
potvrzení. Převzaté číslo zůstává a čítač se nečerpá.

## Smlouva

`ContractDocument` — vlastní sada stavů `facility.buildings.docStates`
(Koncept, V pořádku, V opravě, Ukončená, Zrušená, Smazaná), přechody přes
dokument (`stateTransitionsRunDocumentHooks`).

| Kdy | Pravidlo | Kód chyby |
|---|---|---|
| vždy | název a druh jsou povinné | `required` |
| vždy | druh jde měnit jen v Konceptu; typ se denormalizuje z druhu | `kindLocked` |
| vždy | ukončení ≥ zahájení | `invalid_range` |
| vždy | místo jen povoleného typu | `place_type` |
| vždy | žádné místo dvakrát, žádné v koši | `duplicate`, `invalid_state` |
| vždy | typ `none` nemá žádná místa | `not_allowed` |
| potvrzení | nájemce, zahájení, u typu `required` aspoň jedno místo | `required` |

Chyby míst jdou na `places.<index>.place` se jménem místa — prvek
`multilookup` je ukáže u pole Místa.

**Výchozí místo druhu** (#185 D129): smlouva bez míst (klíč `places`
chybí nebo je prázdný a u změny druhu nejsou ani uložená) dostane výchozí
místo svého druhu při **vložení** a při **změně druhu konceptu** — stejná
příležitost jako kopie šablony řádků (D32). Doplňuje `validate()`, ne
`beforeSave()`: validace běží dřív a pravidla typu místa i potvrzení musí
doplněné místo vidět (stejný důvod jako u `inv_from`). Smlouva s místy se
nemění a kdo místo smaže a smlouvu uloží, znovu ho nedostane. Formulář
po výběru druhu prázdná Místa předvyplní (`ContractsForm::recalculate()`).
Výchozí místo, které mezitím skončilo v koši, ohlásí běžná chyba místa na
smlouvě — opravuje se na druhu.

**Překryv míst je varování, ne chyba** (`overlap`, D7): místo, které je
v jiné smlouvě V pořádku nebo V opravě s překrývající se dobou. Prázdné
ukončení = doba neurčitá na obou stranách; koncepty, ukončené, zrušené
a smazané se nepočítají; jeden nález na místo. Varování putuje v úspěšné
odpovědi uložení (`warnings[]`) a uložení ani potvrzení nezastaví.
Hlásí se **jen mezi obsazujícími smlouvami** (D41, upravuje D22):
obsazovat místo musí typ kontrolované smlouvy i té druhé — dvě virtuální
kanceláře na jedné budově ani kancelář proti virtuální kanceláři nic
nehlásí. Dotaz patří třídě `PlaceOccupancy` (viz Napojení na Místa).

Přechod do Ukončená / Zrušená doplní prázdné ukončení dneškem. Fyzicky
smazat jde jen koncept (i z koše); s ním odejdou vazby míst a řádky
předpisu.

## Fakturace smluv (fáze 2, #174 D29–D37)

Smlouva se fakturuje enginem periodické fakturace
([README enginu](../../economy/periodicInvoicing/README.md)); doplněk dodává
předpis, řádky a zdroj. Engine o doplňku neví.

### Předpis

Efektivní hodnoty skládá jen `InvoicingSettingsResolver` (smlouva → druh →
výchozí hodnota enginu). **Periodicita je nepovinná** (D36) — smlouva bez
ní se nefakturuje a nic z fakturace se u ní nevyžaduje.

| Kdy | Pravidlo | Kód chyby |
|---|---|---|
| vždy | známá periodicita, typ dokladu, okamžik fakturace; splatnost ≥ 0 | `invalid` |
| vždy | řada dokladů existuje a patří efektivnímu typu dokladu | `not_found`, `series_type_mismatch` |
| vždy | prázdné `inv_from` se doplní zahájením; dřív než zahájení být nesmí | `before_start` |
| vždy | prázdná měna se doplní domácí měnou zdroje dat | — |
| potvrzení s periodicitou | `inv_from`, efektivní typ dokladu a řada dokladů | `required` |
| potvrzení s periodicitou | aspoň jeden řádek předpisu | `_form` / `rows_required` |
| potvrzení s periodicitou | platnost každého řádku uvnitř platnosti smlouvy | `_form` / `row_outside_contract` |

Doplnění `inv_from` je ve `validate()`, ne v `beforeSave()` — validace běží
dřív a potvrzení by jinak spadlo na povinné pole. Druh hlídá u svých
výchozích hodnot jen tvar (`ContractKindDocument`), povinné nejsou.

### Řádky a šablona

Řádky předpisu (`ContractRowDocument`, `ContractRowsForm`) i řádky šablony
na druhu (`ContractKindRowDocument`, `ContractKindRowsForm`) dědí ze
společného základu enginu `Rows\AbstractPrescriptionRow*` a dodávají jen
rodiče. Řádek smlouvy navíc hlídá platnost uvnitř platnosti smlouvy
(`outside_contract` na `valid_from` / `valid_to`); tutéž kontrolu dělá
smlouva při potvrzení, protože její platnost se může změnit později.

**Šablona řádků (D32)** se do smlouvy zkopíruje, když jde o **vložení nebo
změnu druhu**, smlouva je Koncept a nemá žádné řádky. Podmínka „nemá
řádky“ sama nestačí — uživatel, který řádky smaže a smlouvu uloží, je
znovu dostat nesmí. `afterPersist()` originál nedostává, proto si dokument
vložení / změnu druhu poznamená v `beforeSave()`; kopie je jeden
`INSERT … SELECT` v transakci uložení (`copyTemplateRows()`), pořadí
šablony, platnost prázdná. Šablona nese i výchozí kód DPH řádků (D33) —
typ smlouvy žádnou takovou vlastnost nemá. Kód řádku šablony i smlouvy smí
zůstat prázdný: faktura ho pak vezme z daňové skupiny položky k svému datu
(#223 U27, `modules/economy/periodicInvoicing/README.md` → Řádek předpisu).

**Dva mechanismy na jednom formuláři:** místa jsou `multilookup` nad child
tabulkou (ukládá je uložení smlouvy), řádky sub-tabulka (ukládá je dialog
řádku) — uložení hlavičky na řádky nesahá.

**Zámky** (`documentLockProviders`, potomci
`Rows\AbstractPrescriptionRowLockProvider`): řádky smlouvy ve stavu
s `readOnly` (`ContractRowLockProvider`) a šablona druhu ve stavu
s `readOnly` sady `core.system.docStatesArchive`
(`ContractKindRowLockProvider`) jsou jen ke čtení — úprava přes V opravě.
Jádro providery vynucuje i na generickém CRUD.

### Zdroj fakturace

`ContractInvoicingSource` (id `buildingContracts`, registrace
`periodicInvoicingSources`): kandidáti jsou smlouvy **V pořádku**
s periodicitou a `inv_from`; záznam je řádek smlouvy 1 : 1 (`customer` =
nájemce, `date_end` = ukončení — období začínající po něm se nevystaví);
řádky `order_pos`, `id`; dimenze dokladu jen `costCenter`; sekce badge
upozornění `buildings`. Text dokladu jako u zakázek (prázdná šablona =
název a `{období}`), proměnná pro místa není (D37).

Akce Vystavit dlužná období / Přegenerovat / Obnovit jsou `recordActions`
nad `facility_buildings_contracts` se třídami enginu (globální id
`facility.buildings.issueDue` / `.regenerate` / `.restore`); záložku
Fakturace zapojuje `ContractsViewer` přes `InvoicingDetailTab` jen u smlouvy
s periodicitou.

```bash
shpd-ds periodic-invoicing-run --source=buildingContracts [--record=<číslo smlouvy>] [--dry-run]
```

## Napojení na Místa (fáze 3, #174 D39–D46)

Tabulku míst (`base_places_places`) doplněk nevlastní — přispívá do ní
jen body rozšíření UI (`docs/modules.md` kap. 5) a jedním viewerem nad
třídou jádra. Jádro o doplňku neví; jediná změna jádra, kterou fáze
potřebovala, je obecná: dekorátory řádků se volají i ve stromovém layoutu
(#187, `docs/viewer-tree.md` § 6).

**Obsazenost** (`PlaceOccupancy`, D40) — smlouva místo obsazuje, když typ
má `occupiesPlaces`, stav je V pořádku nebo V opravě a dnešek je
v platnosti (prázdné ukončení = neomezeně, prázdné zahájení = platí).
Koncept neobsazuje; smlouva V pořádku s ukončením v minulosti také ne.
Jedna třída pro obě čtení, ať se pravidla nerozejdou:

- `overlaps()` — varování o překryvu při uložení smlouvy (D41);
- `states()` — pro seznam míst počet smluv platných dnes a nejbližší
  budoucí zahájení, **jedním dotazem** pro všechna místa.

Neobsazující typy vyřazuje dotaz podle denormalizovaného sloupce `type`
smlouvy (`type NOT IN` z `ContractTypes::nonOccupyingTypes()`), takže typ
mimo konfiguraci obsazuje. „Dnes“ jde parametrem (přepsatelné `today()`
volajících) — žádné `CURDATE()` v dotazu; časová zóna zdroje dat je
otevřená v #179.

**Štítek** (`OccupancyLabel`, D42) — jen u místa přímo ve smlouvě,
obsazenost se nedědí nahoru ani dolů stromem:

| Stav místa | Text | Span řádku | Štítek hlavičky |
|---|---|---|---|
| jedna platná smlouva | Pronajato | `primary` | `primary` |
| dvě a víc platných | Pronajato 2× | `warning` | `warning` |
| žádná platná, jen budoucí | Pronajato od 01.03.2027 | `muted` | `neutral` |
| volné | — | — | — |

Registrace v `module.jsonc` nad `base_places_places`:

| Pole | Třída | Co dělá |
|---|---|---|
| `rowDecorators` | `PlaceOccupancyRowDecorator` | štítek v řádku — ve stromu za štítkem stavu v buňce Název, v seznamu na konci druhého řádku; jeden dotaz na odpověď (strom dostává všechny uzly najednou včetně předků v kontextu) |
| `detailExtensions` | `PlaceContractsDetailExtension` | tentýž štítek v hlavičce detailu a záložka **Smlouvy** (D43) |

**Záložka Smlouvy** — smlouvy s místem v podstromu (`PlaceTree::subtreeIds()`)
ve všech stavech kromě Smazaná; bez smlouvy záložka není. Sloupce číslo,
název, nájemce, místo (jen u místa s podřízenými — místa smlouvy uvnitř
podstromu), platnost (`ContractValidity`, sdílená se seznamem smluv)
a stav (text ze sady `facility.buildings.docStates`); číslo i název jsou
odkaz `open_detail` na viewer smluv (koncept číslo nemá). Pořadí: platné
dnes → budoucí → koncepty → ostatní (Ukončená, Zrušená a platné
s ukončením před dneškem) s `_class: muted`; uvnitř skupiny zahájení,
pak číslo. Virtuální kanceláře v záložce jsou — je to seznam smluv, ne
obsazenost.

**Místa v sekci Budovy** (D45) — viewer `facility.buildings.places` nad
`base_places_places` s třídou `Shipard\Module\Base\Places\PlacesViewer`
(`navSection` `buildings`, za Smlouvami). Tentýž strom, seznam i detail
jako Nastavení → Místa, který zůstává beze změny; registr vieweru ani
pravidla modulů viewer s třídou a tabulkou jiného modulu neomezují.
Rozšíření UI jsou per tabulka, platí proto v obou viewerech a na id
vieweru se nic neptá; paměť rozbalení stromu je per viewer. Proklik
z tabulky míst v detailu smlouvy vede na Místa v sekci Budovy
(`ContractsViewer::PLACES_VIEWER`).

## Import smluv a krok převodu (#185 D128–D130)

Smlouvu z cizího systému ukládá výměnný formát **`shpd.buildings.contract.v1`**
— jedna smlouva včetně míst, řádků předpisu a cílového stavu. Schéma leží
v doplňku ([schemas/](schemas/), ruční pár `.jsonc` + `.json`, hlídá
`SchemaDriftTest`), kontrakt je v `docs/exchange-format.md` § 14. REST
endpoint ani datová sada zatím nejsou (#188) — formát volá převod dat.

```jsonc
{
  "format": "shpd.buildings.contract.v1",
  "source": { "kind": "import.oldShipard", "ref": "1234" },  // povinný — podle něj se páruje
  "contract": {
    "kind": 3, "title": "Pronájem kanceláře",
    "state": "confirmed",            // draft | confirmed | finished | cancelled
    "customer": 41, "dateStart": "2025-01-01", "dateEnd": null,
    "costCenter": null, "currency": "czk",
    "invoicing": {                   // null = smlouva se nefakturuje
      "periodicity": "month", "invoiceFrom": "2027-01-01", "docText": "Pronájem kanceláře",
      "docType": "invno", "numberSeries": 3, "dueDays": 14, "timing": "start",
      "vatMode": "fromTotal", "paymentMethod": "bankTransfer", "bankAccount": null
    }
  },
  "places": [12, 15],                // [] = výchozí místo druhu
  "rows": [{ "item": 15, "description": "Nájemné", "quantity": 1, "unit": "mnth", "unitPrice": 4500, "vatCode": "cz-110" }]
}
```

Reference (`kind`, `customer`, `places`, `item`, `costCenter`,
`numberSeries`, `bankAccount`) jsou **id cíle**, kódy jako u zakázek
a dokladů. Jednotka řádku je text (kód), nebo celé číslo — id aktivní
jednotky (#185 D139). **Číslo formát nenese** — smlouva ho dostane při potvrzení
podle druhu v cíli a roku zahájení.

**Průběh** (`ContractImportApplier`, `apply()` / `validate()`):

1. Schéma → 400 `schema_invalid`.
2. Smlouva se stejným původem mimo Smazanou → `skipped` s varováním
   `contract_exists`, nic se nemění. Hledá se **před kontrolou** —
   opakovaný pokyn se neposuzuje (jako `source.ref` u dokladů).
3. Kontrola před zápisem (`ContractImportVerifier`) → 422
   `validation_failed` s nálezy `{severity, path, code, message}`: druh
   živý, nájemce, středisko, bankovní účet, místa a položky existují, řada
   dokladů patří efektivnímu typu dokladu, měna, jednotka, kód DPH a pohyb
   (společná `Rows\PrescriptionRowImportChecks` enginu fakturace — tatáž
   pravidla jako import zakázek), pravidla cílového stavu (mimo `draft`
   nájemce a zahájení; `finished` / `cancelled` ukončení ≥ zahájení;
   s fakturací mimo `draft` aspoň jeden řádek).
4. V jedné transakci cestou dokumentů: hlavička v **Konceptu** s místy
   a původem → řádky předpisu v pořadí pokynu → **cílový stav** uložením
   hlavičky (`finished` a `cancelled` přes V pořádku, bez klíče míst).

Od formuláře se zápis liší dvěma věcmi:

- **Šablona řádků druhu se nekopíruje** — marker `ContractDocument::IMPORT_KEY`
  (`_import`) v `beforeSave()` vypne D32 a do SQL nejde. Zámky ani validace
  marker nemění.
- **Přepisy druhu jen odlišné** (`ContractImportApplier::overrides()`):
  pokyn nese plné efektivní hodnoty sedmi sloupců s výchozí hodnotou na
  druhu; shodná s druhem v cíli se uloží jako `null` (smlouva dědí),
  odlišná jako přepis. Prázdnou hodnotu proti vyplněné hodnotě druhu
  uložit nejde — platí hodnota druhu a výsledek nese poznámku
  `kind_value_applies`.

Co bez zápisu ověřit nejde (typ místa, řádek mimo platnost smlouvy),
hlídá dokument; aplikátor jeho chyby překládá na cesty pokynu
(`places.N.place` → `places.N`, `inv_periodicity` →
`contract.invoicing.periodicity`, `_form` → `contract`, řádek →
`rows.N.<pole>`) a transakci vrátí. Varování dokumentu (překryv míst)
jsou poznámky a uložení nezastaví; prázdná místa s výchozím místem druhu
dají poznámku `places_from_kind`.

**Kontrola bez zápisu** (`validate()`) je tentýž průběh s vrácením
transakce — pravidla potvrzení závisejí na uložené hlavičce a řádcích.
Čítač čísel běží v téže transakci (`TransactionlessTableGateway`), vrácení
ho nevyčerpá; odpověď nese číslo, které by smlouva dostala, a `contractId`
`null`. Transakce je `NestedTransaction` — vlastní, nebo `SAVEPOINT` uvnitř
transakce volajícího.

Odpověď: `status` (`created` / `skipped`), `contractId`, `number`,
`warnings` a `notes` (`{code, path, message}`).

### Krok Smlouvy v plánu převodu

Doplněk se do převodu dat zapojuje jen body rozšíření — převodník
nejmenuje a ten nejmenuje doplněk (`docs/import-converter.md` § 6a, § 6b):

- **`importRecordFormats`** — `ContractRecordFormat` pod id
  `shpd.buildings.contract.v1`: `existing()` = smlouvy s původem z převodu
  mimo Smazanou (popisek „číslo — název“, datum zahájení), `finish()`
  vypustí místo, které vyhodnocení odkazů dalo `null` (místo se
  nepřevádí), s poznámkou `places.notConverted`, `apply()` / `check()`
  volají aplikátor a jeho varování i poznámky vracejí jako poznámky
  záznamu.
- **`importPlanSteps`** — krok **Smlouvy** (`contracts`, pořadí 80) po
  Přípravě dokladů, Položkách a Místech; na Doklady nečeká. Oblasti:
  **Druhy smluv** (`contractKinds`, volitelná, tabulka druhů s klíčem
  `number_code`, odkazy na řady dokladů, bankovní účty a místa) a **Smlouvy**
  (`contracts`, oblast záznamů s formátem doplňku; smlouva druhu, který se
  nepřevádí, se nepřevádí také). Oblast Smlouvy odkazuje i na **Jednotky**
  (`references` s `units`, #185 D139) — vlastní jednotku zdroje posílá
  konektor na řádku položkou mapy jednotek a pokyn ji po vyhodnocení nese
  jako id.
- **Smlouvy jsou volba rozsahu převodu** (#225 D2,
  `docs/import-converter.md` § 6a → Rozsah převodu): oblast má
  `scope: {choice: true, with: ["contractKinds", "places"]}` — se
  smlouvami jdou vždy jejich druhy a místa (obojí je volitelná oblast,
  kterou by odkaz sám do rozsahu nepřivedl) a z odkazů Osoby, Položky
  s podklady, Bankovní účty a Číselné řady. Fiskální roky, saldokonta
  ani registrace DPH smlouvy nepotřebují: převod smluv bez Dokladů na
  nich nestojí (`BuildingsImportPlanTest::testContractsAreAChoiceOfTheConversionScope`).

Krok je v plánu jen ve zdroji dat se zapnutým doplňkem; složený plán
(kroky převodníku + krok doplňku) proti pravidlům plánu ověřuje
`BuildingsImportPlanTest`.

## Zdrojové soubory

| Soubor | Popis |
|---|---|
| [ContractTypes.php](src/ContractTypes.php) | Jediné čtení cfgItem typů smluv — vlastnosti typu |
| [ContractKindDocument.php](src/ContractKindDocument.php) | Druh smlouvy — vzorec čísla, zámek typu, výchozí místo, koš použitého druhu |
| [ContractKindsProvisioner.php](src/ContractKindsProvisioner.php) | Výchozí druhy (`ModuleProvisioner`) |
| [ContractDocument.php](src/ContractDocument.php) | Smlouva — validace, místa podle typu a výchozí místo druhu, překryv, číslo, stavy; fakturační předpis a kopie šablony řádků |
| [ContractRowDocument.php](src/ContractRowDocument.php) / [ContractRowsForm.php](src/ContractRowsForm.php) | Řádek předpisu smlouvy — platnost uvnitř platnosti smlouvy; sub-formulář tabu Řádky |
| [ContractKindRowDocument.php](src/ContractKindRowDocument.php) / [ContractKindRowsForm.php](src/ContractKindRowsForm.php) | Řádek šablony na druhu (bez platnosti); sub-formulář tabu Šablona řádků |
| [ContractRowLockProvider.php](src/ContractRowLockProvider.php) / [ContractKindRowLockProvider.php](src/ContractKindRowLockProvider.php) | Zámek řádků podle stavu smlouvy / šablony podle stavu druhu |
| [ContractInvoicingSource.php](src/ContractInvoicingSource.php) | Zdroj periodické fakturace `buildingContracts` |
| [ContractsLookup.php](src/ContractsLookup.php) | Lookup smluv (číslo, název, nájemce) pro odkazy z dalších agend |
| [PlaceOccupancy.php](src/PlaceOccupancy.php) / [OccupancyLabel.php](src/OccupancyLabel.php) | Obsazenost míst — překryv a stav místa ke dni jedním dotazem; text a vzhled štítku |
| [PlaceOccupancyRowDecorator.php](src/PlaceOccupancyRowDecorator.php) | Štítek obsazenosti v řádku místa (`rowDecorators`) |
| [PlaceContractsDetailExtension.php](src/PlaceContractsDetailExtension.php) | Štítek v hlavičce a záložka Smlouvy v detailu místa (`detailExtensions`) |
| [ContractValidity.php](src/ContractValidity.php) | Text platnosti smlouvy pro seznam smluv i záložku |
| [ContractKindsViewer.php](src/ContractKindsViewer.php) / [ContractKindsForm.php](src/ContractKindsForm.php) | Druhy smluv v Nastavení → Budovy; ukázka čísla podle vzorce; výchozí místo, výchozí hodnoty fakturace a tab Šablona řádků |
| [ContractsViewer.php](src/ContractsViewer.php) | Smlouvy v sekci Budovy — filtry druh a typ, bez dolních tabů, detail s tabulkou míst a záložkou Fakturace |
| [ContractsForm.php](src/ContractsForm.php) | Formulář smlouvy — pole Místa (`multilookup`) podle typu druhu, sekce Fakturace a přepisy hodnot druhu, tab Řádky |
| [BuildingsViewerBase.php](src/BuildingsViewerBase.php) | Společný základ viewerů (texty z katalogu, typy, stavy) |
| [Import/ContractImportVerifier.php](src/Import/ContractImportVerifier.php) / [ContractImportCheck.php](src/Import/ContractImportCheck.php) | Kontrola pokynu smlouvy před zápisem — reference, kódy, pravidla cílového stavu; nálezy s cestou |
| [Import/ContractImportApplier.php](src/Import/ContractImportApplier.php) / [ContractImportResult.php](src/Import/ContractImportResult.php) | Zápis pokynu `shpd.buildings.contract.v1` — Koncept → řádky → cílový stav v jedné transakci, přepisy druhu, kontrola bez zápisu |
| [Import/ContractRecordFormat.php](src/Import/ContractRecordFormat.php) | Formát záznamů převodu (`importRecordFormats`) nad aplikátorem |
| [schemas/](schemas/) | Schéma formátu smlouvy (`.jsonc` + `.json`) |

## Konfigurace

| Klíč | Soubor | Popis |
|---|---|---|
| `facility.buildings.contractTypes` | [config/contractTypes.jsonc](config/contractTypes.jsonc) | Typy smluv a jejich vlastnosti |
| `facility.buildings.docStates` | [config/docStates.jsonc](config/docStates.jsonc) | Stavy smlouvy (sada jako u zakázek, texty v rodě smlouvy) |
| `facility.buildings.resetScopes` | [config/resetScopes.jsonc](config/resetScopes.jsonc) | Restart čítače: průběžně / ročně |
| `facility.buildings.viewerLabels` | [config/viewerLabels.jsonc](config/viewerLabels.jsonc) | Texty viewerů |
| `facility.buildings.formTexts` | [config/formTexts.jsonc](config/formTexts.jsonc) | Texty prvků formulářů |

Vlastní sekce: `navSections` `buildings` (sidebar, mezi Zakázkami
a Majetkem — Smlouvy a Místa) a `settingsSections` `buildings`
(Nastavení — Druhy smluv).

## Testy

- `tests/Unit/Module/Facility/Buildings/` — typy, druh, provisioner,
  smlouva, formuláře, viewery a deklarace modulu (včetně pravidla, že jádro
  doplněk nejmenuje).
  Fáze 2: `ContractInvoicingModelTest` (šablona, D36, zámky, tvar
  tabulek), `ContractInvoicingSourceTest` (zdroj a běh enginu se dvěma
  skutečnými zdroji — Zakázky + Smlouvy), `ContractInvoicingUiTest`
  (formuláře, záložka Fakturace).
  Fáze 3: `PlaceOccupancyTest` (obsazenost ke dni, překryv, dotaz,
  štítek), `PlaceContractsTest` (dekorátor řádku, štítek hlavičky, záložka
  Smlouvy), `BuildingsNavigationTest` (Místa v sekci Budovy právě jednou,
  Nastavení → Místa beze změny).
- `tests/Integration/Facility/ContractGatewayTest.php`
  a `ContractInvoicingGatewayTest.php` — smlouva přes skutečný
  `TableGateway` (místa, číslo; kopie šablony `INSERT … SELECT`, potvrzení
  s periodicitou, zámky řádků a šablony); `PlaceOccupancyGatewayTest` —
  obsazenost, rozšíření detailu a dekorátor nad skutečným SQL. Běží jen
  nad volným zdrojem dat se zapnutým doplňkem
  (`SHIPARD_INTEGRATION_DS_PATH`), jinak se přeskočí.
- Import (#185): `tests/Unit/Module/Facility/Buildings/Import/` —
  `ContractImportVerifierTest` (reference, kódy, stavy, cesty),
  `ContractImportApplierTest` (průběh nad pamětí, přepisy, cesty chyb),
  `BuildingsImportPlanTest` (deklarace formátu záznamů, krok v plánu
  složeném s převodníkem, `finish()`); integračně
  `tests/Integration/Facility/ContractImportApplierTest.php` — potvrzená
  smlouva s místy, řádky a číslem podle druhu, výchozí místo, šablona se
  nekopíruje, koncové stavy, `skipped`, kontrola bez zápisu nechá tabulky
  i čítač, formát záznamů.

## Co přijde

- Mimo rozsah fáze 3 (#174 D39): časová osa rezervací, filtr „jen volná
  místa“, proměnná `{místa}` v textu faktury.
- Později (#174 D38): přehled rezervací, jistota, zálohy na služby
  a vyúčtování, měřiče, indexace nájmu, demo data Budov (s nimi REST
  endpoint formátu smlouvy, datová sada a číslo ve formátu).
- Převod (#185): štítek „Převzato převodem“ v detailu smlouvy a druhu —
  registraci by musel udělat převodník nad tabulkami doplňku; šablona
  řádků druhu se nepřevádí.
- Odložené body jsou v #188 (Doplněk Budovy — další funkce, #174 D46).
