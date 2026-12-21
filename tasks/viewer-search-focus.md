# Viewer — focus v hledání po otevření a zkratka „/“

**Stav:** hotovo — 2026-12-21 (#215 D210–D215, U1–U5, 3 commity vč. dvou oprav po prokliku; odchylky viz Jak to dopadlo), ručně ověřeno ve Firefoxu a na telefonu 2026-12-21 včetně oprav, #215 uzavřené

## Kontext / Cíl

Po otevření vieweru z menu není focus nikde — kdo chce hledat, musí
nejdřív kliknout do pole hledání. Focus má být rovnou v hledání, aby šlo
hned psát, a zkratka `/` má do hledání skočit odkudkoli ve vieweru.

**Mimo rozsah:** jiné zkratky, focus na stránkách mimo viewer (dashboard,
reporty, stránky modulů), změna pole hledání (#214).

## Návaznost

- **#215** — D210–D215
- **#214** — klíčová slova v hledání: `ViewerSearchField.focusSilently()`
  a nápovědný řádek (D208)
- **#213** — lišta vieweru (`ViewerBar`)
- **#160** — zavírání vrstev (`utils/layerStack.js`)

## Před implementací přečti

- `frontend/src/stores/navigation.svelte.js` — `navigate()`,
  `navigateToViewer()`, `navigateToPanel()`, `pendingRecordId` (vzor
  jednorázového hintu), `enterSettings()` / `exitSettings()`
- `frontend/src/components/shells/WildShell.svelte` — `handleTabNavigate`,
  `handleSelectSection`; `ClassicShell.svelte`, `SidebarShell.svelte`,
  `layout/Sidebar.svelte`, `stores/palette.svelte.js` (volání `navigate`)
- `frontend/src/components/viewer/Viewer.svelte` (init po změně `tab`,
  konzumace `pendingRecordId`), `ViewerBar.svelte`,
  `ViewerSearchField.svelte` (`focusSilently`)
- `frontend/src/utils/layerStack.js`, `utils/paletteShortcut.js`,
  `components/layout/AppShell.svelte` (globální zkratka palety — vzor)
- `docs/native-bridge.md` §2.7 (vyhrazené zkratky — `/` nekoliduje)
- `docs/design-system.md` §8 *Lišta vieweru a filtry*, *Zavírání vrstev*

## Rozhodnutí (potvrzená v #215)

- ✓ **D210** Focus do hledání při otevření vieweru navigací: sidebar,
  paleta příkazů, menu Nastavení, záložka ve wild shellu.
- ✓ **D211** Ne při prokliku z jiného záznamu (dashboard, chat, Přehled
  firmy, akce detailu) a ne při návratu na už otevřený viewer.
- ✓ **D212** Při načtení stránky rovnou na vieweru taky (dnes aplikace po
  načtení otevírá dashboard — platí, až to půjde).
- ✓ **D213** Ne na dotykovém zařízení bez myši (`hover: none` a
  `pointer: coarse`) — tablet s klávesnicí a trackpadem focus dostane.
- ✓ **D214** Až po vykreslení lišty; ne, když uživatel mezitím klikl jinam
  nebo je otevřená vrstva (modal, paleta, bublina). Automatický focus
  neotevře nápovědný řádek (#214 D208).
- ✓ **D215** Zkratka `/` skočí do hledání odkudkoli ve vieweru — ne při
  psaní do pole, editoru nebo formuláře, ne s Ctrl / Alt / Cmd, ne při
  otevřené vrstvě; ve wild shellu jen viditelný viewer.

## Upřesnění v tasku (schválená 2026-12-21, komentář v #215)

- **U1 Odkud se pozná „navigace“.** Jednorázový hint
  `pendingSearchFocus` v `navigationStore` (vzor `pendingRecordId`):
  - `navigate(item, { focusSearch = true } = {})` ho nastaví;
    `navigateToViewer`, `navigateToPanel`, `navigateToReport`,
    `navigateToPage` ho vynulují;
  - **wild shell:** klik na záložku (`handleTabNavigate`) i přepnutí na
    jinou sekci v liště vlevo (`handleSelectSection`) = navigace → focus,
    pokud se otevře viewer (záložka AI asistenta hledání nemá). Klik na
    sekci, která už je aktivní, nic nenaviguje (`navigate` se nevolá) —
    focus se nemění;
  - jediný „návrat“ je přepnutí Aplikace ↔ Nastavení (`enterSettings` /
    `exitSettings`) — `navigate` nevolá, vrácený viewer focus nedostane;
  - Viewer hint vyzvedne a vynuluje při inicializaci nového `tab`
    (jako `pendingRecordId`), takže se neuplatní podruhé.
- **U2 Kdy přesně (D213, D214).** Viewer po načtení meta a vykreslení lišty
  (`tick()`) zavolá `ViewerBar.focusSearch()` →
  `ViewerSearchField.focusSilently()`, jen když platí čistá funkce
  `shouldAutoFocusSearch({ pending, touchOnly, activeElement, hasLayer })`:
  - hint je nastavený;
  - zařízení není jen dotykové (`matchMedia('(hover: none) and (pointer:
    coarse)')`);
  - `document.activeElement` je `body`, nebo prvek navigace, odkud se
    přišlo (sidebar, lišta sekcí a záložek wild shellu) — ne pole nebo
    tlačítko v obsahu (uživatel mezitím klikl jinam);
  - není otevřená žádná vrstva — `layerStack.js` dostane `hasAnyLayer()`.
  Telefonní rozvržení s myší (úzké okno na počítači) focus dostane —
  rozhoduje dotyk, ne šířka.
- **U3 Zkratka `/` (D215).** Posluchač `keydown` ve `Viewer.svelte` (jen
  vykreslený viewer; ve wild shellu je vidět vždy jeden). Čistá funkce
  `isSearchShortcut(event, activeElement)`: `event.key === '/'`, bez
  Ctrl / Alt / Meta (Shift povolený — na české klávesnici je `/` přes
  Shift), ne `isComposing`, ne když je focus v `INPUT`, `TEXTAREA`,
  `SELECT` nebo `contenteditable`; k tomu `!hasAnyLayer()`. Po zkratce
  `preventDefault()` a **běžný focus** (ne `focusSilently`) — uživatel
  hledat chce, takže se nápovědný řádek u prázdného pole ukáže jako po
  kliknutí. Text v poli se označí (`select()`), aby šlo rovnou psát nový.
- **U4 Kde je kód.** `utils/viewerSearchFocus.js` (`shouldAutoFocusSearch`,
  `isSearchShortcut`, `isTouchOnly`) + `tests/Unit/viewerSearchFocus.test.mjs`;
  `hasAnyLayer()` v `layerStack.js` + test; hint v `navigationStore`.
- **U5 Dokumentace.** `docs/design-system.md` §8 *Lišta vieweru a filtry* —
  odstavec Focus a zkratka (D210–D215); `docs/frontend.md` — hint
  `pendingSearchFocus` vedle `pendingRecordId`; `help/seznamy.md` — po
  otevření se dá hned psát, zkratka `/`.

## Co je potřeba udělat

1. `navigationStore`: `pendingSearchFocus`, parametr `focusSearch`
   u `navigate()`, nulování v `navigateTo*` (U1).
2. `layerStack.js`: `hasAnyLayer()`.
3. `utils/viewerSearchFocus.js` + testy (U2–U4):
   - auto focus: hint × dotyk × `activeElement` (body, sidebar, záložka,
     pole v obsahu) × vrstva;
   - zkratka: `/` ano, Shift+`/` ano, Ctrl / Alt / Meta ne, v inputu /
     textarea / select / contenteditable ne, `isComposing` ne.
4. `ViewerBar.focusSearch({ silent })` → pole hledání v plné, kompaktní
   i telefonní liště; `Viewer.svelte` — vyzvednutí hintu a focus po
   vykreslení lišty, posluchač zkratky.
5. Dokumentace (U5); `npm test`, `npm run build`,
   `python3 scripts/help-index.py --check`, `python3 scripts/tasks-index.py`.

## Commity

1. `feat(frontend): focus v hledání po otevření vieweru a zkratka / (#215, D210–D215)`
2. `docs: focus v hledání a zkratka / (#215)` + `**Stav:**`

## Ověření

Ručně (Firefox, Chrome; telefon), zdroj dat `free`:

1. Klik v sidebaru na Přijaté faktury → kurzor v hledání, jde hned psát,
   nápovědný řádek se neotevře; klik do pole ho otevře.
2. Paleta příkazů (Ctrl+K) → viewer → focus v hledání.
3. Nastavení → Kurzovní lístky (nebo jiný viewer v Nastavení) → focus;
   zpět do aplikace → vrácený viewer focus nedostane.
4. Wild shell: klik na záložku → focus; přepnutí na jinou sekci vlevo,
   která otevře viewer → focus; sekce s AI asistentem → nic; klik na už
   aktivní sekci → nic se nemění.
5. Proklik z dashboardu, Přehledu firmy a z akce detailu (Otevřít
   v deníku) → bez focusu.
6. Rychlý klik na řádek hned po otevření → focus se nevrací do hledání.
7. `/` v seznamu → focus v hledání s označeným textem a nápovědným řádkem;
   `/` při psaní v poli, v komentáři úkolu, ve formuláři a při otevřeném
   modalu nic neudělá; Firefox neotevře rychlé hledání.
8. Telefon a tablet ovládaný prstem: klávesnice se po otevření nevysune.
9. Úzké okno na počítači: focus v poli kompaktní lišty.

## Hotovo když

- [x] Focus po otevření navigací, ne po prokliku a návratu (D210–D212, U1)
- [x] Ne na dotyku, ne po kliknutí jinam, ne při vrstvě, bez nápovědného
      řádku (D213, D214, U2)
- [x] Zkratka `/` (D215, U3)
- [x] Testy (U4), `npm test`, `build` zelené
- [x] Dokumentace (U5)
- [x] Ruční ověření 1–9 (Firefox a telefon 2026-12-21, výsledek v Ověřeno ručně)

## Pasti

- **Firefox** má na `/` rychlé hledání na stránce (když focus není v poli).
  `preventDefault()` v `keydown` ho zastaví — ověřit ve Firefoxu.
- **Pozdní focus:** meta se načítá asynchronně; když uživatel mezitím
  klikne na řádek nebo otevře formulář, focus se mu nesmí vzít (U2 —
  kontrola `activeElement` a vrstev až v okamžiku focusu, ne při
  navigaci).
- **Měřicí kopie lišty** (`ViewerBar` v režimu `measure`) má vlastní pole
  hledání — focus musí jít do skutečného pole, ne do neviditelné kopie.
- **Telefon v emulaci** (úzké okno s myší) není dotykové zařízení —
  rozhoduje `matchMedia`, ne `layoutStore.isMobile`.
- **Klávesnice v sidebaru:** kdo prochází menu Tabem a Enterem, po otevření
  skončí v hledání — to je záměr (focus jde do hlavního obsahu); Shift+Tab
  ho vrátí do navigace.
- **Detail s rozepsaným komentářem** (`detailDirty`) — zkratka `/` je
  v `TEXTAREA`, takže se neuplatní; automatický focus nastává jen
  při otevření nového vieweru, kdy detail rozepsaný není.

## Jak to dopadlo

Implementováno 2026-12-21. Automaticky ověřeno: `npm test` (977 testů,
z toho 18 v `viewerSearchFocus.test.mjs` a dva nové v
`layerStack.test.mjs`), `build`, kontroly CSS, `help-index.py --check`
a scénář v prohlížeči nad demo sadou (Chromium, uživatel `e2e`, 46
kontrol): body 1–7 a 9 z oddílu Ověření, bod 8 v emulaci dotykového
zařízení (`hover: none` a `pointer: coarse`). Ručně zbývá Firefox —
rychlé hledání na `/` (bod 7) — a skutečný telefon a tablet (bod 8).

**Odchylky a upřesnění proti zadání:**

- **Hint jen pro položku, která otevře viewer, a nuluje ho přepnutí
  módu** (U1). `navigate()` se volá i pro stránku nastavení, dashboard
  a chat; hint by tam nikdo nevyzvedl a dostal by ho viewer, na který se
  uživatel vrátí (viewer → Nastavení → stránka Aplikace → zpět = focus
  proti D211). Rozhoduje `wantsSearchFocus()`; `enterSettings`,
  `exitSettings`, `enterAccount`, `exitAccount` a `exitToApp` hint nulují.
- **Pole hledání je v liště jedna instance** (U2, past Pozdní focus).
  Lišta ho kreslila ve dvou větvích režimu (plná × kompaktní); přepnutí
  režimu přichází z `ResizeObserver` až po načtení filtrů, tedy po focusu,
  a pole by zahodilo. Akce, hledání a přepínače se teď kreslí mimo větev
  režimu — focus i rozepsaný text přepnutí přežijí (i když lištu přepne
  filtr nastavený slovem, #214).
- **Vrstva, která překrývá práci — `hasBlockingLayer()`, ne
  `hasAnyLayer()`** (U2, U3). Detail v draweru a boční chat jsou
  v zásobníku vrstvy, ale pracuje se vedle nich (#160 D122, D123):
  s otevřeným chatem by viewer focus nikdy nedostal a `/` by nefungovalo
  v mřížce s otevřeným detailem. Nepočítá se proto nedočasný `panel`;
  modal, bublina, nabídka, paleta, panel vzhledu, drawer sidebaru i tažení
  hrany panelu focus zastaví.
- **„Prvek navigace“ = mimo obsah a není to pole** (U2). Místo značek na
  sidebaru, pásu classic shellu, railu a záložkách wild shellu nese jednu
  značku obsah (`<main data-content-area>`): focus uvnitř obsahu nebo
  v poli kdekoli = uživatel dělá něco jiného.
- **Tichý focus trvá, dokud uživatel do pole nesáhne** (D214). Návrat do
  okna prohlížeče pošle poli `focus` znovu — nápovědný řádek by se otevřel
  po každém přepnutí oken. `ViewerSearchField` si tichý focus pamatuje do
  kliknutí, psaní, šipky nebo opuštění pole.
- **Viewer skrytý pod záložkou AI wild shellu** (U3) zůstává namontovaný
  (`display: none`) i s posluchačem zkratky. `focusSearch()` vrací, zda
  pole focus dostalo, a `preventDefault()` se volá jen tehdy.
- **D212 platí hned:** `ensureDefaultActiveItem()` nastaví hint, když je
  výchozí položka po načtení viewer. Dnes je výchozí dashboard nebo
  portál, takže se neprojeví.
- **Zkratka navíc ignoruje** držené `/` (`repeat`) a stisk, který už
  spotřeboval někdo jiný (`defaultPrevented`).
- **Oprava po prokliku 2026-12-21 — kompaktní rozložení (wild shell):**
  návrat do sekce, jejíž viewer byl schovaný pod AI záložkou, focus
  nedával — poslední záložka sekce byla už aktivní položka, wild shell
  nenavigoval a viewer se neinicializoval. Nově okamžitý požadavek
  `searchFocusRequest` (`requestSearchFocus()`,
  `shouldRefocusShownViewer()`). Klik na už aktivní záložku navigaci dělá
  (viewer se inicializuje znovu) a focus dostane z hintu. Klik na sekci,
  která už je vidět, nic nedělá — focus zůstane na tlačítku sekce
  (rozhodnuto neřešit).
- **Stará odpověď meta focus nedává:** kdo během načítání přejde jinam,
  tomu se focus nevrací (pořadové číslo inicializace ve `Viewer.svelte`).

**Co se chová, jak říká zadání, a stojí za zmínku:**

- Klik na už otevřenou položku sidebaru viewer znovu inicializuje
  (hledání a výběr se vynulují jako dřív) — focus proto dostane.
- Wild shell: přepnutí na sekci, jejíž zapamatovaná záložka je pořád
  aktivní položkou, nic nenaviguje a viewer se jen znovu ukáže, jak byl —
  bez focusu (návrat, D211). Klik na tu záložku z AI asistenta naviguje
  a focus dá.

## Ověřeno ručně (2026-12-21)

Firefox a telefon, ukázkový zdroj dat:

- body 1–3, 5–8 v pořádku — sidebar (nápovědný řádek až po kliknutí),
  paleta, Nastavení (zpět do aplikace bez focusu), prokliky z upozornění,
  Přehledu firmy a majetku bez focusu, rychlý klik na řádek, zkratka `/`
  (v modalech a formulářích nereaguje — Firefox tam otevře své rychlé
  hledání, jako před tímto taskem), telefon bez klávesnice; boční chat
  a tabulka s detailem v draweru v pořádku;
- bod 4: klasické rozložení v pořádku; v kompaktním návrat do sekce po
  AI záložce focus nedával — opraveno (Jak to dopadlo);
- bod 9: mezi plnou a úzkou lištou text i focus zůstávají. Zúžení až na
  telefonní šířku vymění shell a viewer se vytvoří znovu (zmizí text,
  filtry i výběr) — chování z doby před tímto taskem, rozhodnuto neřešit.
- opravy proklikané 2026-12-21: v kompaktním rozložení návrat do sekce
  po AI záložce dává focus; klik na aktivní záložku (seznam se znovu
  načte) dává focus v klasickém i kompaktním rozložení. Klik na sekci,
  která už je vidět, focus nechá na tlačítku sekce (neřeší se).
