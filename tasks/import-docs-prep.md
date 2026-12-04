# Task: Převod — krok Příprava dokladů: číselné řady a registrace DPH se správcem daně (#185 D109, D110, D112)

**Stav:** hotovo — 2026-12-04 (#185 D109, D110, D112); ověřeno na `54dw-o…` (kap. Výsledek ověření); odchylky v kap. Výsledek implementace

**Issue:** #185 (D79–D81, D84–D91, D102–D104, D108–D112; komentář „Příprava dokladů a doklady — rozhodnutí D109–D120“)

**Cíl:** Převod dostane krok **Příprava dokladů** — to, co doklady
potřebují v cíli dřív, než se začnou převádět (etapa 2, D113–D119):

- oblast **Číselné řady** — doklady ze starého systému si ponesou číslo
  a řada musí existovat; tabulka řad dostane původ záznamu a plnič
  výchozích řad,
- oblast **Registrace DPH** se sem přesune z Úvodního nastavení a dostane
  **správce daně** odkazem přes mapu osob — osoby jsou až za Úvodním
  nastavením a odkaz smí vést jen do dřívějšího kroku (D104).

**Předpoklad:** hotové `tasks/import-items.md` a `tasks/item-kinds-default.md`.
Konektor starého Shipardu doplní privátní task
`shipard_old_import:tasks/connector-number-series.md` (mapa řad, správce
daně u registrací).

## Před implementací přečti

- issue #185: D79–D81, D84–D91, D102–D104, D108–D112
- `tasks/import-items.md` (vzor plniče nad provisionerem a oblasti
  s výchozími daty, U3, U4), `tasks/item-kinds-default.md` (D108 —
  provisioning „jen pro typ bez záznamu“, vzorem byly právě číselné řady),
  `tasks/import-map-references.md` (odkazy, `references`),
  `tasks/number-series-vat-registration-codes.md` (kód řady)
- `docs/import-converter.md` § 2 (konektor, odkazy), § 5 (návrhy),
  § 6a (plán, výchozí data, Převést, Převzít úvodní nastavení ze zdroje)
- `docs/table-definitions.md` § 4 (`exchangeKey`), § 9 (původ záznamu)
- tabulky a kód modulů:
  - `modules/docs/core/tables/docs_core_number_series.jsonc` + `.md`,
    `docs_core_number_counters.md`
  - `modules/docs/core/src/NumberSeriesProvisioner.php`,
    `BoundNumberSeriesProvisioner.php`, `NumberSeriesCodeGenerator.php`,
    `NumberSeriesCodeBackfill.php`, `NumberSeriesDocument.php`,
    `NumberSeriesViewer.php`, `config/docTypes.jsonc` (`series_binding`,
    `doc_number_pattern_default`)
  - `modules/economy/assets/src/Posting/AssetPostingSeriesProvisioner.php`
    (jen pro U5 — pozor na řadu „Majetek“)
  - `modules/economy/codebooks/tables/economy_codebooks_vat_registrations.md`
    (správce daně), `src/VatRegistrationDocument.php`
  - `src/Command/DataSource/DsUpgradeCommand.php`
    (`provisionDocCoreNumberSeries`, větev režimu převodu)
  - imports.core: `config/conversionPlan.jsonc`, `Areas/Standard/`
    (`StandardFills`, `UnitsFill`, `ItemKindsFill`, `StandardKeys`,
    `StandardContext`), `Areas/SetupFromSource.php`,
    `Areas/ConversionPlanRules.php`
  - `tests/Fixtures/modules/test/importConnector/src/TestSystemConnector.php`,
    `tests/Unit/Core/Database/RecordLineageContractTest.php`,
    `tests/Unit/Module/Imports/Core/Areas/ConversionPlanTest.php`,
    `tests/Integration/Imports/` (`ImportMapsTestCase`, `MapRefreshTest`,
    `ConversionPageTest`, `AreaPreviewsTest`, `RestartJobTest`)

## Rozhodnutí k designu (potvrzená 2026-12-04, #185)

- **D109** — krok Příprava dokladů (`docsPrep`) po Číselnících a Osobách;
  oblasti Číselné řady a Registrace DPH.
- **D110** — Číselné řady jako oblast `numberSeries`: `docs_core_number_series`
  dostane původ záznamu, mapa řad zdroje má klíč id řady ve zdroji.
  Způsob „ze zdroje“ = řady zdroje (hlavní scénář u starého Shipardu —
  číslování pokračuje), „výchozí Shipardu“ = výchozí řada typu a staré řady
  se na nové zmapují (D86). Řada typu, který Nový Shipard nemá, je
  blokovaná s důvodem (privátní task).
- **D112** — Registrace DPH se přesouvají z Úvodního nastavení do Přípravy
  dokladů (mění D80) a dostanou správce daně odkazem přes mapu osob.
  Převzít úvodní nastavení ze zdroje (D81) je už nepřebírá.
- **D111** (pořadí čísla jen při shodě vzorce) patří k převodu dokladů —
  etapa 2, **ne do tohoto tasku**.
- D91 platí: ve „výchozí Shipardu“ je „založit“ dovolené, ne navrhované.

## Upřesnění pro implementaci

### U1 — Původ u číselných řad

`docs_core_number_series` dostane dvojici původu podle kontraktu (`source_kind`
`enumString(40)` s cfgItem `core.system.sourceKinds`, `source_ref`
`varchar(60)`, nullable, `system`, skupina `lineage`, index `idx_source`).
Tabulka do `WITH_LINEAGE` v `RecordLineageContractTest`; `.md` tabulky.

Přirozený klíč (`code`, #166 D17) už tabulka má. Řada, kterou převod
založí, nese kód z hodnot konektoru — `NumberSeriesDocument` ho validuje
jako ruční kód (tvar, jedinečnost) a `NumberSeriesCodeBackfill` ho
nepřepisuje (doplňuje jen prázdný). Ověřit testem.

### U2 — Plnič `numberSeries`

- `NumberSeriesProvisioner` dostane čtecí **`plan()`** — které typy by
  `provision()` založil (nevázaný typ bez řady mimo Smazáno), bez zápisu;
  vzor `ItemKindsProvisioner::plan()`. `provision()` zůstává, jak je,
  a `ds-upgrade` ho volá dál.
- **`NumberSeriesFill`** v `Areas/Standard/` (modul `docs.core`), vzor
  `UnitsFill`: `missing()` z `plan()`, `fill()` z `provision()`. Provisioner
  potřebuje `docs.core.docTypes` — když ho plnič ze `StandardContext`
  nedostane, kontext dostane přístup ke konfiguraci zdroje dat.
- **`StandardKeys`:** klíče = kódy výchozích řad, které by plnič založil
  (`<typ dokladu>` — kód výchozí řady typu z `NumberSeriesCodeGenerator`).
  „Založit“ na takový kód je konflikt `keyTaken` a formulář položky mapy
  na něj upozorní (D91).
- **Typy se `series_binding`** (pokladní doklad, prodejka) plnič přeskakuje
  stejně jako `provision()` — jejich řady přijdou s oblastí pokladen
  (D120).
- Řádky plniče nemají původ (D71); existující řadu plnič nemění.

### U3 — Krok Příprava dokladů a oblast Číselné řady (D109, D110)

`config/conversionPlan.jsonc`:

- **Krok `docsPrep`** — „Příprava dokladů“ / „Document preparation“,
  `order: 60`, `requires: ["codebooks", "persons"]`.
- **Oblast `numberSeries`** — „Číselné řady“ / „Number series“,
  `table: docs_core_number_series`, `standard: "numberSeries"`,
  `requiresModules: ["docs.core"]`, není volitelná. Náhled `table` (viewer
  `docs.core.numberSeries`) se sloupci `code`, `name`, `doc_type`,
  `doc_number_pattern`, `doc_number_code`, `reset_scope`, `{origin: true}`.
  Způsoby „ze zdroje“ a „výchozí Shipardu“ jako u Druhů položek.

Převést nepotřebuje zvláštní kód — řady jsou běžná oblast s tabulkou
a Document třídou. Ověřit testem:

- **ze zdroje:** řady vznikají cestou `NumberSeriesDocument` s původem,
  kódem z hodnot konektoru a stavem V pořádku; druhý běh nic,
- **výchozí Shipardu:** plnič založí výchozí řady nevázaných typů, obnova
  map dá řadě zdroje s kódem výchozí řady návrh „stejný kód“, ostatní jdou
  k rozhodnutí — zmapovat na výchozí řadu, nepřevádět, nebo založit (D91),
- blokovaná řada (konektor dal `createBlocked`) se nezakládá; s návrhem
  „nepoužito“ nebo rozhodnutím „nepřevádět“ je oblast vyrovnaná,
- **Začít znovu** řady postaví znovu.

### U4 — Registrace DPH v Přípravě dokladů, správce daně odkazem (D112)

- Oblast **`vatRegistrations`** se v plánu přesune z kroku `setup` do
  `docsPrep` (za Číselné řady) a dostane `references: ["persons"]`. Náhled
  přidá sloupec `tax_office_person` („Správce daně“ / „Tax office“).
  Komentáře v plánu (D80 → D112).
- Konektor posílá `tax_office_person` jako odkaz `{map: "persons", key}`
  (D102). Převodník nic zvláštního nepotřebuje — `tax_office_person` je
  sloupec editovatelný i ve stavu V pořádku (`VatRegistrationDocument`),
  takže doplnění správce daně k registraci, kterou převod už založil, je
  běžná aktualizace. Ověřit testem s testovacím konektorem:
  - osoba správce daně bez rozhodnutí → nález `undecided`: nová
    registrace nevznikne, už založená zůstane beze změny (D103, chování se
    nemění),
  - osoba „založit“ → registrace má správce daně,
  - osoba „zmapovat“ na existující osobu → správce daně je ta osoba,
  - osoba „nepřevádět“ → nález `notConverted`,
  - registrace bez správce daně ve zdroji (`null`) → bez nálezu.
- **Převzít úvodní nastavení ze zdroje** (`SetupFromSource`) pracuje dál
  nad krokem `setup` — registrace už nepřebírá a jejich návrhy
  neschvaluje (D81 se zúží). Kód se nemění; texty potvrzení, nápověda
  a testy, které registrace v kroku `setup` čekají, ano.
- **Evidence oblastí se nemigruje** — je po id oblasti, krok je jen v plánu.
  Zdroj dat, který má registrace převedené a zamčené v Úvodním nastavení,
  je po `ds-upgrade` uvidí v Přípravě dokladů (dál zamčené; Převést je
  ve stavu `lockedToConvert` doplní o správce daně). Ověřit, že pravidla
  zámků (`AreaLockRules`) a stav kroků takový stav unesou; jinak to
  vyřeší Začít znovu.

### U5 — Řady převedené ze zdroje a `ds-upgrade` po režimu převodu

- `NumberSeriesProvisioner` zakládá řadu jen typu, který žádnou řadu mimo
  Smazáno nemá — řady převedené ze zdroje tedy po skončení režimu převodu
  nic nezdvojí, doplní se jen typy bez řady (např. zálohová faktura
  přijatá). Ověřit integračním testem (vzor D108 v
  `tasks/item-kinds-default.md`).
- **Známé omezení, mimo rozsah:** `AssetPostingSeriesProvisioner` po
  skončení režimu převodu založí řadu „Majetek“ (kód v čísle `MA`)
  a nastaví ji, pokud nastavení `economy.assets.accountingSeries` řadu
  nemá — i když ze zdroje přišla jeho řada majetku s jiným kódem v čísle.
  Patří k převodu majetku (nastavení řady majetku), zapsat do
  `docs/import-converter.md` jako otevřený bod.

### U6 — Dokumentace, nápověda

- `docs/import-converter.md` § 6a: krok Příprava dokladů v tabulce kroků,
  oblast Číselné řady (způsoby, plnič `numberSeries`, `StandardKeys`),
  Registrace DPH přesunuté se správcem daně, Převzít úvodní nastavení bez
  registrací; README doplňku.
- `modules/docs/core/tables/docs_core_number_series.md`: původ záznamu,
  `plan()` provisioneru; `economy_codebooks_vat_registrations.md`: správce
  daně převodem odkazem přes mapu osob (dnes „nepřevádí“).
- **Nápověda** `help/import-dat/kroky-a-oblasti.md`: krok Příprava
  dokladů — číselné řady (ze zdroje = číslování pokračuje; výchozí
  Shipardu = staré řady zmapovat), registrace DPH se správcem daně;
  Úvodní nastavení bez registrací. Případně další stránky sekce, které
  registrace v Úvodním nastavení zmiňují. Pak
  `python3 scripts/help-index.py`.

## Mimo rozsah

- převod dokladů, D111 a výsledek po dokladech — etapa 2
- řady vázané na pokladnu nebo sklad a oblast pokladen (D120)
- řada „Majetek“ a nastavení řady majetku (U5)
- odesílatel e-mailu řady, autor dokladů řady, platnost řady

## Kroky (commit strategie)

1. Původ u číselných řad (U1) + test kontraktu.
2. `plan()` provisioneru řad a plnič `numberSeries` (U2) + testy.
3. Krok Příprava dokladů a oblast Číselné řady, mapa řad v testovacím
   konektoru (U3) + integrační testy.
4. Registrace DPH v Přípravě dokladů se správcem daně (U4), úpravy
   dotčených testů + integrační testy.
5. `ds-upgrade` po režimu převodu (U5) — integrační test.
6. Dokumentace a nápověda (U6), `python3 scripts/tasks-index.py`, stav
   tasku.

## Testy

**Unit:**

- `RecordLineageContractTest` s číselnými řadami,
- `NumberSeriesProvisioner::plan()`: prázdná tabulka, typ s řadou, typ
  jen s řadou ve stavu Smazáno, vázaný typ se nepočítá; `plan()` a
  `provision()` se shodují,
- `NumberSeriesFill::keys()` = kódy výchozích řad nevázaných typů,
- `ConversionPlanRules` nad skutečným plánem (krok `docsPrep`, `references`
  registrací na osoby — odkazovaná oblast v kroku z `requires`),
- `ConversionPlanTest` — kroky a oblasti v novém pořadí.

**Integrační** (zdroj dat `free` v režimu převodu, testovací konektor
s mapou `numberSeries` a správcem daně u registrací):

- Číselné řady „ze zdroje“ a „výchozí Shipardu“ — scénáře z U3,
- Registrace DPH — scénáře z U4,
- Převzít úvodní nastavení ze zdroje registrace nepřebírá,
- Začít znovu postaví řady i registrace se správcem daně,
- `ds-upgrade` po skončení režimu převodu — U5.

## Ověření na dev serveru

Dělá člověk se zdrojem `54dw-o…` (`realCopy`), po privátním tasku:

1. `ds-upgrade`, Obnovit mapy.
2. Úvodní nastavení je bez registrací DPH, krok Příprava dokladů je
   otevřený (Číselníky a Osoby jsou hotové).
3. Číselné řady „ze zdroje“: 6 řad s návrhem „založit“ (faktury vydané
   a přijaté, 4 řady účetních dokladů), 8 s návrhem „nepoužito“ (mezi nimi
   4 řady typů, které Nový Shipard nemá). Schválit, Převést → 6 řad
   s kódem, typem, vzorcem a původem. Hotovo.
4. Registrace DPH: Převést doplní správce daně (osoba je v mapě osob
   „založit“). Bez nálezů, Hotovo.
5. `import-convert --dry-run` nemá co zapsat.

## Hotovo když

- [x] číselné řady mají původ záznamu; provisioner řad má `plan()`,
  plnič `numberSeries`
- [x] krok Příprava dokladů s oblastmi Číselné řady a Registrace DPH,
  registrace se správcem daně odkazem přes mapu osob
- [x] po skončení režimu převodu se řady nezdvojí
- [x] testy prochází, dokumentace, nápověda a hlavička tasku aktualizované
- [x] ověření na dev serveru (člověk)

## Výsledek implementace (2026-12-04)

Hotovo v šesti commitech podle kap. Kroky. Testy: unit sada a
`Integration\Imports` nad volným zdrojem dat `vlm9-y…`. Stránka Převod dat
nebyla otevřená v prohlížeči — krok a náhledy oblastí pokrývají jen
integrační testy stránky.

Odchylky od zadání:

- **`DsUpgradeCommand` se nemění** a `NumberSeriesProvisioner` nemá
  továrnu pro zdroj dat: konfiguraci, kterou plnič potřebuje, dává
  `StandardContext::configuration()`.
- **Detail číselné řady** dostal štítek a záložku původu
  (`detailExtensions` nad `docs_core_number_series`) — zadání ho
  nejmenovalo, ostatní tabulky s původem z převodu ho mají.
- **Fixtura** `tests/Fixtures/raw/converter*.sql` má u registrací DPH
  sloupec správce daně prázdný; testy správce daně si ho zapínají
  náhradou. Testovací konektor navíc blokuje vlastní firmu s kódem delším
  než 10 znaků — test „položka bez návrhu“ u Převzít úvodní nastavení už
  nemůže stát na registraci DPH.
- **Odemykání odzadu**: registrace DPH je v posledním kroku, takže hotová
  registrace drží zámky oblastí všech dřívějších kroků (Fiskální roky,
  Účty, Osoby…). Pravidlo se neměnilo, změnil se dosah; popisuje to
  nápověda a hlídá `AreaLocksTest`.

Otevřený bod mimo rozsah: po skončení režimu převodu založí
`AssetPostingSeriesProvisioner` řadu „Majetek“ a nastaví ji jako řadu
účetních dokladů majetku, i když ze zdroje přišla jiná
(`docs/import-converter.md` § 8).

## Výsledek ověření (2026-12-04)

Člověk na `54dw-o…` po privátním `connector-number-series.md`
(`ds-upgrade`, obnova map, Převést kroku Příprava dokladů); kontrola
čtením a cílenými testy, agregovaně, bez názvů.

- **Testy:** unit (`NumberSeriesProvisionerTest`, `NumberSeriesFillTest`,
  `StandardFillsTest`, `ConversionPlanTest`, `RecordLineageContractTest`,
  `NumberSeriesCodeBackfillTest`, `NumberSeriesDocumentTest`,
  `ImportConnectorsTest`) a integrační (`NumberSeriesAreaTest`,
  `VatRegistrationsAreaTest`, `TakeSetupFromSourceTest`, `AreaLocksTest`,
  `PlanStatusTest`, `ConversionPageTest`) nad `vlm9-y…` procházejí.
- **Číselné řady** „ze zdroje“: mapa 14 řad — 6 „založit“ (použité od
  1. 1. 2025), 8 „nepřevádět“ (návrh „nepoužito“, z toho 4 blokované řady
  typů bez protějšku). V cíli 6 řad s původem: faktury vydané (`invno`)
  a přijaté (`invni`) a 4 řady účetních dokladů (`cmnbkp-2`, `cmnbkp-5`,
  `cmnbkp-9`, `cmnbkp-X`); kód v čísle = kód řady ve zdroji, vzorec
  `%D%y%C%4`, `reset_scope` `fiscal_year`, stav V pořádku.
- **Registrace DPH** (v kroku Příprava dokladů, převedené a zamčené už
  z Úvodního nastavení): Převést doplnil správce daně — osobu s původem
  z mapy osob, V pořádku.
- **Plán převodu:** všech 14 oblastí zamčených, bez nálezů;
  `import-convert <kód> --dry-run` nemá v žádné oblasti co zapsat.
