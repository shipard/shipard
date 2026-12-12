# Design system — široký detail s náhledem přílohy vedle údajů

**Stav:** hotovo — 2026-12-11 (5 commitů, #202 D162–D164, D167, D168, D170); ručně proklikáno ve Firefoxu na velkém monitoru (výsledek níže); Odeslaná pošta ověřená jen testy — na vývojových zdrojích dat se nic neodesílá

## Kontext / Cíl

Část 1 issue #202 (velké monitory). Detail záznamu vedle seznamu má šířku
okna bez ~693 px — při okně 1920 px asi 1230 px, při 2560 px asi 1870 px.
Obsah se dnes jen roztáhne a příloha (PDF faktury) leží až na konci
Přehledu, takže se pro ni musí rolovat.

**Cíl:** když je detail široký aspoň `70rem` a záznam má přílohu, kterou
jde zobrazit (PDF, obrázek), rozdělí se — lišta akcí a hlavička přes celou
šířku, pod nimi vlevo taby a obsah, vpravo náhled přílohy. Náhled je vidět
na všech tabech a s obsahem neroluje. Bez takové přílohy, na užším detailu
a se skrytým náhledem je detail přesně jako dnes.

Detail už data má: `detail.attachments.groups` nese přílohy zdrojové zprávy
došlé pošty (`kind: mail`) i vlastní přílohy záznamu (`kind: record`), takže
přijatá faktura ukáže PDF z pošty bez změny backendu. Backend se mění jen
u Došlé a Odeslané pošty (§5).

**Mimo rozsah:**

- editační formulář (D165, D166) — část 2 #202, vlastní task se sdíleným
  zdrojem příloh na backendu;
- tabulkové seznamy (D169) — detail v draweru `35rem` je pod prahem,
  rozdělení se tam samo nezapne; drawer se nemění;
- viewery s vlastním tabem Přílohy (`detailAttachments: "tab"` — Majetek,
  Úkoly, D168) — beze změny;
- telefon — pod prahem, beze změny;
- detail bez přílohy na široké šířce, širší seznam, dashboard — #202
  „Na později“.

## Návaznost

- **#202** — D162–D170 (zamčeno 2026-12-10)
- **#133** — D42, D43 (obsah reaguje na svou šířku), D46, D47 (kontrola
  prahů), D58 (úzký viewer — vzor měření šířky v JS)
- **#136** D21, D22 (přílohy a Odeslaná pošta na konci Přehledu), **#140**
  D27, **#137** D28 (`SectionHeading`)
- **#139** — review modal (`DocumentExchangePreviewModal`, `PdfViewerPanel`)

## Před implementací přečti

- `docs/design-system.md` §8 *Viewer (seznam + detail)* (řetěz výšky),
  §8 *Responzivita* (tabulka prahů, D58), §12 *Detail záznamu*
  (Přílohy, Odeslaná pošta, Úzká šířka, Review)
- `docs/frontend.md` → Formát detail panelu (typy `attachment-grid`,
  `attachments`; umístění příloh `overview` / `tab` / `content`)
- `frontend/src/components/viewer/ViewerDetail.svelte` — `isOverviewTab`,
  `hasAttachmentsTab`, `overviewAttachmentGroups`, snippet `viewerBlock`
  (`attachment-grid`), sekce Přílohy a Odeslaná pošta
- `frontend/src/components/viewer/DetailAttachments.svelte` (nadpis skupiny
  `mail` s odkazem na zprávu, `openSourceMessage`, přepínač režimu)
- `frontend/src/components/viewer/AttachmentGrid.svelte`,
  `frontend/src/components/ui/AttachmentFile.svelte`
- `frontend/src/components/exchange/PdfViewerPanel.svelte`
  a `DocumentExchangePreviewModal.svelte`
- `frontend/src/stores/attachmentView.svelte.js`,
  `frontend/src/stores/layout.svelte.js` (`VIEWER_SPLIT_MIN`),
  `frontend/src/utils/viewerSplit.js`, `Viewer.svelte` (měření D58)
- `frontend/src/components/viewer/detailContent.js` (`contentHasAttachments`)
- `modules/core/mail/src/IncomingMessagesViewer.php` (`buildContentTab`),
  `modules/core/mail/src/Sent/SentMessagesViewer.php`
- `scripts/check-css-units.py` (`VIEWER_SPLIT_MIN`, `CONTAINER_THRESHOLDS`)

## Rozhodnutí (potvrzená v #202)

- ✓ **D162** Detail se rozdělí podle **své šířky, ne okna**, od `70rem`
  (údaje aspoň `36rem` — řádky dokladu zůstanou tabulkou, náhled A4 zhruba
  `30rem`). Monitor 1920 px ano, notebook ne. Nová hodnota v §8.
- ✓ **D163** Lišta akcí a hlavička přes celou šířku; pod nimi vlevo taby
  a obsah, vpravo náhled. Náhled je vidět **na všech tabech**, má vlastní
  výšku a s obsahem neroluje.
- ✓ **D164** Vpravo jen přílohy, které jdou zobrazit (PDF, obrázek),
  s přepínáním — **sdílená komponenta s review**. Ostatní soubory (ISDOC,
  eml, …) jako malé dlaždice pod náhledem. Odkaz na zdrojovou zprávu
  (#kód · datum) v hlavičce sloupce. Sekce Přílohy na konci Přehledu se
  v rozděleném režimu nekreslí. Bez náhledovatelné přílohy je detail jako
  dnes.
- ✓ **D167** Přepínač „Skrýt náhled“ v hlavičce sloupce, pamatovaný stejně
  jako volba Miniatury / Velké náhledy. Skrytý náhled = detail jako dnes.
- ✓ **D168** Rozsah: viewery s přílohami v Přehledu (`overview`) a Došlá /
  Odeslaná pošta (`content`, tělo zprávy vlevo, příloha vpravo); viewery
  s tabem Přílohy (`tab` — Majetek, Úkoly) beze změny.
- ✓ **D170** Pořadí: nejdřív přílohy zdrojové zprávy došlé pošty, pak
  vlastní přílohy záznamu; uvnitř skupiny PDF a obrázky před ostatními,
  jinak pořadí ze serveru.
- D165, D166 (formulář) a D169 (tabulkové seznamy) — mimo tento task.

## Upřesnění v tasku (schválená 2026-12-10, komentář v #202)

Implementační volby, které rozhodnutí neřeší — při změně se mění tady
i v #202.

- **U1 Měření v JS, ne `@container`.** Rozdělení mění, co se kreslí
  (náhled se nesmí načíst, když není vidět; sekce Přílohy se skryje), CSS
  dotaz to neumí. Měří se kořen detailu (`.shpd-detail`) přes
  `ResizeObserver` stejně jako viewer v D58; práh `DETAIL_SPLIT_MIN =
  '70rem'` vedle `VIEWER_SPLIT_MIN`, přepočet na px z aktuálního písma
  kořene. D162 platí beze změny — rozhoduje vlastní šířka detailu.
- **U2 Zdroj náhledu.** `overview`: `detail.attachments.groups`. `content`:
  bloky `attachment-grid` prvního tabu (i vnořené v `composite`), každý
  jako skupina `record`. Viewer s obsahem typu `attachments`
  (`contentHasAttachments`, umístění `tab`) se nerozdělí.
- **U3 Nadpis v bloku `attachment-grid`.** Blok dostane volitelné `title`
  a nadpis si nakreslí sám (`SectionHeading`). Došlá a Odeslaná pošta
  pošlou nadpis v bloku místo samostatného `heading` — v rozděleném režimu
  pak blok zmizí celý a nadpis nezůstane viset.
- **U4 Sdílená komponenta** `components/ui/AttachmentPreview.svelte`
  vznikne z `PdfViewerPanel` nad tvarem přílohy detailu `{id, name,
  mime_type}`; review svůj tvar (`ndx`, `filename`) převede při předání
  a `PdfViewerPanel` zanikne. Review vypadá jako dnes.
- **U5 Cesta zpět ke skrytému náhledu.** „Zobrazit náhled“ v řádku nadpisu
  sekce příloh (vedle Miniatury / Velké náhledy) a v liště bloku
  `attachment-grid` — jen když je detail dost široký a má co ukázat.
- **U6 Read-only modal** (`ViewerDetailModal`, šířka od `75rem`) se rozdělí
  také, i na notebooku — řídí se šířkou jako ostatní hostitelé; u „Otevřít“
  z dashboardu je to žádoucí. Ověřit v prokliku.

## 1. Zdroj náhledu a práh (čisté funkce)

Nový `frontend/src/components/viewer/detailPreview.js` (vzor
`detailContent.js`), bez Svelte a bez storů:

- `isPreviewable(mime)` — `application/pdf` nebo `image/*`.
- `previewGroups(detail)` — skupiny podle U2: `detail.attachments.groups`,
  jinak bloky `attachment-grid` prvního tabu jako `{kind: 'record',
  attachments}`; viewer s tabem příloh → `[]`.
- `previewModel(groups)` → `{items, others}`: `items` = náhledovatelné
  přílohy v pořadí D170 (skupiny `mail` před ostatními, uvnitř skupiny
  pořadí ze serveru), každá s odkazem na svou skupinu (pro nadpis sloupce);
  `others` = ostatní soubory ve stejném pořadí skupin.
- `canSplit(detail)` — `previewModel(previewGroups(detail)).items.length >
  0`.

Do `utils/viewerSplit.js` přibude `isWideDetail(widthPx, minWidth,
rootFontSizePx)` nad `remToPx`: šířka rovná prahu **je** široká (stejná
hrana jako D58 — viewer široký přesně `55rem` úzký není); nespočitatelný
práh nebo šířka → `false` (detail jako dnes).

Unit testy `frontend/tests/Unit/detailPreview.test.mjs` a doplnění testu
`viewerSplit`: pořadí `mail` před `record`, PDF a obrázek před XML v obou
skupinách, `attachment-grid` v `composite`, viewer s tabem příloh, detail
bez příloh, jen ISDOC (nic náhledovatelného → `canSplit` false), hrana
prahu, písmo 20 px.

## 2. Sdílený náhled přílohy (D164, U4)

`components/ui/AttachmentPreview.svelte` z `PdfViewerPanel`:

- props `attachments` (`{id, name, mime_type}`), volitelně `selectedId`
  (bindable) a snippet `aside` pro hlavičku hostitele; přepínání mezi
  přílohami jako dnes (záložky s názvem souboru, `overflow-x: auto`),
  PDF v `<iframe>`, obrázek `<img>`, jiný typ text s tlačítkem Stáhnout
  (`downloadAttachment`), přes `AttachmentFile` s `lazy={false}`.
- Výběr se vrací na první přílohu, když vybraná v novém seznamu není
  (jiný záznam).
- Texty z neutrálních klíčů `attachments.preview.*` (cs i en); klíče
  `exchange.preview.pdf.*` zaniknou, pokud je nic jiného nepoužívá.
- Tlačítko Stáhnout na sdíleném `Button` místo vlastního CSS s `color:
  white`.
- `DocumentExchangePreviewModal`: `AttachmentPreview` s
  `attachments.map(a => ({id: a.ndx, name: a.filename, mime_type:
  a.mime_type}))`; `PdfViewerPanel.svelte` smazat. Vzhled review se nemění
  (záložky, výška, prázdný stav).

## 3. Rozdělení ve `ViewerDetail` (D162–D164, D170, U1, U2)

- **Měření:** `ResizeObserver` na kořeni `.shpd-detail`, první měření
  synchronně v `$effect` (vzor D58 — žádné probliknutí opačného režimu),
  odpojení v cleanupu. `isWide = isWideDetail(šířka, DETAIL_SPLIT_MIN,
  písmo kořene)`; šířka 0 se ignoruje.
- `split = isWide && canSplit(detail) && !attachmentViewStore.previewHidden`.
- **Struktura:** lišta akcí, hlavička a pruh zámku zůstávají nahoře přes
  celou šířku. Pod nimi nový obal `.shpd-detail__body` (`flex: 1;
  min-height: 0`) se dvěma sloupci v rozděleném režimu:
  - `.shpd-detail__main` — taby + `.shpd-detail__content` (roluje jako
    dnes), `min-width: 0`;
  - `aside.shpd-detail__preview` — vlastní výška, neroluje s obsahem;
    oddělený od hlavního sloupce čarou `--shpd-color-border`.
  Bez rozdělení je `.shpd-detail__body` jediný sloupec a výsledek je
  pixelově jako dnes.
- **Šířky sloupců:** `grid-template-columns: minmax(36rem, 1fr)
  minmax(30rem, 1fr)` — při prahu oba na minimu, nad ním rostou stejně
  (jako 50/50 v review). Minima jsou rozměry v rem (§10) a vycházejí
  z D162.
- **Sloupec náhledu** shora dolů:
  1. řádek nadpisu (`SectionHeading`, úroveň jako skupiny příloh): u
     skupiny `mail` vybrané přílohy krátký kód zprávy jako odkaz + datum
     (chování a vzhled jako v `DetailAttachments` — vytáhni nadpis skupiny
     do sdílené `AttachmentGroupTitle.svelte`, ať se odkaz nekopíruje),
     u `record` „Přílohy“; vpravo ve snippetu `aside` textové tlačítko
     „Skrýt náhled“ ve stylu přepínače Miniatury / Velké náhledy;
  2. `AttachmentPreview` s `items` (zabere zbytek výšky);
  3. `others` jako `AttachmentGrid` v režimu `grid` (miniatury s ikonou),
     `flex-shrink: 0`, nejvýš asi `12rem` s vlastním rolováním — jen když
     nějaké jsou.
- **Co se v rozděleném režimu nekreslí:** sekce Přílohy na konci Přehledu
  (`overviewAttachmentGroups`) a bloky `attachment-grid` v prvním tabu
  (snippet `viewerBlock` dostane příznak). Odeslaná pošta na konci
  Přehledu zůstává (jiné soubory, D22).
- **Tab a rolování:** `activeTabId` žije v `ViewerDetail`, přepnutí
  režimu ho nemění. Vybraná příloha se při změně záznamu vrací na první.
- Komentáře v `ViewerDetail` a `DetailAttachments` doplnit o D163, D164.

## 4. Skrytí náhledu (D167, U5)

- `attachmentViewStore`: getter `previewHidden` a `togglePreview()`,
  uloženo pod vlastním klíčem v `localStorage` (vedle `shpd_att_view`),
  výchozí náhled zobrazený; stejné ošetření nedostupného `localStorage`.
- „Skrýt náhled“ v hlavičce sloupce (§3). „Zobrazit náhled“ v řádku
  nadpisu první skupiny `DetailAttachments` (vedle Miniatury / Velké
  náhledy) a v liště bloku `attachment-grid` — jen když `isWide &&
  canSplit(detail)` a náhled je skrytý (`ViewerDetail` předá prop).
- Texty `viewer.attachments.hidePreview` „Skrýt náhled“ / „Hide
  preview“, `viewer.attachments.showPreview` „Zobrazit náhled“ / „Show
  preview“.

## 5. Došlá a Odeslaná pošta (D168, U3)

- Typ `attachment-grid` přijme volitelné `title` (text, ne HTML); frontend
  ho kreslí `SectionHeading` nad mřížkou (přepínač režimu v jejím `aside`
  místo dnešní samostatné lišty `.shpd-detail__att-toolbar`).
- `IncomingMessagesViewer::buildContentTab` a `SentMessagesViewer`:
  nadpis „Přílohy“ v `title` bloku místo samostatného bloku `heading`.
- Testy: `SentMessagesViewerTest` (pořadí typů bloků bez `heading`),
  test Došlé pošty, pokud pořadí bloků hlídá; `DetailContractTest` beze
  změny seznamu typů.
- Bez rozdělení vypadá tab Obsah jako dnes (nadpis, přepínač, mřížka).

## 6. Kontrola a dokumentace

- `scripts/check-css-units.py`: konstanta `DETAIL_SPLIT_MIN = "70rem"`
  s odkazem na #202 D162, kontrola JS konstanty v `stores/layout.svelte.js`
  stejně jako `VIEWER_SPLIT_MIN`; text chybové hlášky doplnit.
- `docs/design-system.md`:
  - §8 *Responzivita*: řádek tabulky `70rem` | JS, šířka detailu
    (`DETAIL_SPLIT_MIN`) | detail s náhledem přílohy vedle údajů; věta, proč
    JS a ne `@container` (U1);
  - §12: nová podkapitola **Široký detail s náhledem přílohy** (D162–D164,
    D167, D168, D170, U2–U6) a úprava odrážky Přílohy (v rozděleném režimu
    se sekce nekreslí); odkaz z *Review dokladu* na sdílený
    `AttachmentPreview`;
  - §14 tabulka souborů: `AttachmentPreview`, `AttachmentGroupTitle`,
    `detailPreview.js`; pryč `PdfViewerPanel`, pokud je zmíněný.
- `docs/frontend.md`: `attachment-grid` s `title`; u umístění příloh
  věta o rozděleném režimu (odkaz na §12).
- Uživatelská nápověda (`help/`): projdi zmínky o přílohách v detailu
  („na konci Přehledu“, Velké náhledy); kde popisují umístění, doplň
  široký detail.
- `**Stav:**` tasku, `python3 scripts/tasks-index.py`.

## Commity

1. `feat(frontend): sdílený náhled přílohy pro review a detail (#202, D164)` — §2
2. `feat(core): nadpis v bloku attachment-grid (#202, D168)` — §5 backend i frontend, testy
3. `feat(frontend): široký detail s náhledem přílohy (#202, D162–D164, D167, D170)` — §1, §3, §4, unit testy
4. `chore: kontrola prahu širokého detailu (#202, D162)` — §6 skript
5. `docs: široký detail s náhledem přílohy (#202)` — §6 dokumentace, `**Stav:**`, `tasks-index.py`

## Ověření

```bash
cd frontend && npm test && npm run build && npm run check:i18n
python3 scripts/check-css-tokens.py && python3 scripts/check-css-units.py
vendor/bin/phpunit --filter 'SentMessagesViewerTest|IncomingMessagesViewer|DetailContractTest'
```

V prohlížeči (Chromium i Firefox, písmo 16 px, volný zdroj dat s došlou
poštou a doklady; sidebar shell):

- **okno 1920 px**, Faktury přijaté: faktura s PDF z došlé pošty — údaje
  vlevo, PDF vpravo, nadpis sloupce „#kód · datum“ otevře zprávu
  v modalu; přepnutí na Účtování a další taby — náhled zůstává;
- faktura s PDF a ISDOC z pošty — PDF v náhledu, ISDOC jako dlaždice pod
  ním; faktura se dvěma PDF — záložky; faktura s vlastní přílohou i PDF
  z pošty — první je PDF z pošty (D170);
- záznam bez přílohy a záznam jen s XML — detail jako dnes;
- Faktury vydané, Spisovna, Smlouvy (Budovy) s přílohou — rozdělené;
  Majetek a Úkoly — beze změny (tab Přílohy);
- **Došlá pošta**: tělo zprávy vlevo, příloha vpravo, v tabu Obsah
  žádná druhá mřížka příloh; taby Návrh a Analýzy — náhled zůstává;
  Odeslaná pošta totéž;
- **Skrýt náhled** → detail jako dnes se sekcí Přílohy a tlačítkem
  „Zobrazit náhled“; volba platí pro další záznamy i po obnovení stránky;
- **okno 1440 px** — bez rozdělení; zúžení a rozšíření okna za běhu
  přepíná bez kmitání na hraně; sbalení sidebaru těsně pod prahem
  rozdělí; písmo prohlížeče 20 px — práh roste s písmem;
- **read-only modal** („Otevřít“ z dashboardu, odkaz na doklad
  v Majetku) při okně 1920 px a 1440 px — rozdělí se podle své šířky (U6);
- **review modal** přijaté faktury — vypadá a funguje jako dnes (záložky
  příloh, prázdný stav);
- tabulkový seznam (Účetní deník, drawer) a **telefon 390 px** beze
  změny; tmavý vzhled.

## Hotovo když

- [x] `detailPreview.js`, `isWideDetail`, unit testy
- [x] `AttachmentPreview` sdílený s review, `PdfViewerPanel` pryč, review beze změny vzhledu
- [x] rozdělený detail: hlavička přes celou šířku, náhled na všech tabech, pořadí D170, dlaždice ostatních souborů, odkaz na zprávu
- [x] sekce Přílohy a bloky `attachment-grid` se v rozděleném režimu nekreslí; bez rozdělení detail jako dnes
- [x] Skrýt / Zobrazit náhled s pamětí volby
- [x] Došlá a Odeslaná pošta: nadpis v bloku, rozdělení funguje
- [x] `DETAIL_SPLIT_MIN` v kontrole, dokumentace (§8, §12, §14, `frontend.md`, nápověda)
- [x] `**Stav:**` aktualizovaný, `tasks-index.py`

## Ruční ověření (2026-12-11)

Firefox, monitor 32″, vývojový zdroj dat `free`; všechno prošlo:

- přijaté faktury: PDF vpravo na všech tabech, neroluje s obsahem, sekce
  Přílohy v Přehledu není, ISDOC jako dlaždice pod PDF, dvě PDF dají
  záložky;
- Skrýt / Zobrazit náhled: přepínání i paměť volby;
- vydaná faktura a Spisovna rozdělené; záznam bez přílohy jako dřív;
  Majetek a Úkoly beze změny (tab Přílohy); Došlá pošta: text vlevo, PDF
  vpravo i na tabech Návrh a Analýzy, bez druhé mřížky příloh v obsahu;
- zúžení okna bez poskakování na hraně, sbalení sidebaru detail rozdělí;
- „Otevřít“ z dashboardu: read-only modal s přílohou rozdělený i na
  notebooku (U6); review přijaté faktury jako dřív; tmavý vzhled; telefon.

Neověřeno ručně: **Odeslaná pošta** (viewer i sekce na konci Přehledu) —
na vývojových zdrojích dat se nic neodesílá; stejná cesta jako Došlá pošta,
pokrývá `SentMessagesViewerTest`.

## Pasti

- **Řetěz výšky** (§8): `.shpd-detail` má `height: 100%; overflow:
  hidden`, pod ním jen flex. Nový `.shpd-detail__body` potřebuje `flex: 1;
  min-height: 0`, oba sloupce `min-height: 0`, jinak náhled vytlačí detail
  nebo roluje celý panel.
- **`min-width: 0` hlavního sloupce** — tabulky a `DocRows` uvnitř by ho
  jinak roztáhly přes náhled (D44).
- **Container queries vlevo** (`.shpd-docdetail`, `PropertyGroups`,
  `doc-rows`) dál reagují na šířku hlavního sloupce — nic neměnit; při
  prahu má sloupec `36rem`, takže řádky dokladu zůstávají tabulkou.
- **Náhled se nenačítá zbytečně:** bez rozdělení se `AttachmentPreview`
  nevykresluje vůbec (ne jen schová CSS) — iframe by stáhl PDF.
- **Kořen se neměří přes obsah:** rozdělení mění jen vnitřek
  `.shpd-detail`, jeho šířku ne — hystereze není potřeba (stejně jako D58).
  Kdyby se při přepnutí objevil posuvník a šířka skočila, zdůvodnit
  a přidat malou hysterezi.
- **Žádné dvě kopie příloh naráz** — v rozděleném režimu nesmí zůstat
  sekce Přílohy ani mřížka v tabu Obsah.
- **Odkaz na zprávu bez `onAction`** (uvnitř `ViewerDetailModal`) přechází
  do vieweru Došlá pošta jako dnes v `DetailAttachments` — sdílený nadpis
  skupiny musí zachovat obě cesty.
- **rem v JS** — práh vždy z aktuálního písma kořene, ne z 16 (D58).
- **JS řetězce** jen s ASCII uvozovkami; texty z `i18n`, ne natvrdo.
