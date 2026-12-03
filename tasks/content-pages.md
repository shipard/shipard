# Task: Stránky modulů skládané serverem a typ obsahu strom (#194)

**Stav:** částečně — kroky 1 (typ obsahu `tree`, U6), 2 (bod rozšíření `pages`: deklarace, cfgItem `core.pages`, položka `contentPage` v navigaci, `src/Core/Page/` s kontrolou kontraktu; U1, U2), 3 (endpointy `GET /_ui/pages/{id}` a `…/cards/{karta}` s izolací `PageRunner`, katalog `core.system.pageTexts`, fixturní modul `test.pages`; U3, U7), 4 (sdílený spouštěč akcí `components/actions/ActionHost.svelte` + `actionDispatch.js`, Viewer převedený beze změny chování, `open_page` v `navActions`, `navigationStore.navigateToPage()` a stavovém řádku; U5) a 5 (`components/page/ContentPage.svelte` + `PageCard.svelte` + `PageItemRow.svelte`, čistý stav `pageState.js`, `api/pages.js`, větev `contentPage` v `ContentArea`, `Card` s tónem `success` a tlumeným stavem, texty `page.*`; U4) hotové 2026-12-03; zbývá krok 6 (dokumentace). Komponenta je ověřená v headless prohlížeči nad odpovědí fixturní stránky; průchod naostro přijde s první skutečnou stránkou (`tasks/import-conversion-page.md`) — žádný modul stránku zatím nedeklaruje

**Issue:** #194 (D1–D6)

**Cíl:** Modul — i doplněk — dodá stránku jen třídou v PHP: jádro ji
zařadí do navigace, vystaví endpoint a nakreslí ji jednou obecnou
komponentou. Stránka má hlavičku, hlášky, akce a karty na plnou šířku
s položkami; obsah je ze sdílených typů obsahu detailu. Mezi sdílené typy
přibude **strom**.

První stránka nad tímto mechanismem je Převod dat
(`tasks/import-conversion-page.md`, #185 D95–D101) — tady vzniká jen
obecný mechanismus a testovací stránka ve fixtuře.

## Před implementací přečti

- issue #194 (D1–D6), #185 komentář „Stránka Převod dat — rozhodnutí
  D95–D101“ (k čemu to je)
- `docs/modules.md` kap. 5 (Pole `recordActions`, `overviewBlocks`,
  `statusItems` — vzory bodu rozšíření) a kap. 9 (doplňky: jádro o doplňku
  neví)
- `docs/overview.md` § 2, § 3, § 6 (stránka skládaná serverem, izolace
  bloků, karty)
- `docs/frontend.md` → Formát detail panelu (sdílené typy,
  `ContentBlock`), Akce detailu (`record_action`, `open_viewer`,
  `open_detail`), Stavový řádek
- `docs/viewer-tree.md` § 3.2, § 5 (`TreeRowsBuilder`, `ViewerTree.svelte`,
  `utils/viewerTree.js`)
- `docs/design-system.md` (Card, Notice, Badge, KebabMenu, typografické role)
- kód:
  - `src/Core/Module/ModuleUiExtensions.php`, `src/Core/Config/ConfigCompiler.php`
    (`OVERVIEW_BLOCKS_ITEM`), `ModuleDefinition`
  - `src/Core/RecordAction/RecordActions.php` (`forDetail()`)
  - `src/Core/Viewer/Detail/DetailContent.php`, `src/Core/Viewer/TreeRowsBuilder.php`
  - `src/Core/Overview/OverviewCollector.php` (izolace)
  - `src/Api/Controller/NavigationController.php` (panely s `navSection`),
    `src/Api/Router.php`, `src/Api/ReadOnlyPolicy.php`, `public/index.php`
    (`dispatchOverview`)
  - frontend: `components/layout/ContentArea.svelte`,
    `components/content/ContentBlock.svelte`,
    `components/viewer/Viewer.svelte` (`handleDetailAction`, větev
    `record_action`), `viewer/RecordActionDialog.svelte`,
    `viewer/recordActionRequest.js`, `viewer/ViewerTree.svelte`,
    `utils/viewerTree.js`, `stores/navigation.svelte.js`,
    `components/overview/CompanyOverview.svelte`, `components/ui/Card.svelte`

## Rozhodnutí k designu (potvrzená 2026-12-03, #194)

- **D1** — bod rozšíření `pages`: deklarace v `module.jsonc`, třída
  skládá stránku; jeden endpoint a jedna komponenta pro všechny stránky;
  vlastní typ položky navigace.
- **D2** — kontrakt: hlavička, akce stránky, hlášky, karty (název,
  podtitul, štítky, tón, tlumený stav, hlavní akce, menu, rozbalení)
  s položkami (název / odkaz, meta, štítky, akce, obsah); obsah jen ze
  sdílených typů.
- **D3** — tělo karty (položky a obsah) smí přijít líně, zvláštním voláním.
- **D4** — akce: `record_action`, `open_viewer`, `open_detail`, nově
  `open_page`; sdílený spouštěč s Viewerem; po akci nové načtení; stránka
  smí chtít obnovu po N sekundách.
- **D5** — izolace: výjimka třídy = záznam v logu a chybová hláška,
  zbytek se vykreslí.
- **D6** — sdílený typ obsahu `tree` (tvar stromu vieweru, jen pro čtení,
  lokální rozbalení, limit 5 000 řádků → hláška).

## Upřesnění pro implementaci

### U1 — Deklarace `pages`

```jsonc
"pages": [
    {
        "id": "conversion",
        "name": "Data conversion", "name:cs": "Převod dat", "name:en": "Data conversion",
        "icon": "cloud-download",
        "navSection": "imports", "navOrder": 5,
        "adminOnly": true,
        "class": "Shipard\\Module\\Imports\\Core\\Ui\\ConversionPage"
    }
]
```

- **Globální id** `<id modulu>.<id>` (jako `recordActions`). Povinné `id`
  (`/^[a-z][a-zA-Z0-9]*$/`), `class`, `navSection`; `navOrder` výchozí
  1000, `adminOnly` výchozí `false`. Chyby tvaru hlásí `ModuleDefinition`,
  duplicitu napříč moduly `ConfigCompiler`.
- **Kompilace** do rezervovaného cfgItemu (např. `core.pages`,
  `{globalId: {class, icon, navSection, navOrder, adminOnly, names}}`) —
  stránku tak vidí jen zdroj dat se zapnutým modulem.
- **Navigace:** `NavigationController` dá stránku do její sekce jako
  položku `{type: "contentPage", id: "page:<globalId>", pageId, label,
  icon}` — stejně jako panely s `navSection`, řazení podle `navOrder`.
  `adminOnly` stránku ne-správci nevypíše (bariéra je i v endpointu).
- Typ `page` v navigaci už znamená stránku Nastavení (`settingsPages`) —
  proto nový typ `contentPage`.

### U2 — Rozhraní a kontrakt (`src/Core/Page/`)

- `ContentPage` (rozhraní, bezparametrický konstruktor):
  - `build(PageContext $ctx): PageResult`
  - `cardBody(PageContext $ctx, string $cardId): ?PageCardBody` — `null`
    = karta neexistuje (404).
- `PageContext` (readonly): `db`, `config`, `language`, `tables`,
  `dsConfig`, uživatel (id, správce); pomocník `recordActions(string
  $table, array $record, int $recordId)` = popisy akcí záznamu přes
  `RecordActions::forDetail()` s uživatelem stránky (stránka si z nich
  vybere podle id); `texts(cfgItem)` jako u Přehledu firmy.
- Hodnotové objekty s `toArray()`:
  - `PageResult` — `title`, `subtitle?`, `badges[]`, `actions[]` (první =
    hlavní), `notices[]` (bloky `notice`), `cards[]`, `refreshSeconds?`
  - `PageCard` — `id`, `title`, `subtitle?`, `badges[]`, `tone`
    (`neutral` / `info` / `success` / `warning` / `danger`), `muted`,
    `open`, `action?` (hlavní), `actions[]` (menu), a buď tělo
    (`items`, `content`), nebo `lazy: true`
  - `PageCardBody` — `items[]`, `content?`
  - `PageItem` — `id`, `title`, `link?` (akce navigace), `meta?`,
    `badges[]`, `action?`, `actions[]`, `content?`
- **Kontrola kontraktu** před odesláním: obsah jen `SHARED_TYPES` (i ve
  vnořeném `composite` — stejná kontrola jako u `detailExtensions`),
  akce jen `record_action` / `open_viewer` / `open_detail` / `open_page`,
  štítky `{label, style}`. Porušení = výjimka → izolace (U3).

### U3 — Endpointy a izolace

| Endpoint | Odpověď |
|---|---|
| `GET /_ui/pages/{globalId}` | `PageResult` |
| `GET /_ui/pages/{globalId}/cards/{cardId}` | `PageCardBody` |

- 401 bez přihlášení, 403 `FORBIDDEN` u `adminOnly` pro ne-správce, 404
  neznámá stránka (i vypnutý modul) nebo karta.
- `ReadOnlyPolicy`: Allow — stránka jen čte; akce jdou přes endpoint akcí
  záznamu, který zdroj jen pro čtení hlídá sám.
- **Izolace (D5):** výjimka z `build()` → 200 s titulkem stránky
  z deklarace a hláškou `danger` „Stránku se nepodařilo sestavit“; výjimka
  z `cardBody()` → tělo s jedinou hláškou. Obojí přes `ErrorLogger`.
  Texty z katalogu jádra (`core.system.pageTexts` nebo stávající katalog
  sběru).

### U4 — Frontend: `ContentPage.svelte`

- `components/page/ContentPage.svelte` + `api/pages.js`; v `ContentArea`
  větev `activeItem.type === 'contentPage'`.
- **Hlavička** (`PageHeader`): titulek, podtitul, štítky; hlavní akce
  stránky jako tlačítko, ostatní v `KebabMenu`.
- **Hlášky** jako `Notice` (stejně jako blok `notice`).
- **Karty** na plnou šířku (`Card`): chevron rozbalení, název, podtitul,
  štítky, hlavní akce a menu v hlavičce; `muted` = tlumený vzhled bez
  akcí, `tone` = rámeček (jako sekce Přehledu firmy).
- **Položky** jako řádky karty: název (odkaz, je-li `link`), štítky, meta
  sekundárním textem, hlavní akce a menu vpravo, pod tím obsah přes
  `ContentBlock`. Na telefonu se řádek zalomí (název a štítky, meta, akce).
- **Líné tělo:** karta s `lazy` se po rozbalení načte
  (`GET …/cards/{id}`); karty s `open: true` se načtou hned po stránce.
  Chyba načtení = `Notice` v kartě s možností zkusit znovu.
- **Rozbalení** drží komponenta po kartách; po novém načtení stránky
  (akce, obnova) zůstává, co uživatel rozbalil nebo sbalil, a otevřená
  těla se načtou znovu. Výchozí stav dává `open`.
- **Obnova:** `refreshSeconds` → nové načtení stránky po N sekundách,
  dokud ho odpověď posílá; při odchodu ze stránky se zastaví.
- Obecné texty `page.*` v `i18n/cs.js` + `en.js`; texty stránky posílá
  server.

### U5 — Sdílený spouštěč akcí

- Obsluhu akcí z `Viewer.svelte` (větev `record_action` — dialog
  `RecordActionDialog`, potvrzení `ConfirmDialog`, `busyActionId`,
  `applyActionResult()`, chyby 409 / 404) vytáhnout do sdíleného modulu
  (např. `components/actions/ActionHost.svelte` + čisté funkce v
  `actions/`), který použije `Viewer` i `ContentPage`. Chování Vieweru se
  nemění.
- Navigace: `open_viewer` → `navigationStore.navigateToViewer()`,
  `open_detail` → `ViewerDetailModal`, **`open_page`** (nové) →
  `navigationStore` otevře položku `page:<globalId>`. `open_page` jde
  použít i v detailu a ve stavovém řádku.
- Po akci: stránka se načte znovu (Viewer: `refreshAfterAction()` jako
  dnes), stavový řádek se obnoví hned.

### U6 — Typ obsahu `tree` (D6)

```json
{"type": "tree",
 "columns": [{"id": "name", "label": "Účet", "tree": true}, {"id": "kind", "label": "Druh", "width": "8rem"}],
 "rows": [{"id": 6, "parent": null, "depth": 0, "childCount": 3, "cells": {"name": [{"text": "6"}, {"text": "Výnosy"}], "kind": "…"}}],
 "expandDepth": 1}
```

- **Backend:** pomocník `Core\Viewer\Detail\TreeContent` nad
  `TreeRowsBuilder` (dostane celý strom, předky nedotahuje): řádky,
  sloupec rodiče, komparátor sourozenců, sloupce a sestavení buněk →
  blok `tree`. Buňky ve tvaru buněk stromu vieweru (text nebo spany
  `{text, class?}` / `{text, badge}`).
- **Limit:** víc než 5 000 řádků → místo stromu blok `notice` (`warning`)
  s počtem; strom se neořezává (jako D25 #169).
- `tree` do `DetailContent::TYPES` i `SHARED_TYPES` — smí ho nést detail,
  rozšíření detailu, prvek formuláře `content` i stránka.
- **Frontend:** `ContentBlock` kreslí `tree` komponentou
  `content/ContentTree.svelte` nad `ViewerTree.svelte` jen pro čtení (bez
  výběru a akcí řádku). Rozbalení lokálně v komponentě (`Set`, nikdy
  měněný na místě), výchozí = uzly s dětmi a `depth < expandDepth`;
  tlačítka Rozbalit vše / Sbalit vše nad stromem; bez `localStorage`.
  Pomocník výchozího rozbalení do `utils/viewerTree.js` (čistá funkce
  s testem).
- `docs/frontend.md` — řádek tabulky typů obsahu.

### U7 — Testovací stránka ve fixtuře

Modul `tests/Fixtures/modules/test/pages` se stránkou, která má hlavičku,
hlášku, akci záznamu (fixturní `recordActions`), kartu s tělem, línou
kartu se stromem, tlumenou kartu a kartu, jejíž tělo vyhodí výjimku. Slouží
testům a ručnímu vyzkoušení komponenty.

## Mimo rozsah

- formulářová pole na stránce, grafy, dashboardové widgety
- převod Přehledu firmy na tento mechanismus
- stránka Převod dat (`tasks/import-conversion-page.md`)

## Kroky (commit strategie)

1. Typ obsahu `tree` — backend pomocník, kontrakt, `ContentTree.svelte`,
   testy (U6).
2. Bod rozšíření `pages`: deklarace, kompilace, navigace, rozhraní
   a hodnotové objekty, kontrola kontraktu (U1, U2) + unit testy.
3. Endpointy a izolace (U3) + fixturní stránka (U7) + testy.
4. Sdílený spouštěč akcí a `open_page` (U5) — refaktor Vieweru beze změny
   chování + testy.
5. `ContentPage.svelte`, `ContentArea`, i18n (U4).
6. Dokumentace (`docs/modules.md` kap. 5 Pole `pages`, `docs/frontend.md`
   — Stránka modulu a typ `tree`, případně `docs/design-system.md`),
   `python3 scripts/tasks-index.py`, stav tasku.

## Testy

- **Unit (PHP):** `ModuleDefinition` a `ConfigCompiler` (`pages`: tvar,
  duplicita, rezervovaný cfgItem), `NavigationController` (položka
  `contentPage` v sekci a pořadí, `adminOnly`, vypnutý modul), kontrola
  kontraktu (nepovolený typ obsahu i ve vnořeném `composite`, nepovolená
  akce), `TreeContent` (pořadí průchodu, `depth`, `childCount`, chybějící
  rodič = kořen, limit → hláška), `DetailContractTest` s typem `tree`.
- **Controller / integrační:** endpointy nad fixturní stránkou — 401 / 403
  / 404 / 200, líné tělo, izolace (`build()` i `cardBody()` s výjimkou),
  akce záznamu v kontraktu stránky mají popis i s dialogem.
- **Frontend (unit):** čisté funkce spouštěče akcí (výběr obsluhy podle
  `kind`, výsledek), výchozí rozbalení stromu (`expandDepth`), sloučení
  stavu rozbalení karet po novém načtení.

## Ověření na dev serveru

S první skutečnou stránkou (`tasks/import-conversion-page.md`) — člověk.
Tady stačí fixturní stránka v testech a ruční kontrola komponenty, pokud
ji jde na dev serveru zapnout.

## Hotovo když

- [x] modul deklaruje stránku v `pages`, je v navigaci své sekce, `adminOnly` platí
- [x] endpointy stránky a líného těla karty s izolací a kontrolou kontraktu
- [x] `ContentPage.svelte` kreslí hlavičku, hlášky, akce, karty a položky; líná těla a obnova
- [x] akce stránky a Vieweru jdou přes sdílený spouštěč; `open_page` funguje i v detailu a stavovém řádku
- [x] typ obsahu `tree` v detailu a formuláři (na stránce s krokem 5)
- [ ] testy prochází, dokumentace a hlavička tasku aktualizované
