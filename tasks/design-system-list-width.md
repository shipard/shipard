# Design system — nastavitelná šířka seznamu vieweru

**Stav:** hotovo — 2026-12-17 (#212 D180–D186, U1–U7, 3 commity; odchylky viz Odchylky), ručně ověřeno ve Firefoxu a Chromu 2026-12-17 (body 1–9), #212 uzavřené

## Kontext / Cíl

Seznam vieweru má pevnou šířku `25rem` (`.shpd-viewer__list-panel`
ve `Viewer.svelte`). Na širokém monitoru se texty v řádcích zbytečně
ořezávají, na notebooku by se naopak hodilo víc místa pro detail.

**Cíl:** šířku seznamu si každý nastaví sám tažením svislé hrany mezi
seznamem a detailem. Šířka se pamatuje pro dané zařízení a zdroj dat
a platí pro všechny viewery. Táhlo a ukládání šířky jsou sdílený prvek,
který později převezme sidebar.

**Mimo rozsah:**

- sidebar — šířka, změna sbalování, zapamatování sbaleného stavu
  (samostatná issue, převezme prvek z kroku 2);
- připínání položek v sidebaru;
- automatická šířka seznamu podle okna (D182) a ostatní nápady pro velké
  monitory (#210);
- tabulka (`grid`) a strom (`tree`) — detail je v draweru a seznam přes
  celou šířku, táhlo tam není;
- telefon (pod `48rem`) — beze změny;
- jiné rozvržení seznam + detail mimo `Viewer.svelte` (seznam konverzací
  v chatu apod.).

## Návaznost

- **#212** — D180–D186 (tělo issue)
- **#210** bod 2 — přesunuto do #212
- **#133** D58 — úzký viewer (`VIEWER_SPLIT_MIN`, detail v draweru),
  D42 breakpoint shellu, D46/D47 rozměry v rem a kontrola konstant
- **#202** D162 — široký detail s náhledem přílohy (`DETAIL_SPLIT_MIN`)
- `tasks/design-system-iframe-layers.md` — klepnutí do vloženého
  dokumentu (PDF) a vrstvy; táhlo jde přes PDF v detailu

## Před implementací přečti

- `docs/design-system.md` §8 *Viewer (seznam + detail)*, §8
  *Responzivita* (tabulka režimů vieweru, práh `55rem`), §10 *Pevné
  rozměry a layout tokeny*, §10 *Kontrola v pre-commitu*, §12 *Široký
  detail s náhledem přílohy*
- `docs/frontend.md` → úzký viewer, `VIEWER_SPLIT_MIN`
- `docs/viewer-grid.md` (zmínka prahu)
- `frontend/src/components/viewer/Viewer.svelte` — *Úzký viewer (#133
  D58)*, měření `.shpd-viewer__body` přes `ResizeObserver`,
  `detailInDrawer`, `--shpd-viewer-width` pro drawer, CSS
  `.shpd-viewer__list-panel`
- `frontend/src/stores/layout.svelte.js`, `frontend/src/utils/viewerSplit.js`
  a `tests/Unit/viewerSplit.test.mjs`
- `frontend/src/utils/viewerLayout.js` (vzor klíče localStorage podle
  zdroje dat), `utils/storedFlag.js` (nedostupné úložiště)
- `frontend/src/components/viewer/ViewerDetail.svelte` (měření šířky
  detailu, `DETAIL_SPLIT_MIN`)
- `scripts/check-css-units.py` (`LAYOUT_STORE_CONSTANTS`)

## Rozhodnutí (potvrzená v #212)

- ✓ **D180** Šířka se pamatuje v localStorage pro dané zařízení a zdroj
  dat (vzor `viewerLayout.js`). Na server ne, ne zvlášť pro uživatele.
- ✓ **D181** Jedna společná šířka pro všechny viewery.
- ✓ **D182** Výchozí šířka zůstává `25rem`, mění se jen tažením.
- ✓ **D183** Nejmenší šířka `20rem`. Největší taková, aby detailu zůstalo
  aspoň `30rem`, a nejvýš polovina vieweru.
- ✓ **D184** Při zúžení okna se uložená šířka nepřepisuje, jen se při
  kreslení ořízne. Práh úzkého vieweru se počítá ze šířky seznamu.
  Dřívější vypnutí náhledu přílohy širším seznamem se nechává na
  uživateli — maximum se kvůli němu neomezuje.
- ✓ **D185** Táhlo na hraně mezi seznamem a detailem (zvýraznění, kurzor
  ↔), dvojklik vrátí výchozí šířku, klávesnice (Tab, šipky). Ukládá se
  po puštění. Ne na telefonu, ne u tabulky a stromu.
- ✓ **D186** Táhlo a ukládání šířky jsou sdílený prvek s pravidlem
  v `docs/design-system.md`.

## Upřesnění v tasku (schválená 2026-12-17, komentář v #212)

- **U1 Šířka v užším vieweru a práh draweru (D183, D184).** Vstupem je
  změřená šířka těla vieweru (`.shpd-viewer__body`, jako dnes) a uložená
  šířka. Všechno v rem, přepočet z písma kořene při každém měření.
  - **Strop:** `min(viewer − 30rem, viewer / 2)`.
  - **Podlaha při ořezu:** `min(uložená, 25rem)`. Zúžením okna se široký
    seznam zmenšuje nejvýš na výchozích `25rem`, ne až na `20rem`. Kdo si
    sám nastavil užší seznam, má podlahu svou šířku.
  - **Kreslená šířka** = `max(podlaha, min(uložená, strop))`.
  - **Úzký viewer** (detail v draweru), když je viewer užší než
    `podlaha + 30rem`.
  - Důsledek: kdo šířku nezměnil, má práh přesně jako dnes (`55rem`). Kdo
    má seznam `20rem`, přijde drawer až pod `50rem`. Kdo má seznam
    `40rem`, má od vieweru `80rem` seznam celý, mezi `55rem` a `80rem`
    se seznam zužuje a pod `55rem` je drawer.
  - Příklad (sidebar shell, písmo 16 px): okno 1920 px, viewer asi
    1630 px (~`102rem`), strop asi `51rem` (polovina). Okno 1440 px,
    viewer asi 1150 px (~`72rem`), strop asi `36rem`.
- **U2 Konstanty místo `VIEWER_SPLIT_MIN`.** Ve `stores/layout.svelte.js`
  nahradí `VIEWER_SPLIT_MIN = '55rem'` tři konstanty:
  `VIEWER_LIST_WIDTH = '25rem'` (výchozí šířka, D182),
  `VIEWER_LIST_MIN_WIDTH = '20rem'` (D183) a
  `VIEWER_DETAIL_MIN_WIDTH = '30rem'` (nejužší detail vedle seznamu, D58).
  Práh draweru z nich počítá čistá funkce (U1), samostatná konstanta
  `55rem` zanikne, aby nebyly dva zdroje pravdy. `check-css-units.py`
  hlídá nové tři hodnoty místo `VIEWER_SPLIT_MIN` (rozhodnutí `#212
  D182`, `D183`, `D58`). CSS `width: 25rem` v `.shpd-viewer__list-panel`
  nahradí inline šířka z U1.
- **U3 Uložení.** Klíč `shpd_viewer_list_width`, v dev s příponou
  `:{dsId}` (vzor `viewerLayout.js`). Hodnota je šířka v rem jako číslo,
  zaokrouhlená na dvě desetinná místa. Ukládá se jen to, co uživatel sám
  nastavil (puštění táhla, klávesa) — ořez U1 se nikdy nezapisuje.
  Výchozí šířka = **žádný klíč**: dvojklik klíč smaže, takže případná
  budoucí změna výchozí šířky platí pro každého, kdo šířku neměnil.
  Neplatná hodnota (nečíslo, ≤ 0) = jako žádný klíč. Hodnota pod `20rem`
  se zvedne na `20rem`; nad stropem se neořezává při čtení, jen při
  kreslení. Nedostupné úložiště = šířka platí jen pro sezení (vzor
  `storedFlag.js`).
- **U4 Sdílená hodnota mezi viewery (D181).** Šířka žije v malém storu
  s runami (`stores/viewerListWidth.svelte.js`): načte ji jednou, drží ji
  jako `$state` a zapisuje přes pomocné funkce z U6. Všechny právě
  vykreslené viewery (taby wild shellu, viewer v Nastavení) se změně
  přizpůsobí hned, ne až po novém otevření.
- **U5 Vzhled táhla (D185).** Žádná ikona ani úchyt. Hrana zůstává
  dnešní 1px čára (`border-right` seznamu). Táhlo je neviditelná plocha
  široká `0.5rem`, vycentrovaná na čáře. Při najetí, tažení a fokusu se
  čára zvýrazní na 2 px barvou `--shpd-color-primary`, kurzor
  `col-resize`. Fokus z klávesnice má navíc obvyklý fokusový obrys podle
  §8. Nápověda (`title`) z katalogu: „Šířka seznamu — táhněte myší,
  dvojklik vrátí výchozí“ / „List width — drag to resize, double-click to
  reset“.
- **U6 Ovládání (D185).**
  - Myš, pero i dotyk na tabletu přes pointer události
    s `setPointerCapture`. Šířka se při tažení mění živě (nejvýš jednou
    za snímek), uloží se po puštění. **Esc během tažení** vrátí šířku
    před tažením a nic neuloží.
  - Dvojklik: výchozí šířka a smazání klíče (U3).
  - Klávesnice na táhle: ← / → o `1rem`, se Shiftem o `5rem`, Home =
    nejmenší, End = největší (strop U1). Uloží se hned.
  - Přístupnost: `role="separator"`, `aria-orientation="vertical"`,
    `aria-valuenow` / `-valuemin` / `-valuemax` v rem (celá čísla),
    `aria-label` „Šířka seznamu“ / „List width“, `aria-controls` na
    panel seznamu, `tabindex="0"`.
- **U7 Sdílený prvek (D186).**
  - `components/ui/PanelResizer.svelte` — jen táhlo a ovládání. Propy:
    `width`, `min`, `max`, `defaultWidth` (vše v rem jako čísla), `label`,
    `title`, `controls` (id panelu), `onInput(width)` (živě při tažení),
    `onCommit(width | null)` (puštění, klávesa; `null` = výchozí). Panel
    sám nekreslí ani neměří — šířku drží rodič. Strana panelu je zatím
    jen vlevo od táhla (seznam, později sidebar).
  - `utils/panelWidth.js` — čisté funkce bez run: ořez a práh z U1
    (`panelLayout(stored, container, limits)` → `{ width, narrow }`),
    krok klávesnice, převod px ↔ rem (`remToPx` z `viewerSplit.js`
    přesunout nebo znovu použít, ne kopírovat).
  - `utils/storedPanelWidth.js` — čtení a zápis šířky pod daným klíčem
    s příponou zdroje dat a validací z U3. Sidebar pak dostane jen vlastní
    klíč a meze.

## 1. Čisté funkce, úložiště a konstanty (U1–U3, U7)

- `stores/layout.svelte.js`: konstanty z U2 s komentářem (původ D58,
  D182, D183), `VIEWER_SPLIT_MIN` pryč. Opravit všechny importy.
- `utils/panelWidth.js` a `utils/storedPanelWidth.js` podle U7.
- `utils/viewerSplit.js`: `isNarrowViewer()` buď zanikne (nahradí ho
  `panelLayout`), nebo zůstane jako tenký obal — žádná logika prahu
  dvakrát.
- `scripts/check-css-units.py`: tři nové konstanty v
  `LAYOUT_STORE_CONSTANTS` místo `VIEWER_SPLIT_MIN`, upravit docstring
  a chybovou hlášku.
- Testy `tests/Unit/panelWidth.test.mjs`, `storedPanelWidth.test.mjs`,
  úprava `viewerSplit.test.mjs`:
  - bez uložené šířky je práh přesně `55rem` (viewer `55rem` úzký není,
    o pixel užší ano) a seznam `25rem`;
  - uložená `20rem` → práh `50rem`;
  - uložená `40rem`: viewer `100rem` → `40rem`; viewer `70rem` → `35rem`
    (polovina); viewer `58rem` → `28rem` (detail `30rem`); viewer `55rem`
    → `25rem`, ne úzký; viewer `54rem` → úzký;
  - strop nikdy nedá detailu méně než `30rem`, dokud viewer není úzký;
  - jiná velikost písma kořene (20 px) dává stejné výsledky v rem;
  - úložiště: klíč s příponou zdroje dat, neplatné hodnoty → `null`,
    pod minimem → minimum, `null` maže klíč, nedostupné úložiště nehází.

## 2. Táhlo a viewer (U4–U7)

- `stores/viewerListWidth.svelte.js` podle U4.
- `components/ui/PanelResizer.svelte` podle U5–U7.
- `Viewer.svelte`:
  - měření těla vieweru zůstává (měří se **tělo**, ne seznam — U1);
    z šířky těla a uložené šířky spočítá `panelLayout` kreslenou šířku
    a `isNarrow`;
  - seznam dostane inline šířku v rem, táhlo se kreslí jen když
    `!detailInDrawer && !layoutStore.isMobile`;
  - během tažení se kreslí živá šířka (`onInput`), po `onCommit` se
    zapíše do storu.
- i18n `cs` / `en`: `viewer.listWidth.label`, `viewer.listWidth.title`
  (texty U5, U6); `npm run check:i18n`.

## 3. Dokumentace a kontroly

- `docs/design-system.md`:
  - §8 *Viewer (seznam + detail)*: nastavitelná šířka (D180–D185);
  - §8 nová podsekce **Nastavitelné panely** (D186): kdy panel smí mít
    táhlo, vzhled a ovládání (U5, U6), ukládání (U3), ořez a podlaha
    (U1), sdílený prvek (U7);
  - §8 *Responzivita*: tabulka režimů — práh úzkého vieweru je
    `min(seznam, 25rem) + 30rem`, výchozí `55rem` (U1, U2);
  - §10: konstanty v kontrole pre-commitu (U2); §14 *Soubory*: nové
    soubory.
- `docs/frontend.md`, `docs/viewer-grid.md`, `CLAUDE.md`: zmínky
  `VIEWER_SPLIT_MIN` / `55rem` přepsat na nové konstanty a pravidlo U1.
- `help/`: najít stránku o práci se seznamem a detailem; pokud existuje,
  přidat jednu větu o změně šířky tažením a dvojkliku. Nová stránka se
  nezakládá. `python3 scripts/help-index.py --check`.
- `npm test`, `npm run check:i18n`, `npm run build`,
  `python3 scripts/check-css-units.py`, `python3 scripts/tasks-index.py`.

## Commity

1. `feat(frontend): šířka seznamu vieweru — čisté funkce a úložiště (#212, U1–U3)`
2. `feat(frontend): nastavitelná šířka seznamu vieweru táhlem (#212, D180–D186)`
3. `docs: nastavitelné panely a šířka seznamu (#212)` + `**Stav:**`

## Ověření

Ručně (Firefox, Chrome), sidebar shell, zdroj dat `free`:

1. Okno 1920 px: tažení hrany rozšíří i zúží seznam, nejméně `20rem`,
   nejvýš polovina vieweru; kurzor ↔, zvýraznění při najetí.
2. Obnovení stránky šířku drží; jiný viewer má stejnou šířku; jiný zdroj
   dat na dev serveru má svou (výchozí).
3. Dvojklik vrátí `25rem`, po obnovení stránky zůstává výchozí.
4. Klávesnice: Tab na táhlo (viditelný fokus), ← → (se Shiftem), Home,
   End; Esc během tažení vrátí původní šířku.
5. Tažení přes detail s PDF náhledem (doklad s přílohou) se nezasekne;
   náhled se při překročení `70rem` detailu vypne a zapne — bez
   opakovaného stahování souboru.
6. Seznam `40rem`, zužování okna: seznam se zmenšuje až na `25rem`, pak
   drawer; rozšíření okna vrátí `40rem`. Seznam `20rem`: drawer později.
7. Tabulka, strom, úzký viewer a telefon: táhlo není.
8. Classic a wild shell: táhlo funguje stejně; dva taby s viewery ve wild
   shellu mají po změně stejnou šířku.
9. Sbalení sidebaru během zobrazeného vieweru: seznam drží šířku, detail
   se rozšíří.

## Hotovo když

- [x] Šířku seznamu jde měnit táhlem, dvojklikem i klávesnicí (D185, U6)
- [x] Šířka se pamatuje pro zařízení a zdroj dat, jedna pro všechny
      viewery, výchozí bez klíče (D180, D181, U3, U4)
- [x] Bez změny šířky je chování pixelově jako dnes včetně prahu `55rem`
      (U1)
- [x] Ořez a práh draweru podle U1, uložená šířka se ořezem nepřepisuje
- [x] `PanelResizer`, `panelWidth.js`, `storedPanelWidth.js` jako sdílený
      prvek (D186, U7)
- [x] Testy z kroku 1, `npm test`, `check:i18n`, `build`,
      `check-css-units.py` zelené
- [x] Dokumentace a pravidlo Nastavitelné panely (krok 3)
- [x] Ruční ověření 1–9

## Ověřeno strojově

Chromium (Playwright), sidebar shell, volný zdroj dat s demo sadou,
písmo 16 px, 53 kontrol:

- výchozí `25rem` bez klíče; táhlo `0.5rem` vycentrované na hraně, kurzor
  `col-resize`, `touch-action: none`, zvýraznění barvou primary při
  najetí, ARIA `separator` s hodnotami v rem;
- tažení: živá šířka, během tažení se nic neukládá, po puštění klíč
  s hodnotou v rem; klik bez pohybu nic neuloží; meze `20rem` a polovina
  vieweru; Esc vrátí šířku před tažením a puštění po něm nic nezmění;
- třída `shpd-panel-resizing` jen po dobu tažení (`<iframe>` bez
  `pointer-events`, text se neoznačuje, kurzor všude);
- obnovení stránky šířku drží, jiný viewer má stejnou; dvojklik vrátí
  `25rem` a klíč smaže;
- klávesnice: ← → (se Shiftem), Home, End, viditelný fokus;
- uložená `40rem`: viewer `100rem` a `80rem` → `40rem`, `70rem` →
  `35rem`, `58rem` → `28rem`, `55rem` → `25rem`, `54rem` → drawer, zpět
  na `100rem` → `40rem`, klíč beze změny; uložená `20rem`: viewer `52rem`
  vedle sebe, `49rem` drawer;
- tabulka (deník) a telefon (390 px): táhlo není, seznam přes celou
  šířku bez inline šířky;
- doklad s přílohou: přechod detailu přes `70rem` tažením (3×)
  i klávesnicí náhled vypne a zapne, soubor se stáhne jen jednou.

Neověřeno strojově: Firefox, strom (demo sada ho nemá), classic a wild
shell, skutečné PDF v `<iframe>` (headless Chromium vložené PDF neumí),
dotyk na tabletu, sbalení sidebaru.

## Ověřeno ručně (2026-12-17)

Firefox a Chrome, body 1–9 z Ověření — vše v pořádku:

1. tažení, meze, zvýraznění a kurzor v obou prohlížečích;
2. šířka po obnovení stránky, stejná v jiném vieweru, jiný zdroj dat
   výchozí;
3. dvojklik vrátí výchozí šířku;
4. klávesnice (← →, Shift, Home, End, fokus, Esc během tažení) v obou
   prohlížečích;
5. tažení přes PDF náhled se nezasekává, náhled při přechodu přes `70rem`
   mizí a objevuje se bez nového stažení souboru, v obou prohlížečích;
6. zužování okna — seznam se zmenšuje, pak drawer, po rozšíření zpět;
7. bez táhla: strom (Místa), tabulka (Účetní deník), telefon;
8. classic a wild shell stejně, přepnutí rozložení drží šířku;
9. sbalení sidebaru — seznam drží šířku, rozšíří se detail.

## Odchylky

- **`isNarrowViewer()` zůstává.** Používá ho `FormSubTable.svelte`
  s prahem `SUBTABLE_STACK_BELOW`; je to obecné porovnání šířky s prahem.
  `Viewer.svelte` ho nevolá a logika prahu vieweru je jen
  v `panelLayout()`.
- **`panelLayout()` vrací navíc `max`** — strop U1 pro táhlo (mez tažení,
  klávesa End, `aria-valuemax`).
- **`PanelResizer` má `onCancel()` a nemá `defaultWidth`.** Tažení, které
  skončí bez volby (Esc, klik bez pohybu, přerušení), musí rodiči říct, ať
  zahodí živou šířku — `onCommit` by ji uložil. Výchozí šířku táhlo
  nepotřebuje: zná ji rodič a dvojklik hlásí `onCommit(null)`.
- **Esc během tažení jde přes zásobník vrstev** (nový druh `drag`,
  nedočasná vrstva), ne vlastním posluchačem — klávesu Esc smí číst jen
  `utils/layerStack.js` (`escapeUsage.test.mjs`, #160 D121). Tažení tím
  žádnou vrstvu nezavírá.
- **ID zdroje dat jde do `storedPanelWidth.js` parametrem.**
  `api/config.js` čte adresu stránky a v unit testu načíst nejde; klíč
  skládá `panelWidthKey()`, zdroj dat dodá store.
- **Inline šířka jen se seznamem a detailem vedle sebe.** Na telefonu
  a s detailem v draweru šířku řídí CSS (`width: 100%`, `--full`) a inline
  hodnota by ho přebila.
- **Náhled přílohy při tažení (past) — vyřešeno cache posledního
  souboru.** `AttachmentFile` hlídá jen stejné `id` u živé instance;
  přechod detailu přes `70rem` ale sloupec náhledu odpojí a každé
  připojení soubor stahovalo znovu (i před #212 při změně šířky okna).
  `utils/attachmentObjects.js` proto drží naposledy stažený plný soubor
  (jeden blob podle id; jiná příloha ho nahradí, odhlášení zahodí).
- **Testy jsou ve `frontend/tests/Unit/`**, ne v `tests/Unit/`.
- **Současně je vykreslený jen jeden viewer** (`ContentArea`), taby wild
  shellu se přepínají — bod 8 ověření znamená „po přepnutí tabu stejná
  šířka“. Store z U4 je přesto `$state`.
- **`help/` beze změny** — stránka o práci se seznamem a detailem
  neexistuje a nová se nezakládá.

## Pasti

- **PDF v detailu chytá ukazatel.** `iframe` / `object` s PDF je jiný
  dokument — bez opatření tažení nad ním zamrzne. Během tažení dát na
  `<html>` třídu, která vypne `pointer-events` vloženým dokumentům
  a výběr textu (`user-select: none`) a nastaví kurzor `col-resize`
  všude. Třídu odebrat i po `pointercancel` a ztrátě capture. Pozor na
  vrstvy z `design-system-iframe-layers.md` — tažení nemá zavírat
  otevřené vrstvy.
- **Neměřit seznam.** Práh a strop počítat ze šířky těla vieweru. Měření
  seznamu nebo detailu dává zpětnou vazbu (změna šířky → změna prahu →
  změna šířky).
- **`overflow: hidden` na seznamu** by táhlo uvnitř panelu ořízlo.
  Táhlo je samostatný prvek mezi panely (nulová šířka ve flexu,
  absolutně umístěná plocha `0.5rem` přes hranu), ne potomek seznamu.
- **Žádná `transition` na šířce seznamu** — tažení by se opožďovalo.
  Sidebar má vlastní `transition: width`, to je v pořádku.
- **Dotyk:** `touch-action: none` na táhle, jinak tablet místo tažení
  posouvá stránku.
- **Zápis při každém pohybu ne** — localStorage až v `onCommit`.
- **rem z písma kořene**, nikdy konstanta 16 (`remToPx`). Uložená
  hodnota je v rem, takže při větším písmu prohlížeče roste i seznam
  (§8 Responzivita, D46).
- **Ořez není volba uživatele** — `panelLayout` nesmí nic ukládat; při
  okně užším, než je uložená šířka, a puštění táhla bez pohybu (klik)
  se nic nezapisuje.
- **Náhled přílohy při tažení** — detail přes `70rem` přepíná rozdělení
  mnohokrát za sekundu. Ověřit, že `AttachmentFile` se při opakovaném
  připojení nestahuje znovu (stahuje podle id); kdyby ano, vyřešit to
  v tomto tasku, ne v D184.
