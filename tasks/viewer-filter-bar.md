# Viewer — lišta přes seznam i detail a filtry seznamů

**Stav:** hotovo — 2026-12-18 (#213 D187–D201, U1–U14, 8 commitů vč. oprav po prokliku; odchylky viz Jak to dopadlo), ručně ověřeno ve Firefoxu a na telefonu 2026-12-18 včetně oprav, #213 uzavřené

## Kontext / Cíl

Filtry seznamů ve viewerech existují (`TableViewer::getFilters()` →
`meta.filters` → `ViewerFilters.svelte`) a používá je zhruba 25 viewerů.
Vykreslují se ale jako řádek polí pod hledáním v úzkém sloupci seznamu, kde
nad sebou leží záložky stavů, hledání, filtry a spodní záložky řad. Doklady
a Osoby nemají filtry žádné (kromě nesmyslného „Zdroje“ na dokladech),
chybí hlavně období.

**Cíl:** jedna lišta přes celou šířku vieweru nad seznamem i detailem
(stav, akce seznamu, hledání, filtry), filtry jako tlačítka s rozbalením,
společný výběr období z reportů a první vlna nových filtrů (doklady, Osoby).
Na úzkém vieweru a telefonu se filtry schovají do jednoho tlačítka.

**Mimo rozsah:**

- klíčová slova v hledání a hledání sbalené do ikony (D195, samostatné issue);
- panel filtrů s počty hodnot pro velké monitory (případně #210);
- pamatování filtrů (D193) — přepnutí vieweru dál vrací výchozí hodnoty;
- spodní záložky řad (`getBottomTabs()`) — beze změny;
- akce záznamu v detailu (Tisk, Odeslat, …) — beze změny (D189);
- filtry Úhrada, Měna, Středisko na dokladech (D201 — až po ověření dat).

## Návaznost

- **#213** — D187–D201 (tělo issue)
- **#212** — nastavitelná šířka seznamu (`PanelResizer`, `panelLayout`,
  úzký viewer); lišta je nad seznamem i detailem, táhlo zůstává pod ní
- **#133** D58 — úzký viewer s detailem v draweru
- **#156** D106–D112 — jedna výška ovládacích prvků, 16px písmo
- **#160** D121–D124 — zavírání vrstev
- Reporty: `reports/PeriodPicker.svelte`, `Core\Reports\FiscalRange`,
  `ReportParamValidator` (období reportů)

## Před implementací přečti

- `docs/frontend.md` § *Filtry vieweru* a § úzký viewer
- `docs/design-system.md` §8 *Viewer (seznam + detail)*, *Nastavitelné
  panely*, *Responzivita*, *Segmentový přepínač*, *Zavírání vrstev*; §10
  *Pevné rozměry*
- `docs/viewer-grid.md` (§4.1 horní lišta a drawer), `docs/viewer-tree.md`
  (dočasný pohled, Rozbalit / Sbalit)
- `frontend/src/components/viewer/Viewer.svelte` — `toolbarActions`,
  `handleToolbarAction`, publikování akcí do `MobileTopBar`
  (`setScreenSurface`), záložky stavů, hledání, `ViewerFilters`,
  `detailInDrawer`, měření těla vieweru
- `ViewerToolbar.svelte`, `ViewerFilters.svelte`, `ViewerDetailDrawer.svelte`,
  `utils/viewerFilters.js` (+ test)
- `reports/PeriodPicker.svelte`, `reports/ReportsPage.svelte` (odkud bere
  `fiscalYears`)
- `ui/Popover.svelte`, `ui/MenuItems.svelte`, `ui/SegmentedControl.svelte`,
  `ui/LookupInput.svelte`, `ui/Modal.svelte`
- `src/Core/Viewer/TableViewer.php` — `getFilters()`, `getToolbarActions()`,
  `getViewGroups()`; `UsesFiscalPeriods`, `FiscalYearFilter`
- `src/Core/Reports/FiscalPeriodProvider.php`, `DbFiscalPeriodProvider.php`,
  `FiscalRange.php`, `ReportParamValidator.php`
- `src/Api/Controller/ViewerController.php` — meta, rows, detail
- `docs/edit-forms.md` §22 *Lookup pole* (endpoint a `TableLookup`)

## Rozhodnutí (potvrzená v #213)

- ✓ **D187** Jedna lišta nad seznamem i detailem, seznam a detail začínají
  pod ní. Pořadí zleva: stav · Přidat · Otevřít · další akce seznamu ·
  oddělovač · hledání · tlačítka filtrů · „+ Filtr“.
- ✓ **D188** Stavy v rozbalovacím tlačítku, záložky nad seznamem zmizí.
  `fixedViewGroup` = tlačítko se neukáže.
- ✓ **D189** Akce záznamu zůstávají v řádku akcí nad detailem.
- ✓ **D190** Prohlížeč u filtru určí umístění: vlastní tlačítko / pod
  „+ Filtr“ / skrytý. Aktivní filtr je vždy vidět jako tlačítko s hodnotou.
- ✓ **D191** Období je vždy první tlačítko u viewerů s účetním datem;
  vlastní tlačítko nejvýš 3 filtry.
- ✓ **D192** Období = `PeriodPicker` z reportů rozšířený o „Vše“, podle
  fiskálního měsíce účetního data; výchozí Vše; vlastní rozsah od–do zatím ne;
  nahradí Fiskální rok + Měsíc v Účetním deníku.
- ✓ **D193** Filtry se nepamatují.
- ✓ **D194** „Zdroj“ na dokladech skrytý, funguje dál pro proklik.
- ✓ **D195** Klíčová slova a sbalitelné hledání později.
- ✓ **D196** Tlačítka lišty se výběrem řádku nemění; Otevřít vždy, bez
  výběru neaktivní.
- ✓ **D197** V liště jen akce seznamu; akce záznamu z horní lišty do řádku
  akcí detailu (Osoby — Z registru vždy; Došlá pošta — Zařadit do Spisovny,
  Znovu analyzovat do detailu).
- ✓ **D198** Stejná lišta u tabulky i stromu (strom včetně stavů
  a Rozbalit / Sbalit).
- ✓ **D199** Telefon: hledání + Filtr s počtem, filtry i stav v panelu
  zdola, Přidat v horním pruhu.
- ✓ **D200** Úzký viewer: filtry i stav do jednoho tlačítka Filtr
  s počtem; akce a hledání zůstávají.
- ✓ **D201** Nové filtry: doklady Období + Partner, Osoby Typ.

## Upřesnění v tasku (schválená 2026-12-18, komentář v #213)

- **U1 Kontrakt definice filtru.** K dnešním klíčům (`id`, `label`,
  `type`, `options`, `default`, `parentFilter`) přibude:
  - `placement`: `bar` (vlastní tlačítko) | `more` (pod „+ Filtr“) |
    `hidden` (jen z prokliku). **Výchozí `more`** — viewer tlačítko vědomě
    žádá.
  - typy `period` (U2) a `lookup` (U13); typ **`enum` zaniká** — převod
    na `select` (U14).
  - Pořadí tlačítek: filtr typu `period` vždy první, ostatní `bar` v pořadí
    definice. Víc než 3 `bar` (D191): frontend přebytek přesune pod
    „+ Filtr“ a ve vývojovém režimu vypíše `console.warn` s id vieweru;
    PHP test hlídá limit u viewerů, které jde postavit bez databáze.
- **U2 Filtr Období (D192).**
  - Typ `period`. Id určuje viewer; doklady, deník a saldokonto používají
    **`fiscal_year`** — hodnota `"<id roku>"` (celý rok) je shodná
    s dnešní, takže prokliky z Přehledu firmy, saldokonta, majetku
    a zakázek fungují beze změny.
  - Hodnota: `""` = Vše, `"<id roku>"` = celý rok, `"<id roku>:<od>-<do>"`
    = interval běžných fiskálních měsíců (pořadí v roce 1…N jako
    `monthFrom` / `monthTo` u reportů; měsíc je `od = do`).
  - Definice nese `fiscalYears: [{id, name, months}]` (nejnovější první),
    `granularities` (podmnožina `month`, `quarter`, `halfYear`, `year` —
    jako u reportů) a volitelně `default`.
  - **Celý rok = všechny měsíce roku včetně otevíracího období**
    (`fiscal_year = id`); **interval = `fiscal_month IN (…)`** jen běžných
    měsíců intervalu.
  - Backend: `Shipard\Core\Viewer\PeriodFilter` — `build()` (definice nad
    `FiscalPeriodProvider`), `parse()` (neplatná hodnota = filtr se
    ignoruje, nehází), `condition()` (SQL fragment nad dvojicí sloupců rok /
    měsíc). Rozklad intervalu na id měsíců sdílet s `ReportParamValidator`
    (vytáhnout společnou funkci), ne napsat podruhé.
    `FiscalPeriodProvider::regularYears()` vrací i `id` roku.
  - Frontend: `PeriodPicker` z reportů dostane prop `allowAll` (řádek „Vše“
    nad mřížkou) — jedna komponenta pro reporty i viewery. Převod hodnoty
    řetězec ↔ `{fiscalYear, monthFrom, monthTo}` je čistá funkce
    v `utils/viewerFilters.js`. Popisek tlačítka stejný jako u reportů
    („2026 / 4Q“, `formatPeriodLabel`).
- **U3 Kde Období.**
  | Viewer | Granularity | Výchozí |
  |---|---|---|
  | doklady (všechny dokladové viewery) | měsíc, čtvrtletí, rok | Vše |
  | Účetní deník (nahradí `fiscal_year` + `fiscal_month`) | měsíc, čtvrtletí, rok | aktuální rok (jako dnes) |
  | saldokonto — Případy, Pohyby | rok | aktuální rok (jako dnes) |
  | Prodejky (nahradí select `period` po měsících, id `period`) | měsíc, čtvrtletí, rok | Vše |

  Výchozí aktuální rok zůstává tam, kde je dnes — D192 „výchozí Vše“ platí
  pro nově zaváděné období. **Účty saldokonta Období nemají** (oprava
  2026-12-18): tabulka nemá sloupec roku, viewer filtruje jen Saldokonto.
- **U4 Tlačítko filtru.** Sdílená komponenta `ViewerFilterButton`: výška
  a rámeček ovládacího prvku (vzor spouštěče `PeriodPicker`, #156).
  - neaktivní: popisek + ▾ („Partner ▾“), popisek barvou textu;
  - aktivní: „Popisek: **hodnota** ▾“ — hodnota tučně, nad `14rem` ořez
    s „…“ (plná hodnota v `title`), pozadí `--shpd-color-primary-soft`;
  - `checkbox` = přepínací tlačítko bez šipky (`aria-pressed`), aktivní
    stejně podbarvené;
  - klik otevře `Popover` s ovládáním filtru (select jako seznam voleb
    `MenuItems`, text jako pole, lookup jako `LookupInput`, období jako
    mřížka) a dole odkazem „Zrušit filtr“ (vrátí prázdnou hodnotu — u filtru
    s výchozí hodnotou tedy Vše).
- **U5 „+ Filtr“.** Tlačítko s ikonou + a přerušovaným rámečkem. Otevře
  `Popover` (`25rem`) se všemi filtry `more` pod sebou (popisek nad polem,
  vzor formuláře) a dole „Zrušit všechny filtry“ (vrátí výchozí hodnoty
  všech filtrů). Aktivní filtr `more` nebo `hidden` se navíc ukáže v liště
  jako vlastní tlačítko za tlačítky `bar`, před „+ Filtr“. Filtr `hidden`
  v „+ Filtr“ není. Viewer bez filtrů `more` tlačítko nemá.
- **U6 Popisek aktivní hodnoty.** U `select` / `period` z definice.
  U `lookup` a u `hidden` filtrů bez `options` (vazba na majetek či
  zakázku v deníku, partner z prokliku) posílá odpověď `rows` klíč
  `filterLabels: {id: text}` pro aktivní filtry — z nové metody
  `TableViewer::filterValueLabels(array $active): array` (výchozí: label
  z `options`, jinak nic). Frontend dává přednost labelu, který zná
  z výběru, jinak `filterLabels`, jinak syrovou hodnotu.
- **U7 Tlačítko stavů (D188).** `ViewerViewGroupMenu`: tlačítko s názvem
  aktuální skupiny a ▾ (bez popisku „Stav:“), nabídka `MenuItems`
  v `Popover` — skupiny z `meta.viewGroups` + Vše. Jako první prvek lišty.
  Nekreslí se u `fixedViewGroup` ani u vieweru bez skupin.
- **U8 Akce lišty (D196, D197).**
  - `meta.toolbar` je **pevný seznam akcí seznamu**; `Viewer.svelte` ho
    výběrem řádku už nenahrazuje `detailToolbar`em (zaniká přepínání
    v `toolbarActions`). Pořadí z backendu (D187: Přidat, Otevřít, další).
  - `TableViewer::getToolbarActions(null)` vrací Přidat **a Otevřít**;
    Otevřít bez vybraného řádku kreslí frontend `disabled`.
  - Úpravy viewerů: `BankStatementsViewer`, `BankTransactionsViewer`,
    `TagRulesViewer`, `ImportsViewerBase` vrací `edit` vždy; `PersonsViewer`
    přidává Z registru vždy (oprava chyby z #213); `IncomingMessagesViewer`
    — Zařadit do Spisovny a Znovu analyzovat se stejnými podmínkami do
    `detail.actions` v `renderDetail()`; obsluha v `handleDetailAction`
    volá dnešní funkce (dialog profilů, `handleFileToRegistry`).
  - Beze změny zůstává `toolbar` odpovědi detailu — z něj dál čte hlavička
    draweru (`ViewerDetailDrawer`) a horní pruh telefonu v detailu.
  - Telefon, seznam: z `meta.toolbar` do horního pruhu jdou akce bez `edit`
    (na telefonu se záznam otevírá klepnutím).
- **U9 Lišta (D187, D198).** Nová komponenta `ViewerBar.svelte` nahradí
  `ViewerToolbar`, záložky stavů, řádek hledání a `ViewerFilters` ve
  sloupci seznamu. Leží nad tělem vieweru (`.shpd-viewer__body`), přes celou
  šířku; seznam začíná rovnou řádky.
  - Pořadí: stav (U7) · akce (U8) · oddělovač (jen když jsou akce) ·
    hledání · přepínač layoutu · u stromu Rozbalit / Sbalit · tlačítka
    filtrů (U4) · „+ Filtr“ (U5).
  - Hledání `flex: 0 1 16rem`, nejméně `10rem`.
  - Výška lišty = výška ovládacího prvku + odsazení; spacer z
    `ViewerToolbar` zaniká (lišta má vždy aspoň hledání).
  - Tabulka (deník, banka): lišta stejná; drawer s detailem zůstává pod ní.
- **U10 Úzká lišta (D200).** Kompaktní režim, když se plná lišta nevejde:
  - přirozená šířka plné lišty se měří z neviditelné kopie
    (`visibility: hidden; position: absolute`), přepnutí když je lišta užší;
    zpět až když je o `2rem` širší než přirozená šířka (proti kmitání);
  - kompaktní lišta: akce · hledání · přepínače layoutu / stromu · jedno
    tlačítko **Filtr** s počtem aktivních filtrů → `Popover` (`25rem`)
    s `ViewerFilterPanel`;
  - `ViewerFilterPanel` (sdílený s telefonem): stav jako segmentový
    přepínač (u víc než 4 skupin jako seznam voleb), všechny filtry kromě
    `hidden` pod sebou, aktivní `hidden` jako štítek s ×, dole „Zrušit
    všechny filtry“;
  - počet = filtry s neprázdnou hodnotou (i výchozí rok v deníku je
    aktivní filtr), stav se nepočítá.
- **U11 Telefon (D199).** Pod horním pruhem řádek hledání + čtvercové
  tlačítko Filtr s počtem (odznak). Pod ním aktivní filtry jako štítky
  s × (zrušení filtru), jen když nějaký je. Tlačítko otevře **`BottomSheet`**
  s `ViewerFilterPanel`; změny platí hned, tlačítko dole „Hotovo“ panel
  zavře. Nový sdílený prvek `ui/BottomSheet.svelte`: panel zdola přes celou
  šířku, nejvýš 85 % výšky, úchyt nahoře, ztmavené pozadí; vrstva jako
  `Modal` (nedočasná, Esc a klepnutí na pozadí zavře).
- **U12 Zdroj (D194).** `source_kind` na dokladech `placement: hidden`.
  Proklik z upozornění (`InvoicesToReviewCheck`) ho ukáže jako aktivní
  tlačítko „Zdroj: Periodická fakturace“.
- **U13 Nové filtry (D201).**
  - Doklady (`DocsHeadsViewer` a podtřídy): `fiscal_year` (`period`, `bar`,
    U3) a `partner` (`lookup` nad `base_persons_persons`, `bar`) — hodnota
    id osoby, podmínka na sloupec partnera hlavičky; `filterValueLabels`
    vrací jméno osoby.
  - Typ `lookup`: definice nese `lookup: {table, filter}` jako pole formuláře
    (§22); popover používá `LookupInput` a stejný endpoint.
  - Osoby: `person_type` (`select`, `bar`, volby z cfgItem
    `base.persons.personTypes`).
- **U14 Umístění stávajících filtrů.** (`bar` = vlastní tlačítko, jinak
  pod „+ Filtr“; pořadí v řádku je pořadí tlačítek)

  | Viewer | `bar` | `more` | `hidden` | Poznámka |
  |---|---|---|---|---|
  | Účetní deník | Období, Účet, Partner | Var. symbol, Jen chyby | `dim_asset`, `dim_workOrder` | Období nahradí rok + měsíc; vazby z majetku a zakázek dnes neviditelné → s labelem |
  | Bankovní transakce | Jen chyby zaúčtování | — | — | |
  | Saldokonto — Případy | Období, Partner, Po splatnosti | Var. symbol, Druh, Měna, Splatné do (dní), Včetně uzavřených | — | |
  | Saldokonto — Pohyby | Období, Partner, Jen otevřené | Var. symbol, Spec. symbol | — | |
  | Účty saldokonta | Saldokonto | — | — | bez Období — tabulka nemá sloupec roku (oprava 2026-12-18) |
  | Pravidla účtování | Syntetika, Účet | — | — | |
  | Majetek | Typ, Účetní skupina | — | — | |
  | Zakázky | Druh, Typ | — | — | |
  | Smlouvy (Budovy) | Druh, Typ smlouvy | — | — | |
  | Prodejky | Období, Stav | Registrace, Jednotka | — | Období nahradí select měsíců |
  | Úkoly | Řešitel, Mnou založené | — | — | |
  | Upozornění | Stav upozornění | — | — | `enum` → `select` |
  | Tiskové úlohy | Stav, Druh, Zařízení | — | — | |
  | Druhy dokladů | Typ dokladu | — | — | |
  | Kurzovní lístky | Typ lístku | — | — | `enum` → `select` |
  | Koeficienty odpočtu | Registrace DPH, Rok | — | — | `enum` → `select` |
  | Podání DPH | Druh přiznání, Druh podání, Rok | — | — | `enum` → `select` |
  | Období DPH | Druh přiznání, Registrace DPH, Rok | — | — | `enum` → `select` |
  | Klíče adres (hosting) | Druh, Vlastník | — | — | |
  | Spotřeba AI (hosting) | Zdroj dat, Jen chyby | — | — | |
  | Zdroje starého Shipardu | Systém | — | — | |
  | Importy — mapy | Zdroj | — | — | |
  | Importy — záznamy mapy | Mapa, Stav, Akce | Čeká, Chybí cíl, Použito v období, Přítomno | — | |
  | Importy — záznamy | Oblast, Stav, Skupina | Nález | — | |

  Var. symbol a Spec. symbol zůstávají jako filtry pod „+ Filtr“ —
  hledání je nepokrývá (schváleno s U14).

  Převod `enum` → `select`: volba „Vše“ (`all`, `0`) z `options` pryč —
  „Vše“ je prázdná hodnota selectu; `default` zůstává. U každého vieweru
  ověřit v `selectRows()`, že chybějící / prázdná hodnota znamená „vše“
  a výchozí hodnota se dnes uplatňuje stejně (dnes ji frontend neposílá,
  takže backend si ji doplňuje sám — po převodu ji pošle frontend a výsledek
  musí být stejný).

## 1. Backend — období, kontrakt filtrů a převody (U1–U3, U6, U12, U14)

- `Core\Viewer\PeriodFilter` (U2) + společný rozklad intervalu s
  `ReportParamValidator`; `FiscalPeriodProvider::regularYears()` s `id`.
- `TableViewer::filterValueLabels()` (U6); `ViewerController::rows` vrací
  `filterLabels`.
- Účetní deník: `fiscal_year` jako `period`, `fiscal_month` zaniká
  (`selectRows` čte interval z hodnoty `fiscal_year`); `dim_asset`,
  `dim_workOrder` jako `hidden` s labelem (název majetku / zakázky).
- Saldokonto (`AccbalViewerBase`): `fiscal_year` jako `period` jen
  s granularitou rok — hodnoty i dotazy beze změny.
- Prodejky: `period` jako `period`.
- `placement` podle U14 u všech viewerů; `enum` → `select` (U14);
  `source_kind` `hidden` (U12).
- `UsesFiscalPeriods::fiscalYearFilter()` a `FiscalYearFilter` nahradí
  `PeriodFilter` (nebo zůstanou jako tenký obal — žádná logika dvakrát).
- Testy (PHPUnit, úzký `--filter`):
  - `PeriodFilterTest`: definice (roky nejnovější první, `months` u kratšího
    roku), `parse` (prázdná, rok, interval, měsíc, nesmysl, cizí rok,
    `od > do`, mimo počet měsíců → ignoruje), `condition` (celý rok včetně
    otevíracího období, interval jen běžné měsíce);
  - deník: hodnota `"<id>"` dává stejné řádky jako dnešní `fiscal_year`,
    interval jako dnešní `fiscal_month`;
  - každý převedený `enum` viewer: bez filtru a s výchozí hodnotou stejný
    výsledek jako dnes;
  - limit tří `bar` (U1) u viewerů z U14, které jde postavit bez DB.

## 2. Akce lišty nezávislé na výběru (U8)

- `TableViewer::getToolbarActions()` a viewery z U8; `IncomingMessagesViewer`
  akce do `detail.actions`; `Viewer.svelte` bez přepínání `toolbarActions`,
  `handleDetailAction` pro `reanalyze` a `fileToRegistry`.
- Testy: base vrací `create` + `edit` bez výběru; Osoby `import_from_registry`
  s výběrem i bez; Došlá pošta — akce v `detail.actions` za stejných
  podmínek jako dnes v toolbaru (stav analýzy, Archiv / Koš).

## 3. Lišta vieweru (U4, U5, U7, U9)

- `ViewerBar.svelte`, `ViewerFilterButton.svelte`,
  `ViewerViewGroupMenu.svelte`; `PeriodPicker` s `allowAll` (U2).
- `Viewer.svelte`: lišta nad tělem, ze sloupce seznamu pryč záložky stavů,
  hledání a `ViewerFilters`; `ViewerToolbar.svelte` a `ViewerFilters.svelte`
  zaniknou (nebo se z nich stane `ViewerFilterButton` — žádný mrtvý kód).
- `utils/viewerFilters.js`: rozdělení podle `placement` a limit (U1),
  aktivní filtry a jejich počet (U10), převod hodnoty období (U2),
  `initialFilterValues` pro nové typy; `supportedFilters` bez `enum`.
- i18n `cs` / `en`: „Filtr“, „Zrušit filtr“, „Zrušit všechny filtry“,
  „Vše“ v období, „Hotovo“, `aria-label` tlačítek; `npm run check:i18n`.
- Testy `tests/Unit/viewerFilters.test.mjs`: placement a přebytek nad 3,
  `period` vždy první, aktivní `more` / `hidden` v liště, počet aktivních,
  převod období oběma směry včetně neplatných hodnot, pending z prokliku
  přebíjí výchozí i prázdnou hodnotou (`fiscal_year: ''` z majetku = Vše).

## 4. Úzká lišta a telefon (U10, U11)

- `ViewerFilterPanel.svelte`, `ui/BottomSheet.svelte`; měření přirozené
  šířky lišty (U10) — čistá funkce rozhodnutí s hysterezí v
  `utils/viewerBarLayout.js` + test.
- Telefon: řádek hledání a Filtr, štítky aktivních filtrů, `BottomSheet`;
  horní pruh beze změny kromě U8.

## 5. Nové filtry (U13)

- Doklady: Období a Partner; Osoby: Typ.
- Testy: doklady — období (rok, čtvrtletí, měsíc, Vše), partner, skrytý
  zdroj z prokliku; Osoby — typ.

## 6. Dokumentace a kontroly

- `docs/design-system.md` §8 *Viewer (seznam + detail)*: lišta (D187,
  D188, D196–D198); nová podsekce **Lišta vieweru a filtry** — umístění
  a pravidla (D190, D191, U1), tlačítko filtru (U4), „+ Filtr“ (U5), úzká
  lišta (U10), telefon (U11); *Zavírání vrstev*: `BottomSheet`; §14
  *Soubory*.
- `docs/frontend.md` § *Filtry vieweru* přepsat (kontrakt U1, typy
  `period` a `lookup`, `filterLabels`, zánik `enum`), § úzký viewer a
  mobilní horní pruh (U8).
- `docs/viewer-grid.md` §4.1 a `docs/viewer-tree.md`: horní lišta, hledání
  a Rozbalit / Sbalit v liště.
- `docs/accounting.md` (deník) a `docs/accbal.md` — filtr období, pokud
  ho popisují.
- `help/`: v `help/zaciname.md` (nebo stránce o práci se seznamy, pokud
  vznikne) krátce lišta, filtry, období; `python3 scripts/help-index.py
  --check`.
- `npm test`, `npm run check:i18n`, `npm run build`,
  `python3 scripts/check-css-tokens.py`, `python3 scripts/check-css-units.py`,
  `python3 scripts/tasks-index.py`.

## Commity

1. `feat(viewer): filtr období a umístění filtrů (#213, D190–D194, U1–U3, U6, U12, U14)`
2. `feat(viewer): akce lišty nezávislé na výběru řádku (#213, D196, D197, U8)`
3. `feat(frontend): lišta vieweru přes seznam i detail (#213, D187–D191, D198, U4–U9)`
4. `feat(frontend): úzká lišta a filtry na telefonu (#213, D199, D200, U10, U11)`
5. `feat(docs-core): filtry Období, Partner a Typ osoby (#213, D201, U13)`
6. `docs: lišta vieweru a filtry (#213)` + `**Stav:**`

## Ověření

Ručně (Firefox, Chrome; telefon), zdroj dat `free` s demo sadou:

1. Přijaté faktury: lišta nad seznamem i detailem, seznam začíná řádky,
   seznam a detail zarovnané; táhlo šířky seznamu funguje pod lištou.
2. Výběr řádku: tlačítka lišty se nehýbou, Otevřít se zaktivní.
3. Stav: tlačítko „Aktivní ▾“ přepne Archív / Koš / Vše; Saldokonto se
   skupinami; viewer s pevnou skupinou z postranního panelu tlačítko nemá.
4. Období na dokladech: Vše, rok, čtvrtletí, měsíc; popisek jako u reportů;
   doklad s účetním datem v jiném měsíci se správně objeví / zmizí;
   „Zrušit filtr“.
5. Partner na dokladech: výběr osoby, popisek se jménem, zrušení.
6. Osoby: Typ fyzická / právnická; Z registru je vidět s vybraným řádkem
   i bez něj.
7. Účetní deník: Období s výchozím aktuálním rokem, interval měsíců;
   proklik z majetku a zakázky ukáže aktivní tlačítko s názvem majetku /
   zakázky a jde zrušit; proklik z Přehledu firmy (pokladna) má správný rok.
8. Upozornění na faktury z periodické fakturace → doklady s tlačítkem
   „Zdroj: …“; ve „+ Filtr“ Zdroj není.
9. Saldokonto Případy: tři tlačítka, zbytek ve „+ Filtr“; aktivní filtr
   z „+ Filtr“ se ukáže v liště; „Zrušit všechny filtry“ vrátí aktuální rok.
10. Převedené `enum` viewery (Upozornění, Kurzovní lístky, Koeficienty,
    Podání DPH, Období DPH): po otevření stejný seznam jako dnes, filtr jde
    změnit.
11. Došlá pošta: Zařadit do Spisovny a Znovu analyzovat v detailu se
    stejnými podmínkami jako dřív; v draweru i na telefonu.
12. Úzký viewer (zúžení okna, wild shell se dvěma taby): kompaktní lišta
    s jedním tlačítkem Filtr a počtem; při rozšíření zpět bez kmitání.
13. Telefon: hledání + Filtr, štítky aktivních filtrů, panel zdola se
    stavem a filtry, Hotovo; Přidat v horním pruhu, Otevřít ne.
14. Tabulka (deník, banka) a strom (Místa — stav Archív, Rozbalit / Sbalit
    v liště).
15. Tmavý vzhled: tlačítka filtrů, aktivní stav, popovery, panel zdola.

## Hotovo když

- [x] Lišta přes seznam i detail ve všech viewerech včetně tabulky a stromu
      (D187, D198, U9)
- [x] Stav v rozbalovacím tlačítku (D188, U7)
- [x] Akce lišty nezávislé na výběru, Otevřít neaktivní bez výběru,
      Z registru vždy, akce pošty v detailu (D196, D197, U8)
- [x] Filtry jako tlačítka s umístěním a limitem, „+ Filtr“, aktivní filtr
      vždy vidět (D190, D191, U1, U4–U6)
- [x] Období z reportů s „Vše“ v dokladech, deníku, saldokontu a prodejkách
      (D192, U2, U3)
- [x] Zdroj skrytý a funkční z prokliku (D194, U12)
- [x] `enum` převedený, chování viewerů beze změny (U14)
- [x] Úzká lišta a telefon (D199, D200, U10, U11)
- [x] Nové filtry doklady a Osoby (D201, U13)
- [x] Testy z kroků 1–5, `npm test`, `check:i18n`, `build`, kontroly CSS
      zelené
- [x] Dokumentace (krok 6)
- [x] Ruční ověření 1–15 (Firefox a telefon 2026-12-18, výsledek níže) — předtím v Chromiu (Playwright, ukázkový zdroj dat)
      prošly body 1–7, 9, 11–13 a 15, u bodu 10 jen otevření a lišta
      (Upozornění a Kurzovní lístky jsou v sadě prázdné — shodu seznamu
      hlídají testy) a lišta stromu bez dat; zbývá Firefox, skutečný
      telefon (šířka 390 px ověřená jen v Chromiu), wild shell se dvěma
      taby, strom Míst s daty (14) a upozornění periodické fakturace (8)

## Jak to dopadlo (2026-12-18)

Commity na `stable`: kroky 1–6 podle seznamu výše a mezi kroky 5 a 6
oprava umístění filtru Typ u zakázek a smluv (U14), kterou krok 1 minul.

Odchylky od zadání a vědomé změny chování:

- **Účty saldokonta nemají Období** — tabulka nemá sloupec roku (U3 a U14
  opravené výše).
- **Dimenze deníku majetek a zakázka** byly podle U14 skryté filtry —
  omyl tasku, dřív to byla běžná textová pole. Po prokliku 2026-12-18
  vrácené pod „+ Filtr“ jako středisko (proklik z karty dál s hodnotou
  `#id` a názvem v tlačítku).
- **Prodejky evidence tržeb** nemají sloupce roku a měsíce — viewer si
  z výběru období dohledá rozsah dat sám.
- `PeriodFilter::condition()` je metoda `PeriodSelection`, kterou vrací
  `parse()`; výběr období je rozdělený na mřížku `PeriodGrid` a spouštěč
  `PeriodPicker` (bublina v bublině by zavřela rodiče).
- `Popover` má novou šířku `content` — používá ji i výběr období reportů
  (mřížka se do `22,5rem` nevešla).
- **Upozornění:** požadavek bez filtru stavu vrací vše; výchozí
  „otevřená“ je výchozí hodnota filtru. Filtry dříve typu `enum` frontend
  nekreslil — teď jsou vidět.
- **Hlavička draweru** úzkého vieweru nese jen Otevřít a akce, které
  lišta seznamu nemá (ne Přidat a další akce seznamu podruhé).
- **„Zrušit všechny filtry“** vrací výchozí hodnoty a nabízí se, jen když
  se od nich hodnoty liší. Stav má v panelu filtrů nad čtyři skupiny
  podobu výběru místo segmentů.
- **Telefon:** v řádku hledání zůstává i přepínač layoutu a Rozbalit /
  Sbalit stromu; `BottomSheet` je vrstva druhu `modal`.
- **Text „Období“** je jednou ve sdíleném katalogu `core.system`
  (`sharedText('period')`) — klíče `period` v katalozích účetnictví
  a saldokonta zanikly, zdroje dat potřebují `ds-upgrade`.
- **Nápověda:** vznikla stránka `help/seznamy.md`; `help/co-dnes-nejde.md`
  říká, že filtry Majetek, Zakázka a Zdroj jdou nastavit jen odkazem a že
  se filtry nepamatují.

## Ověřeno ručně (2026-12-18)

Firefox a telefon, ukázkový zdroj dat a zdroje dat `free` se stromem Míst
a periodickou fakturací:

- body 1, 2, 4–15 v pořádku — mimo jiné stav u tabulky bankovních
  transakcí, úzká lišta, wild shell se dvěma taby, strom Míst (stav,
  Rozbalit / Sbalit, hledání rozbalí strom, přepnutí na seznam), Zdroj
  z upozornění periodické fakturace (bez upozornění filtr není), akce
  Došlé pošty v detailu i na telefonu, tmavý vzhled;
- bod 3 (Osoby): Z registru i Otevřít vidět vždy; u Typu osoby přání dát
  „Neurčeno“ nakonec (vzniká jen importem) — opraveno;
- dimenze deníku majetek a zakázka vrácené pod „+ Filtr“ (viz Jak to
  dopadlo) — opraveno;
- obě opravy proklikané 2026-12-18: Majetek a Zakázka pod „+ Filtr“
  v deníku fungují, Typ osoby má pořadí Fyzická osoba, Firma, Neurčeno.

## Pasti

- **Prokliky s `fiscal_year`.** Přehled firmy (pokladna, saldokonto)
  posílá id roku, majetek a zakázky `fiscal_year: ''` (= Vše, přebíjí
  výchozí rok). Formát hodnoty období proto začíná id roku; prázdná pending
  hodnota musí dál výchozí hodnotu přebít (`initialFilterValues`).
- **Otevírací období.** Celý rok zahrnuje i otevírací období (počáteční
  stavy), interval ne — stejně jako `FiscalRange` u reportů. Deník s celým
  rokem musí dát stejné řádky jako dnešní `fiscal_year`.
- **Kratší fiskální rok.** Měsíce a čtvrtletí podle `months` roku, ne 12.
- **Filtry z prokliku bez definice byly dosud neviditelné** (`dim_asset`,
  `dim_workOrder` v deníku) — každý filtr, který nějaký proklik posílá,
  musí mít definici (aspoň `hidden` s labelem), jinak zůstane neviditelný
  a nejde zrušit. Projít všechny `open_viewer` s `filters`
  (`grep "'filters'"` v `modules/`).
- **`enum` s výchozí hodnotou** si dnes backend doplňuje sám, protože ji
  frontend neposílal. Po převodu ji frontend pošle; „Vše“ je prázdná
  hodnota, ne `all` / `0`. Ověřit u každého vieweru, že prázdná hodnota
  opravdu znamená všechno (u Upozornění dnes chybějící = `open`).
- **Mobilní horní pruh** dnes filtruje `create` z akcí detailu; po U8
  musí ze seznamu filtrovat `edit`.
- **Drawer** (tabulka, strom, úzký viewer) má vlastní hlavičku s akcemi
  z `toolbar` detailu — lišta nad ním zůstává v kontextu seznamu, akce se
  nesmí zdvojit v jednom místě.
- **Měření lišty bez zpětné vazby** — neměřit samotnou lištu v kompaktním
  režimu (její šířka závisí na režimu); měřit neviditelnou plnou kopii
  a kontejner, s hysterezí.
- **Popover uvnitř lišty** — lišta nesmí mít `overflow: hidden`, jinak se
  popovery ořežou (Popover se kreslí do těla stránky, ale ověřit).
- **Strom v dočasném pohledu** (`isTemporaryView`) bere v úvahu aktivní
  filtry — nové typy hodnot (období, lookup) do něj musí vstupovat stejně.
- **Výchozí hodnoty se nepamatují** (D193) — žádný localStorage pro
  filtry.
- **Telefon a `BottomSheet`** — při otevřeném panelu neposouvat stránku
  pod ním; po zavření vrátit fokus na tlačítko Filtr.
- **Lookup endpoint** je pro formuláře — ověřit, že ho smí volat viewer
  bez otevřeného formuláře (oprávnění čtení tabulky).
