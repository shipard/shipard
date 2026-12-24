# Daňová skupina a cena s DPH ve výměnném formátu, datových sadách a převodu (#223)

**Stav:** částečně — kód, testy, dokumentace a nápověda hotové 2026-12-24 (4 commity; unit sada, integrační testy sad a dokladů na `blkm-i`, převodu na `vlm9-y`); zbývá ruční proklik (krok Položky převodu, výběr skupiny Mimo DPH na položce)

> Task pro Claude Code (4 commity). Design: issue #223 (D1–D12), D13 níže. Třetí ze
> tří tasků, navazuje na `items-vat-groups.md` a `items-vat-groups-docs.md`
> (hotové). Hodnoty ze starého Shipardu dodá konektor v privátním repu
> samostatným taskem po commitu 3.

## Proč

Položka nese daňovou skupinu a cenu s DPH, ale ven ani dovnitř se
nepřenášejí: vývoz datové sady je vynechá, REST a import je nenaplní
a převod ze starého Shipardu bere jen cenu bez DPH. Položky, které mají ve
zdroji vyplněnou jen cenu s DPH, tak přijdou o cenu a zboží ve snížené sazbě
by se prodávalo se základní.

## Před implementací přečti

- `docs/exchange-format-items.md` § 3, § 4a, § 9; `accountingAccount` jako
  vzor pole přidaného později
- `docs/datasets.md` — Sekce `setup/`, Cizí klíče přes přirozený klíč
- `docs/import-converter.md` § 6a; `Areas/Standard/PlaceKindsFill` jako vzor
  oblasti bez hodnot ze zdroje
- `modules/economy/items/README.md` → Daňové skupiny, Cena

## Rozhodnutí k designu

- ✓ **D9** — Formát položky dostane cenu s DPH a daňovou skupinu, import
  převede cenu s DPH a sazbu.
- ✓ **D13 — Pátá základní skupina „Mimo DPH“** (`outOfScope` → `cz-000`),
  doplňuje D2. Pro kauce, vratné obaly a poukazy. Starý Shipard má na
  položkách sazbu „bez daně“, kterou Nový Shipard na dokladech převádí na
  „Mimo DPH“; bez téhle skupiny by taková položka zůstala bez skupiny
  a prodávala se se základní sazbou.

## Upřesnění (schválená 2026-12-24)

- **U29 — Pole formátu:** `vatGroup` (kód skupiny, `"reduced"`, `"knihy"`)
  a `salesPriceWithVat`. Verze formátu se nemění, obě jsou nepovinná.
- **U30 — Neznámá skupina je chyba** (`vat_group_not_found`), ne varování
  jako u účtu. Položka uložená bez skupiny by se tiše prodávala se základní
  sazbou. Skupina v koši se počítá jako neznámá, archivovaná platí.
- **U31 — Chybějící pole a `null` hodnotu nemění**, stejně jako u ceny bez
  DPH a účtu. Vymazat skupinu importem nejde.
- **U32 — Datová sada nese jen vlastní skupiny** a jejich řádky; základní
  založí `ds-upgrade`. Přejmenování základní skupiny se nepřenáší.
- **U33 — Řádky skupiny** se párují klíčem skupina + země + platnost od.
  Prázdná platnost od je platná hodnota klíče.
- **U34 — Převod: oblast Daňové skupiny** v kroku Položky, bez hodnot ze
  zdroje a se způsobem „výchozí Shipardu“ (jako Druhy míst). Plnič založí
  základní skupiny, položky na ně odkazují systémovým kódem. Vlastní skupiny
  převod nezakládá — starý Shipard je nemá.
- **U35 — Jazyk plničů převodu** jde ze stejného pravidla jako `ds-upgrade`
  (`ProvisioningLanguage`); dnes čte `StandardContext::forDataSource()` ještě
  `getDefaultLanguage()`, i když slibuje totéž.
- **U36 — Konektor** (privátní repo, vlastní task): cena s DPH přímo, sazba
  na skupinu — základní → `standard`, snížená, první a druhá snížená →
  `reduced`, bez daně → `outOfScope`, osvobozeno → `exempt`. Účetní položka
  skupinu nedostane. Dosavadní runner 1:1 se neupravuje.

## Rozsah

**V rozsahu:** pátá základní skupina, formát položky (schéma, validátor,
applier, export), sekce `setup/` datových sad, oblast a plnič převodu, jazyk
plničů, testy, dokumentace, nápověda.

**Mimo rozsah:** konektor starého Shipardu (U36) a runner 1:1; hromadné
zařazení položek do skupin; ceníky; OSS; úprava existujících ukázkových sad.

## Co je potřeba udělat

### Commit 1 — základní skupina Mimo DPH (D13)

- `world.vat.cz.itemVatGroups`: `outOfScope` na konec. Kontrola konfigurace
  (`VatRateResolver::itemVatGroupErrors()`) kód `cz-000` v základní skupině
  dnes odmítne, protože nemá směr ani místo — povolit ho jako u vlastní
  skupiny.
- Existujícím zdrojům dat ji doplní `ds-upgrade` (provisioner zakládá, co
  chybí). Pořadí za ostatní základní.
- Ověřit cestu na doklad: kód `cz-000`, cena s DPH = cena bez DPH, řádek
  mimo rekapitulaci.

### Commit 2 — výměnný formát položky

- Schéma (`.jsonc` i `.json`), `ItemValidator` (cena nesmí být záporná),
  nový `VatGroupResolver` v `Exchange\Resolve` (kód, pak `system_code`;
  pojmenuj ho tak, ať se neplete s `Economy\Items\VatGroupResolver`),
  `ItemApplier` (založení i aktualizace podle strategie, U30, U31),
  `ItemExporter` (kód skupiny, cena).
- Dohledání skupiny patří před transakci a nález i do `/validate`
  a `/preview`, pokud tam dnes chodí nález účtu; jinak stejně jako u účtu
  jen do `/apply`, ale se závažností chyba.
- Test z prvního tasku „import pole nemaže“ zůstává.

### Commit 3 — datové sady a převod

- `SetupExporter::TABLES`: `vat_groups` a `vat_groups_rows` (jména souborů
  drží pořadí seedu: skupiny před řádky). Filtr „jen vlastní skupiny“
  potřebuje podmínku na `NULL` a řádky filtr přes skupinu — rozšířit obecně,
  ne výjimkou pro jednu tabulku.
- Seed řádků podle U33 včetně prázdné platnosti od; odkaz na skupinu kódem
  (`SetupReferences`).
- `VatGroupsProvisioner`: plán a založení použitelné i mimo
  `ModuleProvisionContext` (vzor `PlaceKindsProvisioner::plan()`), pravidlo
  zůstává na jednom místě.
- `StandardFills`: plnič `vatGroups`; `conversionPlan.jsonc`: oblast před
  Položkami, `items.references` o ni rozšířit, náhled s názvem a kódem.
- `StandardContext::forDataSource()` podle U35.

### Commit 4 — dokumentace, nápověda, stav

- `docs/exchange-format-items.md`, `docs/datasets.md`,
  `docs/import-converter.md`, `modules/economy/items/README.md`,
  `modules/world/vat/README.md`, `modules/imports/core/README.md`.
- Nápověda: `polozky/zalozeni-polozky.md` (pět základních skupin),
  `co-dnes-nejde.md` (importy a datové sady už skupinu a cenu nesou; věta
  o převodu z jiného systému se změní až s konektorem),
  `import-dat/kroky-a-oblasti.md`. Pak `python3 scripts/help-index.py`.
- **Stav** a `python3 scripts/tasks-index.py`.

## Testy

- `ItemApplierTest`, `ItemExporterTest`, `SchemaDriftTest`: založení,
  aktualizace podle strategií, neznámá a smazaná skupina, archivovaná,
  chybějící pole, `null`, záporná cena.
- `DatasetRoundTripTest`: vlastní skupina se dvěma řádky (první bez platnosti
  od) a položka v ní i v základní skupině; druhý seed nic nezdvojí.
- Pravidla plánu převodu (`ConversionPlanRules`) nad novou oblastí; plnič
  v režimu převodu založí pět skupin, opakovaně nic; položka s odkazem
  `@system_code:reduced`.
- `VatRateResolverTest`, `VatGroupsProvisionerTest`: pátá skupina, doplnění
  k existujícím čtyřem.

## Hotovo když

- [x] cílené PHPUnit, integrační testy na zdroji dat třídy `free`, celá sada
- [x] `ds-upgrade` doplní skupinu Mimo DPH na zdroj dat se čtyřmi
- [x] vývoz a nové načtení sady zachová skupiny, zařazení položek i obě ceny
- [x] zdroj dat v režimu převodu má v kroku Položky oblast Daňové skupiny
- [ ] ruční proklik: krok Položky převodu, výběr skupiny Mimo DPH na položce
- [x] dokumentace a nápověda aktualizované, **Stav** a index tasků
