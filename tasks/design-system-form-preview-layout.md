# Design system — formulář s přílohou: velký modal, náhled přes celou výšku, řádky dokladu

**Stav:** hotovo — 2026-12-16 (9 commitů, #209 D171–D175, D177–D179, U1–U6); implementace i doplnění ručně ověřené ve Firefoxu 2026-12-16 (výsledky níže), #209 uzavřené

## Kontext / Cíl

Navazuje na #202 část 2 (`tasks/design-system-form-preview.md`, hotovo
2026-12-11). Editační formulář s přílohou má od té doby vpravo náhled
nad všemi taby. Rozdělí se od šířky formuláře `70rem`, tedy i na notebooku.
Při ručním prokliku se ukázalo, že na notebooku (okno 1440 px, modal
1200 × 710 px) je:

- náhled malý (asi 480 px, stránka A4 zhruba na 55 % velikosti);
- sub-tabulka řádků dokladu ve sloupci polí (~720 px) natěsnaná: devět
  sloupců s akcemi se nevejde, popis řádku se zalamuje na několik řádků
  a Celkem s DPH i akce jsou až za vodorovným posuvníkem;
- dialog řádku (vnořený `FormDialog`) zakryje náhled — při opisování řádků
  z PDF ho uživatel nevidí.

**Cíl:**

1. Formulář s náhledem dostane modal skoro přes celé okno (D171).
2. Náhled je pravý sloupec **přes celou výšku modalu**. Hlavička, taby,
   pole a patička jsou v levém sloupci a křížek je v liště náhledu (D172).
3. Sloupce jsou 1 : 1 (D173).
4. Řádky dokladu mají v užším sloupci **popis nad čísly** (D174).
5. Dialog řádku ukazuje náhled příloh dokladu (D175).

Telefon a úzké okno zůstávají beze změny (D177).

**Mimo rozsah:**

- detail záznamu a modal detailu (`ViewerDetail`, `ViewerDetailModal`) —
  rozvržení i práh beze změny;
- formuláře bez náhledu (bez `attachment_preview`, nový záznam) —
  velikost i vzhled beze změny;
- dvousloupcové sekce polí — práh skládání `30rem` se nemění (D176
  zamítnuto);
- popis nad čísly v ostatních sub-tabulkách (kontakty, adresy, řádky
  smluv…) — rozhodne se podle výsledku tohoto tasku;
- ostatní nápady pro velké monitory (#210).

## Návaznost

- **#209** — D171–D175, D177 (komentář s rozhodnutími 2026-12-11)
- **#202** — D162–D170, U7–U14; `tasks/design-system-form-preview.md`
  (panel ve `FormEditor`, endpoint `attachment-preview`,
  `AttachmentPreviewColumn`, `formPreviewHidden`)
- **#139** D45 — složený řádek dokladu v detailu (`DocRows`). Ve
  formuláři se **nepoužije**, čísla zůstávají ve sloupcích.
- **#53** — sub-tabulka formuláře (`FormSubTable`), dialog řádku
  s navigací ‹ ›
- **#133** D46, D47 — rozměry v rem, kontrola konstant v
  `check-css-units.py`

## Před implementací přečti

- `docs/design-system.md` §8 *Responzivita* (tabulka prahů), §10 *Pevné
  rozměry a layout tokeny* (šířky modalů), §12 *Formulář s náhledem
  přílohy*, §14 *Soubory*
- `docs/edit-forms.md` kap. 9 *Velikost modalu*, kap. 15 *Sub-tabulky*,
  kap. 29 *Náhled přílohy vedle polí*
- `docs/frontend.md` → `DETAIL_SPLIT_MIN`, *Formulář s náhledem přílohy*
- `frontend/src/components/ui/Modal.svelte` (hlavička, `cardStyle`,
  hloubka vnořených modalů 30 px na stranu, mobilní fullscreen)
- `frontend/src/components/form/FormDialog.svelte`, `FormEditor.svelte`
  (sekce *Náhled přílohy vedle polí*, struktura `__body` / `__main`,
  `FormStateBar`), `FormTab.svelte`, `FormSubTable.svelte`
- `frontend/src/components/viewer/AttachmentPreviewColumn.svelte`,
  `detailPreview.js`, `frontend/src/utils/viewerSplit.js`,
  `frontend/src/stores/layout.svelte.js`, `stores/attachmentView.svelte.js`
- `src/Core/Form/TableForm.php` (`renderSubtable()`),
  `src/Api/Controller/FormController.php` (endpoint sub-tabulky),
  `modules/docs/core/src/DocsHeadsFormBase.php` (`renderItemRows()`,
  `renderContationRows()`)
- `scripts/check-css-units.py` (konstanty `VIEWER_SPLIT_MIN`,
  `DETAIL_SPLIT_MIN`)

## Rozhodnutí (potvrzená v #209)

- ✓ **D171** Formulář s povoleným náhledem (`attachment_preview`), který
  edituje existující záznam, má modal skoro přes celé okno. O velikosti
  rozhoduje definice a existence záznamu, ne to, jestli záznam zrovna má
  přílohu k zobrazení. Velký modal má tedy i doklad bez přílohy. Formuláře
  bez náhledu zůstávají jako dnes. Mění #202 D166.
- ✓ **D172** Dva sloupce přes celou výšku. Vlevo hlavička (titulek,
  podtitulek se stavem, souhrn, navigace ‹ ›), taby, pole a patička.
  Vpravo jen lišta náhledu (nadpis skupiny, Skrýt náhled) a náhled.
  Křížek je vždy v pravém horním rohu modalu, v rozděleném formuláři tedy
  v liště náhledu. Se skrytým náhledem nebo bez přílohy vypadá formulář
  jako dnes (hlavička a patička přes celou šířku).
- ✓ **D173** Sloupce 1 : 1 nad minimy `36rem` (pole) a `30rem` (náhled),
  práh `70rem` beze změny.
- ✓ **D174** Řádky dokladu v užším sloupci: **popis nad čísly**. Nahoře
  pořadí, popis přes celou šířku a akce řádku. Pod tím čísla ve sloupcích
  pod hlavičkou, která má stejné dvě linky. Zatím jen řádky dokladu.
- ✓ **D175** Dialog řádku otevřený ze sub-tabulky formuláře s náhledem má
  vlastní sloupec náhledu se stejnými přílohami jako doklad. Rodič mu
  předá tabulku a id, žádný nový endpoint.
- ✗ **D176** zamítnuto — sekce polí zůstávají ve dvou sloupcích.
- ✓ **D177** Telefon a úzké okno beze změny: pod prahem není náhled ani
  velký modal.

## Upřesnění v tasku (schválená 2026-12-11, komentář v #209)

- **U1 Kdo co kreslí.** Sloupec přes celou výšku nemůže zůstat ve
  `FormEditor` — hlavička je v `Modal`.
  - `Modal` dostane nepovinný snippet **`side`**. Když je zadaný, karta má
    dva sloupce: vlevo hlavička, tělo a patička jako dnes, vpravo `side`
    přes celou výšku karty. Hlavička pak nemá křížek. `Modal` ho předá
    snippetu jako argument (`side(closeButton)`), aby ovládání zavírání
    zůstalo v `Modal` a jen se kreslilo v liště náhledu.
  - Logika náhledu (načtení skupin, obnova po změně příloh, `previewState`,
    nabídka „Zobrazit náhled“) zůstává ve `FormEditor`. Ten stav hlásí
    nahoru callbackem `onPreviewChange` a sloupec nekreslí.
  - `FormDialog` kreslí `AttachmentPreviewColumn` ve snippetu `side`.
  - Bez `side` je `Modal` pixelově jako dnes, i všude jinde v aplikaci.
- **U2 Velikost.** Velký modal má šířku `min(100vw − 3rem, 120rem)`
  a výšku `min(100dvh − 3rem, 80rem)`. Okraj `--shpd-space-lg` kolem
  odpovídá dnešnímu `max-width` karty.
  - Okno 1440 × 800: karta asi 1392 × 752 px, sloupce po ~696 px.
  - Okno 2560 × 1440 (vnitřní výška ~1300): karta 1920 × ~1250 px,
    sloupce po 960 px.
  - Stropy jsou konstanty `FORM_PREVIEW_MAX_WIDTH = '120rem'`
    a `FORM_PREVIEW_MAX_HEIGHT = '80rem'` v `stores/layout.svelte.js`.
  - Vnořený dialog je jako dnes o 30 px z každé strany menší (hloubka
    v `Modal`).
- **U3 Kdy je modal velký a kdy se dělí.** Velikost a rozdělení jsou dvě
  různé otázky:
  - **Velký modal:** formulář je „způsobilý“ (definice
    `attachment_preview` + existující záznam, nebo zděděný zdroj náhledu
    U5) **a** okno je široké aspoň `70rem + 3rem` (73rem, 1168 px).
    Rozhoduje šířka okna, protože šířka formuláře teď závisí na velikosti
    modalu.
  - **Rozdělení** (`isWide` pro `previewState`): měřená šířka **karty**
    modalu je aspoň `DETAIL_SPLIT_MIN`. Neměří se `FormEditor` ani levý
    sloupec — ty se rozdělením zúží a rozdělení by se samo zrušilo
    (zpětná vazba).
  - Vnořený dialog (o 60 px užší) se proto na samé hraně prahu nerozdělí
    a zůstane bez náhledu. Žádný sloupec nepřeteče.
  - U formuláře záznamu se způsobilost zjistí až po načtení definice:
    „Načítání…“ je v dnešní velikosti a modal se jednou zvětší ve chvíli,
    kdy se objeví obsah. Dialog řádku (U5) zná zdroj předem a je velký
    hned.
- **U4 Velký modal bez sloupce.** Velký modal bez náhledu k zobrazení
  (doklad bez PDF, skrytý náhled) je jeden sloupec přes celou kartu
  s hlavičkou a patičkou přes celou šířku a křížkem v hlavičce. Je to
  dnešní rozvržení, jen větší (důsledek D171).
- **U5 Zdroj náhledu pro dialog řádku.**
  - `FormEditor` způsobilého formuláře posílá do `FormTab` →
    `FormSubTable` → `FormDialog` řádku prop
    `previewSource = {table, id}` rodiče.
  - Dialog řádku s `previewSource` je způsobilý vždy (bez ohledu na
    `attachment_preview` definice řádku) a skupiny načítá z
    `attachment-preview` **rodiče**.
  - Hlouběji se zdroj předává dál beze změny: řádek řádku má zdroj
    dokladu.
  - `LookupInput` (úprava partnera, položky…) zdroj nepředává — je to
    jiný záznam.
  - Skrytí náhledu je společné s formulářem
    (`attachmentViewStore.formPreviewHidden`). Dialog řádku nemá tab
    Přílohy, takže „Zobrazit náhled“ kreslí nad obsahem (U13 z #202).
- **U6 Řádky: popis nad čísly.**
  - **Kontrakt:** odpověď sub-tabulky dostane nepovinné `title_column` (id
    sloupce, který jde na horní linku; `null` = bez dvou linek). Vrací ho
    `renderSubtable()` a `FormController` ho předá. `DocsHeadsFormBase`
    ho nastaví na `description` v položkové i kontační sadě — obě jsou
    řádky dokladu. Rekapitulace DPH ne.
  - **Práh:** `SUBTABLE_STACK_BELOW = '64rem'` (1024 px). Pod ním se tabulka
    s `title_column` přepne na dvě linky. Měří se šířka kořene
    `FormSubTable` v JS jako jinde (`isNarrowViewer`). Ověřené šířky:
    notebook s náhledem 696 px → dvě linky; notebook se skrytým náhledem
    ~1360 px → jedna linka; 1920 px s náhledem 960 px → dvě linky.
  - **Struktura** (jedna tabulka, sloupce zarovnané pod sebou):
    - každý záznam je vlastní `<tbody>` se dvěma `<tr>`;
    - horní linka: první sloupec (pořadí), buňka `title_column` přes
      všechny ostatní datové sloupce, akce;
    - dolní linka: prázdná buňka pod pořadím, ostatní sloupce v původním
      pořadí; **poslední z nich má `colspan="2"`** a zabere i místo pod
      akcemi, takže čísla mají celou šířku jako v mockupu;
    - hlavička má stejné dvě linky („# Popis“ / popisky čísel);
    - textový řádek (všechny ostatní buňky prázdné) má jen horní linku.
  - **Vzhled:**
    - hover a dvojklik jsou nad celým `<tbody>`;
    - čára jen pod dolní linkou;
    - třída stavu (`docState_*`) na obou `<tr>`;
    - popisky dolní linky hlavičky se smí zalomit;
    - číselné sloupce bez `width: 1%`, aby si šířku rozdělily.
  - Jedna linka (nad prahem nebo bez `title_column`) je pixelově jako
    dnes.
- **Rozsah D171 (potvrzeno 2026-12-11).** Velký modal dostane každý
  formulář s tabem Přílohy (nebo zapnutým `attachment_preview`), který
  edituje existující záznam — i osoba, Spisovna nebo pošta bez PDF. Zatím
  se to neomezuje. Kdyby velké formuláře bez náhledu vadily, omezí se
  velikost na doklady a projde se, které další formuláře větší plochu
  potřebují (i Majetek, #210).

## 1. Modal se sloupcem přes celou výšku (U1, U2)

`frontend/src/components/ui/Modal.svelte`:

- nové propy:
  - `side?: Snippet<[Snippet]>` — pravý sloupec přes celou výšku karty.
    Argument je snippet zavíracího tlačítka (stejný `<button
    class="shpd-modal__close">` jako dnes v hlavičce, se stejným
    `aria-label`).
  - `sideColumns?: string` — `grid-template-columns` karty se `side`,
    výchozí `minmax(0, 1fr) minmax(0, 1fr)`.
  - `maxHeight?: string` — strop výšky karty, výchozí `'90vh'` (dnešní
    hodnota v `cardStyle` i v CSS). Hloubka vnořených modalů se odečítá
    jako dnes.
  - `cardWidth` — `$bindable`, šířka karty v px přes
    `bind:clientWidth` (pro U3).
- se `side`:
  - karta je mřížka `grid-template-columns: {sideColumns}` s jedním
    řádkem `minmax(0, 1fr)`;
  - první buňka je dnešní flex sloupec (hlavička, tělo, patička), druhá
    `side`;
  - hlavička bez křížku;
  - obě buňky `min-width: 0; min-height: 0`, řetěz výšky jako dnes.
- bez `side` se DOM ani CSS nemění. Mobilní pravidla platí dál (velký
  modal na telefonu nevznikne, U3).
- dokumentace propů v hlavičce komponenty.

`AttachmentPreviewColumn.svelte`: nepovinný prop `headEnd` (snippet)
vykreslený v lište za „Skrýt náhled“. Detail ho nepředává a vypadá jako
dnes.

## 2. Formulář: velikost, rozdělení, sloupec v modalu (D171–D173, U3, U4)

Čisté funkce (testovatelné bez Svelte):

- `utils/viewerSplit.js`: `fitsWideModal(viewportWidthPx, minWidth,
  marginRem, rootFontSizePx)` — `viewport − margin ≥ minWidth`
  (rem přepočítané podle písma kořene; nespočitatelné → `false`).
- `viewer/detailPreview.js`:
  - `formPreviewSource(formDef, table, recordId, inherited)` →
    `{table, id}` nebo `null`. Zděděný zdroj má přednost, jinak vlastní
    záznam, jen když `attachment_preview === true` a `recordId != null`.
  - `wantsFormPreview()` přepsat na `wantsFormPreview(source, isWide)`
    (`source != null && isWide`).
  - testy obou v `detailPreview.test.mjs`; `fitsWideModal`
    v `viewerSplit` testech.

`FormEditor.svelte`:

- **pryč** vlastní měření šířky (`ResizeObserver` nad `rootEl`) — nový
  prop `wide` (bool) od hostitele;
- nový prop `previewSource` (zděděný zdroj, U5, výchozí `null`);
- `source = formPreviewSource(formDef, table, currentId, previewSource)`.
  Klíč načtení (`previewKey`) a načítání skupin jdou ze `source`, ne
  z `table` / `currentId`. Pravidla beze změny: jiný záznam = skupiny
  pryč hned, starší odpověď se zahodí, chyba = bez panelu.
- `previewState(wide, preview, formPreviewHidden)` jako dnes;
- nový callback `onPreviewChange({ eligible, split, preview })` volaný
  efektem při změně (`eligible = source != null`);
- **pryč** vykreslení `AttachmentPreviewColumn` a mřížka
  `.shpd-form-editor__body--split` (tělo má vždy jeden sloupec).
  „Zobrazit náhled“ v tabu Přílohy i nad obsahem (U12, U13) zůstává;
- do `FormTab` → `FormSubTable` předat zdroj pro řádky (§3).

`FormDialog.svelte`:

- prop `previewSource` (předá `FormEditor`);
- `viewportWide` = `fitsWideModal(innerWidth, DETAIL_SPLIT_MIN, '3rem',
  rootFontSize)` (`<svelte:window bind:innerWidth>`, písmo kořene jako
  v dnešním měření);
- `big = eligible && viewportWide` (`eligible` z `onPreviewChange`;
  s `previewSource` je `true` hned od otevření);
- modal: `big` → `width="min(100vw - var(--shpd-space-lg) * 2,
  FORM_PREVIEW_MAX_WIDTH)"`, `height="min(100dvh - var(--shpd-space-lg) * 2,
  FORM_PREVIEW_MAX_HEIGHT)"`, `maxHeight="100dvh - var(--shpd-space-lg) * 2"`
  (přesný zápis podle toho, jak `cardStyle` skládá `calc()`), jinak dnešní
  `clamp()`;
- `bind:cardWidth` z `Modal` → `wide = isWideDetail(cardWidth,
  DETAIL_SPLIT_MIN, rootFontSize)` → prop `wide` do `FormEditor`;
- `split` → `Modal` `side` se snippetem: `AttachmentPreviewColumn`
  s `preview`, `linkable={false}`, `testid="form-preview"`,
  `onHide={() => attachmentViewStore.toggleFormPreview()}`
  a `headEnd={closeButton}` (argument snippetu); `sideColumns="minmax(36rem,
  1fr) minmax(30rem, 1fr)"` (D173);
- notice (`readOnly` řádku) zůstává nad formulářem v levém sloupci.

`stores/layout.svelte.js`: `FORM_PREVIEW_MAX_WIDTH`,
`FORM_PREVIEW_MAX_HEIGHT` s komentářem (#209 D171, U2).

Komentáře u velikosti a měření s odkazem na D171–D173, U3 — hlavně proč se
měří karta a ne formulář.

## 3. Dialog řádku s náhledem dokladu (D175, U5)

- `FormEditor` → `FormTab` (nový prop `previewSource`) → `FormSubTable`
  (nový prop `previewSource`) → `FormDialog previewSource={previewSource}`.
- Hodnota, kterou `FormEditor` posílá dětem: jeho vlastní `source` (U5 —
  zděděný, nebo vlastní záznam, je-li způsobilý); jinak `null`.
- `LookupInput` beze změny (zdroj nepředává).
- Test: čistá funkce `formPreviewSource` pokrývá zdědění. V prohlížeči
  §Ověření.

## 4. Řádky dokladu: popis nad čísly (D174, U6)

Backend:

- `TableForm::renderSubtable()` — tvar návratu doplnit o nepovinný klíč
  `title_column` (`?string`) v docblocku a výchozí implementaci (`null`).
- `FormController` (endpoint sub-tabulky) — do odpovědi
  `'title_column' => $rendered['title_column'] ?? null`. Neznámé id
  sloupce → `null` (ověřit proti `columns`).
- `DocsHeadsFormBase::renderItemRows()` a `renderContationRows()` →
  `'title_column' => 'description'`. `renderRecapRows()` beze změny.
- Testy: endpoint vrací `title_column` (položková sada, kontační sada,
  rekapitulace `null`, sub-tabulka osoby `null`); stávající testy
  sub-tabulky beze změny.

Frontend:

- `components/form/subtableStack.js` (čistá funkce + test):
  `stackColumns(columns, titleColumn)` → `{first, title, rest}` nebo
  `null`. `null`, když sloupec chybí, je první, nebo nezbývá žádný
  sloupec pro dolní linku.
- `stores/layout.svelte.js`: `SUBTABLE_STACK_BELOW = '64rem'` s komentářem
  (#209 D174, U6).
- `FormSubTable.svelte`:
  - `title_column` z odpovědi do stavu;
  - měření šířky kořene (`ResizeObserver`, první měření synchronně,
    šířka 0 se ignoruje — vzor `ViewerDetail`) →
    `stacked = stack != null && isNarrowViewer(width,
    SUBTABLE_STACK_BELOW, rootFontSize)`;
  - vykreslení buňky do snippetu sdíleného oběma režimy (spany, štítky,
    třídy beze změny);
  - režim `stacked` podle U6. `colgroup`: první sloupec, ostatní bez
    šířky, sloupec akcí jako dnes. Hlavička se dvěma řádky
    `<tr>` v `<thead>` s `position: sticky; top: 0` **na `thead`**
    (sticky `th` po řádcích by druhý řádek překryl prvním);
  - `data-testid="subtable-row"` a `data-row-id` na `<tbody>` záznamu
    (v režimu jedné linky zůstávají na `<tr>`), tlačítka akcí
    s dnešními `testid`;
  - filtr, přesun ▲ ▼, read-only a nezávislé řádky beze změny.

## 5. Dokumentace a kontroly

- `docs/design-system.md`:
  - §12 *Formulář s náhledem přílohy* přepsat (velký modal, sloupec přes
    celou výšku, křížek v liště, 1 : 1, kdy je modal velký a kdy se dělí,
    dialog řádku; schéma rozvržení);
  - §12 nebo §8 krátce řádky s popisem nad čísly (D174, U6) s odkazem na
    rozdíl proti složenému řádku detailu (D45);
  - §8 tabulka prahů: `DETAIL_SPLIT_MIN` u formuláře měří kartu, nový
    řádek `SUBTABLE_STACK_BELOW` (`64rem`);
  - §10 šířka obsahových modalů: formulář s náhledem `min(100vw − 3rem,
    120rem)` × `min(100dvh − 3rem, 80rem)`;
  - §14 soubory (`subtableStack.js`).
- `docs/edit-forms.md`:
  - kap. 9 *Velikost modalu* (velký modal);
  - kap. 15 (`title_column`, dvě linky);
  - kap. 29 (kdy se náhled kreslí — karta místo formuláře,
    `previewSource` dialogu řádku).
- `docs/frontend.md` — odstavce o `DETAIL_SPLIT_MIN` a *Formulář
  s náhledem přílohy*.
- `CLAUDE.md` — věta o formuláři s náhledem, jestli zmiňuje měření
  formuláře.
- Nápověda `help/faktury-prijate/dokonceni-dokladu.md` — náhled i při
  úpravě řádku.
- `scripts/check-css-units.py` — `SUBTABLE_STACK_BELOW` (`64rem`, #209
  D174), `FORM_PREVIEW_MAX_WIDTH` (`120rem`) a `FORM_PREVIEW_MAX_HEIGHT`
  (`80rem`) hlídat stejně jako `DETAIL_SPLIT_MIN`, včetně textu v §8
  o kontrole.
- `tasks/README.md` — řádek v tabulce *Design system (vzhled)*;
  `**Stav:**` tohoto tasku; `python3 scripts/tasks-index.py`.

## Commity

1. `feat(frontend): modal se sloupcem přes celou výšku (#209, D172)` — §1
2. `feat(frontend): velký formulář s náhledem přílohy přes celou výšku (#209, D171–D173)` — §2
3. `feat(frontend): náhled přílohy dokladu v dialogu řádku (#209, D175)` — §3
4. `feat(core): sub-tabulka hlásí sloupec názvu řádku (#209, D174)` — §4 backend
5. `feat(frontend): řádky dokladu s popisem nad čísly (#209, D174)` — §4 frontend
6. `docs: formulář s přílohou přes celou výšku a řádky dokladu (#209)` — §5, `**Stav:**`, `tasks-index.py`

## Ověření

```bash
cd frontend && npm test && npm run build && npm run check:i18n
python3 scripts/check-css-tokens.py && python3 scripts/check-css-units.py
vendor/bin/phpunit --filter 'FormController|Subtable|DocsHeadsForm'
```

V prohlížeči (Chromium i Firefox, volný zdroj dat s doklady z došlé pošty):

- **okno 1440 × 800**, přijatá faktura s PDF → Upravit:
  - modal skoro přes celé okno;
  - vlevo hlavička se souhrnem, taby, pole a patička; vpravo lišta
    (nadpis, Skrýt náhled, ×) a PDF přes celou výšku; sloupce zhruba
    stejně široké;
  - × zavírá (i s dotazem na neuložené změny), Esc funguje;
- tab Řádky:
  - popis nad čísly, celé řádky bez vodorovného posuvníku;
  - akce ▲ ▼ ✎ 🗑 na horní lince, dvojklik otevře řádek;
  - filtr od 11 řádků, přesun nahoru a dolů;
  - textový řádek jen s popisem;
  - doklad s datem sazby na řádcích nebo předmětem plnění (víc sloupců)
    — jen se zalomí popisky nebo odroluje, nic se nepřekrývá;
- **Skrýt náhled** → jeden sloupec přes velký modal, × v hlavičce, řádky
  na jedné lince (šířka nad `64rem`); Zobrazit náhled v tabu Přílohy;
- **dialog řádku** (Upravit řádek): menší než rodič o hloubku, vlevo pole
  řádku, vpravo PDF dokladu; ‹ › mezi řádky drží náhled; Přidat
  a pokračovat; skrytí náhledu v řádku skryje i v dokladu;
- doklad **bez přílohy**: velký modal, jeden sloupec (U4);
- účetní doklad (kontační sada): popis nad Pohyb / Účet / Strana /
  Částka;
- formulář bez náhledu (osoba bez přílohy k zobrazení, položka, číselník,
  nový doklad): velikost a vzhled jako dnes — poznámka: osoba má tab
  Přílohy, takže je způsobilá a velká i bez PDF (D171);
- úprava partnera z dokladu přes lookup: vlastní formulář osoby, bez PDF
  dokladu;
- **okno 1920 a 2560 px**: strop `120rem` × `80rem`, modal vycentrovaný;
- **okno ~1170 px** (těsně nad prahem): formulář dokladu rozdělený, dialog
  řádku bez náhledu (karta pod `70rem`), nic nepřetéká; **okno 1100 px**:
  dnešní modal bez náhledu;
- telefon a tmavý vzhled; detail záznamu a modal detailu beze změny.

## Hotovo když

- [x] `Modal` se `side` (sloupec přes celou výšku, × v něm), bez `side` beze změny
- [x] formulář s náhledem: velký modal podle definice a šířky okna, rozdělení podle šířky karty, sloupce 1 : 1, × v liště náhledu, bez přílohy / se skrytým náhledem jeden sloupec
- [x] dialog řádku s náhledem příloh dokladu, zdroj zděděný jen přes sub-tabulku
- [x] `title_column` v odpovědi sub-tabulky, řádky dokladu pod `64rem` s popisem nad čísly, nad prahem jako dnes
- [x] testy čistých funkcí a endpointu, kontroly CSS konstant
- [x] dokumentace a nápověda, řádek v `tasks/README.md`

## Výsledek implementace (2026-12-11)

Šest commitů podle seznamu výše. Odchylky a důsledky proti zadání:

- **`Modal` nemá obal levého sloupce** (U1 mluví o „dvou sloupcích karty“).
  Hlavička, tělo a patička zůstávají přímé děti karty a do prvního sloupce
  je umístí mřížka (`grid-column` / `grid-row`), sloupec `side` zabírá
  všechny tři řádky. Obal vkládaný podmínkou `{#if side}` by při každém
  skrytí a zobrazení náhledu znovu vytvořil `FormEditor` — rozepsaný
  formulář by přišel o data a měření by se zacyklilo.
- **Dvě linky i v úzkém okně a na telefonu.** U6 měří šířku sub-tabulky,
  ne okna, takže řádky dokladu mají popis nad čísly všude, kde je
  sub-tabulka užší než `64rem` — i v okně pod prahem velkého modalu a na
  telefonu (D177 mluví o náhledu a velikosti modalu, ty se tam nemění).
- **Modal nového dokladu se zvětší po prvním uložení** (D171: zdroj náhledu
  má jen existující záznam).
- **Užší mezery mezi sloupci ve dvou linkách** (`--shpd-space-xs`): se
  standardními mezerami se sedm čísel do nejužšího sloupce polí (`36rem`,
  okno ~1170 px) nevešlo o 17 px a tabulka se posouvala do strany.
- **Popisky čísel v hlavičce netučně** — tučně zůstává horní linka
  („# Popis“), jinak dvě tučné linky splývaly.
- Textový řádek pozná `hasBottomLine()` podle prázdných buněk dolní linky
  (ne podle `row_kind` — ten frontend nezná).

Automatický proklik (Playwright, Chromium, volný zdroj dat se sadou
it-servis, přijaté faktury s PDF ze zprávy):

- 1440 × 800: modal 1392 × 752 vycentrovaný, sloupce 696 + 696, náhled přes
  celou výšku karty, hlavička a patička jen vlevo, jediný × v liště náhledu;
  jeden dotaz na přílohy; skrytí a zobrazení náhledu nechává tentýž prvek
  formuláře (žádné nové vytvoření); se skrytým náhledem jeden sloupec, ×
  v hlavičce;
- 1920 px: 1872 × 1032, 2560 px: 1920 × 1252 vycentrovaný (strop `120rem`);
- 1170 a 1168 px: velký modal rozdělený na 576 + 546 / 544, nic nepřetéká;
  1167 a 1100 px: dnešní modal bez náhledu a bez dotazu na přílohy;
- doklad bez přílohy: velký modal, jeden sloupec; nový doklad: 1200 × 720;
  telefon 390 px: přes celou obrazovku bez náhledu;
- dialog řádku: o 60 px menší než doklad, 666 + 666, tytéž přílohy, dotaz
  na `attachment-preview` dokladu, skrytí platí pro oba, × zavře jen řádek;
  při 1170 px velký bez náhledu;
- řádky: 1440 a 1920 px s náhledem dvě linky bez posuvníku (sub-tabulka
  664 / 904 px), se skrytým náhledem a na 2560 px jedna linka; hlavička
  drží jako celek; dvojklik na dolní linku otevře řádek; koncept
  s akcemi ▲ ▼ ✎ 🗑 na horní lince;
- rozepsaný formulář (doklad v prohlížeči podaný jako upravitelný, zápis
  na server zablokovaný): hodnota pole přežije Skrýt i Zobrazit náhled,
  × v liště náhledu i Esc se ptají na neuložené změny, Zůstat hodnotu
  nechá, Zahodit zavře;
- úprava partnera přes lookup: formulář osoby se ptá na přílohy osoby,
  ne dokladu, a sloupec s PDF dokladu nemá;
- sub-tabulka s podvrženou odpovědí (13 řádků, sloupce Datum sazby
  a Předmět plnění navíc, textový řádek, dlouhý popis), 1440 a 1170 px:
  textový řádek jen horní linka, dlouhý popis se zalomí, filtr od
  11 řádků, ▲ prvního a ▼ posledního řádku neaktivní, hlavička obou linek
  drží při rolování, filtr přesun skryje; s devíti sloupci na dolní lince
  se tabulka posouvá do strany ve svém obalu (nic se nepřekrývá);
- účetní doklad (okno 1000 px): popis nad Pohyb / Účet / Strana / Částka;
- tmavý vzhled: snímek rozděleného formuláře s řádky zkontrolovaný okem.

Automaticky **neověřeno** (zbývá ruční proklik): Firefox, skutečné
vykreslení PDF (headless Chromium vložené PDF nezobrazí), uložení řádku
a Přidat a pokračovat v dialogu řádku s náhledem, ‹ › mezi řádky
s náhledem, přesun řádku proti serveru ve dvou linkách.

## Doplnění po ručním ověření (2026-12-16)

**Ruční proklik (Firefox, notebook a 32″ monitor, 2026-12-16):**

- přijatá faktura s PDF: velký modal, náhled přes celou výšku, × v liště
  náhledu, Skrýt / Zobrazit náhled — v pořádku;
- řádky: dvě linky, ▲ ▼ proti serveru, dvojklik, se skrytým náhledem jedna
  linka — v pořádku, vzhled zatím takto;
- dialog řádku: náhled dokladu, ‹ ›, uložení řádku, Přidat a pokračovat,
  společné Skrýt náhled a Zobrazit náhled nad poli řádku, úprava partnera
  přes lookup bez PDF dokladu — v pořádku;
- velký monitor, doklad bez PDF, formulář osoby, úzké okno, tmavý vzhled —
  v pořádku.

Dvě zjištění:

1. **Velikost modalu skáče.** Uložený záznam se otevře v běžné velikosti
   a po načtení definice se zvětší (probliknutí). Nový doklad je malý
   a zvětší se po prvním uložení. Příčina: velikost podle D171 závisí na
   definici formuláře a existenci záznamu (U3).
2. **PDF v dialogu řádku problikává** při listování ‹ ›, jako by se
   náhled pokaždé načetl znovu.

### Rozhodnutí (potvrzená 2026-12-16, komentář v #209)

- ✓ **D178 Velikost editačního formuláře jen podle okna** (mění D171, U3).
  Každý `FormDialog` (nový i uložený záznam, dialog řádku, formulář
  z lookupu) je velký — `min(100vw − 3rem, 120rem)` × `min(100dvh − 3rem,
  80rem)` — když je okno aspoň `70rem + 3rem` (`fitsWideModal`). Pod tím
  dnešní `clamp(75rem, 80vw, 106.25rem)` × `clamp(45rem, 88vh,
  68.75rem)` (D177 platí). Velikost nezávisí na definici, záznamu ani
  přílohách, takže se po otevření ani po prvním uložení nemění; po prvním
  uložení dokladu se jen přidá sloupec náhledu. Malé formuláře (číselníky,
  položky nastavení) jsou velké taky.
- ✓ **D179 Modal detailu stejným pravidlem.** `ViewerDetailModal` má
  stejnou velikost jako formulář (pravidlo §10 „obsahové modaly mají
  jednotnou velikost“ zůstává). Rozvržení detailu beze změny — detail
  měří svou šířku a rozdělí se sám (#202 D162).
- Rozdělení formuláře se dál řídí šířkou karty (U3) a sloupec náhledu se
  kreslí jen se zdrojem a přílohou k zobrazení (U4, U5) — beze změny.

### A. Velikost obsahových modalů (D178, D179)

- Jedno místo pro velikost obsahového modalu, ať se formulář a detail
  nerozejdou: např. `components/ui/contentModalSize.js` s čistou funkcí
  `contentModalSize(viewportWidthPx, rootFontSizePx)` → `{width, height,
  maxHeight}` (velký přes `fitsWideModal(…, DETAIL_SPLIT_MIN, '3rem', …)`
  a stropy `FORM_PREVIEW_MAX_*`, jinak dnešní `clamp()` a `maxHeight`
  `undefined`). Konstanty stropů jsou v `stores/layout.svelte.js` (store
  s runami nejde načíst v unit testu) — funkci je předat parametrem, nebo
  hodnoty držet ve funkci a `check-css-units.py` upravit, ať hlídá to
  místo. Test velikosti na hraně okna (`1167` / `1168` px při písmu 16 px,
  větší písmo prohlížeče).
- `FormDialog`: `big` jen z okna; `eligible` z velikosti pryč. Pokud
  `eligible` po změně nic nepotřebuje, odstranit ho i z `onPreviewChange`
  ve `FormEditor` (a z typu `PreviewInfo`). Komentář bloku *Velký modal
  a náhled přílohy* přepsat (proč jen okno, D178).
- `ViewerDetailModal`: `<svelte:window bind:innerWidth>` + táž funkce;
  komentář „Rozměry shodné s FormDialog“ ponechat a doplnit odkaz na D179.
- Žádná jiná změna `Modal` ani rozdělení.

### B. Probliknutí PDF v dialogu řádku

Nejdřív zjistit příčinu, pak opravit — nehádat:

- V prohlížeči (Firefox i Chromium) otevřít řádek přijaté faktury s PDF
  a listovat ‹ ›. Sledovat síť (nový `GET …/attachment-preview/…`? nové
  stažení souboru přílohy?) a DOM (vzniká znovu `.shpd-modal__side`,
  `aside.shpd-att-preview` nebo `<iframe>` — `MutationObserver` nebo
  devtools; mění se `src` iframe?).
- Podezřelí, ve kterých hledat:
  - `split` na okamžik `false` → `Modal` sloupec `side` odebere a znovu
    vytvoří (iframe se načte znovu). Např. `previewKey` na chvíli `null`
    (`wide` z `cardWidth`, `source`) → `attachmentGroups = []`;
  - nové objekty příloh při každém přepočtu (`previewModel()` vrací
    `{...attachment, group}`) → `selected` je nový objekt a
    `AttachmentFile` / `AttachmentPreview` si soubor stáhne znovu (nové
    object URL);
  - efekt `onPreviewChange` ve `FormEditor` běží při každém novém objektu
    `source` (`formPreviewSource()` vrací nový objekt při změně
    `currentId`) a hostitel dostane nový `previewInfo`.
- Cíl: listování ‹ › v dialogu řádku se náhledu nedotkne — žádný nový
  dotaz na přílohy, žádné nové stažení souboru, tentýž `<iframe>` se
  stejným `src`, vybraná záložka přílohy (u dokladu se dvěma PDF) zůstane.
  Totéž po uložení řádku (rodič se přenačte a pošle nový objekt
  `previewSource` se stejným záznamem).
- Je-li příčina v čisté funkci (identita zdroje, stabilní klíč), přidat
  test. Příčinu a opravu zapsat do *Výsledek doplnění* níže.

### C. Dokumentace a nápověda

- `docs/design-system.md` §10 (šířka obsahových modalů: velké podle okna,
  pod `73rem` dnešní `clamp()`, D178, D179), §12 *Formulář s náhledem
  přílohy* (velikost už nezávisí na zdroji náhledu; nový doklad je velký
  hned).
- `docs/edit-forms.md` kap. 9 *Velikost modalu*, kap. 29; `docs/frontend.md`
  (odstavec o velkém modalu); `CLAUDE.md`, pokud velikost zmiňuje.
- `help/faktury-prijate/dokonceni-dokladu.md`: věta „U nového dokladu se
  náhled objeví až po prvním uložení — tehdy se formulář i zvětší.“ →
  bez zvětšení (náhled se po uložení jen objeví vedle polí).
- `**Stav:**` tohoto tasku, `python3 scripts/tasks-index.py`.

### Commity doplnění

7. `fix(frontend): velikost obsahových modalů jen podle okna (#209, D178, D179)` — A
8. `fix(frontend): PDF v dialogu řádku neproblikává při listování (#209)` — B
9. `docs: velikost obsahových modalů podle okna (#209, D178, D179)` — C, `**Stav:**`, `tasks-index.py`

### Ověření doplnění

```bash
cd frontend && npm test && npm run build
python3 scripts/check-css-units.py && python3 scripts/check-css-tokens.py
```

V prohlížeči (Firefox i Chromium):

- okno 1440 px: uložený doklad, osoba, položka číselníku — modal se otevře
  rovnou velký, bez probliknutí menší velikosti;
- **Nový doklad**: velký hned; po prvním uložení s PDF se jen objeví sloupec
  náhledu, velikost se nezmění;
- dashboard → Otevřít doklad (modal detailu): stejná velikost jako
  formulář, s PDF rozdělený jako dosud;
- dialog řádku: ‹ › přes několik řádků — PDF neproblikne, v síti žádný nový
  dotaz ani stažení; u dokladu se dvěma PDF vybraná záložka zůstává;
  po uložení řádku taky bez probliknutí;
- okno 1167 a 1100 px: dnešní velikost formuláře i detailu; telefon
  beze změny.

### Výsledek doplnění

Implementováno 2026-12-16, tři commity podle seznamu výše.

**A. Velikost.** Nová čistá funkce `contentModalSize(šířka okna, písmo
kořene, meze)` v `components/ui/contentModalSize.js`; meze předává volající
jako `CONTENT_MODAL_LIMITS` ze `stores/layout.svelte.js` (práh
`DETAIL_SPLIT_MIN` a stropy `FORM_PREVIEW_MAX_*` tak zůstaly ve storu, kde
je hlídá `check-css-units.py` — skript se změnil jen v textech). Volá ji
`FormDialog` i `ViewerDetailModal`; oba čtou šířku okna hned při vzniku
komponenty, ne až z první události. `eligible` zaniklo ve `FormDialog`,
v `onPreviewChange` i v typu `PreviewInfo`. Test `contentModalSize.test.mjs`
(hrana 1167 / 1168 px, písmo 20 px → hrana 1460 px, nespočitatelný vstup).

**B. Probliknutí PDF — příčina.** Měřeno v Chromiu (`MutationObserver`
a síť): při každém ‹ › v dialogu řádku se **dvakrát znovu stáhl soubor
přílohy** a `<iframe>` vznikl nový s jiným `src` (object URL). Dotaz na
`attachment-preview` se neopakoval a sloupec `.shpd-modal__side` ani
`aside.shpd-att-preview` nezanikly — první podezřelý (`split` na okamžik
`false`) to tedy nebyl. Řetěz byl:

1. `FormEditor` hlásil hostiteli stav náhledu efektem, který četl i objekt
   zdroje (`eligible: source != null`); jiný řádek = nový objekt zdroje
   téhož dokladu → nové hlášení (třetí podezřelý), po načtení řádku ještě
   jednou;
2. `FormDialog` držel hlášení v hlubokém `$state`, takže přílohy dostaly
   při každém hlášení nové proxy objekty;
3. `AttachmentFile` spouštěl stažení efektem nad propem `id` — prop čte
   výraz rodiče (`selected.id`) a efekt se spustil, i když hodnota id
   zůstala stejná.

**Oprava.** Rozhodující je bod 3: `AttachmentFile` čte id přes derivaci nad
primitivem (`$derived(id)`), stejná hodnota se dál nešíří a soubor se znovu
nestahuje. Ověřeno samostatně — s touto jedinou změnou a původním
`FormDialog` probliknutí zmizelo. K tomu `FormDialog` drží stav náhledu
v `$state.raw` (bod 2) a hlášení při změně zdroje odpadlo se zánikem
`eligible` v části A (bod 1). Příčina je v reaktivitě komponent, ne
v čisté funkci — unit test k ní není, hlídá ji komentář v `AttachmentFile`
a dokumentace.

**Automatický proklik** (Playwright, Chromium, volný zdroj dat se sadou
it-servis; zápisy na server zablokované nebo podvržené):

- okno 1440 × 800, rozměr karty vzorkovaný po snímcích od vzniku: uložený
  doklad s PDF, doklad bez přílohy, **nový doklad**, osoba, účet rozvrhu —
  jediná hodnota 1392 × 752 od prvního snímku; dialog řádku 1332 × 692;
- hrany: 1920 → 1872 × 1032, 2560 → 1920 × 1252, 1168 → 1120 × 752 (velký,
  s náhledem), 1167 a 1100 → běžná velikost bez náhledu; písmo 20 px: okno
  1440 běžná velikost, 1460 velký; telefon 390 px přes celou obrazovku;
- modal detailu z dashboardu (Otevřít e-mail): 1440 → 1392 × 752, 1920 →
  1872 široký, 1167 a 1100 → běžná velikost;
- dialog řádku, ‹ › čtyřikrát vpřed a dvakrát zpět: tentýž `<iframe>` se
  stejným `src` v řádku i v dokladu, žádný požadavek na síti; při otevření
  jeden dotaz na přílohy a jedno stažení souboru za dialog;
- doklad se dvěma PDF (druhá příloha podvržená v odpovědi): vybraná druhá
  záložka i `<iframe>` při listování zůstávají;
- uložení řádku (podvržená odpověď uložení): doklad se přenačte, jeho
  `<iframe>` zůstává, žádný dotaz na přílohy ani stažení.

**Automaticky neověřeno:** Firefox (Playwright tu má jen Chromium), modal
detailu **s PDF** z dashboardu (kartu s takovou akcí se v sadě nepodařilo
otevřít — rozvržení detailu se neměnilo), skutečné první uložení nového
dokladu s přílohou a Přidat a pokračovat v dialogu řádku.

**Ruční ověření doplnění (Firefox, 2026-12-16):** nový doklad má od
otevření stejný modal jako uložený, Uložit velikost nemění a po prvním
uložení s PDF se jen objeví náhled; ‹ › a Přidat a pokračovat v dialogu
řádku bez probliknutí PDF; dashboard → Otevřít doklad: stejná velikost,
PDF vpravo. Regrese `AttachmentFile`: ruční přepínání záložek dvou PDF,
přechod na jiný doklad v seznamu, obnova náhledu a dlaždic v tabu
Přílohy, přechod v review („Projít frontu“) — vždy správný soubor.

## Pasti

- **Zpětná vazba měření.** Dnešní `FormEditor` měří sám sebe. Po přesunu
  sloupce do `Modal` je `FormEditor` jen levý sloupec (~696 px < `70rem`)
  → rozdělení by se zrušilo, formulář by se rozšířil, zase rozdělil…
  Rozdělení se řídí šířkou **karty**, velikost karty šířkou **okna**
  (U3). Žádné z nich nezávisí na rozdělení.
- **`Modal` je všude.** Bez `side` nesmí změna pohnout s žádným dialogem —
  zkontrolovat aspoň potvrzovací dialog, review, detail v modalu
  a průvodce. Výchozí `maxHeight` musí dát přesně dnešní `90vh`.
- **`calc()` s `min()`.** `cardStyle` skládá `calc(${width} - …px)`. Vnořit
  `min(…)` do `calc()` jde, ale zápis s `var()` uvnitř ověřit v obou
  prohlížečích. Mobilní `!important` pravidla pod `48rem` musí dál vyhrát.
- **Výška `dvh`.** `100dvh` je ve všech cílových prohlížečích. Fallback
  `100vh` stačí jako druhá deklarace jen v CSS, inline styl ji nemá —
  pokud by bylo potřeba, dát `vh`.
- **Okamžik zvětšení (U3).** Způsobilost formuláře záznamu se zná až po
  `meta`. Neměnit velikost později než v tu chvíli (žádná druhá změna po
  načtení příloh) — D171 je právě o tom.
- **Sticky hlavička se dvěma řádky.** `position: sticky` na `thead` (ne na
  `th`). S `border-collapse: separate` (dnešní tabulka) funguje v Chromiu
  i Firefoxu. Ověřit rolování dlouhého dokladu.
- **`colspan` posledního čísla.** Bez něj jsou čísla v dolní lince užší
  o sloupec akcí (~148 px) a popisky „Cena/jednotka“, „Celkem s DPH“ se
  nevejdou.
- **Hover a `docState_*` přes dvě `<tr>`.** Hover na `tbody:hover > tr >
  td`. Globální `.docState_archive` / `.docState_trash` patří na obě
  `<tr>`.
- **E2E a unit testy se `subtable-row`.** V režimu dvou linek je `testid`
  na `<tbody>`. Selektory, které čekají `<tr>`, upravit nebo ověřit, že
  jedou na šířce nad prahem.
- **Zděděný zdroj jen ze sub-tabulky.** `LookupInput` otevírá `FormDialog`
  jiné tabulky — nesmí dostat `previewSource`, jinak by úprava partnera
  ukazovala PDF dokladu.
- **Společné skrytí.** Skrytí v dialogu řádku skryje náhled i v dokladu
  pod ním (jedna volba formuláře, U14 z #202). To je záměr, ne chyba.
