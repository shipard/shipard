# Design system — sidebar: skrytí do proužku, vysunutí najetím, nastavitelná šířka

**Stav:** hotovo — 2026-12-21 (#218 D216–D223, U1–U9, 3 commity; odchylky viz Odchylky), ručně ověřeno ve Firefoxu a Chromu 2026-12-21 (body 1–10), #218 uzavřené; odlišení sidebaru v tmavém vzhledu → #221

## Kontext / Cíl

Sidebar (výchozí shell `sidebar`) má dnes pevnou šířku `16.25rem`
a sbaluje se na pás ikon `3rem` (`NavIconStrip`). Sbalený stav se
nepamatuje. Na notebooku chybí místo pro obsah.

**Cíl:**

1. Sbalení = úplné skrytí. U levého okraje zůstane proužek `0.5rem`
   v barvě sidebaru (D216).
2. Najetí myší na proužek vysune sidebar jako překryv přes obsah (D217).
3. Ctrl+B / ⌘B přepíná skrytý a připnutý sidebar (D218).
4. Šířka se mění sdíleným táhlem z #212; tažení pod minimum sidebar skryje
   (D219).
5. Skrytí i šířka se pamatují pro zařízení a zdroj dat (D221).

**Mimo rozsah:**

- telefon (drawer), classic a wild shell — beze změny (D222);
- připínání položek v sidebaru — samostatná issue;
- seznam vieweru — chování táhla beze změny (D223 mění jen sidebar).

## Návaznost

- **#218** — D216–D223 (tělo issue)
- **#212** — `tasks/design-system-list-width.md`: `ui/PanelResizer.svelte`,
  `utils/panelWidth.js`, `utils/storedPanelWidth.js`,
  `stores/viewerListWidth.svelte.js` (vzor storu), třída
  `shpd-panel-resizing`
- **#160** D121 — zásobník vrstev (`utils/layerStack.js`), Esc jen přes něj
- **#177** — `docs/native-bridge.md` §2.7 vyhrazené zkratky,
  `NATIVE_RESERVED_SHORTCUTS`
- `tasks/sidebar-collapsed-icons.md` — pás ikon a zrušené vysunutí nad
  ním (srpen 2026); tento task obojí nahrazuje

## Před implementací přečti

- `docs/design-system.md` §8 *Sidebar*, *User dropdown v patce
  sidebaru*, *Nastavitelné panely*, *Zavírání vrstev*, *Responzivita*;
  §3 *Sidebar* (tokeny barev), §10 *Pevné rozměry a layout tokeny*
- `docs/frontend.md` §4 *Aplikační shell* — *Shelly*, *Sidebar —
  struktura*, *Sidebar — kolapsibilní*
- `docs/ui-shells.md` §4 *Shell kontrakt*, §5 *Sdílené primitivy chrome*
- `frontend/src/components/layout/Sidebar.svelte`,
  `components/shells/SidebarShell.svelte`,
  `components/layout/AppShell.svelte` (Ctrl/Cmd+K, `themePanelLeftOffset`),
  `components/layout/ThemePanel.svelte`
- `frontend/src/components/chrome/NavIconStrip.svelte`, `ModeBackBar.svelte`,
  `UserMenu.svelte` (`compact`, `fixedFlyout`, `left:
  calc(var(--shpd-sidebar-width) …)`)
- `frontend/src/components/ui/PanelResizer.svelte`,
  `utils/panelWidth.js`, `utils/storedPanelWidth.js`, `utils/storedFlag.js`
- `frontend/src/utils/paletteShortcut.js`, `frontend/src/native/contract.js`,
  `frontend/tests/Unit/native/contract.test.mjs`
- `frontend/src/utils/layerStack.js`, `tests/Unit/escapeUsage.test.mjs`

## Rozhodnutí (potvrzená v #218)

- ✓ **D216** Sbalení = úplné skrytí, pás ikon zaniká. U levého okraje
  proužek asi `0.5rem` v barvě sidebaru, bez ikony, s nápovědou „Zobrazit
  sidebar (Ctrl+B)“. Obsah dostane zbytek šířky.
- ✓ **D217** Najetí myší na proužek s prodlevou asi 0,3 s vysune sidebar
  jako překryv přes obsah, obsah se neposune. Odjetí myši, výběr položky
  nebo Esc ho schová. Tlačítko **Připnout** v hlavičce ho vrátí natrvalo;
  klik na proužek ho připne rovnou. Na dotyku jen klik.
- ✓ **D218** Ctrl+B / ⌘B přepíná skrytý ↔ připnutý sidebar.
- ✓ **D219** Šířka táhlem z #212: výchozí `16.25rem`, nejméně `12.5rem`,
  nejvýš `25rem`, dvojklik = výchozí. Tažení pod minimum sidebar skryje;
  tažením z proužku se ukáže.
- ✓ **D220** Dlouhé názvy se zalamují, bez tří teček.
- ✓ **D221** Skrytí i šířka se pamatují pro zařízení a zdroj dat.
- ✓ **D222** Jen sidebar shell na desktopu.
- ✓ **D223** Zvýraznění hrany při tažení je na sidebaru světlou barvou,
  seznam vieweru beze změny.

## Upřesnění v tasku (schválená 2026-12-21, komentář v #218)

- **U1 Tři stavy.** Sidebar je **připnutý** (v toku vedle obsahu,
  nastavená šířka), **skrytý** (jen proužek) nebo **vysunutý** (skrytý +
  překryv přes obsah). Pamatuje se jen připnutý / skrytý (D221) —
  vysunutí je vždy dočasné a po obnovení stránky ho nikdo nečeká. Na
  telefonu stav nic nedělá (drawer jako dnes) a uložená volba se nemění.
- **U2 Proužek (D216).** Samostatný `<button>` přes celou výšku, šířka
  nový token `--shpd-sidebar-strip-width: 0.5rem`, pozadí jako sidebar
  (`--shpd-sidebar-bg-image` / `--shpd-color-bg-sidebar` — vlastní vzhled
  barví i proužek). Bez ikony. `aria-label` a `title` z katalogu
  („Zobrazit sidebar (Ctrl+B)“ / „Show sidebar (Ctrl+B)“), fokus z
  klávesnice s obvyklým obrysem dovnitř. Při najetí se proužek nemění —
  odezvou je vysunutí.
- **U3 Vysunutí (D217).**
  - Otevře ho najetí ukazatele typu myš nebo pero (`pointerType`, ne
    dotyk) na proužek, které trvá **300 ms**. Odjetí z proužku dřív
    časovač zruší.
  - Překryv je `Sidebar` v nastavené šířce u levého okraje okna nad
    obsahem (pod modaly a paletou, nad draweru detailu), se stínem
    vpravo. Obsah se neposune. Krátké vysunutí zleva (150 ms), při
    `prefers-reduced-motion` bez animace.
  - Schová ho: odjetí ukazatele z překryvu (i z proužku pod ním) na
    **300 ms**, výběr položky navigace, Esc (překryv je nedočasná
    vrstva zásobníku, druh `panel`), klik mimo něj, otevření palety
    a otevření bočního chatu z jeho hlavičky.
  - **Nezavírá se**, dokud je nad ním otevřená jiná vrstva zásobníku
    (uživatelské menu, bublina) — uživatelské menu vyjíždí mimo překryv
    a ukazatel na něm by ho jinak zavřel. Zavře se až po zavření té
    vrstvy, pokud ukazatel není nad překryvem.
  - V hlavičce je místo tlačítka Skrýt tlačítko **Připnout** (ikona
    připínáčku + text) — připne sidebar (stav připnutý, U1).
  - Klik na proužek (i před uplynutím 300 ms) sidebar rovnou připne.
- **U4 Zkratka (D218).** Ctrl+B / ⌘B v `AppShell` vedle Ctrl/Cmd+K, jen
  když je efektivní shell `sidebar` a nejde o telefon. Přepíná připnutý
  ↔ skrytý; z vysunutého připne. **Nereaguje jen v `contenteditable`**
  (editor formátovaného textu — tam je Ctrl+B tučné písmo), v `input`
  a `textarea` funguje: po otevření vieweru je fokus v hledání (#215)
  a zkratka by jinak nešla použít. Klávesa jako konstanta vedle klávesy
  palety (`utils/paletteShortcut.js` → přejmenovat na
  `utils/shellShortcuts.js`, nebo nový soubor), test v
  `native/contract.test.mjs` hlídá, že `b` není v
  `NATIVE_RESERVED_SHORTCUTS`; `docs/native-bridge.md` §2.7 doplnit, že
  ⌘B patří webové aplikaci. `preventDefault()` — ve Firefoxu by Ctrl+B
  jinak otevřel postranní panel záložek.
- **U5 Šířka a táhlo (D219, D223).**
  - Konstanty ve `stores/layout.svelte.js`: `SIDEBAR_WIDTH = '16.25rem'`
    (dnešní `--shpd-sidebar-width`), `SIDEBAR_MIN_WIDTH = '12.5rem'`,
    `SIDEBAR_MAX_WIDTH = '25rem'`; `check-css-units.py` je hlídá jako
    konstanty seznamu.
  - Táhlo `PanelResizer` na pravé hraně připnutého sidebaru **i
    vysunutého překryvu**. Tažení překryvu sidebar připne v nové šířce.
  - Strop táhla `min(25rem, okno / 2)`; uložená širší šířka se při
    kreslení ořízne na polovinu okna a neukládá se (vzor #212 U1).
  - **Skrytí tažením:** když ukazatel při tažení klesne pod **polovinu
    minima** (`6.25rem`), sidebar se živě schová do proužku; mezi
    polovinou a minimem zůstává na minimu. Návrat nad polovinu ho v témže
    tažení zase ukáže. Puštění ve skrytém stavu = skrytý (uloží se);
    šířka se nemění — po znovuzobrazení má sidebar poslední nastavenou
    šířku, ne minimum.
  - **Tažení z proužku:** stisk na proužku a pohyb doprava o víc než
    `0.25rem` zruší časovač vysunutí a sidebar se ukáže v šířce podle
    ukazatele (nejméně minimum); puštění = připnutý v té šířce. Stisk
    bez pohybu = klik (U3).
  - `PanelResizer` dostane nepovinné `collapseBelow` (rem) a
    `onCollapse(live)` — bez nich se chová jako dnes (seznam). Zvýraznění
    hrany je CSS proměnná `--shpd-panel-resizer-color` (výchozí
    `--shpd-color-primary`), sidebar ji nastaví na
    `--shpd-color-text-sidebar-muted` (D223). Nápověda táhla „Šířka
    sidebaru — táhněte myší, dvojklik vrátí výchozí“.
- **U6 Uložení (D221).** Store `stores/sidebarPanel.svelte.js` (vzor
  `viewerListWidth.svelte.js`): šířka pod klíčem `shpd_sidebar_width`
  přes `storedPanelWidth.js` (výchozí = žádný klíč), skrytí pod klíčem
  `shpd_sidebar_hidden` (`'1'` / žádný klíč, vzor `storedFlag.js`), oba
  s příponou zdroje dat na dev serveru (`panelWidthKey`). Jedna hodnota
  pro všechny módy (aplikace, Nastavení, účet).
- **U7 Šířka pro ostatní prvky.** Globální token `--shpd-sidebar-width`
  zůstává výchozí hodnotou v `variables.css`. Skutečnou šířku nastaví
  `Sidebar` inline na svůj kořen (`--shpd-sidebar-width: <šířka>rem`),
  takže ji dědí fixní nabídka `UserMenu` v patce.
  `SidebarShell.themePanelLeftOffset` počítá z hodnoty storu: připnutý
  `calc(<šířka>rem + space-sm)`, skrytý `calc(var(--shpd-sidebar-strip-width)
  + space-sm)`.
- **U8 Co zaniká.** `NavIconStrip.svelte` (jediný uživatel je
  `Sidebar`), varianta `compact` v `ModeBackBar` (jen pro sbalený sidebar),
  stav `collapsed` v `Sidebar` / `SidebarShell` a s ním CSS
  `.shpd-sidebar--collapsed`, druhá lupa a chat ve sbaleném pásu.
  `UserMenu compact` zůstává (wild shell). Token
  `--shpd-sidebar-width-collapsed` zůstává, jen pokud ho dál používá
  `SectionRail` — pak ho přejmenovat podle účelu, nebo nechat
  s komentářem.
- **U9 Hlavička sidebaru.** Připnutý: lupa, chat, **Skrýt sidebar**
  (ikona dnešního sbalení, `title` „Skrýt sidebar (Ctrl+B)“). Vysunutý:
  lupa, chat, **Připnout** (U3). Názvy položek se zalamují jako dnes
  (D220) — ověřit, že se nezalamuje nadpis skupiny s odznakem stavu.

## 1. Store, konstanty, zkratka (U4–U6)

- `stores/layout.svelte.js` — konstanty U5; token
  `--shpd-sidebar-strip-width` ve `variables.css`.
- `stores/sidebarPanel.svelte.js` — `{ pinned | hidden }`, uložená šířka,
  meze, `toggle()`, `hide()`, `pin()`, `setWidth()`.
- Klávesa zkratky (U4), test vyhrazených zkratek, `check-css-units.py`.
- Testy (`frontend/tests/Unit/`): ořez šířky na polovinu okna, skrytí
  pod polovinou minima, návrat nad ni, šířka po znovuzobrazení,
  ukládání a mazání klíčů, zkratka (`b` s Ctrl/⌘ ano, bez modifikátoru
  ne, v `contenteditable` ne, v `input` ano — čistá funkce nad
  událostí a cílem).

## 2. Táhlo a sidebar (U2, U3, U5, U7–U9)

- `PanelResizer`: `collapseBelow`, `onCollapse`, CSS proměnná barvy (U5).
  Seznam vieweru se nesmí změnit (testy #212 zelené).
- `SidebarShell` + `Sidebar`: tři stavy (U1), proužek (U2), překryv
  (U3) s vrstvou zásobníku, táhlo na hraně připnutého sidebaru
  i překryvu, tažení z proužku, inline `--shpd-sidebar-width` (U7),
  hlavička (U9), úklid (U8).
- `AppShell`: zkratka (U4); `themePanelLeftOffset` (U7).
- i18n `cs` / `en`: `sidebar.show`, `sidebar.hide`, `sidebar.pin`,
  `sidebar.widthLabel`, `sidebar.widthTitle` (texty U2, U5, U9);
  `npm run check:i18n`.

## 3. Dokumentace a kontroly

- `docs/design-system.md` §8 *Sidebar* (tři stavy, proužek, vysunutí,
  zkratka), §8 *Nastavitelné panely* (sidebar jako druhý panel, skrytí
  tažením, barva zvýraznění na tmavém panelu — D223), *Zavírání vrstev*
  (vysunutý sidebar), §10 tokeny a konstanty, §14 soubory.
- `docs/frontend.md` §4 — *Sidebar — kolapsibilní* přepsat (pás ikon
  zanikl), `docs/ui-shells.md` §5 (`NavIconStrip` pryč), `CLAUDE.md`
  zmínky, `docs/native-bridge.md` §2.7 (U4).
- `help/`: stránka o ovládání aplikace / navigaci, pokud existuje —
  věta o skrytí, Ctrl+B a změně šířky. Nová stránka se nezakládá.
  `python3 scripts/help-index.py --check`.
- `npm test`, `npm run check:i18n`, `npm run build`,
  `python3 scripts/check-css-units.py`, `python3 scripts/tasks-index.py`.

## Commity

1. `feat(frontend): stav a šířka sidebaru, zkratka Ctrl+B (#218, U4–U6)`
2. `feat(frontend): skrytý sidebar s proužkem, vysunutí a táhlo šířky (#218, D216–D223)`
3. `docs: sidebar — skrytí, vysunutí, šířka (#218)` + `**Stav:**`

## Ověření

Ručně (Firefox, Chrome), sidebar shell, zdroj dat `free`:

1. Tlačítko Skrýt a Ctrl+B sidebar skryjí — zbude proužek, obsah se
   rozšíří (seznam vieweru podle #212). Ctrl+B / klik na proužek ho vrátí.
2. Najetí na proužek (po krátké chvíli) vysune překryv, obsah se nehne;
   odjetí, výběr položky, Esc a klik mimo ho schovají. Připnout ho připne.
3. V překryvu: uživatelské menu se otevře a překryv při přejetí do menu
   nezmizí; paleta a chat z hlavičky překryv zavřou.
4. Tažení hrany: meze `12.5rem`–`25rem`, dvojklik = výchozí; tažení pod
   polovinu minima sidebar skryje, zpět nad ni ukáže; po skrytí
   a znovuzobrazení má poslední šířku. Hrana zvýrazněná světlou barvou.
5. Tažení z proužku sidebar ukáže a připne; tažení hrany překryvu ho
   připne v nové šířce.
6. Obnovení stránky drží skrytí i šířku; jiný zdroj dat na dev serveru má
   výchozí stav.
7. Ctrl+B funguje s fokusem v hledání vieweru; v editoru formátovaného
   textu (e-mail k faktuře) dělá tučné písmo a sidebar nechá být; ve
   Firefoxu neotevře panel záložek.
8. Nastavení aplikace a účtu (tlačítko Zpět v sidebaru), vlastní vzhled
   (proužek v barvě sidebaru), panel vzhledu u okraje sidebaru
   v obou stavech.
9. Telefon, classic a wild shell beze změny; uložený skrytý stav na
   telefonu nevadí (drawer funguje).
10. Úzké okno (těsně nad `48rem`): skrytý i připnutý sidebar, ořez šířky
    na polovinu okna.

## Hotovo když

- [x] Tři stavy, proužek a vysunutí podle D216, D217, U1–U3
- [x] Ctrl+B / ⌘B podle D218, U4, zkratka v dokumentu vyhrazených zkratek
- [x] Šířka táhlem včetně skrytí tažením a tažení z proužku (D219, U5)
- [x] Skrytí a šířka uložené pro zařízení a zdroj dat (D221, U6)
- [x] Zvýraznění hrany na sidebaru světlou barvou, seznam beze změny (D223)
- [x] Pás ikon a `collapsed` odstraněné (U8)
- [x] Testy z kroku 1, `npm test`, `check:i18n`, `build`,
      `check-css-units.py` zelené
- [x] Dokumentace (krok 3)
- [x] Ruční ověření 1–10

## Ověřeno ručně (2026-12-21)

Firefox a Chrome, body 1–10 z Ověření — v pořádku:

1. skrytí tlačítkem a Ctrl+B / ⌘B, proužek, návrat klikem i zkratkou;
   Firefox neotevře panel záložek;
2. vysunutí najetím, překryv přes obsah, schování odjetím, Esc
   a výběrem položky, Připnout;
3. vysunutý sidebar drží s otevřeným uživatelským menu; paleta a chat
   ho zavřou;
4. tažení hrany: meze, světlé zvýraznění, dvojklik, skrytí pod polovinou
   minima a návrat v témže tažení, šířka po znovuzobrazení, Esc;
5. tažení z proužku i z hrany vysunutého sidebaru připne v nové šířce;
6. obnovení stránky drží stav i šířku, jiný zdroj dat má vlastní;
7. Ctrl+B s fokusem v hledání vieweru (text i fokus zůstanou);
   v editoru formátovaného textu (e-mail, komentář v Úkolech) tučné
   písmo a sidebar beze změny;
8. Zpět v Nastavení ve skrytém i vysunutém stavu, vlastní vzhled
   (i gradient), panel vzhledu u okraje v obou stavech;
9. nadpis sekce s odznakem v nejužším sidebaru na jednom řádku;
10. telefon (hamburger otevře celý sidebar i s uloženým skrytým stavem),
    wild shell včetně Nastavení (Ctrl+B a pamatování).

**Mimo rozsah:** v tmavém vzhledu se sidebar (připnutý i vysunutý) málo
odlišuje od seznamu a detailu — stín překryvu tam není vidět a pozadí jsou
blízko. Platilo i před #218, řeší se samostatně v #221.

## Odchylky

- **Text u Připnout jen od výchozí šířky** (U3, U9). V sidebaru užším
  než `16.25rem` má tlačítko jen ikonu připínáčku (s `title`
  a `aria-label`) — s textem zbyla z názvu aplikace v hlavičce jedna
  litera.
- **Panel vzhledu u vysunutého sidebaru** (U7). `themePanelLeftOffset`
  bere nastavenou šířku i ve vysunutém stavu, jinak by panel skončil pod
  překryvem; U7 jmenuje jen připnutý a skrytý.
- **Sidebar je jedna instance**, která se ve skrytém stavu nekreslí
  (`concealed`), ne dvě (připnutá a v překryvu) — rozbalení stromu
  a načtená navigace Nastavení tak skrytí přežijí. `UserMenu` se ve
  skrytém stavu odpojuje.
- **Token `--shpd-sidebar-width-collapsed` zanikl** (U8) — `SectionRail`
  ho nepoužíval (má `--shpd-rail-width`). Zanikla i ikona `iconExpand`.
- **`utils/paletteShortcut.js` → `utils/shellShortcuts.js`** — soubor
  nese obě zkratky shellu a `shortcutLabel()`.
- **Stín překryvu v tmavém vzhledu není vidět** (`--shpd-shadow-lg` je
  černá s 10 %); sidebar je tam od obsahu odlišený světlejším pozadím.
  Token stínu se kvůli tomu neměnil.

## Ověření skriptem (2026-12-21)

Chromium (Playwright), okno 1440 × 900, zdroj dat `free`, uživatel
`e2e`: skrytí tlačítkem a Ctrl+B, proužek `8 px` a fokus na něm,
vysunutí po 300 ms a zavření odjetím, Esc, klikem mimo, výběrem položky
a paletou, Připnout, klik na proužek, Ctrl+B z vysunutého, tažení hrany
(nejmenší šířka 200 px, živé skrytí pod polovinou minima a návrat,
puštění pod prahem se zachovanou šířkou, Esc při tažení, dvojklik),
tažení z proužku, obnovení stránky v obou stavech, Ctrl+B v hledání
vieweru (text i fokus zůstávají), uživatelské menu a panel vzhledu nad
vysunutým sidebarem, telefon bez proužku. Nadpisy skupin se při výchozí
ani nejmenší šířce nezalamují (zdroj dat bez odznaků stavu — s odznakem
zbývá ověřit ručně).

## Pasti

- **Překryv a vrstvy.** Uživatelské menu vyjíždí mimo překryv (fixní
  nabídka vpravo od sidebaru). Zavírání odjetím musí počkat, dokud je
  nad překryvem jiná vrstva (`layerStack` — `isTop()`), jinak menu zmizí
  pod rukou.
- **Časovače.** Otevření i zavření mají prodlevu; každé nové najetí nebo
  odjetí ruší ten druhý časovač. Při unmountu (přepnutí shellu, telefon)
  časovače zrušit a vrstvu odebrat.
- **Dotyk nevysouvá.** `pointerenter` přijde i z dotyku — vysouvat jen pro
  `pointerType` myš a pero. Klik / klepnutí připne.
- **Tažení z proužku vs. klik vs. vysunutí.** Stisk na proužku hned zruší
  časovač vysunutí; rozhoduje pohyb (víc než `0.25rem` = tažení).
- **`overflow: hidden` sidebaru** — táhlo je sourozenec sidebaru (vzor
  #212), ne jeho potomek. U překryvu totéž uvnitř obalu překryvu.
- **Žádná `transition` na šířce** při tažení (§8 Nastavitelné panely).
  Dnešní `transition: width 0.2s` sidebaru odstranit; přepnutí
  připnutý ↔ skrytý je okamžité.
- **Ctrl+B v editoru** — kontrolovat `isContentEditable` na cíli
  události (i potomka editoru), ne jen `document.activeElement`.
- **ThemePanel** se kreslí v `AppShell` — inline proměnnou ze sidebaru
  nedědí, proto offset jako hodnota z `SidebarShell` (U7).
- **Vlastní vzhled** barví sidebar inline tokeny na `<html>` — proužek
  i překryv musí použít stejné proměnné jako sidebar.
- **Uložený skrytý stav na telefonu** — drawer se otevírá hamburgerem
  a ve skrytém stavu nesmí zůstat prázdný ani úzký.
