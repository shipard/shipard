# Daňová skupina a cena s DPH na dokladech a v periodické fakturaci (#223)

**Stav:** hotovo — 2026-12-24 (5 commitů: jazyk výchozích dat modulů, U28; kód ze skupiny a cena podle režimu v `DocRowDefaults`, pokyn; formulář řádku dokladu; řádek předpisu periodické fakturace; dokumentace a nápověda); zbývá ruční proklik formuláře řádku a předpisu a `ds-upgrade` zdrojů dat (nové texty nápověd)

> Task pro Claude Code (5 commitů). Design: issue #223 (D1–D12). Druhý ze
> tří tasků, navazuje na `items-vat-groups.md` (hotový). Oba se nasazují
> **spolu**. Třetí task je výměnný formát položek, datové sady a import.

## Proč

Položka už nese daňovou skupinu a cenu s DPH, ale doklad je nepoužívá:
řádek dostane vždy první kód nabídky (základní sazbu) a cenu bez DPH, i na
dokladu s cenami s DPH. Zboží ve snížené sazbě se tak musí opravovat ručně
a maloobchodní kasa (#222) by účtovala špatnou daň.

## Před implementací přečti

- `tasks/items-vat-groups.md` — hlavně U12, U13, U17
- `modules/economy/items/README.md` → Daňové skupiny, Cena
- `docs/document-system.md` § 12c (jediné místo pravidel výchozích hodnot)
- `docs/exchange-format.md` § 3 „Výchozí hodnoty pokynu“
- `docs/vat-calculation.md` § 1.1, 1.2, 2, 4, 5.2

**Kód, kterého se to týká**

- `docs.core`: `Defaults\DocRowDefaults`, `DocRowsForm`, `DocHeadVatContext`,
  `VatRateDates`
- `core.exchange`: `Document\InstructionDefaults` (adaptér, vlastní pravidlo
  nemá a mít nebude)
- `economy.periodicInvoicing`: `Rows\AbstractPrescriptionRowsForm`
- `economy.items`: `VatGroupResolver`, `ItemPrice`, `VatGroupsProvisioner`

## Rozhodnutí k designu (schválená, #223)

- ✓ **D7** — Doklad bere cenu podle svého režimu, chybějící se dopočítá.
- ✓ **D8** — Kód i cenu doplňuje jedno místo (`DocRowDefaults`) pro
  formulář, pokyn, periodickou fakturaci i kasu. Ručně zvolená nebo
  výslovně poslaná hodnota má přednost.
- ✓ **D10** — Skupina platí jen pro prodej v tuzemsku.
- ✓ **D12** — Skupina bez kódu k datu: řádek zůstane bez kódu a doklad
  nejde potvrdit. Základní sazba se nedosazuje.

## Upřesnění (schválená 2026-12-24)

- ✓ **U21 — Výběr položky ve formuláři řádku nastaví kód DPH ze skupiny**
  stejně, jako dnes přepisuje text, cenu a jednotku. Výjimka: kód mimo
  `VatRateResolver::itemVatCodes()` (tuzemské přenesení daňové povinnosti)
  zůstává — volí ho uživatel podle odběratele a oprava karty položky
  z řádku by ho jinak zahodila.
- ✓ **U22 — Položka bez skupiny kód na řádku nemění** (dnešní chování).
  Řádek tak může po výměně položky zůstat s kódem té předchozí; proto
  formulář u položky bez skupiny a kódu jiného než výchozí ukáže nápovědu,
  ať si kód uživatel zkontroluje.
- ✓ **U23 — Nejdřív kód, potom cena.** Chybějící cena se dopočítá sazbou
  **skutečného kódu řádku** k datu sazby řádku, ne sazbou skupiny — poslaný
  kód tak dá správnou cenu. Řádek bez kódu nebo s kódem bez sazby dostane
  jen cenu, která je na položce vyplněná přímo, nic se nepočítá.
- ✓ **U24 — Kód, u kterého odběratel daň neplatí** (`noPayTax`), bere v obou
  režimech cen cenu **bez DPH** — celá cena řádku je u něj základ
  (`docs/vat-calculation.md` § 4).
- ✓ **U25 — Mimo prodej v tuzemsku se nic nemění:** přijaté doklady a plnění
  do EU a třetích zemí berou cenu bez DPH, je-li vyplněná, a první kód
  nabídky. Z ceny s DPH se tam nic nedopočítává.
- ✓ **U26 — Doklad Bez DPH** bere cenu bez DPH. Není-li vyplněná, vezme
  neplátce cenu s DPH (jiná u něj není); u plátce zůstane cena prázdná.
- ✓ **U27 — Předpis periodické fakturace kód ze skupiny neukládá.** Pole
  zůstane prázdné a kód se určí až na faktuře k datu její sazby, takže se
  plánovaná změna projeví sama. Cena se do předpisu dosadí podle režimu DPH
  předpisu. Řádky s výslovným kódem platí beze změny.
- ✓ **U28 — Jazyk výchozích dat modulů.** Zdroj dat bez klíče
  `defaultLanguage` dostává názvy z `provisioners` anglicky, i když je
  česká země. Jazyk se má bez klíče odvodit ze země. Týká se starších
  zdrojů dat, proto první commit — před nasazením.

## Rozsah

**V rozsahu:** výchozí kód a cena řádku ve formuláři a v pokynu, řádek
předpisu periodické fakturace včetně šablony na druhu, jazyk výchozích dat
modulů, testy, dokumentace, nápověda.

**Mimo rozsah:** výměnný formát položek, datové sady a import (třetí task);
kasa (#222); přepočet ceny z domácí měny na dokladu v cizí měně (dnes se
částka přenese tak, jak je); zpětná změna existujících dokladů a řádků
předpisů; OSS.

## Co je potřeba udělat

### Commit 1 — jazyk výchozích dat modulů (U28)

- `DsUpgradeCommand::loadModuleConfig()`: jazyk z `defaultLanguage`, bez
  klíče jazyk země zdroje dat; pravidlo ověř podle toho, co zapisuje
  `ds-create`, a dej ho na jedno místo. `DataSourceConfig::getDefaultLanguage()`
  se nemění — čtou ho i tisky, sestavy a datové sady. Stejné
  pravidlo dostane i `loadPlaceTypes()` (názvy druhů míst).
- Provisioner existující řádky dál nepřepisuje. Anglické názvy základních
  skupin na vývojovém serveru přejmenuje člověk.
- Test: bez klíče a země `cz` → české názvy, s klíčem `en` → anglické.
- ✓ Hotovo: pravidlo je `Core\Config\ProvisioningLanguage` (bez klíče
  hlavní jazyk země, jen když je to jazyk rozhraní `cs` / `en` — totéž, co
  bere `ds-create`; jinak `en`), klíč hlásí `DataSourceConfig::hasDefaultLanguage()`.
  Katalog modelů a AI funkce v `ds-upgrade` čtou dál `getDefaultLanguage()`
  — názvy do databáze nezapisují.

### Commit 2 — výchozí hodnoty řádku

- `DocRowDefaults::item()` načte i `sales_price_with_vat` a `vat_group`.
- Nová veřejná metoda pro kód položky v kontextu hlavičky, ze které čte
  `apply()` i formulář: prodej v tuzemsku a položka se skupinou → kód
  z `VatGroupResolver` (země registrace z kontextu, datum
  `VatRateDates::lineDate()`), skupina bez kódu → výslovně „bez kódu“
  (D12), jinak výchozí kód jako dnes. Tři výsledky rozliš typem, ne `null`.
- Nová veřejná metoda pro cenu položky podle režimu, směru, místa a kódu
  řádku (U23–U26). Přepočet jen přes `ItemPrice`.
- `apply()`: kód před cenou; „bez kódu“ zapíše `vat_code` = `null`
  a nahlásí ho mezi doplněnými sloupci, aby ho odpověď pokynu ukázala
  v `_resolve.defaults`.
- `InstructionDefaults`: do kontextu nic nepřidává, jen ověř, že `null`
  v `vat.code` projde zpět do payloadu jako „záměrně prázdné“ a potvrzení
  skončí `vat_code_missing`.
- Importní mód beze změny (obsah řádku se nedoplňuje).
- ✓ Hotovo: `DocRowDefaults::vatCodeFor()` vrací `Defaults\RowVatCode`
  (zdroj `RowVatCodeSource`: `Group` / `GroupWithoutCode` / `Default`),
  `unitPriceFor()` cenu, `isDomesticSale()` je jediné místo otázky „prodej
  v tuzemsku“. Upřesnění z implementace: doklad Bez DPH (U26) se rozhoduje
  dřív než směr a místo (U25); řádek bez kódu, s neznámým kódem nebo kódem
  bez sazby k datu cenu nedopočítává — dostane cenu svého režimu, jen je-li
  na položce vyplněná přímo; „Mimo DPH“ se počítá sazbou 0; skupina, kterou
  číselník nezná, je „bez kódu“; kód skupiny se proti nabídce hlavičky
  neověřuje. Formulář řádku čte `item()['unit_price']` (cena bez DPH) do
  commitu 3.

### Commit 3 — formulář řádku dokladu

- `DocRowsForm::recalculate('item')`: kód (U21, U22), pak cena; ruční změna
  kódu cenu nepřepočítává.
- Nápovědy u kódu DPH: skupina bez kódu k datu (název skupiny a datum),
  položka bez skupiny s jiným než výchozím kódem (U22). Texty do katalogu
  formuláře (cs + en).
- `applyNewRecordDefaults()` jde přes `apply()` — řádek s předvyplněnou
  položkou dostane kód ze skupiny.
- ✓ Hotovo: `DocRowsForm::applyItemVatCode()` a `vatCodeHint()`, texty
  `vatCode.groupNoCode` / `groupUnknown` / `itemWithoutGroup` v
  `docs.core.formTexts`. Nápovědy jsou bezstavové — počítají se z toho, co
  řádek právě nese: „skupina nemá kód“ jen u řádku bez kódu (po ručním
  výběru kódu mizí), „položka nemá skupinu“ jen u prodeje v tuzemsku, kódu
  jiného než výchozí a ne u kódu přenesení daňové povinnosti (ten volí
  uživatel podle odběratele, výběr položky se ho netýká). Položka bez ceny
  pro režim dokladu cenu řádku nemění (jako dřív). `DocRowDefaults::item()`
  už klíč `unit_price` nevrací — cenu dává jen `unitPriceFor()`.

### Commit 4 — periodická fakturace

- `AbstractPrescriptionRowsForm::recalculate('item')`: cena podle
  efektivního `inv_vat_mode` (`InvoicingSettings::$vatMode`) stejnou metodou
  jako doklad, k dnešku; kód DPH se nevyplňuje (U27).
- Nápověda u kódu DPH: prázdné = podle daňové skupiny položky k datu
  faktury, bez skupiny základní sazba. Zachovat dnešní nápovědu bez typu
  dokladu.
- `InvoiceBuilder` se nemění — prázdný kód už dnes nechává na pokynu.
- ✓ Hotovo: `AbstractPrescriptionRowsForm::itemUnitPrice()` a
  `vatCodeHint()`, text `row.vatCodeEmptyHint` v
  `economy.periodicInvoicing.formTexts`; `InvoiceBuilder` beze změny.
  Chybějící cena se dopočítá sazbou kódu, který faktura dostane: výslovný
  kód řádku, jinak kód skupiny položky k dnešku (bez skupiny první kód
  nabídky); skupina bez kódu k dnešku cenu nemění. Nová nápověda je jen
  u předpisu faktury s DPH — bez typu dokladu zůstává dosavadní, u režimu
  Bez DPH žádná. Položku čte `DocRowDefaults::item()`, vlastní `loadItem()`
  formuláře zanikl. Kód k datu faktury hlídá integrační test
  `InvoiceVatGroupTest` (skutečný `InvoiceBuilder` → `DocumentApplier`,
  skupina se změnou kódu mezi dvěma obdobími).

### Commit 5 — dokumentace, nápověda, stav

- `docs/document-system.md` § 12c (řádky `vat_code` a `unit_price`),
  `docs/vat-calculation.md` § 1.2 (zrušit „doklady skupinu zatím
  nepoužívají“), `docs/exchange-format.md` § 3 (věta o základní sazbě),
  `modules/economy/items/README.md`, dokument periodické fakturace.
- Nápověda: `polozky/zalozeni-polozky.md`, `co-dnes-nejde.md`,
  `co-shipard-umi.md`, `uctarna/kod-dph-radku.md`,
  `faktury-vydane/vystaveni-faktury.md`, `pokladna/prodejka.md`,
  `zakazky/periodicka-fakturace.md` — včetně rady nechat u plánované změny
  sazby kód na předpisu prázdný. Pak `python3 scripts/help-index.py`.
- **Stav** a `python3 scripts/tasks-index.py`.
- ✓ Hotovo: navíc `docs/work-orders.md` § 5.3 (řádek předpisu),
  `modules/facility/buildings/README.md` a `help/budovy/smlouvy.md` (řádky
  smlouvy mají týž formulář) a odrážka výchozích hodnot v `CLAUDE.md`.
  `help/co-dnes-nejde.md` říká, co zůstává: přijaté doklady a prodej do
  zahraničí, doklad v cizí měně, importy a sady, zpětná změna.

## Testy

- `DocRowDefaultsTest`: skupina základní, vlastní, bez kódu k datu, kód bez
  sazby, položka bez skupiny; nákup, EU, vývoz; poslaný kód a poslaný `null`
  mají přednost; datum sazby dokladu i vlastní datum řádku; opravný doklad.
- Cena: režimy 0, 1, 2 × vyplněná jedna, druhá, obě, žádná; `noPayTax`;
  plátce a neplátce bez DPH; 35,00 při 12 % → 31,25 a zpět.
- `DocRowsFormTest`: výměna položky (skupina → skupina, skupina → bez
  skupiny s nápovědou), přenesení daňové povinnosti zůstane, úprava karty
  položky z řádku.
- `DocumentFormInstructionInvariantTest`: formulář a pokyn dají stejný
  řádek pro položku se skupinou v režimu 1 i 2.
- Pokyn: prodejka s cenami s DPH a položkou ve snížené sazbě → celkem přesně
  cena s DPH × množství; skupina bez kódu → koncept projde, V pořádku skončí
  `vat_code_missing`.
- Periodická fakturace: cena podle režimu předpisu, prázdný kód; faktura
  před změnou a po změně platnosti skupiny dostane jiný kód.

## Hotovo když

- [x] cílené PHPUnit, integrační testy na zdroji dat třídy `free` a na
      konci celá sada
- [x] doklad s položkou **bez skupiny** a jen s cenou bez DPH v režimu ze
      základu je stejný jako dřív (`DocRowDefaultsTest`, `DocRowsFormTest`,
      `PrescriptionRowsBaseTest`)
- [ ] ruční proklik: faktura a prodejka s položkou ve snížené sazbě; skupina
      bez kódu k datu dá nápovědu a doklad nejde potvrdit
- [ ] ruční proklik: řádek předpisu s položkou, vygenerovaný koncept má kód
      ze skupiny
- [x] nikde v `docs/` ani `help/` nezůstala věta, že se skupina na doklad
      nepřenáší
- [x] **Stav** a index tasků
