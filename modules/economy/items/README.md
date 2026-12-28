# Modul: Položky (economy.items)

Modul spravuje katalog položek používaných v dokladovém a skladovém
systému — zboží, služby, účetní položky a ostatní. Položky jsou
klasifikovány **druhem** (uživatelsky definovatelný číselník) a
**typem** (systémový enum: služba / zásoba / účetní / ostatní).

Modul je úmyslně úzký: nezahrnuje skladovou evidenci, ceníky ani ceny
v cizí měně. DPH řeší jen **daňovou skupinou** položky a dvěma cenami
(#223) — viz kapitoly Daňové skupiny a Cena.

## Závislosti

- `core.system`
- `core.units` — položka odkazuje na měrnou jednotku
- `world.base` — číselník zemí pro řádky daňové skupiny
- `world.vat` — kódy DPH, sazby a základní daňové skupiny země
- `economy.codebooks` — `VatAgendaNavGate` skrývá číselník daňových
  skupin zdroji dat bez agendy DPH

## Tabulky

| Tabulka | Popis |
|---|---|
| [economy_items_kinds](tables/economy_items_kinds.md) | Druhy položek (Konzultace IT, Materiál, …) |
| [economy_items](tables/economy_items.md) | Hlavní katalog položek |
| [economy_items_supplier_codes](tables/economy_items_supplier_codes.md) | Kódy, pod kterými položku uvádí dodavatel |
| [economy_items_vat_groups](tables/economy_items_vat_groups.md) | Daňové skupiny položek |
| [economy_items_vat_group_rows](tables/economy_items_vat_group_rows.md) | Přiřazení kódů DPH vlastní daňové skupině |

## Zdrojové soubory

| Soubor | Popis |
|---|---|
| [ItemKindDocument.php](src/ItemKindDocument.php) | Validace druhu — chrání před změnou `item_type` u použitého druhu |
| [ItemKindsForm.php](src/ItemKindsForm.php) | Formulář pro druh položky |
| [ItemKindsViewer.php](src/ItemKindsViewer.php) | Viewer druhů včetně tabu se seznamem položek |
| [ItemKindsProvisioner.php](src/ItemKindsProvisioner.php) | Idempotentní seed systémových druhů — podle typu položky (`ds-upgrade`) nebo podle kódu (plnič převodu), režim `ItemKindsRule` |
| [ItemKindsSeed.php](src/ItemKindsSeed.php) | Jediné čtení seedu systémových druhů (kódy, typ → systémový kód) |
| [ItemKinds.php](src/ItemKinds.php) | Výchozí druh typu položky `defaultFor()` a živé stavy druhu |
| [ItemDocument.php](src/ItemDocument.php) | Validace položky (i daňové skupiny a ceny s DPH) + auto-gen kódu + denormalizace `item_type` |
| [ItemsForm.php](src/ItemsForm.php) | Formulář pro položku, recalculate na změnu druhu, sekce Cena s dopočtem v nápovědě |
| [ItemsViewer.php](src/ItemsViewer.php) | Viewer položek s JOIN na druh, jednotku a daňovou skupinu; seznam a tabulka, filtr „Účetní bez účtu“ a výběr účtu v řádku |
| [ItemsWithoutAccount.php](src/ItemsWithoutAccount.php) | **Jediné pravidlo „účetní položka bez účtu“** — podmínka SQL, počet a test jednoho záznamu |
| [ItemPrice.php](src/ItemPrice.php) | Čistý přepočet ceny bez DPH ↔ s DPH a shoda dvou zadaných cen |
| [ItemVatRate.php](src/ItemVatRate.php) | Sazba pro přepočet cen položky k zemi a datu (`ItemVatRateResult`) |
| [VatGroupDocument.php](src/VatGroupDocument.php) | Validace daňové skupiny — kód, pevná základní skupina, koš použité skupiny |
| [VatGroupRowDocument.php](src/VatGroupRowDocument.php) | Řádek vlastní skupiny — nabídka kódů, platnost, překryv |
| [VatGroupCodeGenerator.php](src/VatGroupCodeGenerator.php) | Kód skupiny z názvu, u základní skupiny systémový kód |
| [VatGroupResolver.php](src/VatGroupResolver.php) | **Jediné určení kódu DPH skupiny** k zemi a datu (`VatGroupResolution`) |
| [VatGroupsProvisioner.php](src/VatGroupsProvisioner.php) | Zakládá základní skupiny země zdroje dat (provisioner modulu) |
| [VatGroupsForm.php](src/VatGroupsForm.php), [VatGroupRowsForm.php](src/VatGroupRowsForm.php) | Formulář skupiny se sub-tabulkou řádků a formulář řádku |
| [VatGroupsViewer.php](src/VatGroupsViewer.php) | Viewer skupin s dnešním kódem a sazbou |
| [VatGroupsLookup.php](src/VatGroupsLookup.php) | Hledání živých skupin |
| [VatCodeTexts.php](src/VatCodeTexts.php) | Zápis kódu DPH se jménem a procenta pro obrazovku |

## Konfigurace

| Klíč | Soubor | Popis |
|---|---|---|
| `economy.items.itemTypes` | [config/itemTypes.jsonc](config/itemTypes.jsonc) | Typ položky — služba / zásoba / účetní / ostatní |
| `economy.items.sourceKinds` | [config/sourceKinds.jsonc](config/sourceKinds.jsonc) | Klíče pro sloupec `source_kind` v `economy_items` — `manual`, `aiExtraction`, `import.oldShipard`, `import.csv`, `import.supplierCatalog`, `setup.accountingItems` |
| `economy.items.viewerDetailLabels` | [config/viewerDetailLabels.jsonc](config/viewerDetailLabels.jsonc) | Texty viewerů položek a daňových skupin |
| `economy.items.formTexts` | [config/formTexts.jsonc](config/formTexts.jsonc) | Nápovědy a hlášky formulářů — dopočtená cena, dnešní sazba skupiny, základní skupina |

## Účetní položky (item_type = 2)

Řádek dokladu s operací `acc.entry` (na interním dokladu `acc.item`) se
účtuje **přímo na účet uvedený na položce** — účtovací předpis má
`accountSrc: "item"` a `AccountingEngine::resolveItemAccount()` vyžaduje
položku typu Účetní položka s vyplněným účtem, jinak vznikne chybový řádek
deníku (`item_account_missing`). Slouží pro bankovní poplatky, úroky,
kurzové rozdíly nebo zaokrouhlení.

Sloupec `accounting_account` **není** přímý sloupec `economy_items` — je to
extension z `modules/economy/accounting/extensions/economy_items.jsonc`
(účetnictví zná položky, položky o účetnictví nevědí).

Startovní sadu sedmi účetních položek lze **jednorázově vygenerovat
z panelu Nastavení zdroje dat** (sekce „Volitelné", ds-setup Task 10,
D18/D19 — není to provisioner, smazané položky se nevracejí). Seed sady
jsou **dvě**, jedna per varianta osnovy
([config/accountingItemsDefault.jsonc](config/accountingItemsDefault.jsonc),
[config/accountingItemsNpo.jsonc](config/accountingItemsNpo.jsonc)) —
obě osnovy používají stejná čísla pro jiné účty, takže filtr podle
existence čísla by byl chyba. Vygenerované položky nesou
`source_kind = 'setup.accountingItems'` a `source_ref` s kódem ze seedu.

**Druh účetních položek** je výchozí druh typu Účetní položka —
`ItemKinds::defaultFor(2)` (#185 D108): systémový druh `accounting`,
ve zdroji dat s druhy na míru živý druh typu s nejnižším id. Jde přes něj
startovní sada, nabídka podle obsahových štítků i seeder datových sad
(`AccountingItemMaterializer`). Zdroj dat bez živého druhu typu vrací
chybu `ITEM_KIND_MISSING` — položka v druhu jiného typu by se nezaúčtovala.

### Účetní položky bez účtu (#225 D9)

Položku jde uložit bez účtu (převod bez Dokladů je tak i zakládá,
`docs/import-converter.md` § 6a → Odkaz, který smí zůstat prázdný);
doklad s ní pak skončí chybovým řádkem deníku. Najít a doplnit je jde
v seznamu:

- **Které položky to jsou**, říká jen `ItemsWithoutAccount`: typ Účetní
  položka, prázdný `accounting_account`, živý stav (Koncept, V pořádku,
  V opravě). Čte ho filtr vieweru, výběr v řádku, akce `setAccount`
  i karta Doplnit účty položek stránky Převod dat — proto všude tentýž
  počet. `applies()` říká, jestli tabulka sloupec vůbec má.
- **Viewer** (`ItemsViewer`): filtr **Účet** s volbou **Účetní bez účtu**
  (`account` = `missing`, klíčové slovo `account` / `ucet`) a rozložení
  **tabulka** se sloupci Kód, Název, Druh, Cena, Účet. Výchozí zůstává
  seznam; odkaz z karty převodu otevírá tabulku (`layout` v cíli
  `open_viewer`). Sloupec Účet je u položky, která účet smí dostat,
  **výběr v řádku** (`docs/modules.md` kap. 5 → Výběr v buňce), jinak
  text „číslo — název“. `gridRecord()` vrací řádek bez ohledu na filtr —
  položka po výběru ze seznamu nezmizí.
- **Zápis** dělá akce záznamu `economy.accounting.setAccount`
  (`SetItemAccountAction` v modulu účetnictví, deklarovaná nad tabulkou
  položek): ukládá cestou `ItemDocument`, takže syntetický a archivovaný
  účet odmítne validace položky (chyba pole). Z detailu položky je to
  tlačítko **Nastavit účet** s dialogem.
- **Hranice modulů:** sloupec i akce patří účetnictví. Viewer položek zná
  jen název sloupce a id akce — ve zdroji dat bez `economy.accounting`
  filtr ani sloupec nemá (`ItemsWithoutAccount::applies()`), a bez akce
  mezi aktivními moduly kreslí účet jako text (`choiceCell()` vrací
  `null`).

Uživatelský návod: `help/polozky/ucetni-polozky-bez-uctu.md`.

## Obsahové štítky a místo plnění

Sloupec `content_tags` (JSON list klíčů taxonomie
`core.exchange.contentTags`) neslouží jen párování řádků návrhu na položku
(obsahová eskalace, `tasks/content-tag-enrichment.md`). U přijatého
dokladu od dodavatele mimo tuzemsko podle něj `core.exchange` rozhoduje
i o **zvláštním místě plnění** řádku pokrytého položkou (#89 D19–D21,
`docs/document-interpretation.md` § 6.4 „Zvláštní místo plnění ze štítků
položky“). Počítají se jen štítky, které mají v taxonomii
`crossBorderSupply`:

- položka jen se štítky `special` (ubytování + jízdné; mýto + správní
  poplatky — štítek bez určení se nepočítá) → řádek má zvláštní místo
  plnění, doklad bez daně dodavatele vznikne Bez DPH;
- **sběrná položka s různorodými štítky** (parkování a ostraha `special`,
  přeprava `services`) → výsledek je nejednoznačný: návrh počítá se
  samovyměřením, řádek dostane varování a karta jde do kontroly.

Položka založená pro štítek nese právě jeden; víc štítků mají nabídkové
a ručně upravené položky. Kdo chce jednoznačný výsledek, sběrnou položku
rozdělí — štítky na položce jsou tu zdroj pravdy, štítek se na řádek
dokladu neukládá.

## Seedovaná data

Seed [config/itemKindsSeed.jsonc](config/itemKindsSeed.jsonc) má **4
systémové druhy**, jeden per `item_type`: `service`, `stock`,
`accounting`, `other`. Provisioner při `ds-upgrade` založí systémový druh
**jen typu položky, který žádný druh mimo koš nemá** (#185 D108) — zdroj
dat s druhy na míru, typicky převedenými ze zdroje, nedostane vedle nich
druh stejného významu. Čerstvý zdroj dat tak dostane všechny čtyři.
Respektuje, pokud uživatel záznam zarchivoval nebo smazal (jako
[`core.units`](../../core/units/README.md)). Plnič převodu „výchozí
Shipardu“ volá totéž v režimu podle kódu — systémové druhy tam vzniknou
vždy.

Systémový druh proto není kotva, na kterou smí kód spoléhat: kdo
potřebuje „druh pro typ“, ptá se `ItemKinds::defaultFor()`. Podrobně
[tables/economy_items_kinds.md](tables/economy_items_kinds.md) →
Systémové druhy, Výchozí druh typu položky.

## Vazby

- `economy_items.item_kind` → `economy_items_kinds.id` (povinné)
- `economy_items.item_type` — denormalizace z `item_kind` (server-side
  v `beforeSave` + recalculate při změně druhu ve formuláři)
- `economy_items.unit` → `core_units.id` (povinné, default `pcs` u nové
  položky)
- `economy_items.vat_group` → `economy_items_vat_groups.id` (nepovinné)
- `economy_items_vat_group_rows.vat_group` → `economy_items_vat_groups.id`

## Daňové skupiny (#223)

Položka nenese sazbu ani kód DPH, ale **daňovou skupinu** — odpověď na
otázku „jak se tohle zboží daní“, která přežije změnu sazeb. Kód DPH se
ze skupiny určuje až k zemi a datu.

- **Základní skupiny** dodává Shipard: `standard`, `reduced`,
  `exemptWithCredit`, `exempt` a `outOfScope` („Mimo DPH“, D13 — kauce,
  vratné obaly, poukazy: řádek není plněním a do rekapitulace nejde).
  V číselníku jsou jako řádky se
  `system_code` (položka tak odkazuje vždy na tutéž tabulku), ale
  **přiřazení kódů mají v konfiguraci země** — sekce `itemVatGroups`
  v [`world.vat`](../../world/vat/README.md), ne v databázi. Změna
  legislativy se tak dostane ke všem zdrojům dat vydáním, bez migrace.
  Formulář jim kódy ukazuje jen ke čtení.
- **Vlastní skupiny** zakládá uživatel a kódy jim přiřazuje řádky
  [`economy_items_vat_group_rows`](tables/economy_items_vat_group_rows.md):
  země, platnost od–do, kód DPH. Tím se dá zapsat i plánovaná změna
  (knihy: `cz-311` do 31. 12. 2023, `cz-124` od 1. 1. 2024).

**Kód ke skupině, zemi a datu určuje jen `VatGroupResolver::resolve()`**
— základní skupině z konfigurace země, vlastní z řádků. Vrací
`VatGroupResolution` s kódem, nebo důvodem `noCode` (skupina k datu kód
nemá) / `unknownGroup`. **Skupina bez kódu k datu nic nedosazuje** (D12)
— ani základní sazbu: snížená sazba má v letech 2015–2023 mezeru, protože
tehdy platily dvě a skupina neví, která to byla. Stav skupiny resolver
nečte (archivovaná skupina, kterou položka nese, kód dává dál) a výsledky
drží v paměti instance; `preload()` načte víc skupin dvěma dotazy.

Číselník je v Nastavení → Položky a skrývá se jako agenda DPH
(`VatAgendaNavGate`). Základní skupiny země zdroje dat zakládá
`VatGroupsProvisioner` při `ds-upgrade` — i pod `skipProvisioning`,
v režimu převodu ne: tam je doplní plnič `vatGroups` oblasti Daňové
skupiny, který volá `plan()` a `create()` téhož provisioneru (U34,
`docs/import-converter.md` § 6a). Skupina přidaná do konfigurace později
se existujícím zdrojům dat doplní za dosavadní. Pravidla dokumentů a tvary tabulek:
[economy_items_vat_groups](tables/economy_items_vat_groups.md),
[economy_items_vat_group_rows](tables/economy_items_vat_group_rows.md).

**Na doklad se skupina dostává jako výchozí kód DPH řádku** — u prodeje
v tuzemsku, k zemi registrace DPH dokladu a k datu sazby řádku. Pravidlo
je v `docs.core` (`DocRowDefaults::vatCodeFor()`), jedním kódem pro
formulář řádku, pokyn výměnného formátu a periodickou fakturaci; skupina
bez kódu k datu nechá řádek bez kódu a doklad nejde potvrdit. Řádek
předpisu periodické fakturace kód ze skupiny neukládá — určí ho až faktura
k svému datu. Viz `docs/vat-calculation.md` § 1.2.

**Ven a dovnitř** (#223 D9, U29–U35):

- **výměnný formát položky** nese skupinu kódem (`vatGroup`) a cenu
  s DPH (`salesPriceWithVat`); neznámá skupina je chyba
  `vat_group_not_found`, chybějící pole a `null` hodnotu nemění
  (`docs/exchange-format-items.md` § 3);
- **datové sady** nesou jen vlastní skupiny a jejich řádky
  (`setup/vat_groups.jsonc`, `setup/vat_groups_rows.jsonc`); základní
  založí `ds-upgrade`. Položka z nabídky osnovy, která dostala skupinu
  nebo cenu, se exportuje do `items/` (`ProvisionedItemsDetector`,
  `docs/datasets.md`);
- **převod** má v kroku Položky oblast Daňové skupiny; položky na základní
  skupinu odkazují systémovým kódem (`@system_code:reduced` —
  `exchangeLookupColumns` tabulky). Vlastní skupiny převod nezakládá.

## Cena

Položka má dvě prodejní ceny v domácí měně zdroje dat —
`sales_price_no_vat` a `sales_price_with_vat` — a **stačí jedna** (D6).
Druhá se neukládá ani nedopočítává do dat: formulář ji jen ukáže
v nápovědě u prázdného pole. Kdo prodává za 35 Kč s daní, drží cenu
s DPH a změna sazby mu ji nepřepíše.

- **Přepočet** je čistá třída `ItemPrice`: `withVat()` zaokrouhluje na
  2 desetinná místa, `noVat()` na 4 (přesnost sloupce), takže 35,00
  s DPH při 12 % dá 31,2500 a zpět zase 35,00.
- **Sazbu** dává `ItemVatRate::at(skupina, země, datum)`: skupina → kód
  (`VatGroupResolver`) → sazba (`VatRateResolver::vatPctAt()`). Položka
  **bez skupiny se počítá základní sazbou** (D4). Skupina bez kódu
  k datu (`noCode`) a kód bez sazby k datu (`noRate`) nepočítají nic
  a formulář řekne proč. Kód „Mimo DPH“ znamená sazbu 0.
- **Formulář** počítá k zemi zdroje dat a k dnešku (U9). Jsou-li
  vyplněné obě ceny a neodpovídají si (`ItemPrice::matches()` — stačí
  shoda jedním směrem, i s cenou bez DPH drženou na haléře), ukáže
  upozornění a uložení neblokuje.
- **Neplátce** (`economy.vatAgenda` výslovně `false`) daňovou skupinu
  ani cenu s DPH ve formuláři nevidí, dokud nemají hodnotu (U6).
- **Doklad** bere cenu podle svého režimu DPH: z ceny celkem cenu s DPH,
  jinak cenu bez DPH; chybějící dopočítá sazbou kódu řádku
  (`DocRowDefaults::unitPriceFor()`, `docs/vat-calculation.md` § 1.2).
- **Seznam** ukazuje cenu s DPH, je-li vyplněná, jinak cenu bez DPH,
  s označením, o kterou jde; u neplátce je jediná cena bez označení.
  Dopočtená cena se v seznamu neukazuje. Detail má obě ceny a skupinu.

Měna položky není sloupec a ceníky v modulu nejsou. Výměnný formát
položek daňovou skupinu ani cenu s DPH zatím nezná: vývoz je vynechá
a import je u existující položky nemaže (`ItemsApplyE2ETest`).
