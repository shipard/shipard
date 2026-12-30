# Shipard — Frontend Architecture

## 1. Přehled

Shipard frontend je single-page aplikace (SPA) postavená na **Svelte 5**, která komunikuje s existujícím REST API. Aplikace se chová jako desktopová — bez klasické URL navigace, s interním stavem řídícím co je vidět.

### Principy

- **Server-driven UI** — server definuje strukturu (sloupce tabulek, pole formulářů, navigaci), klient renderuje podle schémat
- **Definovat, ne programovat** — nový modul = nová definice na serveru, zero práce na klientovi
- **Konzistentní UX** — uživatel se naučí prohlížeč tabulek a formuláře → umí celou aplikaci
- **Minimální klientská logika** — silná JS knihovna se základními komponentami, inteligentní renderery
- **Žádné URL routing** — stav navigace interně (sidebar, taby, dialogy), ne přes URL

### Technologický stack

| Komponenta | Technologie | Důvod |
|------------|------------|-------|
| UI framework | Svelte 5 | Kompiluje do čistého JS (žádný runtime), reaktivita bez boilerplate, blízké vanilla HTML/JS |
| Build tool | Vite | Nativní podpora Svelte, rychlý HMR pro vývoj |
| CSS | Vlastní (bez frameworku) | Plná kontrola, žádný overhead z nepoužívaných stylů |
| Ikony | Font Awesome (SVG/JS) | Tree-shakeable, jen použité ikony v bundle, inline SVG |
| HTTP klient | Fetch API | Nativní v moderních prohlížečích, nepotřebujeme knihovnu |
| State management | Svelte stores (runes) | Vestavěný v Svelte 5, nepotřebujeme externí knihovnu |

### Cílové prohlížeče

Chrome, Firefox, Edge a Safari (macOS i iPadOS) — poslední 2 roky. K tomu
WKWebView v nativní aplikaci Shipardu (macOS 26, iPadOS 26 a iOS 26; #177 D10, D36) —
aplikace z App Store může být starší než web, proto se obrazovky řídí
capabilities mostu, ne verzí aplikace (viz [13.5 Nativní most](#135-nativní-most)).
Žádná podpora IE nebo starších verzí.

### Jazyk

- **UI texty:** čeština (výchozí jazyk aplikace), s podporou vícejazyčnosti přes existující i18n systém
- **Kód a komentáře:** angličtina

---

## 2. Adresářová struktura

```
frontend/
├── package.json
├── vite.config.js
├── svelte.config.js
├── index.html
├── dev.html                            # Vstup vývojářského dashboardu /_dev/ (viz níže)
├── vite.dev.config.js                  # Druhý Vite config: base /_dev/, výstup public/_dev/
├── src/
│   ├── main.js                         # Bootstrap — mount Svelte app
│   ├── dev/                            # Vývojářský dashboard (samostatná SPA, česky): router, api, pages/, testing/
│   ├── App.svelte                      # Root — přepíná login/app shell
│   ├── api/
│   │   ├── config.js                   # Detekce DS ID z URL, API_BASE_URL
│   │   ├── client.js                   # HTTP klient (fetch wrapper s auth, refresh, retry)
│   │   └── auth.js                     # Login, refresh, logout (raw fetch)
│   ├── icons.js                        # Centrální registr ikon (importy, mapování, resolveIcon)
│   ├── native/                         # Most nativní aplikace (kap. 13.5) — čisté JS bez t() a api/client.js
│   │   ├── bridge.js                   # Obálka window.shipardNative: nativeCall, nativeInfo, onNativeEvent
│   │   ├── hostingList.js              # Seznam zdrojů dat z hostingu pro aplikaci: publishHostingList, clearHostingList
│   │   ├── externalAuth.js             # Přihlášení přes poskytovatele mostem auth.external: verifier, parseCallbackUrl, startProviderSignIn
│   │   ├── scanRouter.js               # Odběr čteček — zásobník odběratelů události shipard:scan
│   │   ├── contract.js                 # Seznamy kontraktu a validátory (validateInfo, validatePeripheral, validateError)
│   │   ├── bytes.js                    # base64 a UUID bez crypto.randomUUID
│   │   ├── escpos/                     # Náhled ESC/POS (decode.js), kódové stránky, zkušební účtenka
│   │   └── mock/                       # Simulace mostu pro vývoj — samostatný chunk (install.js, state.js, deviceKey.js)
│   ├── stores/
│   │   ├── native.svelte.js            # Most nativní aplikace: available, info, capabilities
│   │   ├── auth.svelte.js              # Auth stav (token, user, isAuthenticated)
│   │   ├── navigation.svelte.js        # Aktivní položka navigace
│   │   └── theme.svelte.js             # Light/dark/auto theme s persistencí
│   ├── components/
│   │   ├── ui/                         # Základní UI prvky
│   │   │   ├── Button.svelte
│   │   │   ├── Input.svelte
│   │   │   ├── NumberInput.svelte
│   │   │   ├── TextArea.svelte
│   │   │   ├── MarkdownEditor.svelte   # Pole s textem v Markdownu — editor WYSIWYG, ProseMirror načítá líně (#192, viz Editor Markdownu)
│   │   │   ├── MarkdownView.svelte     # Text v Markdownu jen ke čtení (typ obsahu `markdown`)
│   │   │   ├── Select.svelte
│   │   │   ├── Checkbox.svelte
│   │   │   ├── DateInput.svelte
│   │   │   ├── Icon.svelte             # Univerzální ikona (inline SVG z FA definition)
│   │   │   ├── Popover.svelte          # Plovoucí panel ukotvený k prvku (dočasná vrstva: klik mimo zavírá, Esc přes zásobník vrstev)
│   │   │   ├── KebabMenu.svelte        # Tlačítko ⋮ s bublinou akcí (jediný kebab aplikace, #155 D114)
│   │   │   ├── SplitButton.svelte      # Dělené tlačítko — hlavní akce a šipka s nabídkou variant téže akce (#199 D20)
│   │   │   ├── MenuItems.svelte        # Položky nabídky v bublině — sdílí KebabMenu a SplitButton
│   │   │   ├── AttachmentThumb.svelte  # Náhled přílohy — <img> z object URL, načítá se až poblíž viewportu
│   │   │   ├── AttachmentFile.svelte   # Původní soubor přílohy jako object URL pro <iframe> / <img> (snippet children(url))
│   │   │   └── Modal.svelte
│   │   ├── chrome/                     # Primitivy aplikačního chrome — shelly je komponují
│   │   │   ├── NavTree.svelte          # Rekurzivní renderer navigačního stromu
│   │   │   ├── SidebarStrip.svelte     # Proužek skrytého sidebaru — najetí vysune, klik připne, tažení zobrazí (#218)
│   │   │   ├── NavFlyoutStrip.svelte   # Pás uzlů úrovně 2 s Popover flyouty (classic)
│   │   │   ├── NavTabStrip.svelte      # Ikonové záložky uzlů úrovně 2 s dropdowny (wild)
│   │   │   ├── UserMenu.svelte         # Avatar + dropdown (nastavení, jazyk, odhlásit)
│   │   │   ├── BrandingHeader.svelte   # Ikona aplikace + logo
│   │   │   └── ModeBackBar.svelte      # „← Zpět do aplikace" v settings/account
│   │   ├── shells/
│   │   │   ├── index.js                # Registry shellů (jméno → komponenta)
│   │   │   ├── SidebarShell.svelte     # Výchozí shell (sidebar/drawer + content)
│   │   │   ├── ClassicShell.svelte     # Classic shell (horní menu + levý pás)
│   │   │   ├── classic/TopMenuBar.svelte # Horní menu classic shellu
│   │   │   ├── WildShell.svelte        # Wild shell (rail + záložky + AI asistent sekce)
│   │   │   └── wild/SectionRail.svelte # Svislý rail sekcí wild shellu
│   │   ├── layout/
│   │   │   ├── AppShell.svelte         # Globální starosti + resolver shellu
│   │   │   ├── Sidebar.svelte          # Sidebar — kompozice chrome primitiv
│   │   │   └── ContentArea.svelte      # Hlavní oblast — renderuje aktivní položku
│   │   ├── auth/
│   │   │   ├── AuthScreen.svelte       # Rám přihlašovacích obrazovek (karta, logo, nadpis)
│   │   │   ├── LinkConfirmScreen.svelte # Potvrzení připojení účtu pozvánkou
│   │   │   ├── SetPasswordScreen.svelte # Odkaz z e-mailu (pozvánka, nastavení hesla)
│   │   │   └── LoginScreen.svelte      # Přihlašovací obrazovka
│   │   ├── browser/
│   │   │   └── TableBrowser.svelte     # Generický prohlížeč tabulek
│   │   ├── viewer/
│   │   │   ├── Viewer.svelte           # Viewer shell (stav lišty, infinite scroll, detail)
│   │   │   ├── ViewerBar.svelte        # Lišta přes seznam i detail: stav, akce, hledání, filtry (#213)
│   │   │   ├── ViewerRow.svelte        # Jeden řádek seznamu (t1/t2/t3, stateStyle)
│   │   │   ├── ViewerDetail.svelte     # Detail panel: hlavička + taby s content bloky
│   │   │   ├── ViewerFilterButton.svelte # Tlačítko filtru s bublinou; ViewerFilterField = pole podle typu
│   │   │   └── ViewerFilterPanel.svelte  # Panel filtrů úzké lišty a telefonu
│   │   ├── actions/
│   │   │   ├── ActionHost.svelte       # Sdílený spouštěč akcí ze serveru — detail záznamu i stránka modulu (#194, viz Sdílený spouštěč akcí)
│   │   │   └── actionDispatch.js       # Čisté: kterou cestou akce půjde, klíč běžící akce, výklad chyby
│   │   ├── page/
│   │   │   ├── ContentPage.svelte      # Stránka modulu skládaná serverem — jedna komponenta pro všechny stránky (#194, viz Stránka modulu)
│   │   │   ├── PageCard.svelte         # Karta stránky: hlavička, rozbalení, líné tělo
│   │   │   ├── PageItemRow.svelte      # Položka těla karty
│   │   │   └── pageState.js            # Čisté: rozbalení, líná těla, rozdělení akcí, interval obnovy
│   │   ├── native/
│   │   │   ├── ReceiptPreview.svelte   # Proužek účtenky z decodeEscPos (sdílí ho i vývojářský dashboard)
│   │   │   └── NativeMockPanel.svelte  # Pruh a panel simulace mostu (jen se simulací, dynamický import)
│   │   └── form/
│   │       ├── FormField.svelte        # Dynamický field renderer (typ → komponenta)
│   │       ├── FormRenderer.svelte     # Generický formulář z metadat
│   │       └── FormDialog.svelte       # Modal wrapper pro FormRenderer
│   ├── utils/
│   │   ├── attachmentObjects.js        # Object URL příloh na jednom místě — cache náhledů, stažení, nová záložka (viz Soubory z API)
│   │   ├── objectUrlCache.js           # Čistá LRU cache object URL s mezí počtu i velikosti
│   │   ├── attachmentTypes.js          # opensInTab() — co se smí otevřít v nové záložce z blob: adresy
│   │   ├── markdown/                   # Jádro editoru Markdownu (#192) — schema.js, convert.js (Markdown ↔ dokument), commands.js, plugins.js, spanGrid.js, editor.js, render.js, entitiesShim.js
│   │   ├── layerStack.js               # Zásobník vrstev — openLayer(), jediný posluchač Esc (#160 D121), dočasnost vrstvy a příznak data-transient-layer (D124)
│   │   ├── viewerSearchFocus.js        # Focus v hledání vieweru a zkratka „/“ (#215) — wantsSearchFocus(), shouldAutoFocusSearch(), isSearchShortcut(), isTouchOnly()
│   │   ├── panelWidth.js               # Čisté funkce nastavitelného panelu — panelLayout() (šířka, úzký kontejner, strop), krok klávesnice, tažení (#212)
│   │   ├── storedPanelWidth.js         # Uložená šířka panelu v localStorage — klíč s příponou zdroje dat, validace (#212 U3)
│   │   ├── sidebarPanel.js             # Čisté funkce sidebaru — meze, sidebarLayout(), tažení z proužku, čtení a zápis skrytí a šířky (#218)
│   │   ├── shellShortcuts.js           # Zkratky shellu — isPaletteShortcut() (Ctrl/⌘+K), isSidebarShortcut() (Ctrl/⌘+B), shortcutLabel()
│   │   ├── navTree.js                  # Čisté helpery nad navigačním stromem (flattenLeaves, findLeafById, findRootSectionId)
│   │   └── shell.js                    # resolveShell + normalizace hodnot shellu (KNOWN_SHELLS)
│   └── styles/
│       ├── variables.css               # CSS custom properties (barvy, spacing, typography)
│       ├── reset.css                   # CSS reset
│       ├── base.css                    # Základní typografie a layout
│       └── markdown-content.css        # Vzhled textu v Markdownu — společný pro editor i zobrazení
```

### Build a nasazení

```bash
cd frontend
npm install
npm run build            # → ../public/app/ (aplikace) a ../public/_dev/ (vývojářský dashboard)
npm run build:app        # jen aplikace + kontrola rozdělení chunků; `build:dashboard` jen dashboard
npm test                 # čisté funkce (tests/Unit/**/*.test.mjs)
```

Nginx konfigurace: viz `docs/nginx/development.conf` (bloky `location` aplikace
jsou v `docs/nginx/development-locations.conf`) a `docs/nginx/production.conf`.

**Chunky aplikace.** Kód z `node_modules` jde do chunku `vendor`
(`manualChunks` ve `vite.config.js`), který se načítá hned. Výjimka jsou
balíčky editoru Markdownu (ProseMirror, `markdown-it` a jejich závislosti,
vzor `MARKDOWN_PACKAGES`): ty se načítají až s prvním polem nebo textem
v Markdownu a jejich rozdělení zůstává na Rollupu. Po `npm run build` má být
v `public/app/assets/` vedle `index` a `vendor` chunk `editor` a společný
chunk parseru (`convert`); `index` ani `vendor` ProseMirror obsahovat
nesmí. Nový balíček, který editor potřebuje, patří do vzoru — jinak skončí
ve `vendor`.

**Hlavní aplikace × miniaplikace** (#184 U9). Vstupní chunk `index` nese
jen to, co je společné — přihlášení, API klient, i18n, vzhled, most
a stores. Obal hlavní aplikace (`AppShell` se vším, co z něj vede) a hostitel
miniaplikací (`MiniAppHost`) jsou samostatné chunky: `App.svelte` načte
dynamickým importem jeden z nich podle adresy dokumentu. Komponenty
miniaplikací jsou další chunky, každá zvlášť (registr
`src/miniApps/index.js`). Co sdílí hostitel s hlavní aplikací (stavový
řádek), vyčlení Rollup do společného chunku. Drží to graf statických
importů — hlídá ho `tests/Unit/miniAppImports.test.mjs` — a **seznamy
přednačítání** v hotovém buildu: Vite dává každému dynamickému importu
seznam chunků, které prohlížeč stáhne s ním, a skládá ho až po minifikaci.
Dva dynamické importy v jednom výrazu (ternár, i ten, který z `if` /
`return` udělá až minifikátor) dostanou jeden společný seznam, a miniaplikace
by tak přednačetla celý chunk hlavní aplikace. `App.svelte` má proto oba
importy v šabloně, každý ve své větvi `{#if}`, a výsledek čte
`scripts/check-chunks.mjs` na konci `npm run build:app` (chyba = build
selže): s hostitelem ani s komponentou miniaplikace se nesmí stahovat
`AppShell`, s hlavní aplikací hostitel ani miniaplikace. Viz Miniaplikace
níže.

`api/client.js` bere `t` a `language` **přímo ze storu jazyka**, ne přes
`i18n/index.js`: store volá API, takže s klientem tvoří kruh, a kdyby kruh
vedl i přes `i18n/index.js`, Rollup by u každého `t` importovaného z jiného
chunku hlásil reexport přes kruhovou závislost mezi chunky. Ostatní kód
importuje `t` z `i18n/index.js` jako dřív.

### Vývojářský dashboard (`/_dev/`)

Druhý vstup Vite (`dev.html`, `vite.dev.config.js`, #103 D57): samostatná
malá SPA pro vývojářský dashboard (`docs/dev/dev-daily.md` § 1), sestavená
do `public/_dev/` s `base: '/_dev/'` a bez `publicDir`. S aplikací sdílí
`styles/`, `icons.js`, `Button`, `Icon`, `Popover` (kebab menu; s ním
zásobník vrstev `utils/layerStack.js`, který nic neimportuje) a čisté jádro
formátu data `utils/formatDateCore.js` (#133 D73, jazyk parametrem) — a záměrně
nic, co tahá `t()` aplikace nebo `api/client.js`; texty má ve vlastním slovníku
`src/dev/i18n/` (cs + en, viz níže), který `check:i18n` kontroluje také. Index servíruje `DevDashboardController`
(jen v módu development, bez buildu 503 s návodem), assety nginx.
Zdroj `src/dev/`: `routes.js` (tabulka rout podle cesty — musí odpovídat
`SPA_PAGES` v controlleru), `router.svelte.js` (History API, `onLinkClick`),
`api.js` + `stream.js` (JSON obálka a řádkový stream `[STEP]` / `[ERROR]`
/ `[DONE]`), `format.js` (čeština), `datasets.js` (sady k seedu: `GET
/_dev/api/datasets` = `DatasetCatalog` nad `tests/datasets` i `demo/datasets`
s druhem `test` / `demo` (#131), seskupení pro `<optgroup>`, úloha `reseed`
přes `POST /_dev/api/data-sources/{id}/reseed` — nezávisle na sekci
Testování, která zůstává jen nad testovacími sadami), `pages/` (Zdroje dat: Otevřít + kebab menu řádku
`components/DevKebabMenu.svelte` nad sdíleným `Popover` — Logy, Upgrade,
Nahrát datovou sadu — `LoadDatasetDialog.svelte` nad `datasets.js`, Kopírovat ID, Smazat… —
`DeleteDataSourceDialog.svelte` s opsáním názvu → `POST
/_dev/api/data-sources/{id}/delete` = úloha `delete` nad `ds-delete <id>
--yes` (#103 D70–D71); Nový zdroj dat s výběrem sady ve skupinách Testovací / Demo, Logy, akce), `pages/testing/` + `testing/metrics.js` (prohlížeč výsledků
evaluací, #103 D53, `docs/test-corpus.md` § 18) a od F6b spouštění
(`testing/api.js` volá `/_dev/api/testing/eval/*` a `/_dev/api/testing/jobs*`,
`testing/jobs.js` = popisky stavů a redukce událostí průběhu;
`pages/testing/DataSourcesPanel.svelte` panel Zdroje dat se sadou,
`EvalRunDialog.svelte` odhad + strop útraty, `JobsPage` / `JobDetailPage`
(polling každé 2 s přes offset `progress.jsonl`), `VerifyResult.svelte`,
`VariantsPage` / `VariantEditorPage.svelte`; testovací kolo #103 F8a:
karta na `DatasetsPage`, `RoundRunDialog.svelte` vrstvy + filtry + odhad
evaluací, `RoundResult.svelte` živá i konečná tabulka kroků ze
`result.json` úlohy `round`, čisté funkce `testing/round.js`,
`testing/api.js` → `/_dev/api/testing/round*`). Dialogy jsou dev-lokální
`components/DevDialog.svelte` + `DevConfirm.svelte` — sdílený `Modal`
a `ConfirmDialog` tahají `t()`. Routy `testing/jobs…` a `testing/variants…`
stojí v `routes.js` **před** `testing/:set` (první shoda vítězí — sada se
nesmí jmenovat `jobs` ani `variants`). Testy čistých funkcí
v `tests/Unit/dev/`.

**Vzhled (#129 fáze 1, `tasks/dev-dashboard-look.md`).** Dashboard má jen
světlý vzhled podle shipard.dev. `src/dev/theme.css` (import v `main.js`
po `variables.css` a `base.css`, před `dev.css`) přepisuje **hodnoty**
tokenů `--shpd-*` jen v bundlu dashboardu — paleta webu (modrá `#005089`,
oranžová `#EB6507`, text `#1c2b3a`, hrany `#d7dee6`, plochy `#f4f6f8` /
`#eef3f8`), písmo `--shpd-font-family` = IBM Plex Sans — a definuje tokeny
jen dashboardu `--dev-*`: `-stripe-bg` / `-ink` / `-chip-bg` (pruh, tmavý
text 5 : 1), `-toolbar-bg` / `-link` / `-link-active` (lišta),
`-class-real-bg` / `-text` (štítek reálné kopie), `-font-mono` (IBM Plex
Mono pro `code`, `.dev-code`, `.dev-output`), `-top-height` (výška pruhu +
lišty; `DevApp` ji měří přes `bind:clientHeight` a nastavuje na
`.dev-shell`, `PdfPane` se lepí pod ni). Písma jsou z `@fontsource/ibm-plex-sans`
(400–700) a `@fontsource/ibm-plex-mono` (400, 500), subsety `latin` +
`latin-ext`, importované **jen** v `src/dev/main.js` — z vlastního bundlu,
žádné Google Fonts. `dev.html` **nikdy nenastavuje `data-theme`** — blok
`[data-theme="dark"]` ve `variables.css` by vrstvu přepsal; tmavý zůstává
jen `.dev-output`. Sdílený `Button` čte u varianty `secondary` volitelné
tokeny `--shpd-btn-secondary-text` / `-border` s fallbackem na dnešní
hodnoty: aplikace je nedefinuje (vzhled beze změny), `theme.css` z nich
dělá bílé tlačítko s modrým textem.

`DevApp.svelte` = jeden sticky blok `.dev-top` (`z-index: 100`, pod `Popover`
a `DevDialog` s 1000): oranžový pruh **DEVELOPMENT DASHBOARD** + server +
verze (`versionLabel()` ve `format.js` nad `GET /_dev/api/info` →
`version {version, hash, fullHash, branch, commitDate}`; s hashem odkaz na
commit, `links.js`) a modrá lišta s logem webu
(`src/dev/assets/shipard-logo.svg`, odkaz na Zdroje dat), navigací
s ikonami (`aria-current="page"` + oranžové podtržení) a odkazem
**Dokumentace** (`docsUrl(lang)` v `links.js`: `cs` → `/pro-vyvojare/`,
jinak `/en/developers/`; totéž u Návodu pro začátečníky v prázdném stavu);
hlavní akce Nový zdroj dat je odkaz `.dev-btn-primary` s rozměry `Button`
(žádný `<Button>` uvnitř `<a>`); favicon `src/dev/assets/icon-192.png` přes Vite assets
(`publicDir` je vypnutý). Ikony podle významu v `icons.js` (`iconTesting`,
`iconDoctor`, `iconUpgrade`, `iconCommit`, `iconClock`); `DevKebabMenu`
bere u položky `icon` a `separator`. Tlačítka (D4): `primary` = jediná
hlavní akce obrazovky nebo dialogu, `secondary` = vše ostatní včetně akcí
opakovaných v řádcích tabulky a tlačítek, která jen otevřou potvrzení,
`danger` = tlačítko, které nevratnou akci provede (vč. potvrzení
v `DevConfirm`); oranžová na tlačítka nepatří. Řada tlačítek mimo tabulku
je `.dev-btnrow`; buňka akcí `.dev-actions` zůstává `nowrap` s obsahem
v `.dev-actions__inner` (jinak se kebab zalomí, B2). Štítky `.dev-badge`
(`--free` / `--real` / `--outline`), odkaz jako tlačítko `.dev-btn-outline`.
Přehled zdrojů dat bez jediného zdroje (a bez chyby) kreslí místo tabulky
kartu **Začni tady** + panel **Co tu ještě najdeš** (`.dev-start`, D15).

**Adresa a nezabezpečený kontext (#183 D3, U10).** `GET /_dev/api/info`
vrací `access` — vstupy vývojového serveru `[{kind, origin, preferred,
current}]` (`kind`: `http-ip` | `https-ip` | `https-host`), jen allowlist
z `Core\Server\DevAccess::publicEntries()`; surová sekce `devAccess` ze
`server.json` ven nejde. `components/AddressMenu.svelte` v pruhu vedle
serveru (vzor `VersionMenu`, tlačítko `.dev-stripe__version-btn`, bublina
nad `Popover`): adresa, přes kterou je stránka otevřená (zámek = https,
štítek „nezabezpečeno“ bez zabezpečeného kontextu), a seznam vstupů —
aktuální označený, ostatní jako odkazy na **stejnou cestu, dotaz i kotvu**
na jiném originu (plná navigace, ne router). Aktuální vstup určuje origin
prohlížeče, ne příznak ze serveru (prohlížeč zná i port); adresa mimo
vstupy serveru (`localhost`, tunel) je první řádek `other`. Pod seznamem
věta, že každá adresa má vlastní přihlášení i nastavení, u `https-ip`
nápověda k varování prohlížeče. `components/InsecureContextAlert.svelte`
(stránky Zdroje dat a Most) se kreslí jen při `window.isSecureContext ===
false`: co na http nepojede (schránka, klíč zařízení simulace mostu, PWA)
a odkaz na tutéž stránku na https vstupu (`httpsEntry()` — preferovaný,
jinak jméno před IP), bez https vstupu rada, jak ho zapnout. Hláška je
`.dev-alert` dashboardu, ne sdílená `Notice`. Čisté funkce `access.js`
(`entryUrl`, `accessEntries`, `httpsEntry`, `normalizeOrigin`), test
`tests/Unit/dev/access.test.mjs`; klíče `access.*`.

**Zastaralost a Aktualizovat (#129 fáze 3, `tasks/dev-dashboard-update.md`).**
Verze v pruhu je `components/VersionMenu.svelte` (D23–D24, nahradil
`UpdateChip`): tlačítko `.dev-stripe__version-btn` (`aria-haspopup="dialog"`,
`aria-expanded`, `aria-label` s celým stavem z `versionAriaLabel()`) s ikonou
commitu, `versionLabel()` v IBM Plex Mono, uvnitř neinteraktivní štítek
`.dev-stripe__badge` podle `chipKind()` („N pozadu“ světlý, `--strong` =
nejstarší chybějící změna starší než 7 dní; „nelze ověřit“ s ikonou
varování; aktuální nebo neznámý stav bez štítku) a šipka, při běžící
kontrole spinner; před načtením `/_dev/api/info` `…`, při chybě `?`.
„aktualizuji…“ (odkaz `.dev-stripe__chip` na detail úlohy) a **Obnovit
stránku** (`.dev-stripe__chip--strong`) jsou samostatné prvky vedle
tlačítka. Bublina nad sdíleným `Popover` (Esc, klik mimo, fokus zpět na
tlačítko jako u `DevKebabMenu`) se otevře **v každém stavu**: hlavička
„Verze 0.1.1“, hash jako odkaz na commit (`COMMIT_URL`), větev a datum
commitu z `/_dev/api/info`; řádek stavu podle `statusKind()` — `current`
(✓ „Aktuální se stable · ověřeno před X min“), `behind` (počet a stáří
změn, 10 commitů, odkaz na porovnání `compareUrl`), `unverified` (chyba
kontroly), `unknown` („Stav zatím neznámý“, při kontrole „Ověřuji…“); na
jiné větvi než `stable` žlutá poznámka z pojistky `notStable`; vždy
**Zkontrolovat teď** (neaktivní při kontrole a během úlohy); při stavu
pozadu navíc žlutá poznámka s radou k pojistce (`dev-alert
dev-alert--warning`) a na `stable` tlačítka **Aktualizovat** (`primary`,
neaktivní při pojistce) / Zobrazit na GitHubu (`.dev-btn-outline`); při
běžící úloze odkaz **Průběh aktualizace**. Data drží store
`updates.svelte.js`: `GET /_dev/api/updates` → `{state, stale, checking,
head, blockers, canUpdate, job}` při startu, každých 5 s dokud `checking`
nebo běží úloha `update`, po `focus` nejvýš jednou za minutu a na
viditelné stránce (`document.visibilityState`) samo každých 10 minut
(`IDLE_POLL_MS`, rozhodnutí `idlePollDue()`, D25 — kontrolu z toho spustí
server jen při cache starší než hodina); selhání dotazu nechává
poslední stav (aktualizace přepisuje PHP i soubory dashboardu); když
běžící úloha z odpovědi zmizí, doptá se `GET /_dev/api/testing/jobs/<id>`
— `finished` → **Obnovit stránku** (`location.reload()` až na klik,
U7), jinak hlášení o selhání s odkazem na úlohu. `POST /_dev/api/updates/check`
(202) a `POST /_dev/api/updates/run` (201 `{job}`; 409 `UPDATE_BLOCKED`
s `details.blockers`, 409 `JOB_RUNNING` s `details.jobId` — bublina je
ukáže s odkazem). Čisté funkce v `updates.js` (`statusKind` / `chipKind`
— stav z cache platí jen pro dnešní HEAD, `idlePollDue`, `versionAriaLabel`,
`daysSince`, `blockerText`, `checkErrorText`; test
`tests/Unit/dev/updates.test.mjs`). Úloha `update` nemá zdroj dat
(`dataSource: null`): `JobsPage` i `JobDetailPage` píší „celý server“ bez
odkazu Otevřít, detail nenabízí Zrušit ani Vynutit (API vrací 409
`JOB_NOT_CANCELLABLE`), po `finished` ukáže **Obnovit stránku**; chyba
pollingu u běžící úlohy nepřepisuje poslední stav.

Nedefinované tokeny hlídá `scripts/check-css-tokens.py` v pre-commit hooku
(D14, #133 D10): projde celý `frontend/src`, token `--shpd-*` / `--dev-*`
použitý ve `var(…)` musí mít definici (`--x:` v CSS, `style=""` nebo JS
objektu, přiřazení `tokens['--x'] =`, direktiva `style:--x=`,
`setProperty('--x'`) — **i když má fallback**; u `var(--a, var(--b))` se
hlídají oba. Bez fallbacku prohlížeč vlastnost tiše zahodí (karta dialogu
bez pozadí), s fallbackem tiše platí fallback a neexistující token vypadá
jako použitý design systém — proto kontrola, ne alias, a žádný seznam
výjimek. Tentýž skript hlídá i hex barvy (#133 D71): hex smí být jen ve
`styles/variables.css` a `dev/theme.css`, komponenta bere token a fallback
ve `var(--x, #hex)` se nepíše; výjimky a meze v `docs/design-system.md` §6.
A tónový `color-mix(…)` (#153 D90): text na tónovaném podkladu kreslí jen
sdílený `Badge`.

Kontrast barev hlídá `scripts/check-contrast.py` (#153 D88–D95): z tokenů
`styles/variables.css` spočítá hlídané dvojice popředí × pozadí ve světlém
i tmavém vzhledu (text 4,5 : 1, značka, ikona a obrys 3 : 1); `--list`
vypíše všechny dvojice. Primary jako text, ikona a odkaz bere
`--shpd-color-primary-text`, ne plochu `--shpd-color-primary` — viz
`docs/design-system.md` §2 a §6.

Px v mezerách, odsazení, zaoblení, písmu a pevných rozměrech hlídá
`scripts/check-css-units.py` (#134 D10, pravidlo D1 a D46 z #133): tytéž
soubory, vlastnosti `padding*`, `margin*`, `gap`, `font-size`,
`border-radius*` a rozměry `width`, `height`, `min-*`, `max-*`, `flex`
v `<style>`, `style=""` i direktivě `style:…=`, k tomu prop `width` /
`height` s px na komponentě (`<Modal width="30rem">`, ne `"480px"`)
a layout tokeny ve `variables.css`; `0px`, ostatní custom properties
a komentáře nevadí, výjimka jen `/* px-ok: důvod */` na stejném řádku
(čáry, proužky). Tokeny a pravidla psaní:
[`design-system.md`](design-system.md) → Jednotky a mezery.

**Videa (#103 F7b D122, D126, D127, `tasks/testing-phase7b.md`).** Stránka
`videos` (`routes.js` `['videos', 'videos']`, `SPA_PAGES` += `videos`,
položka lišty jen s flagem `videos` z `GET /_dev/api/info` =
`demo/scenarios` + `tools/video-runner` v checkoutu): `pages/videos/VideosPage.svelte`
(karta zdrojů dat per sada s tlačítkem Založit zdroj dat, tabulka scénářů
se stavem posledního ověření a natočení, akce Ověřit / Natočit s nápovědou
důvodu neaktivity, přehrávač `<video controls preload="metadata">` nad
`GET /_dev/api/videos/{id}/file` a odkaz Stáhnout s `?download=1`),
`pages/videos/VideoResult.svelte` (výsledek úlohy `video` v detailu
úlohy: stav, kroky, krok a selektor selhání, délka a velikost videa),
`videos/api.js` (`videosApi`), `videos/videos.js` (čisté funkce:
`blockerText`, `checkState`, `datasetsOf`, `formatBytes`, `formatDuration`,
popisky `jobs.videoStep.*` / `jobs.videoStatus.*`; test
`tests/Unit/dev/videos.test.mjs`). Průběh úlohy `video` čte
`reduceProgress` beze změny (události `step` s názvy kroků `build` /
`reseed` / `check` / `record` / `compose`); `JobDetailPage` má pro typ
`video` blok průběhu, výsledek a vlastní větu zrušení. Klíče `videos.*`.

**Most (#177 D29, `tasks/native-frontend-bridge.md`).** Stránka `bridge`
(`routes.js` `['bridge', 'bridge']`, `SPA_PAGES` += `bridge`, položka lišty
vždy, ikona `iconPlug`): `pages/bridge/BridgePage.svelte` ověří most nativní
aplikace `window.shipardNative` kterékoli platformy proti kontraktu
`docs/native-bridge.md`. Otevírá se v nativní aplikaci, která má zdroj dat
tohoto serveru přidaný (dashboard sdílí jeho origin, aplikace bere jen
`https`); bez mostu stránka nespadne, vysvětlí to
a nabídne **přepínač simulace** (`localStorage` `shpd_native_mock`), kterým
se simulace zapne v aplikaci na tomto serveru — v dashboardu samotném se
nespouští. Karta **Seznam zdrojů dat z hostingu** (#177 U65) ukazuje
poslední seznam, který přijala simulace: čas, stránku, která ho poslala,
počet položek a tabulku — čte ho z `localStorage` (`loadHostingList`
z `native/mock/state.js`) a obnoví se tlačítkem Obnovit i událostí
`storage`, když portál v jiné záložce pošle nový. S mostem, který nabízí
capability `hosting`, má tlačítko **Poslat zkušební seznam**
(`testHostingItems()` z `bridge/checks.js` — syntetické
`test-test-test-…` na `example.com`); aplikace má z dashboardu odpovědět
`NOT_SUPPORTED`, protože stránka není portál přidaného hostingu. S mostem: **Info** (JSON, capabilities jako štítky, nálezy
`validateInfo`; dashboard je stránka mimo zdroj dat, čeká `dataSource:
null`, D33), **Kontroly kontraktu** (tlačítko Spustit, nic netisknou —
čisté funkce `bridge/checks.js` `runContractChecks(call)`: tvar `info`,
`UNKNOWN_METHOD`, `print.submit` bez parametrů → `INVALID_PARAMS`,
`peripherals.list`, každá chyba podle `validateError`; volají most
**napřímo**, ne přes `nativeCall`, aby viděly chybu tak, jak ji aplikace
zamítla; kontrola bez potřebné capability je „přeskočeno“), **Periferie**
(tabulka z `peripherals.list`, u tiskárny Zkušební tisk s volbou kódové
stránky a šířky — výchozí CP852 / 48 — náhled odeslaných bajtů přes
`ReceiptPreview` a **Ověřit dvojí tisk**: stejné `jobId` znovu, čeká
`DUPLICATE_JOB`) a **Události** (živý výpis posledních 50 `shipard:scan`
a `shipard:peripheral`). Z aplikace bere jen `native/bridge.js`,
`native/contract.js`, `native/bytes.js`, `native/escpos/*`,
`native/mock/state.js` a `components/native/ReceiptPreview.svelte` — nic z toho netahá `t()` ani
`api/client.js`; popisky značek účtenky dává ze svého slovníku (`bridge.*`).
Test `tests/Unit/dev/bridge.test.mjs` pouští kontroly proti simulaci.

**Čeština a angličtina (#129 D12, `tasks/dev-dashboard-i18n.md`).** Dashboard
má vlastní slovníky `src/dev/i18n/cs.js` / `en.js` (ploché objekty, tečkové
klíče podle obrazovky: `app.*`, `common.*`, `ds.*`, `dsCreate.*`, `logs.*`,
`action.*`, `testing.*`, `jobs.*`, `updates.*`, `metrics.*`, `format.*`) a helper
`src/dev/i18n/index.js`: `t(key, params)` nad `IntlMessageFormat`
(`ignoreTag: true` — `<id>` v textu je text) s cache a fallbackem jazyk →
`en` → klíč, `has(key)`, `label(prefix, code)` pro kódy ze serveru (stav
úlohy, stav pole, skupina metrik — bez klíče vrátí kód, ne klíč),
`currentLanguage()`, čistá `resolveLanguage(stored, navigatorLanguage)`,
`use(lang)` bez persistence (start, testy) a `setLanguage(lang)` =
`localStorage` **`shpd_dev_language`** + `location.reload()`. Výchozí
jazyk: uložená volba, jinak `navigator.language` (čeština → `cs`, jinak
`en`); `main.js` nastaví `<html lang>` před mountem; přepínač **CS · EN**
je v liště před Dokumentací (`.dev-topbar__lang`). Záměrně **ne** store
aplikace (`stores/language.svelte.js` tahá `api/account.js`) a ne `t()`
z `src/i18n/` — dashboard uživatele nemá; aplikace naopak nesmí importovat
`src/dev/i18n`. `format.js` formátuje podle jazyka (`cs-CZ` / `en-GB`,
procentní body `b.` / `pp`), `DevTable` řadí `localeCompare` aktuálním
jazykem, prázdný `.dev-output` čte text z `data-empty`. Nepřekládá se:
řádky streamu z CLI, `ApiError.message` a `problems` ze serveru, popisky
skupin a tabulek v detailu dokladu evaluace (posílá server), názvy sad
z manifestu, kódy a ID (`exit 1`, `pid`, `c.status`). `npm run check:i18n`
(`scripts/check-i18n.mjs`) hlídá paritu cs ↔ en obou slovníků, že každý
statický klíč `t('…')` v `src/dev` existuje, že každý klíč slovníku někdo
používá (literál kdekoli v kódu, nebo prefix dynamického volání
`t(\`jobs.status.${s}\`)` / `label('jobs.status', s)`) a že každou zprávu
přeloží ICU MessageFormat. Testy `tests/Unit/dev/i18n.test.mjs`; ostatní
testy dashboardu volají `use('cs')` (v Node je `navigator.language`
`en-US`).

### Dev mód — DS ID v URL

V dev módu se aplikace otevírá na `http(s)://{host}/{ds-id}/app/` (IP, `localhost` i jméno — #183 D1). Frontend automaticky detekuje DS ID z URL a přidává ho jako prefix ke všem API voláním (`/{ds-id}/api/v1/...`). Logika je v `api/config.js`.

V produkčním módu (subdoména) se DS ID nepoužívá — API je na `/api/v1/...`.

---

## 3. Přihlášení a autentizace

### API endpointy

```
POST /api/v1/_auth/login      # login + password → session token
POST /api/v1/_auth/refresh    # starý token → nový token
DELETE /api/v1/_auth/logout   # invalidace tokenu
```

Token má prefix `shpd_st_`, expirace 24h, uložen v `core_system_sessions`.

### Flow

1. `App.svelte` kontroluje auth store → není přihlášen → `LoginScreen`
2. Uživatel zadá login + heslo → `POST /_auth/login`
3. Úspěch → token + user do auth store + `localStorage`
4. App přepne na `AppShell`

### Bezpečnost

- Token v `localStorage` (přijatelné pro session token s expirací)
- Token jde jen hlavičkou `Authorization` — žádné cookies ani token v adrese.
  API bez hlavičky vrací 401 (`docs/auth.md` → Přihlášení v API je
  fail-closed), proto se soubory z API nenačítají adresou v `src` / `href`
  (níže → Soubory z API)
- Automatický refresh při 401 s retry původního requestu
- Logout vyčistí `localStorage`
- HTTPS v produkci

---

## 4. Aplikační shell

### Shelly (volba chrome, UI shells Fáze 4)

Aplikace má vyměnitelné navigační chrome — **shelly** (`docs/ui-shells.md`).
Shell je Svelte komponenta registrovaná v mapě
`components/shells/index.js` (`{sidebar, classic, wild}`); jména drží
`KNOWN_SHELLS` v `utils/shell.js` (store nesmí importovat komponenty).

- **`AppShell.svelte`** už nekreslí chrome — zůstaly mu globální starosti
  (Ctrl/Cmd+K, badge polling, položky stavového řádku, ThemePanel,
  CommandPalette, ChatPanel, load app navigace) a **resolver shellu**:
  alternativní shell platí jen na desktopu v app módu
  (`!layoutStore.isMobile && mode === 'app'`); mobil a settings/account
  módy dostávají vždy `SidebarShell`. Přepnutí = soft swap komponenty —
  `navigationStore` přežije, uživatel zůstane na aktivní položce.
  **Výšku okna drží obal v `AppShell`** (`.shpd-app`, flex sloupec
  `100dvh` s fallbackem `100vh`): nahoře aktivní shell
  (`.shpd-app__shell`, `flex: 1; min-height: 0`), pod ním **stavový
  řádek** přes celou šířku (#128, níže). Shelly vlastní výšku nenastavují
  (`height: 100%`) a řádek nekreslí.
- **`SidebarShell.svelte`** — 1:1 extrakce původního layoutu AppShellu:
  desktopový sidebar i mobilní větev (MobileTopBar + drawer + overlay).
- **`ClassicShell.svelte`** — horní menu agend (`classic/TopMenuBar`)
  + levý pás `chrome/NavFlyoutStrip` (uzly úrovně 2 aktivní sekce; leaf
  naviguje, skupina otevírá `ui/Popover` flyout s úrovní 3, oddělovače
  podskupin; max jeden otevřený flyout, pás scrolluje). Domeček = `_top`
  (root-level leafy v pásu), badge sekcí vč. `_top` čte shell přímo ze
  `sectionBadgesStore`. Desktop-only.
- **`WildShell.svelte`** (UI shells Fáze 6) — AI-first kompaktní shell:
  svislý rail sekcí (`wild/SectionRail`, ikony s badge vč. `_top` na
  domečku, dole paleta + UserMenu compact) + horní ikonové záložky
  úrovně 2 (`chrome/NavTabStrip`) s AI záložkou jako prvním vstupem do
  sekce (`chat/SectionAssistant`, ikona chatu, gate = Chat leaf ve
  stromu). Stav prohlížení je shell-lokální
  (`stores/wildShell.svelte.js`): `browsingSection` + paměť poslední
  záložky per sekce (`lastTabBySection`) — klik na rail nenaviguje, jen
  mění prohlíženou sekci; přistání řeší čistá funkce
  `utils/wildLanding.js` (první vstup → AI záložka, jinak poslední
  stav; domeček AI nemá a padá na dashboard). Externí navigace
  (paleta, deep link) srovnává prohlížení efektem reagujícím jen na
  změnu `activeSection`/`activeId` proti poslední adoptované navigaci
  — tu drží store, takže mount dožene i navigaci provedenou bez
  namontovaného shellu (paleta ze settings módu). `ContentArea` zůstává při AI
  záložce mounted (skrytá přes CSS) — viewery nepřicházejí o stav.
  Paměť přežije settings/account mód (module-level store), reload ji
  čistí. Desktop-only.
- **`stores/shell.svelte.js`** — follow/override/dsDefault po vzoru
  theme, ale bez anti-flash mechaniky (localStorage `shpd_shell` /
  `shpd_ds_shell` jen boot cache); efektivní shell přes čistý
  `resolveShell()` s fallbackem `sidebar`. Volba v Nastavení účtu
  (`ShellField`, okamžitě) a Nastavení aplikace (`DsShellField`, přes
  Uložit) — `docs/app-settings.md`.
- **ThemePanel** dostává levý offset jako CSS délku (`leftOffset`) —
  hlásí ji aktivní shell přes bind (sidebar podle stavu: připnutý
  i vysunutý = nastavená šířka, skrytý = `--shpd-sidebar-strip-width`;
  classic konstantou `--shpd-classic-strip-width`, wild konstantou
  `--shpd-rail-width`).
- **App nav strom** načítá `navigationStore.loadAppNavTree()` (trigger:
  AppShell `$effect` při vstupu do app módu) — strom potřebují všechny
  shelly i paleta, fetch nesmí záviset na namontovaném shellu. Ordering
  side-effectů (strom → deep-link reportu → adresa záznamu → default
  položka) drží store.
- **Adresa záznamu** (`utils/recordLink.js`, #222 U42):
  `/app/?viewer=<id vieweru>&record=<id>` otevře po načtení navigace viewer
  s vybraným záznamem. Slouží odkazům z jiného okna — miniaplikace ji
  otevírá přes `openRecord(viewerId, recordId)` z `miniApps/route.js` (kasa
  → prodejka). `main.js` oba parametry přečte ze snímku query před mountem
  (`parseRecordLink()` — platné id vieweru v tečkové notaci a kladné id
  záznamu, jinak nic) a **adresu hned vyčistí**: výběr v seznamu se dál
  mění a obnovení stránky by vracelo k záznamu, na kterém uživatel už není.
  Stash v `navigationStore` přežije přihlašovací obrazovku;
  `activateRecordLink()` pak volá `navigateToViewer()` a viewer z navigace
  dostane svůj popisek a ikonu. Oprávnění neřeší — viewer, na který
  uživatel nemá právo, se zachová jako při jakémkoli jiném prokliku. Návrat
  z přihlášení u poskytovatele (OIDC) adresu záznamu nenese.

Výchozí (sidebar) layout je bez horní lišty — logo a uživatelské info
jsou integrovány v sidebaru:

```
┌──────────┬──────────────────────────────────────────┐
│ Shipard  │                                          │
│ [◀]      │  ContentArea                             │
├──────────┤                                          │
│ Sidebar  │  ┌─ Viewer ───────────────────────────┐ │
│ (server) │  │  [Přidat]  [Otevřít]               │ │
│          │  │  [Aktivní][Archív][Vše][Koš]        │ │
│ ─ Systém │  │  [🔍 Hledat...]                    │ │
│   Users  │  │  ┌─ Seznam ──────┐ ┌─ Detail ────┐ │ │
│   Sett.  │  │  │  Řádek 1      │ │  Tab 1 Tab2 │ │ │
│ ─ Základ │  │  │  Řádek 2      │ │  ...obsah...│ │ │
│   Osoby  │  │  │  ...          │ │             │ │ │
│   ...    │  │  └───────────────┘ └─────────────┘ │ │
├──────────┤  └───────────────────────────────────────┘ │
│ J. Novák │                                          │
│ Odhlásit │                                          │
└──────────┴──────────────────────────────────────────┘
```

### Mobilní režim (drawer)

Na viewportu ≤ 48rem (768 px při výchozím písmu) se shell přepne do
mobilního režimu (řídí
`layout.svelte.js` store přes `window.matchMedia`):

- Nahoře se objeví `MobileTopBar` — hamburger (otevře drawer), titul
  aktuální obrazovky (`navigationStore.activeItem.label`), vpravo akce.
  Akce + kontext (list/detail) publikuje aktuální obrazovka přes
  **screen surface** kanál v `layout.svelte.js` (`setScreenSurface` /
  `clearScreenSurface`, gettery `surface*`) — obecný kontrakt „obrazovka
  publikuje, shell rozhoduje kde vykreslí" (`docs/ui-shells.md` §6);
  MobileTopBar je jeho mobilní konzument. Když nikdo nic nepublikuje
  (`surfaceContext === null`, např. dashboard), fallback na hamburger
  + titul z navigace + prázdný slot. Detaily publikování viz
  **Mobilní viewer (list/detail)** v sekci 7.
- Stavový řádek se na telefonu nekreslí — `MobileTopBar` má vpravo před
  akcemi obrazovky **indikátor stavu** (`data-testid="status-indicator"`):
  ikona s tečkou podle nejhoršího tónu položek, jen když nějaké jsou;
  klepnutí otevře `Popover` se seznamem položek (#128 D8, *Stavový řádek*
  níže).
- Sidebar vystoupí z toku layoutu a stane se z něj **drawer** — vysune
  se zleva přes obsah (`position: fixed`, `transform: translateX`),
  zbytek ztmaví overlay. Recykluje stejný `Sidebar.svelte` jako desktop.
- Drawer se zavírá: klikem na overlay, ✕ tlačítkem v hlavičce drawera
  (nahrazuje desktopové tlačítko Skrýt sidebar), klávesou Esc, a klikem na
  položku navigace. Esc jde přes zásobník vrstev (`SidebarShell` drawer
  zapisuje jako vrstvu `drawer`): s otevřeným uživatelským menu zavře
  první stisk menu, drawer až další.
- Skrytí sidebaru a jeho šířka (`sidebarPanelStore`) se na mobilu
  nepoužívají — drawer je buď otevřený, nebo zavřený, vždy plný sidebar
  v šířce tokenu. Uložená volba se na telefonu nečte ani nemění.

Na desktopu (> 48rem) je sidebar sloupec vedle obsahu, který jde skrýt
do proužku a jehož šířku si uživatel nastaví — *Sidebar — skrytí,
vysunutí a šířka* níže.

**Breakpoint shellu `48rem`** (#133 D42) je jediná hodnota: JS konstanta
`MOBILE_BREAKPOINT` v `layout.svelte.js` (řetězec s jednotkou, `matchMedia`
ji dosazuje přímo) a `@media (max-width: 48rem)` v shellových komponentách
(`Modal`, `Viewer`, review modal, `AttachmentGrid`). `rem` v media query
bere výchozí písmo prohlížeče, takže při větším písmu přijde mobilní
rozložení dřív a CSS i JS se přepnou současně. Shodu hodnot hlídá
`scripts/check-css-units.py` v pre-commitu — jiná hodnota je nové
rozhodnutí v #133. Obsah (formuláře, nastavení, dialogy) se neřídí oknem,
ale šířkou svého kontejneru (`@container`, práh `30rem`) —
[`design-system.md`](design-system.md) §8 *Responzivita*.

**Úzký viewer se seznamem a šířka seznamu** (#133 D58, #212): vedle
`MOBILE_BREAKPOINT` nese `layout.svelte.js` tři meze seznamu —
`VIEWER_LIST_WIDTH = '25rem'` (výchozí šířka), `VIEWER_LIST_MIN_WIDTH =
'20rem'` a `VIEWER_DETAIL_MIN_WIDTH = '30rem'` (nejužší detail vedle
seznamu). Samostatná konstanta prahu není: `Viewer.svelte` měří šířku
`.shpd-viewer__body` (`ResizeObserver`, jen na desktopu; první měření
synchronně v efektu, aby se detail panel nemihl), převede ji na rem podle
aktuálního písma kořene a čistá funkce `panelLayout(uložená, tělo, meze)`
z `utils/panelWidth.js` vrátí kreslenou šířku seznamu, úzký viewer
a strop šířky. Viewer užší než `min(seznam, 25rem) + 30rem` (bez
nastavené šířky `55rem`) = derived `detailInDrawer`: seznam přes celou
šířku, detail ve `ViewerDetailDrawer`; hlavička draweru nese Otevřít
a akce záznamu, které lišta vieweru nemá (`recordToolbarActions()`),
lišta zůstává nad seznamem.
`effectiveLayout` se nemění (žádný refetch) a mobilní přepínání seznam /
detail zůstává. Hodnoty konstant hlídá tentýž skript.

Šířku seznamu nastavuje uživatel táhlem `ui/PanelResizer.svelte` mezi
seznamem a detailem (tažení, dvojklik = výchozí, klávesnice). Uloženou
šířku drží `stores/viewerListWidth.svelte.js` (`$state`, jedna pro
všechny viewery; `localStorage` přes `utils/storedPanelWidth.js`, klíč
`shpd_viewer_list_width` s příponou zdroje dat, hodnota v rem, výchozí
šířka = žádný klíč). `Viewer.svelte` kreslí šířku inline stylem **jen se
seznamem a detailem vedle sebe** (`listBesideDetail` — na telefonu
a s detailem v draweru šířku řídí CSS a inline hodnota by ho přebila);
při tažení kreslí živou šířku z `onInput` a do storu zapíše až
`onCommit`. Ořez podle šířky okna se nikdy neukládá. Práh i strop se
počítají ze šířky **těla** vieweru — seznam ani detail se neměří.
Pravidla v [`design-system.md`](design-system.md) §8 *Nastavitelné
panely*.

**Široký detail s náhledem přílohy** (#202 D162): třetí konstanta
`DETAIL_SPLIT_MIN = '70rem'` — nejmenší šířka detailu záznamu, při které
se vedle údajů kreslí náhled přílohy. `ViewerDetail.svelte` měří svůj
kořen `.shpd-detail` stejným vzorem (`ResizeObserver`, první měření
synchronně) a `isWideDetail()` z `utils/viewerSplit.js` šířku porovná
s prahem; šířka rovná prahu je široká. Měří každý hostitel detailu (panel
vedle seznamu, drawer, `ViewerDetailModal`) sám za sebe — drawer i telefon
jsou pod prahem. Co se v rozděleném detailu kreslí, je v
[`design-system.md`](design-system.md) §12 *Široký detail s náhledem
přílohy*; hodnotu konstanty hlídá tentýž skript.

**Velikost obsahových modalů** (#209 D178, D179): editační formulář
(`FormDialog.svelte`) i detail záznamu v modalu (`ViewerDetailModal.svelte`)
berou rozměr z jediné čisté funkce `contentModalSize()`
(`components/ui/contentModalSize.js`) — rozhoduje **jen šířka okna**
(`innerWidth` čtená hned při vzniku komponenty): okno bez okrajů `3rem`
aspoň `DETAIL_SPLIT_MIN` dává velký modal `min(100vw − 3rem, 120rem)` ×
`min(100dvh − 3rem, 80rem)`, užší okno dosavadní `clamp()`. Meze jsou
`CONTENT_MODAL_LIMITS` v `layout.svelte.js` (stropy
`FORM_PREVIEW_MAX_WIDTH` / `FORM_PREVIEW_MAX_HEIGHT`). Na definici
formuláře, záznamu ani přílohách velikost nezávisí, takže se po otevření
nemění.

**Formulář s náhledem přílohy** (#202 D165, D166; #209 D172–D175): formulář
se **zdrojem náhledu** — existující záznam, jehož definice nese
`attachment_preview`, nebo dialog řádku takového formuláře — má s přílohou
k zobrazení náhled jako pravý sloupec modalu přes celou výšku. Dvě měření,
ani jedno nezávisí na rozdělení:

- **velikost modalu** řídí šířka okna (odstavec výše);
- **rozdělení** řídí šířka karty modalu (`Modal` → `bind:cardWidth`,
  `isWideDetail()` s týmž prahem) — `FormEditor.svelte` svou šířku neměří,
  v rozděleném modalu je jen levý sloupec.

`FormEditor` si se zdrojem náhledu a širokou kartou načte skupiny příloh
(`GET /_ui/form/{table}/attachment-preview/{id}` — tabulka a id ze zdroje)
a hostiteli hlásí `onPreviewChange({split, preview})` — jen při změně
rozdělení nebo příloh, ne při listování řádky nad týmž zdrojem; sloupec
kreslí `FormDialog` jako snippet `side` komponenty `Modal` sdílenou
`viewer/AttachmentPreviewColumn.svelte` — tentýž sloupec jako široký detail,
jen s `linkable={false}` (kód zdrojové zprávy bez odkazu) a se zavíracím ×
modalu v liště (`headEnd`). Zdroj náhledu předává formulář dialogu řádku
(`previewSource`: `FormEditor` → `FormTab` → `FormSubTable` → `FormDialog`),
lookup ne. Rozhodují čisté funkce `formPreviewSource()`,
`wantsFormPreview()` a `previewState()` z `viewer/detailPreview.js`;
`AttachmentPanel` hlásí změnu příloh přes `onChanged` a se skrytým náhledem
nabízí „Zobrazit náhled“ (`onShowPreview`). Volba Skrýt náhled je vlastní
formuláři (`attachmentViewStore.formPreviewHidden`, U14) — sloupec ji
hostiteli hlásí propem `onHide`, detail má svou. Přepínače zobrazení příloh
(Miniatury / Velké náhledy, Skrýt / Zobrazit náhled) kreslí
`ui/ViewToggle.svelte`. Soubor přílohy stahuje `ui/AttachmentFile.svelte`
podle **hodnoty** id (derivace nad primitivem) — nový objekt téže přílohy
od rodiče stažení nespustí, takže PDF při listování řádky ani po uložení
řádku neproblikne (#209). Kontrakt v [`edit-forms.md`](edit-forms.md) kap. 29,
vzhled v [`design-system.md`](design-system.md) §12 *Formulář s náhledem
přílohy*.

**Řádky dokladu s popisem nad čísly** (#209 D174): čtvrtá konstanta
`SUBTABLE_STACK_BELOW = '64rem'` — šířka sub-tabulky formuláře, pod kterou
se řádek s názvem (`title_column` z odpovědi sub-tabulky) kreslí na dvou
linkách. `FormSubTable.svelte` měří svůj kořen stejným vzorem
(`isNarrowViewer()` z `utils/viewerSplit.js` — obecné porovnání šířky
s prahem), rozdělení sloupců dávají čisté funkce
`components/form/subtableStack.js`. Kontrakt v
[`edit-forms.md`](edit-forms.md) kap. 15, vzhled v
[`design-system.md`](design-system.md) §12 *Řádky dokladu ve formuláři*;
hodnotu konstanty hlídá tentýž skript.

### Mode systém — App / Settings / Account

Aplikace má tři navigační módy: `'app'` (běžná práce), `'settings'`
(Nastavení aplikace, DS-scoped) a `'account'` (Nastavení účtu, per-user).
Mode drží `navigation.svelte.js` ve `$state`.

- **Vstup do Nastavení aplikace**: dropdown v patce sidebaru → „Nastavení
  aplikace" → `navigationStore.enterSettings()`
- **Vstup do Nastavení účtu**: dropdown v patce sidebaru → „Nastavení
  účtu" → `navigationStore.enterAccount()`
- **Výstup**: tlačítko „← Zpět do aplikace" v hlavičce sidebaru pod
  logem → `navigationStore.exitToApp()` (společné pro settings i account)
- **Stav per mode**: každý mode si pamatuje vlastní `activeItem`
  (`appActiveItem` / `settingsActiveItem` / `accountActiveItem`). Přepnutí
  app→settings→app (i app→account→app) vrátí uživatele na poslední položku
  v app módu

Navigační strom per mode:
- `'app'` → `GET /_ui/navigation` — načítá `navigationStore.loadAppNavTree()`
  (volá AppShell; strom sdílí všechny shelly i paleta), Sidebar ho čte
  z `navigationStore.appNavTree`
- `'settings'` → `GET /_ui/settings/navigation` — lokální fetch v Sidebaru
- `'account'` → `GET /_ui/account/navigation` — lokální fetch v Sidebaru

**Obnovení navigace po změně modulů** (#178 D7, U9): když se zdroji dat
změní aktivní moduly (stránka Doplňky), volá se
`navigationStore.refreshAfterModulesChange()` a `paletteStore.resetSources()`
— sekce doplňku se objeví nebo zmizí bez obnovení stránky:

- strom Nastavení a účtu — store zvýší `settingsNavVersion`, které čte
  efekt v `Sidebar.svelte`; při obnovení téhož módu se **starý strom drží**,
  dokud nepřijde nový (bez probliknutí „Načítám…“), přepnutí módu ho
  vyprázdní jako dřív;
- strom aplikace — načte se hned (`loadAppNavTree()`; v módu Nastavení jen
  do stavu), další načtení přijde s návratem do aplikace;
- otevřená položka aplikace, která **byla** ve stromu a po změně v něm
  není (viewer vypnutého doplňku), se zahodí — po návratu se otevře
  výchozí. Položka, která ve stromu nikdy nebyla (záznam otevřený
  z dashboardu), zůstává;
- paleta příkazů zahodí uložené stromy všech módů; číslo generace hlídá,
  aby načítání rozběhlé před resetem nezapsalo starý výsledek.

V režimu `!== 'app'` je v hlavičce sidebaru navíc tlačítko „Zpět do
aplikace" (pod logem); v dropdownu patky se zobrazují jen ta nastavení, ve
kterých uživatel právě není — v settings módu se skrývá „Nastavení
aplikace", v account módu „Nastavení účtu" (`mode !== 'account'` resp.
`mode !== 'settings'`). Stránka **Základní** v account módu nese pole vzhledu
(`ThemeField`) a jazyka (`LanguageField`) — řízené widgety vázané na
`themeStore` / `language` (viz sekci 11). Detaily account módu a per-user
úložiště: `docs/app-settings.md` sekce 8.

Žádné URL routing — mode se nepamatuje napříč reloady (po F5 se vrátí
do `'app'` módu). Persistence módu je out of scope této fáze.

### Sidebar — struktura

`Sidebar.svelte` je **kompozice sdílených primitiv chrome**
(`components/chrome/`) — budoucí shelly (viz `docs/ui-shells.md`) tytéž
primitivy komponují jinak, místo reimplementace:

| Primitiv | Obsah |
|---|---|
| `NavTree` | rekurzivní renderer stromu (skupiny s toggle, leafy, aktivní stav); interní stav rozbalení + auto-expand cesty k aktivní položce |
| `SidebarStrip` | proužek skrytého sidebaru (`0.5rem`): najetí, klik a tažení hlásí shellu |
| `NavFlyoutStrip` | pás uzlů úrovně 2 (classic shell): leaf naviguje, skupina otevírá Popover flyout s úrovní 3 |
| `NavTabStrip` | horizontální ikonové záložky uzlů úrovně 2 (wild shell): leaf naviguje, skupina otevírá Popover dropdown s úrovní 3 — chování 1:1 s NavFlyoutStrip, jen orientace; o AI záložce nic neví (kreslí ji WildShell vedle) |
| `UserMenu` | avatar + dropdown (Nastavení účtu/aplikace, jazyk, odhlásit); `compact` varianta se side-overlay dropdownem, `direction="down"` pro horizontální top bar |
| `BrandingHeader` | ikona aplikace (branding slot) + logo/shortName, čte `appInfoStore` sám |
| `ModeBackBar` | „← Zpět do aplikace" v settings/account módu |

Sidebaru samotnému zůstává: fetch settings/account navigace (app strom
drží `navigationStore`), loading/error stav a normalizace kliknuté položky
(`handleItemClick` → `navigationStore.navigate`).
Layout je flex column: header (BrandingHeader + lupa, chat a tlačítko
Skrýt sidebar / Připnout), volitelný ModeBackBar, scrollovatelný nav
(`flex: 1`, NavTree), UserMenu v patce. Propy `peek` (vysunutý —
v hlavičce Připnout), `width` (nastavená šířka v rem; kořen ji nese jako
inline `--shpd-sidebar-width`, takže ji dědí i podmenu `UserMenu`)
a `concealed` (skrytý — nekreslí se).

App strom drží `navigationStore` (`loadAppNavTree()`) — z něj store
derivuje getter `activeSection` (id sekce úrovně 1, do níž patří aktivní
leaf; `_top` leafy a sekundární módy → `null`). Čistá derivace bez zápisu
při navigaci, funguje i pro `navigateToViewer()` z dashboardu a deep linky.
Tree helpery (`flattenLeaves`, `findLeafById`, `findRootSectionId`) žijí
v `utils/navTree.js` jako čisté, unit-testované funkce.

### Sidebar — skrytí, vysunutí a šířka

Jen sidebar shell na desktopu (#218 D216–D223; pravidla a vzhled jsou
v `docs/design-system.md` §8 *Sidebar* a *Nastavitelné panely*). Sidebar
je **připnutý** (v toku vedle obsahu), **skrytý** (jen proužek
`SidebarStrip`) nebo **vysunutý** (skrytý + překryv přes obsah). Pás ikon
`NavIconStrip` zanikl.

Kdo co drží:

| Kde | Co |
|---|---|
| `stores/sidebarPanel.svelte.js` | trvalý stav: `hidden`, uložená šířka `stored`, meze `limits`; `hide()`, `pin()`, `toggle()`, `setWidth(šířka \| null)`. Čte a píše `localStorage` (`shpd_sidebar_hidden`, `shpd_sidebar_width`, na dev serveru s příponou zdroje dat) přes čisté funkce `utils/sidebarPanel.js` |
| `shells/SidebarShell.svelte` | dočasný stav: vysunutí (`peek`), živé tažení (`live`), časovače 300 ms, měření šířky shellu (`ResizeObserver`) → `sidebarLayout()` = kreslená šířka se stropem poloviny okna |
| `layout/AppShell.svelte` | zkratka Ctrl+B / ⌘B (`isSidebarShortcut()` z `utils/shellShortcuts.js`) — jen když je efektivní shell `sidebar` a nejde o telefon |
| `layout/Sidebar.svelte` | tlačítka hlavičky: Skrýt sidebar (`sidebarPanelStore.hide()`), ve vysunutém Připnout (`pin()`) |

- **Sidebar je jedna instance.** Skrytý se jen nekreslí (`concealed`),
  vysunutý má obal `position: absolute` nad obsahem — rozbalení stromu
  a načtená navigace Nastavení tak skrytí i vysunutí přežijí. `UserMenu`
  se ve skrytém stavu odpojí, aby po sobě nenechalo otevřenou vrstvu.
- **Vysunutí** otevře najetí ukazatele typu `mouse` / `pen` na proužek po
  300 ms; je to nedočasná vrstva zásobníku druhu `panel`. Zavírá ho
  odjetí (300 ms), výběr položky, Esc, klik mimo, paleta a boční chat;
  odjetí a klik mimo jen když je vrstva nahoře (`isTop()`) — s otevřeným
  uživatelským menu nebo panelem vzhledu se časovač natahuje znovu.
  Animace vysunutí končí `transform: none`: zbylý `transform` by byl
  containing block pro fixní podmenu `UserMenu`.
- **Šířka** — `PanelResizer` na pravé hraně (připnutý i vysunutý; tažení
  hrany vysunutého ho připne) s `collapseBelow` = polovina minima:
  `onCollapse(true)` sidebar živě skryje, puštění pod prahem volá
  `hide()` a šířku nemění. Táhlo i proužek zůstávají po dobu svého
  tažení v DOM (skrytý proužek jde mimo tok s `opacity: 0`) — odpojení by
  tažení zrušilo. Po skrytí tažením se sidebar nevysune, dokud ukazatel
  proužek neopustí.
- **Meze** jsou řetězce `SIDEBAR_WIDTH` / `SIDEBAR_MIN_WIDTH` /
  `SIDEBAR_MAX_WIDTH` ve `stores/layout.svelte.js` (`16.25rem`,
  `12.5rem`, `25rem`); hlídá je `scripts/check-css-units.py` včetně shody
  výchozí šířky s tokenem `--shpd-sidebar-width`.
- **Fokus:** skrytí z klávesnice nebo tlačítkem přesune fokus na proužek.
- `data-testid`: `sidebar-hide`, `sidebar-pin`, `sidebar-strip`,
  `sidebar-overlay` (obal sidebaru jen ve vysunutém stavu); táhlo
  sidebaru je `.shpd-shell__sidebar [data-testid="panel-resizer"]`.

Čisté funkce (`sidebarLayout()`, `stripDragState()`, čtení a zápis,
`isSidebarShortcut()`, `dragCollapsed()`) mají testy v
`tests/Unit/sidebarPanel.test.mjs`, `shellShortcuts.test.mjs`
a `panelWidth.test.mjs`.

### Sidebar — dynamická navigace ze serveru

Sidebar načítá navigační strom z `GET /_ui/navigation`. Server seskupuje
viewery a tabulky do **sémantických sekcí** — ne podle prefixu module ID, ale
podle pole `navSection`, které každý viewer/tabulka deklaruje.

- **Sekce definuje cfgItem `global.navSections`**
  (`modules/install/base/config/navSections.jsonc`) — `id`, `name`/`name:cs`/
  `name:en`, `icon`, `order`. Analogie k `global.settingsSections`.
  `NavigationController` ho čte přes `ConfigRuntime::cfgItem` (jako
  `SettingsController` settingsSections); když compiled config chybí, použije
  vestavěný PHP fallback (degradovaně, ne crash).
- **`navSection` + `navOrder` na vieweru** (v `module.jsonc` `viewers[]`) určují,
  do které sekce viewer patří a v jakém pořadí. Tabulky bez vieweru (generický
  fallback item) mohou `navSection`/`navOrder` nést v `*.jsonc`.
- **Sentinel `navSection: "_top"`** = root-level leaf nad sekcemi (Došlá pošta,
  Úkoly). Řadí se dle `navOrder` a vkládá za Dashboard/Chat, před sekce.
- **Dashboard a Chat** zůstávají hardcoded root leaves (nejsou viewery).
- **Fallback:** co nemá `navSection` (nebo má neznámou sekci) → sekce `system`
  (nic nezmizí, kdyby přibyl viewer bez konfigurace). Prázdné sekce se vynechají.
- **Skrytí z navigace:** `hideFromNavigation: true` funguje i na **vieweru**
  (nejen na tabulce). Použito pro souhrnný `docs.core.heads` — skryje JEN ten
  viewer; sdílenou tabulku `docs_core_heads` dál zobrazují per-typ viewery
  Faktury přijaté/vydané. (Tabulka reprezentovaná jakýmkoli viewerem se nikdy
  nevykreslí jako syrový fallback table item — viz `tablesWithViewer`.)

Cílové uspořádání: Dashboard → Chat → Došlá pošta → Úkoly → Základní → Nákup →
Prodej → Majetek → Účtárna → Systém.

```json
{
    "success": true,
    "data": [
        {"id": "dashboard", "label": "Dashboard", "type": "dashboard", "icon": "dashboard"},
        {"id": "chat", "label": "Chat", "type": "chat", "icon": "chat"},
        {"id": "viewer:core.mail.incoming", "label": "Došlá pošta", "type": "viewer", "viewerId": "core.mail.incoming", "icon": "mail"},
        {
            "id": "basic",
            "label": "Základní",
            "icon": "folder",
            "children": [
                {"id": "viewer:base.persons", "label": "Osoby", "type": "viewer", "viewerId": "base.persons", "icon": "user"}
            ]
        }
    ]
}
```

API tvar (`id`/`label`/`children`/`type`/`icon`/`viewerId`/`table`) je shodný
jako u dřívějšího prefix-groupingu — `NavTree` rozlišuje root-leaf
(má `type`) vs skupinu (má `children`) a nemění se. Klik v sidebaru přímo
nahradí obsah hlavní oblasti. `navigation.svelte.js` spravuje jedinou aktivní
položku (`activeItem`). `ContentArea` renderuje obsah podle typu (`table` →
`TableBrowser`, `viewer` → `Viewer`, `contentPage` → `ContentPage`).

**Stránka modulu** (#194): modul s polem `pages` přidá do své sekce (nebo
mezi položky `_top`) položku `{"id": "page:<globální id>", "label": "…",
"type": "contentPage", "pageId": "<globální id>", "icon": "…"}`, řazenou
mezi viewery podle `navOrder`; stránku `adminOnly` ne-správce nedostane.
Viz Stránka modulu níže.

**Miniaplikace** (#184 U5): modul s polem `miniApps` a `navSection` přidá
položku `{"id": "miniApp:<id>", "label": "…", "type": "miniApp",
"miniAppId": "<id>", "icon": "…"}`. Neotevírá se v obsahu, ale **v novém
okně** na adrese miniaplikace — zpracuje ji `navigationStore.navigate()`
(jediné místo, kudy jde klik ve všech shellech i výběr v paletě): zavolá
`openMiniApp()` a aktivní položku, nedávné položky ani čekající nápovědy
nemění. Položka, která otevírá okno (`opensWindow()` v `utils/navTree.js`),
proto není výchozí položkou po přihlášení (`ensureDefaultActiveItem`) ani
záložkou či přistáním sekce v shellu wild; shelly jí při normalizaci
položky předávají `miniAppId`. Viz Miniaplikace níže.

### Sidebar — badge stavů sekcí

Signalizace „v této sekci na tebe něco čeká" (UI shells Fáze 3, issue #45)
— pilot v rozbaleném NavTree.

- **Data:** `GET /_ui/section-badges` — serverová agregace dashboard feedu
  per `navSection` karet (`{sections: {"<id>": {count, severity}}}`, jen
  neprázdné sekce; `docs/dashboard.md` §7).
- **Store `stores/sectionBadges.svelte.js`:** `badges` ($state mapa),
  `refresh()`, `startPolling()`/`stopPolling()`. Polling à 60 s + refresh
  při focusu okna; tick se přeskočí při `document.hidden`. Chyba fetche
  i 401 ponechají poslední známý stav — tichá degradace (vzor AI shrnutí).
  Životní cyklus řídí `AppShell` (`$effect` s cleanup).
- **Render:** `Sidebar` předává mapu do `NavTree` propem `sectionBadges`
  (jen app mód — settings/account strom badge nemá). `NavTree` kreslí na
  root hlavičkách sekcí tečku v barvě severity (`--shpd-color-warning` /
  `--shpd-color-danger`) + počet (cap `99+`), `aria-label` s ICU plurálem
  (`sidebar.sectionBadge`). Klíč `_top` se ignoruje přirozeně (není uzlem
  stromu) — položky `_top` jsou trvale viditelné.
- **Rozsah:** rozbalený strom — tedy i mobilní drawer (renderuje tutéž
  `Sidebar`) i vysunutý sidebar.
  Classic shell (Fáze 4) kreslí badge na položkách horního menu
  a `_top` badge na domečku (`TopMenuBar` čte store přímo).

### Stavový řádek

Jeden řádek přes celou šířku okna pod shellem (#128 D1–D9,
`tasks/status-bar.md`) — stav prostředí, zdroje dat, modulů, úloh na
pozadí a tohoto zařízení. Nahradil pruhy nad obsahem (jen ke čtení, kopie
reálných dat, cron vypnutý, pojistka pošty). Vzhled a pravidla, co do něj
patří: `docs/design-system.md` §8 → Hlášky a pruhy.

- **Data ze serveru:** `GET /_ui/status-items` → `{items: [{id, group,
  tone, icon, label, text, order, actions, progress}]}` (jen přihlášený,
  povolené i ve zdroji dat jen ke čtení). Položky dodávají moduly polem
  `statusItems` v `module.jsonc`; **texty posílá server** už v jazyce
  uživatele a klient je kreslí, jak přišly (`docs/modules.md` → Pole
  `statusItems`). Veřejné `/_app/info` řádek nečte.
- **Store `stores/statusItems.svelte.js`:** `items` (seřazené položky
  serveru i klienta), `worstTone`, `announcement`, `refresh()`,
  `setClientItem(item)` / `removeClientItem(id)`, `start()` / `stop()`.
  Polling jako badge sekcí — à 60 s, při focusu okna, skrytá karta se
  neobnovuje, chyba i 401 ponechají poslední stav. Na `AppShell`
  nezávisí: `start()` počítá volající, takže ho miniaplikace (#184)
  pustí samy a polling sdílí. `AppShell` ho startuje vedle
  `sectionBadgesStore`.
- **Okamžitá obnova** (U5): `api/client.js` po odpovědi 403
  `DS_READ_ONLY` vedle toastu zavolá posluchače `onDsReadOnly()` — store
  se na ně přihlašuje a položky obnoví hned, takže štítek „Jen ke čtení“
  přijde s prvním odmítnutým zápisem. Registrace místo importu: store
  sám volá API a import opačným směrem by byl kruhový.
- **Obnova po akci záznamu** (#185 D60): `Viewer.svelte` po úspěšné akci
  záznamu zavolá `statusItemsStore.refresh()` — položka úlohy na pozadí
  (skupina `jobs`) tak přijde s oznámením akce, ne až s další pravidelnou
  obnovou. Obecně pro všechny akce; průběh běžící úlohy se pak obnovuje
  jako ostatní položky (à 60 s a při focusu okna).
- **Položky z klienta** (D7): skupina `device`, skládá je frontend
  ve stejném storu. První je výpadek připojení `client.offline`
  (události okna `offline` / `online`, texty `statusBar.offline.*`
  v i18n frontendu). Stav periferie mostu (`shipard:peripheral`,
  `docs/native-bridge.md` §4) se napojí týmž `setClientItem()` s tiskem
  v aplikaci.
- **Čisté funkce `utils/statusItems.js`** (testy
  `tests/Unit/statusItems.test.mjs`): `mergeItems` (skupinu `device`
  ze serveru nebere, při shodě id vyhrává první), `sortItems` (skupina →
  tón od nejhoršího → `order` → `id`), `zoneOf`, `worstTone`, `diffItems`
  (nová položka a zhoršený tón — nic jiného se neohlašuje), `pickLayout`
  (změřené šířky → režim `full` / `icons` / `more` a počet viditelných),
  `splitOverflow` (pod „+N“ mizí nejdřív klidné stavy).
- **Komponenty:** `layout/StatusBar.svelte` (řádek: tři zóny, skrytá
  měřicí kopie štítků + `ResizeObserver`, tlačítko „+N“, skrytá oblast
  `role="status"` pro ohlášení — ta žije i bez řádku a na telefonu),
  `ui/StatusChip.svelte` (štítek = tlačítko s bublinou; sdílený i pro
  miniaplikace), `ui/StatusItemDetails.svelte` (obsah bubliny — sdílí ho
  štítek, „+N“ i seznam na telefonu). Všechny tři mají prop `actions`
  (výchozí `true`): hostitel miniaplikací ho vypíná a položky jsou v něm
  jen k přečtení — cíle akcí jsou obrazovky hlavní aplikace. Akce bubliny
  provádí
  `utils/navActions.js` → `runNavAction()` — navigační druhy
  (`open_viewer`, `open_panel`, `open_report`, `open_page`) jako holá
  volání `navigationStore`; překlad akce na volání je čistá `navCall()`
  (`utils/navActionCall.js`), sdílená se spouštěčem akcí.
- **Fixní vrstvy:** `AppShell` nastaví na `<html>` vlastnost
  `--shpd-statusbar-offset` (výška řádku, jen když ho kreslí; výchozí
  hodnota tokenu je nula) — `applyStatusBarOffset()` z
  `utils/statusBarOffset.js`, stejně ji nastavuje hostitel miniaplikací. `ChatPanel` a `ViewerDetailDrawer` podle ní
  končí nad řádkem, `GlobalToast`, lokální toasty Dashboardu a portálu
  a panel simulace mostu stojí o ni výš.
- **`data-testid`:** `status-bar` (atribut `data-mode` = režim rozložení),
  `status-item-<id>`, `status-popover-<id>`, `status-more`,
  `status-more-popover`, `status-detail-<id>`, `status-live`, na telefonu
  `status-indicator` a `status-indicator-popover`.

### Miniaplikace

Rozhraní na celou obrazovku mimo hlavní aplikaci (#184,
`tasks/mini-apps-core.md`; pojem, deklarace a endpointy
[mini-apps.md](mini-apps.md)). Dokument na adrese `/app/<id>/` (ve vývoji
`/<ID zdroje dat>/app/<id>/`) je táž SPA — nginx vrací `index.html` pro
každou cestu pod `/app/` — a o tom, co nakreslí, rozhoduje adresa.

- **Adresa:** čisté funkce `utils/miniAppRoute.js` (`miniAppIdFromPath`,
  `miniAppIdFromReturn`, `miniAppReturnTo`, `miniAppPath`, `appPath`,
  `documentLinks`; testy `tests/Unit/miniAppRoute.test.mjs`) a tenká
  obálka nad adresou stránky `miniApps/route.js` (`currentMiniAppId()`,
  `miniAppUrl()`, `mainAppUrl()`, `openMiniApp()`, `openMainApp()`,
  `syncDocumentLinks()`). Miniaplikace je jen přesně `/app/<id>` s platným
  id; neplatné a rezervované id (`assets`, `icons`) i hlubší cesta vedou do
  hlavní aplikace. Tvar id musí odpovídat `MiniAppDeclaration` na serveru.
- **Volba obrazovky:** `App.svelte` volí obrazovku jako dřív
  (`startScreen()`); stavová obrazovka, přihlášení a obrazovky odkazů
  z e-mailu jsou společné. Pro `screen === 'app'` načte dynamickým importem
  `MiniAppHost` (je-li v adrese miniaplikace), nebo `AppShell`. Chunk, který
  se nestáhl, končí hláškou s tlačítkem Načíst znovu
  (`data-testid="app-load-failed"`).
- **Přihlášení:** heslem uživatel v miniaplikaci zůstane sám (adresa se
  nemění). Přes poskytovatele posílá `LoginScreen` `returnTo` `?app=<id>`;
  poskytovatel vrací na `/app/` a `main.js` po úspěšné výměně kódu přepíše
  adresu na miniaplikaci (`history.replaceState`) ještě před mountem.
  Transakce OP (`?op_auth`) má přednost a `app` se s ní neposílá. Chyba
  přihlášení přes poskytovatele se vrací na `/app/` (známá mez).
- **Odkazy dokumentu** (U8): `index.html` nese manifest a `apple-touch-icon`
  relativně k `/app/`; `syncDocumentLinks()` je při startu přepíše na
  absolutní a v miniaplikaci odkaz na manifest hlavní aplikace odebere —
  „Nainstalovat“ by z ní nainstalovalo hlavní aplikaci.
- **Hostitel `components/miniApps/MiniAppHost.svelte`** (U6): lišta
  v barvách chrome (ikona a název miniaplikace; přepínač miniaplikací, jen
  když jich uživatel má víc — přepnutí je přechod na adresu; uživatel
  s nabídkou Otevřít Shipard a Odhlásit), obsah, pod ním `StatusBar`
  s `actions={false}` (i na telefonu) a nad vším `GlobalToast`. Startuje
  `statusItemsStore` a nastavuje posun fixních vrstev jako `AppShell`.
  Titulek okna je název miniaplikace. Odhlášení (`signOut()`) odhlásí
  i hlavní aplikaci v tomtéž prohlížeči — relaci sdílejí. Vzhled a jazyk
  jdou z preferencí uživatele jako v aplikaci (načítá je start a přihlášení).
- **Seznam a komponenta:** hostitel načte `GET /_ui/mini-apps`
  (`api/miniApps.js` → `list()`), najde miniaplikaci z adresy a její
  komponentu vezme z registru **`miniApps/index.js`** (`klíč component →
  () => import(…)`, `loadMiniAppComponent()`). Miniaplikace, kterou seznam
  nemá (neznámá, vypnutý modul, jen pro správce), nebo jejíž komponentu
  build nezná, dostane hlášku s tlačítkem Otevřít Shipard; chyba načtení
  hlášku s Načíst znovu. Odpověď 401 uživatele vrátí na přihlášení.
- **Komponenta miniaplikace** dostává props `app` (`{id, name, icon,
  component}`) a `api` (`{read(operace, parametry), write(operace,
  tělo)}` — `miniAppApi(id)`, vlastní endpointy miniaplikace). Výjimku při
  vykreslení zachytí `<svelte:boundary>` hostitele (hláška místo prázdné
  obrazovky). Operace zápisu ve zdroji dat jen ke čtení vrací 403
  `DS_READ_ONLY` — toast i štítek stavového řádku přijdou z `api/client.js`
  jako v aplikaci.
- **Hranice chunků** (U9): hostitel ani nic v `miniApps/` staticky
  neimportuje `AppShell`, `Sidebar`, `ContentArea` ani `components/shells/`,
  vstup aplikace staticky nedosáhne na hlavní aplikaci, hostitele ani
  komponentu miniaplikace a komponenty miniaplikací načítá jen registr
  dynamickým importem — `tests/Unit/miniAppImports.test.mjs` prochází graf
  importů a při porušení vypíše cestu. Co prohlížeč skutečně stáhne
  (i přednačítání), hlídá nad hotovým buildem `scripts/check-chunks.mjs`
  (Build a nasazení → Hlavní aplikace × miniaplikace).
- **`data-testid`:** `mini-app-host` (atributy `data-mini-app` = id
  a `data-status` = `loading` / `ready` / `unknown` / `failed`),
  `mini-app-title`, `mini-app-switcher`, `mini-app-switcher-menu`,
  `mini-app-switch-<id>`, `mini-app-user`, `mini-app-user-menu`,
  `mini-app-open-shipard`, `mini-app-logout`, `mini-app-unknown`,
  `mini-app-go-shipard`, `mini-app-failed`, `mini-app-crashed`.

### Miniaplikace Kasa

První skutečná miniaplikace (#222, `tasks/pos-sale-screen.md`,
`tasks/pos-payment.md`, `tasks/pos-browser-receipt.md`): prodejní obrazovka doplňku Maloobchodní kasa na
`/app/pos/`. Co dělá a jak mluví se
serverem, popisuje [README doplňku](../modules/economy/pos/README.md);
obecné vzory pro další miniaplikace [mini-apps.md](mini-apps.md) § 10.
Všechno žije v `frontend/src/miniApps/pos/`, texty pod klíči `posApp.*`.

- **Logika bez DOM** (čisté funkce, testy `tests/Unit/pos/`):

  | Soubor | Co drží |
  |---|---|
  | `money.js` | částky v haléřích a množství v tisícinách jako celá čísla, čtení vstupu obsluhy; součet na obrazovce je předběžný, platí server |
  | `saleRows.js` | řádky prodeje: slučování stejné položky, − / +, úprava, co se ptá tlačítko, sladění s řádky ze serveru |
  | `saleSync.js` | stav prodeje a přechody (`beginSave` → `finishSave`), smyčka ukládání `createSaveLoop()` — síť a časovače dostává zvenku; částky k úhradě ze serveru (`payables`) a zaplacený prodej s výsledkem (`doneSale()`, `isDone()`) |
  | `payment.js` | úhrada: způsoby kasy s částkami ze serveru, Přijato a Vrátit, rychlé bankovky, přechody `beginPay` → `finishPay` / `resolveCheck` a běh `createPayRun()` (níže) |
  | `todaySales.js` | čtení odpovědi operace `sales`, štítek stavu prodejky, která prodejka má účtenku (`hasReceipt()` — V pořádku a stornovaná) a kterou jde otevřít |
  | `afterPay.js` | kudy stránka tiskne účtenku (`receiptPrintPath()`), co se po zaplacení stane samo (tisk účtenky, zásuvka) a značky v paměti prohlížeče, aby se to stalo jednou za prodej (níže) |
  | `registerChoice.js` | pořadí výběru kasy, `deviceId` z mostu s limitem 2 s, paměť prohlížeče pod klíčem se zdrojem dat |
  | `itemSearch.js` | co s načteným kódem, hledání se zdržením psaní a zahozením staršího výsledku |
  | `wedgeScanner.js` | čtečka v režimu klávesnice (níže) |
  | `screenLayout.js` | jeden nebo dva sloupce podle změřené plochy |
  | `tileColors.js`, `display.js` | klíče barev dlaždic; formát ceny, množství a bankovky |

- **Komponenty:** `Pos.svelte` (fáze `loading` / `choose` / `none` /
  `sale` / `failed`, ukládání, obnova tlačítek při návratu do okna a jednou
  za 5 minut), `PosRegisterChoice`, `PosTiles` (skupiny a dlaždice),
  `PosRows`, `PosTotal`, `PosAskDialog`, `PosRowDialog`, `PosSearchDialog`,
  `PosPayment` (obrazovka úhrady), `PosResult` (výsledek místo řádků
  zaplaceného prodeje) a `PosReceiptDialog` (náhled účtenky). Dialogy jsou
  sdílený `Modal`.
- **Úhrada** (`payment.js`, U29–U35): k úhradě vede Zaplatit, klepnutí na
  částku, nebo — u kasy s tlačítky úhrady — rovnou Hotově / Kartou. Platit
  jde jen prodej, který server potvrdil (`isPayable()`), a **částku
  k úhradě dává jen server** (`sale.payables` z `open` a `save`; hotovost
  zaokrouhlená, karta na haléře) — obrazovka ji nepočítá. Přijato je
  nepovinné a zůstává jen v paměti okna. Po stisku **Zaplaceno** je úhrada
  zamčená (`isLocked()`): prodej nejde měnit, zrušit ani zavřít a
  `beforeunload` varuje. Výsledek volání `pay` třídí `finishPay()`:

  | Co přišlo | Co obrazovka udělá |
  |---|---|
  | `paid` | výsledek (`doneSale()`) |
  | výpadek sítě, `busy`, odpověď, které nerozumí | zůstává zamčená („Ověřuji, zda prodejka vznikla“) a posílá **totéž volání** znovu — prodlevy jako u ukládání, návrat spojení pokus uspíší |
  | chyba serveru | zeptá se na prodej operací `open` (`resolveCheck()`): dokončený = výsledek, rozpracovaný v placené revizi = prodejka nevznikla a jde to zkusit znovu |
  | `conflict` | úhrada se zavře, platí stav ze serveru a hláška `payConflict` |
  | `refused`, 422 | úhrada se zavře, důvody jsou nad řádky prodeje a řádky z `rows.<n>` zvýrazněné |
  | `missing` | nový prodej s hláškou |

  Zaplacený prodej zůstává na obrazovce jako výsledek do **Nový prodej**
  nebo do první další položky (dlaždice, hledání, čtečka), i po obnovení
  stránky — tam bez Přijato a Vrátit. Okno, které se o zaplacení dozvědělo
  jinak než odpovědí `pay` (`save` vrátil `done`), si výsledek načte přes
  `open`.
- **Dnešní prodeje** (`PosTodaySales`, `todaySales.js`, U42): dialog
  z lišty kasy čte operaci `sales` — čas, číslo prodejky, částka, úhrada
  a štítek stavu prodejky (Storno, Smazáno, Rozpracováno, Bez prodejky;
  V pořádku štítek nemá). **Zobrazit účtenku** u prodejky V pořádku
  a stornované (U52), **Vytisknout účtenku** u týchž a jen s tiskárnou,
  **Otevřít v Shipardu** u každé existující prodejky — otevře adresu
  záznamu vieweru `docs.cashRegister.heads` v novém okně (`openRecord()`).
  Dialog jen čte; stornuje se v Shipardu.
- **Zobrazit účtenku** (`PosReceiptDialog`, U46) je ve výsledku úhrady
  i v dnešních prodejích, v prohlížeči i v nativní aplikaci. Dialog si
  účtenku načte sám (`fetchReceipt()` z `api/prints.js` — tisk
  `docs.cashRegister.receiptPos` ve formátu `receipt`) a kreslí ji sdílená
  `ReceiptView` (→ Účtenka v prohlížeči) v šířce z nastavení kasy
  (`register.receiptWidth` z `open`). Stav dialogu dává
  `receiptFromResponse()`: účtenka, která se nenačte, má **Zkusit znovu**,
  prodejka bez účtenky (koš, V opravě, zmizelá) jen hlášku — prodej je
  zaplacený dál. Tlačítko tisku má dialog jen tam, kde stránka tisknout
  umí, a tiskne **načtenou** účtenku — co je vidět. Otevřený dialog drží
  čtečku stranou jako ostatní dialogy.
- **Tisk účtenky a zásuvka** (`afterPay.js`, U40, U41, U47–U51). **Kudy se
  tiskne, říká jen `receiptPrintPath()`:**

  | Stránka | Cesta | Co se děje |
  |---|---|---|
  | smí tisknout na účtenkovou tiskárnu (`pageCanPrintPos()` z `api/printJobs.js`: most s `print.escpos` na zařízení registrovaném v tomto zdroji dat) | `job` | sdílený `submitPrintJob()` — tisk `docs.cashRegister.receiptPos` nad prodejkou; neúspěch ukáže `PrintJobErrorDialog` se Zkusit znovu |
  | obyčejný prohlížeč (bez mostu) | `browser` | struktura účtenky (`fetchReceipt()`) → `printReceiptInBrowser()` → dialog tisku prohlížeče (→ Účtenka v prohlížeči) |
  | most bez účtenkové tiskárny | `none` | tlačítko **Vytisknout účtenku** není, účtenku jde jen zobrazit — systémový dialog v nativní aplikaci nefunguje |

  Tlačítka tisku (výsledek úhrady, dnešní prodeje, náhled účtenky) se
  kreslí mimo cestu `none`. V prohlížeči se netvrdí nic o výsledku: jak
  tisk dopadl, prohlížeč neřekne, takže po zavření dialogu není oznámení
  a tlačítko zůstává (U50). Účtenka, která se nenačte, je oznámení —
  prodej je zaplacený dál. Po tisku se fokus vrací tlačítku, které tisk
  spustilo (po dobu tisku je zablokované). **Zásuvka** jde jen úlohou
  `drawer`, tedy jen cestou `job`; neúspěch je oznámení. Plán po zaplacení
  `afterPayPlan()` vrací cestu, kterou účtenka u kasy s tiskem Vždy vyjde
  sama (`print: 'job' | 'browser' | null`) — v prohlížeči se dialog tisku
  otevře sám (U48). **Automatika běží jednou za prodej a jen v okně, které
  platilo:** `createAfterPayMarks()` zapíše značku do `localStorage` před
  odesláním úhrady a před prvním pokusem ji promění na vyřízenou — obnovená
  stránka po ztracené odpovědi tak vytiskne jednou, po zaplacení už ne,
  a jiné okno netiskne vůbec. Efekt čeká i na `info` mostu, které se po
  obnovení stránky načítá později než prodej — stránka s mostem do té doby
  netiskne nijak, takže v aplikaci se dialog prohlížeče neotevře ani na
  okamžik.
- **Rozložení** řídí změřená plocha komponenty (`bind:clientWidth` /
  `clientHeight`), ne okno:
  dva sloupce od `48rem`, když je plocha širší než vyšší
  ([design-system.md](design-system.md) §8 → Responzivita).
- **Zařízení:** `deviceIdFromBridge()` čte `info` mostu
  (`native/bridge.js`) jen při startu; bez mostu, při chybě a po 2 s bez
  odpovědi pokračuje bez zařízení.
- **Čtečka přes most:** `onScan()` z `native/scanRouter.js` je přihlášený
  jen při otevřené kase se zapnutým hledáním — první odběratel čteček
  v aplikaci.
- **Čtečka v režimu klávesnice** (`wedgeScanner.js`, U26): čtečka píše jako
  klávesnice a od člověka ji odliší jen rychlost. Kód = aspoň 3 znaky
  s prodlevou nejvýš 60 ms zakončené Enterem; klávesy v textovém poli se
  neposuzují (tam čtečka píše jako člověk), klávesa s Ctrl / Alt / Meta je
  zkratka, Shift řadu nepřerušuje. `createWedgeDetector().feed()` dostává
  jen popis klávesy a čas; posluchač `keydown` na okně je v `Pos.svelte`
  a Enter, který kód zakončil, spolkne — jinak by stiskl tlačítko
  s fokusem. Detektor zatím žije u kasy; druhá obrazovka se čtečkou ho
  přesune do `utils/`.
- **`data-testid`:** `pos-app` (jen při otevřené kase; atributy
  `data-register` = id kasy a `data-layout` = `columns` / `stacked`),
  `pos-loading`,
  `pos-failed`, `pos-retry`, `pos-session-expired`, `pos-register-choice`,
  `pos-pick-register-<id>` (`pos-pick-register-name`), `pos-no-register`,
  `pos-device-register-unavailable`, `pos-device-cash-desk`,
  `pos-register-name`, `pos-switch-register`, `pos-tiles`,
  `pos-group-<id>`, `pos-tile-<id>` (`pos-tile-text`, `pos-tile-price`),
  `pos-no-buttons`, `pos-rows`,
  `pos-rows-empty`, `pos-row` (`pos-row-minus`, `pos-row-plus`,
  `pos-row-edit`, `pos-row-text`, `pos-row-detail`, `pos-row-amount`),
  `pos-total`, `pos-total-amount`,
  `pos-save-status`, `pos-sale-notice`, `pos-notice-dismiss`,
  `pos-rejected`, `pos-read-only`, `pos-cancel-sale`, `pos-cancel-dialog`,
  `pos-pay` (kasa s tlačítky úhrady `pos-pay-cash` / `pos-pay-card`),
  `pos-pay-dialog` (`pos-pay-method-<způsob>`, `pos-pay-reason-<způsob>`,
  `pos-pay-amount`, `pos-pay-pad`, `pos-pay-note-<haléře>`,
  `pos-pay-change`, `pos-pay-card-reminder`, `pos-pay-saving`,
  `pos-pay-progress`, `pos-pay-failed`, `pos-pay-back`, `pos-pay-confirm`),
  `pos-pay-refused`, `pos-result` (`pos-result-amount`,
  `pos-result-received`, `pos-result-change`, `pos-result-number`,
  `pos-result-print`, `pos-result-next`, `pos-result-loading`),
  `pos-today-open-list`, `pos-today-dialog` (`pos-today-list`,
  `pos-today-sale` s `data-receipt`, `data-doc` a `data-method`,
  `pos-today-number`, `pos-today-amount`, `pos-today-print`,
  `pos-today-open`, `pos-today-empty`, `pos-today-more`,
  `pos-today-failed`, `pos-today-retry`, `pos-today-close`),
  `pos-ask-dialog`, `pos-row-dialog`, `pos-search-open`,
  `pos-search-dialog`, `pos-search-input`, `pos-search-results`,
  `pos-search-item` (`pos-search-item-name`), `pos-search-empty`,
  `pos-search-more`. Názvy tlačítek, řádků, kas a položek hledá průchod
  kasy (`tests/e2e/pos-walkthrough.spec.mjs`) přes vnořené testidy
  `…-text` / `…-name` a porovnává je s daty sady, ne s texty rozhraní.

### Účtenka v prohlížeči

Účtenku pro účtenkovou tiskárnu umí nakreslit i prohlížeč (#222 U45, U46,
U49, `tasks/pos-browser-receipt.md`) — z **téže šablony**: server pošle
přečtené značky jako strukturu ([prints.md](prints.md) § 13.9) a frontend
z nich složí obraz. Druhá šablona nevzniká.

- **`utils/receiptRows.js`** (čisté funkce, test
  `tests/Unit/receiptRows.test.mjs` nad společnými vzory
  `tests/Fixtures/EscPos/*.receipt.json`): `receiptRows(elements)` →
  `{rows, unknown}`. Řádek je `text`, `row` (levá a pravá strana), `line`
  nebo `feed`; `qr` se vypíše jako text, `cut` a `drawer` se vynechají
  a posun papíru na konci účtenky se zahodí (U51). Neznámý prvek se
  přeskočí a jeho typ vrátí `unknown` — komponenta ho zapíše do konzole.
  Mezery na začátku textu jsou `indent` (odsazení bloku), dvojitá šířka
  nebo výška je `size: 'large'`, obojí `'huge'`. `receiptPaper(šířka)` dává
  rozměry: papír 80 mm má okraj 4 mm (obsah 72 mm), 58 mm okraj 5 mm
  (obsah 48 mm) — tisková plocha účtenkové tiskárny je užší než papír —
  a násobky velkého písma, na úzkém papíře menší. `receiptFromResponse()`
  třídí odpověď endpointu na `ready` / `unavailable` / `failed` / `expired`.
- **`components/receipt/ReceiptView.svelte`** (props `receipt`, `width`)
  kreslí řádky; text vkládá jako text, nikdy jako HTML. Vzhled je v
  samostatném **`components/receipt/receipt.css`** — bez tokenů aplikace,
  rozměry v mm a bodech, **černá na bílé v každém vzhledu** (obraz papíru,
  ne část rozhraní). Tutéž komponentu a styl používá dokument pro tisk
  z prohlížeče.
- **Zalamování:** písmo je proporcionální, šířku řádku neurčuje počet
  znaků. Levá část řádku se láme, hodnota vpravo zůstává na posledním řádku
  u pravého okraje a nezlomí se; číslice mají stejnou šířku
  (`tabular-nums`), takže sloupec částek drží. Která hodnota se zlomit
  nesmí, říká `isAmountLike()` (částka, číslo, datum, procento); ostatní
  hodnoty (jméno, IBAN) se na úzkém papíře zalomit smějí a popisek vlevo
  se pak neláme uvnitř slova.
- **Tisk přes dialog prohlížeče** (U47–U50):
  `components/receipt/printReceipt.js` `printReceiptInBrowser({receipt,
  width, title})` připojí `ReceiptView` do vlastního dokumentu skrytého
  rámu se stylem `receipt.css?inline` — tiskne se jen účtenka a styl
  stránky se do ní neplete. Rám a list řeší obecné
  **`utils/browserPrint.js`** `printInFrame()` (test
  `tests/Unit/browserPrint.test.mjs`): dokument rámu se plní přes DOM
  (titulek, jazyk, styl — žádný text do HTML), po `document.fonts.ready`
  a vykreslení se změří výška obsahu a dosadí `@page { size: <šířka>mm
  <výška>mm; margin: 0 }` (`pageHeightMm()` — nahoru na desetinu milimetru
  s rezervou 1 mm, aby zaokrouhlení nepřidalo druhý list). Okraje nese
  obsah, ne list. Název dokumentu (číslo prodejky) se nastaví rámu
  i stránce — jméno úlohy bere Chrome ze stránky, Firefox a Safari z rámu
  — a stránce se po tisku vrací. Po `afterprint` se rám odstraní a fokus
  se vrátí stránce, aby čtečka v režimu klávesnice psala dál do ní;
  prohlížeč, který konec tisku neohlásí, uklidí další tisk nebo pojistka
  po 5 minutách. Funkce vrací jen `{ok}` = dialog se otevřel. **Rozměr
  listu je pro prohlížeč doporučení** — rozhoduje ovladač tiskárny a volba
  uživatele v dialogu; na tiskárně A4 vyjde účtenka vlevo nahoře.
- Nový prvek struktury = úprava `receiptRows()` a `ReceiptView` ve stejném
  commitu jako `ReceiptElement::toArray()` a přegenerované vzory.

### Číselná klávesnice (`ui/NumberPad.svelte`)

Sdílená klávesnice na obrazovce pro zadání čísla prstem (#222 U27) — displej
s rozepsaným číslem a mřížka 3 × 4. Vznikla pro kasu, ale kasu nezná.

- **Displej není `<input>`:** fokus pole by na tabletu vysunul systémovou
  klávesnici. `value` (bindable) je rozepsané číslo s desetinnou **tečkou**
  (`''`, `'12'`, `'0.'`, `'1.5'`); čárku podle jazyka dosazuje až zobrazení.
  Co je platná hodnota, rozhoduje volající (`invalid` jen obarví displej).
- **Props:** `decimals` (0 = bez klávesy čárky), `maxIntegerDigits`, `unit`,
  `label`, `invalid`, `onSubmit`, `testid`.
- **První stisk nahrazuje předvyplněnou hodnotu** (jako psaní do označeného
  pole), mazání ji upravuje. Komponenta proto vzniká s dialogem
  (`{#if open}`), ne jednou pro víc zadání.
- **Hardwarová klávesnice:** komponenta sama neposlouchá — volající jí
  předá událost přes `handleKey(event)` z místa, které ví, že je navrchu
  (`Modal` `onKeydown`). Vrací `true`, když klávesu zpracovala.
- Čisté funkce `utils/numberPad.js` (`padPress`, `padKeyFromEvent`,
  `padDisplay`; testy `tests/Unit/numberPad.test.mjs`), `data-testid`
  `pad-display`, `pad-key-<0–9>`, `pad-key-decimal`, `pad-key-backspace`,
  `pad-key-clear`.

### Stránka Doplňky

Panel `addons` v Nastavení → Aplikace (`components/settings/AddonsPanel.svelte`,
`api/addons.js`, #178; server [rest-api.md](rest-api.md) → `/_ui/addons…`,
[modules.md](modules.md) §9). Jen pro administrátora.

- **Co jde, říká server** — tlačítka Zapnout / Vypnout / Dokončit se kreslí
  z `addon.actions`, ne ze stavu (D12). Stav → štítek (`Badge`), tlačítka,
  obsah dialogu, texty výsledků a oznámení počítají čisté funkce
  `utils/addons.js` (testy `tests/Unit/addons.test.mjs`).
- **Změna běží na serveru** (POST → 202). Stránka sleduje `id` změny —
  založené tady, nebo zahlédnuté jako běžící — a po dobu `busy` se obnovuje
  po 2 s: tik přeskočí skrytou stránku (`document.hidden`), návrat na ni
  (`visibilitychange`) obnoví hned, chyba dotazu nechává poslední stav
  (server může být uprostřed upgradu). Efekt závisí jen na odvozeném
  `polling`, takže odpovědi interval nezakládají znovu.
- **Po doběhnutí** oznámení přes globální `noticeStore` a obnovení navigace
  (viz Mode systém → Obnovení navigace po změně modulů) — i po neúspěchu,
  nedokončená změna už `main.json` změnila.
- **Vypnout** = `GET …/disable-check` → `Modal` (ne `ConfirmDialog` — ten
  bere jen text): blokující nálezy `Notice` danger a neaktivní Vypnout,
  varování `Notice` warning, potvrzení posílá otisk nálezů. Odpověď 409
  s nálezy dialog překreslí s poznámkou, že se stav změnil. Zapnout
  a Dokončit potvrzuje `ConfirmDialog`.
- **Nedokončeno** — `Notice` danger s rozbalitelným koncem výpisu
  (`<details>`), akce Dokončit. Pod seznamem tabulka Historie změn.
- **Doplněk spravovaný správcem serveru** (`addon.managed`, #216 D5) —
  řádek nemá tlačítka (`actions` jsou prázdné) a pod popisem nese větu
  `addons.managed`; o tom, jestli se vypíše, rozhoduje `managedNote()`.
  Vypnutý takový doplněk server v seznamu neposílá.
- Texty `addons.*`, chybové kódy `error.ADDON_*`; pravidlo služby (422
  `ADDON_RULES`) se překládá podle `details[0].code` (`addons.rule.*`) —
  `missingPrerequisite` vypisuje jména modulů z `details[0].prerequisites`.

### Command palette

Spotlight/Cmd-K overlay pro rychlou navigaci — **shell-nezávislá**: renderuje
ji `AppShell`, shelly dodávají jen trigger (kontrakt `docs/ui-shells.md` §4,
koncept §9). Realizováno Fází 2 UI shells (issue #45).

- **Trigger:** globální zkratka `Ctrl/Cmd+K` (keydown v `AppShell`; nereaguje
  při focusu v `input`/`textarea`/`contenteditable` mimo paletu) + lupa
  v hlavičce sidebaru (připnutý, vysunutý i mobilní drawer — otevření
  palety drawer i vysunutý sidebar zavře; skrytý sidebar lupu nemá, zbývá
  zkratka). Tooltip nese
  zkratku dle platformy (`⌘K` / `Ctrl+K`). Klávesa je v
  `utils/shellShortcuts.js` (`isPaletteShortcut(event)`): nativní
  aplikace ji nepoužije a **webová aplikace nepoužívá zkratky vyhrazené
  aplikaci** (⌘O, ⌘1–⌘9, ⌘N, ⌘W a další) — seznam je v kontraktu mostu
  [`native-bridge.md`](native-bridge.md) §2.7, viz
  [13.5 → Vyhrazené klávesové zkratky](#vyhrazené-klávesové-zkratky).
  Nová zkratka s Ctrl / ⌘ se proti němu ověřuje. Tamtéž je druhá zkratka
  shellu Ctrl+B / ⌘B (`isSidebarShortcut(event)`, skrytí sidebaru —
  *Sidebar — skrytí, vysunutí a šířka* výše).
- **Architektura providerů** (`stores/palette.svelte.js`): zdroj nabídky =
  záznam `SOURCE_DEFS` (mód + i18n klíč skupiny + URL stromu) — v1 tři
  navigační stromy (app / settings / account) + skupina recents na prázdný
  vstup. Přidání zdroje (nápověda, fulltext záznamů — v2) = nový provider,
  ne přepis. Stromy se stahují lazy při prvním otevření a cachují po dobu
  session (`resetSources()` je zahodí po změně modulů zdroje dat, #178 U9); app strom přednostně z `navigationStore.appNavTree`. Selhání
  jednoho zdroje = chybový řádek ve výsledcích, paleta zůstává použitelná.
- **Matching** (`utils/paletteMatch.js`, čisté funkce): folding diakritiky
  („uctarna" → „Účtárna") per znak s mapou indexů — zvýraznění shod
  (`ranges`) se mapuje na původní label. Ranking prefix > začátek slova >
  subsequence; remíza → boost položek z recents; max 10 výsledků na skupinu,
  žádná virtualizace.
- **Recents** (`utils/recents.js`): localStorage `shpd_recents_<userId>`
  (DS izolaci řeší origin/subdomain), pole `{id, label, icon, type, ts}`,
  cap 7, dedup dle id. Zaznamenává `navigationStore.navigate()` — **jen app
  mód** a jen položky s `id`, takže se učí i z běžné navigace sidebarem;
  ad-hoc cíle (`navigateToViewer`/`navigateToPanel`) se neukládají. Paleta
  při zobrazení resolvuje živý leaf ze stromu podle id (zmizelé položky se
  přeskočí).
- **Výběr cíle z jiného módu** = přepnutí módu
  (`enterSettings`/`enterAccount`/`exitToApp`) + `navigate()` s originálním
  objektem leafu ze stromu.
- **UI** (`chrome/CommandPalette.svelte`): vlastní overlay v horní třetině
  (ne `ui/Modal`), lifecycle dle vzoru `ThemePanel` (klik na backdrop,
  keydown listener registrovaný až po otevření; Esc přes zásobník vrstev —
  paleta nad modalem zavře jen sebe), šipky/Enter, autofocus,
  `aria-activedescendant`; aktivní řádek mění `mousemove` (ne hover),
  aby se výběr nehýbal pod rukama při psaní.

---

## 5. Prohlížeč tabulek (TableBrowser)

Generická komponenta — dostane název tabulky a vykreslí prohlížeč s daty z API.

### Flow

1. Fetch metadata: `GET /_meta/tables/{table}` → sloupce, typy, groups
2. Fetch data: `GET /{table}?limit=20&offset=0` → záznamy
3. Vykreslí tabulku podle metadat

### Funkce

- **Dynamické sloupce** — z metadat, filtrované (bez id, password_hash, json)
- **Formátování podle typu** — varchar→text, int→číslo vpravo, boolean→Ano/Ne, date a datetime přes `utils/formatDate.js` (česky `dd.mm.yyyy` / `dd.mm.yyyy hh:mm`, anglicky `yyyy-mm-dd` / `yyyy-mm-dd hh:mm` — `docs/design-system.md` §11 → Datum a čas), numeric→desetinná místa
- **Řazení** — klik na hlavičku, toggle asc/desc, API sort parametr
- **Stránkování** — offset-based, 20/50/100 na stránku, předchozí/další
- **Tlačítko „Nový záznam"** — otevře FormDialog pro vytvoření
- **Dvojklik na řádek** — otevře FormDialog pro editaci

---

## 6. Editační formuláře

Generický renderer — `FormRenderer` dostane tabulku a volitelně ID záznamu, stáhne metadata a vykreslí formulář.

### Flow

1. Fetch metadata: `GET /_meta/tables/{table}` → sloupce, typy, groups, nullable
2. Pokud editace: fetch záznamu `GET /{table}/{id}`
3. Vykreslí formulář — `FormField` mapuje typ sloupce na UI komponentu
4. Uložení: `POST /{table}` (nový) nebo `PUT /{table}/{id}` (editace)
5. Validační chyby ze serveru se mapují na pole formuláře

### Mapování typ → komponenta (FormField)

| Typ sloupce | Komponenta |
|-------------|-----------|
| varchar | Input (text) |
| text, longtext | TextArea |
| text, longtext s `format` (`markdown`, `markdownTemplate`) | MarkdownEditor — prvek `input_type: markdown` (viz Editor Markdownu) |
| int, smallint, bigint | NumberInput (step=1) |
| numeric | NumberInput (step z scale) |
| boolean | Checkbox |
| date | DateInput |
| datetime | Input (datetime-local) |
| enumInt, enumString | Select (budoucí: options z konfigurace) |

### Editor Markdownu

Pole s formátovaným textem (#192) — prvek formuláře `input_type: markdown`
kreslí `ui/MarkdownEditor.svelte`. Píše se v něm jako ve Wordu, ukládá se
Markdown; formát, renderer na serveru a meze popisuje `docs/markdown.md`.

- **Líné načtení.** Komponenta je v hlavním balíku, ProseMirror ne:
  `utils/markdown/editor.js` bere dynamickým importem při připojení a do té
  doby drží výšku pole. Když se modul nenačte, zůstane pole se zdrojovým
  Markdownem. Totéž `ui/MarkdownView.svelte` s `utils/markdown/render.js`.
- **Hodnota.** `value` je Markdown v podobě editoru (`-` u odrážek, `##`,
  zarovnané tabulky). Mění ji **jen úprava uživatele** — po připojení ani
  po převzetí hodnoty zvenku se nepřepisuje, jinak by formulář hlásil změnu
  hned po otevření. Kdo porovnává text s vlastní předlohou, vezme její
  podobu z `onNormalized` (nebo z `normalizeMarkdown()` v `convert.js`).
- **Šablona** (`template`, z prvku `template: true`): značky Twig
  `{{ … }}`, `{% … %}`, `{# … #}` zůstávají znak po znaku a zvýrazní se.
  Mimo šablonu jsou složené závorky obyčejný text.
- **Popisek.** Editor není `<input>` — popisek si bere přes
  `aria-labelledby`. `FormElement` proto dává popisku id
  `shpd-label-<sloupec>-<suffix>` (`FormFieldRow` prop `labelId`); id pole
  `shpd-<sloupec>-<suffix>` nese kořen editoru.
- **Vložení textu zvenku.** Kořen editoru poslouchá událost
  `shpd-insert-text` (`detail.text`) a text vloží na místo výběru —
  používá ji nabídka proměnných `PrintTextVariables.svelte`, která pole
  hledá podle začátku id. Pole jen ke čtení nese `data-disabled="true"`.
- **Lišta** je `role="toolbar"` s jednou zastávkou tabulátoru a šipkami
  mezi tlačítky; přepínače nesou `aria-pressed`. V tabulce přibude řádek
  úprav tabulky a blokové příkazy jsou vypnuté. Adresa odkazu se zadává
  v `ui/Popover.svelte` (Esc přes zásobník vrstev) a projde jen `http(s)`
  a `mailto` (`safeHref` / `resolveHref`).
- **Styly obsahu** jsou v `styles/markdown-content.css` (kořen
  `.shpd-markdown`), globální a společné pro editor i zobrazení: DOM
  uvnitř kořene píše ProseMirror, scoped styly Svelte na něj nedosáhnou.
- **Testy** převodu, adres odkazů a rozkladu sloučených buněk:
  `tests/Unit/markdownConvert.test.mjs`. `convert.js`, `schema.js`
  a `spanGrid.js` neimportují DOM ani `prosemirror-view`.

### Layout

- Pole seskupené podle `columnGroups` z metadat
- Dvousloupcový grid (responzivní → 1 sloupec na úzkých obrazovkách)
- Auto-managed pole (id, created, modified) a systémové pole (`system: true`) se nezobrazují
- password_hash se nezobrazuje v editaci

**`FormInline` v úzké sekci** — inline skupina (víc polí na jednom řádku,
např. „Platnost od / do") se pod `30rem` šířky sekce (kontejner
`form-section`, #157 D119) rozpadne na samostatná pole pod sebou, každé
se svým popiskem nad sebou (splyne s běžnými poli, která mají v úzké
sekci popisek také nad polem). Rozhoduje šířka sekce, ne okno; obě podoby
jsou jedno DOM přepínané CSS (`@container`), `layoutStore.isMobile` se
nepoužívá. Detaily v [`edit-forms.md`](edit-forms.md) sekce *4.4 inline*.

**`FormStateBar` na mobilu** — footer formuláře má na desktopu Uložit
+ všechny přechody dokladu (Potvrdit, Archivovat, Storno…) vedle sebe.
Na ≤ 48rem se na úzkou obrazovku nevejdou, proto jdou do kebab menu (⋮)
— sdílený `ui/KebabMenu` (#155 D114; placement `top` — footer je dole,
otevírá se nahoru):
**destruktivní** přechody (`archive`/`trash`/`cancelled` — Archivovat,
Stornovat, Smazat; v kebabu červeně), **`concept`** (Uložit jako koncept
— pomocná akce, v kebabu neutrálně) a přechody s příznakem **`mobileKebab`**
v docStates (vedlejší akce, jejíž `stateStyle` na rozlišení nestačí — např.
„Pozastavit" u úkolů má `edit` stejně jako „Opravit" u faktur). **Postupové**
přechody (Potvrdit, V pořádku, Opravit…; v daném stavu jich je max pár)
zůstávají viditelné vedle Uložit. Stejná komponenta jako
kebab ve vieweru (`MobileTopBar`) a v patičce náhledu dokladu z pošty —
strukturní přepnutí (tlačítka → kebab) řízené `layoutStore.isMobile`
(ne CSS); pravidla v `design-system.md` §8 *Akce na telefonu*. Kebab volá stejný `onTransition`
jako tlačítko, takže případný `confirm` proběhne stejně. Detaily v
[`edit-forms.md`](edit-forms.md) sekce *Toolbar formuláře (FormStateBar)*.

### FormDialog

Modal wrapper — otevírá se z TableBrowser (tlačítko / dvojklik). Po uložení se prohlížeč automaticky refreshuje.

---

## 7. Viewer systém

Viewer je specializovaný prohlížeč pro složitější tabulky — na rozdíl od generického `TableBrowser` (který funguje čistě z metadat) viewer implementuje vlastní renderování řádků, filtrování a detail panel. Každý viewer je PHP třída dědící `TableViewer`.

### Grid layout (tabulka)

Vedle výchozího list layoutu (t1/i1/t2/i2/t3) umí viewer **grid** — klasickou
tabulku se sloupci, sticky hlavičkou, volitelným součtovým footerem a detailem
v non-modálním slide-over draweru. Layout je prezentační režim jednoho vieweru
(ne jiná třída): `selectRows()`, filtry, search i detail zůstávají sdílené,
viewer navíc implementuje `getGridColumns()` + `renderGridRow()` (volitelně
`getDefaultLayout()`, `renderGridFooter()`, `getGridOptions()`). Meta pak vrací
`layouts`/`defaultLayout`/`grid`, endpoint `rows` přijímá `layout=grid`.
Na mobilu (≤ 48rem) grid degraduje na list — `renderRow()` zůstává povinný.
Stejný drawer používá i list layout, když je viewer užší než seznam
+ nejužší detail — bez nastavené šířky seznamu `55rem` (#133 D58, #212,
výše *Úzký viewer se seznamem a šířka seznamu*).
Buňky používají stejný span formát jako list vč. badge varianty
(`{text, badge: style}` → pilulka, sdílená `SpanBadge.svelte` +
`viewerSpans.js`; `badge: success` = tečka + text, #153 D99).

**Řazení** (F2): sloupce se `sortable: true` mají klikatelnou hlavičku
(cyklus asc → desc → výchozí, indikátor ↑/↓); server dostává
`sort=<colId>:<asc|desc>`, controller validuje proti sortable sloupcům
a injektuje přes `TableViewer::setSort()` — viewer řadí helperem
`buildSortedOrderBy()` (signatura `selectRows()` se nemění). **Toggle
list ↔ grid** (F2): ikona vedle searche (desktop, `layouts.length > 1`),
volba se persistuje per-DS v localStorage `shpd_viewer_layout`
(`utils/viewerLayout.js`), priorita persisted > `defaultLayout`.
Kompletní kontrakty a rozhodnutí: `docs/viewer-grid.md`. Piloty:
`JournalViewer` (grid default + footer Σ MD/DAL, 4 sortable sloupce),
`BankTransactionsViewer` (první editovatelný grid, badge Zaúčtování,
bez footeru).

### Stromový layout (tree)

Třetí layout pro tabulky se sloupcem rodiče: odsazené řádky s rozbalováním,
celý strom v jedné odpovědi bez stránkování, detail vždy v draweru. Viewer
implementuje `getTreeOptions()` + `selectTreeRows()` +
`selectTreeRowsByIds()` + `compareTreeRows()` + `renderTreeRow()`; pořadí,
hloubku a předky nalezených uzlů (kontext při hledání, tlumeně) skládá
`TreeRowsBuilder`. Meta vrací `layouts` s `tree` a klíč `tree`, endpoint
`rows` přijímá `layout=tree`. Rozbalení si pamatuje prohlížeč per zdroj
dat a viewer (`utils/viewerTreeState.js`); při hledání, vlastním filtru
nebo jiné záložce stavů je strom dočasně rozbalený celý. Řádek smí nést
akci (`rowAction`, „+“ na konci řádku). Na telefonu strom **nedegraduje**
na seznam — kreslí se přes celou šířku s dvouřádkovými řádky.
**Přepínač layoutů** je obecný: další layout v pořadí `meta.layouts`.
Kompletní kontrakt: `docs/viewer-tree.md`. Pilot: `PlacesViewer`.

### Mobilní viewer (list/detail)

Na ≤ 48rem se viewer přepne z dvoupanelu na list/detail přepínání:
v daný moment je vidět buď seznam, nebo detail (řídí `selectedRowId`).
Bez vybraného záznamu se zobrazí seznam přes celou šířku; po kliknutí
na řádek se seznam skryje (CSS přes třídy `shpd-viewer__body--mobile`
a `shpd-viewer__body--detail`) a detail zabere celou šířku.

Lišta vieweru je na telefonu jen řádek hledání s tlačítkem filtrů
a štítky aktivních filtrů (*Lišta vieweru* níže, režim `phone`). Akce se
přesouvají do `MobileTopBar` (přes screen surface kanál
v `layout.svelte.js`):

- Seznam: hamburger + titul + akce seznamu jako ikony (Přidat, …) — bez
  Otevřít, záznam se otevírá klepnutím na řádek.
- Detail: ← zpět (vlevo, místo hamburgeru) + titul záznamu + hlavní
  akce jako ikona + kebab (⋮) se zbytkem akcí (sdílený `ui/KebabMenu`,
  podoba `plain`).

Viewer publikuje akce reaktivně přes `layoutStore.setScreenSurface(...)` podle
`selectedRowId`; akce nesou navázaný `onClick`, takže MobileTopBar
o vieweru nic neví — jen volá `action.onClick()`. Seznam mapuje
`meta.toolbar`, detail `detailToolbar` (= `result.data.toolbar`); obojí
přes `handleToolbarAction`, stejně jako lišta vieweru na desktopu.
Hlavní akce v detailu = heuristika „první v `detailToolbar`". Snooze/
dismiss/recheck a `kind` akce nejsou v `detailToolbar` — žijí v
`detail.actions` uvnitř `ViewerDetail` (na mobilu plná šířka detailu),
takže do top baru nepatří. Při unmountu / přepnutí na desktop viewer
volá `clearScreenSurface()`. Na desktopu akce nese lišta vieweru.

### Architektura

```
Viewer.svelte          (frontend — lišta, infinite scroll, detail panel)
  ↕ REST API
ViewerController       (PHP — meta, rows, detail)
  ↕
TableViewer (abstract) (PHP — bázová třída se všemi helpers)
  ↕
PersonsViewer          (PHP — konkrétní viewer pro base.persons)
```

### API endpointy vieweru

| Endpoint | Popis |
|----------|-------|
| `GET /_ui/viewer/{id}/meta` | Metadata: name, table, filters, toolbar, viewGroups, bottomTabs, newRecordDefaults, layouts, defaultLayout, grid, tree |
| `GET /_ui/viewer/{id}/rows` | Záznamy (stránkované, fulltext, viewGroup + bottomTab filter) |
| `GET /_ui/viewer/{id}/detail/{recordId}` | Detail vybraného záznamu (tabs) |

Parametry pro `rows`:
- `page=0` — číslo stránky (0-based), server vrátí pageSize+1 pro detekci `hasMore`
- `search=text` — fulltext hledání
- `filter[viewGroup]=active` — filtr skupiny stavů (active / archive / trash; bez = vše)
- `filter[bottomTab]=<id>` — aktivní záložka vieweru (id z `meta.bottomTabs`;
  význam zná jen viewer — číselná řada, šanon…, viz níže). Viewer, který
  otevírá na první neprázdné záložce, dostane první dotaz **bez** ní
  a záložku vybere server (`bottomTabs.active` v odpovědi)
- `filter[<id>]=<hodnota>` — custom filtry vieweru (definice z `meta.filters`,
  tlačítka v liště — viz *Filtry vieweru* níže). `ViewerController::rows`
  parsuje `filter[...]` genericky a předává do `selectRows()` jako
  `[{id, value}, …]`. Odpověď stránky 0 nese `filterLabels` — popisky
  hodnot aktivních filtrů pro tlačítka lišty
- `layout=grid` — grid render řádků (`renderGridRow()`, tvar `cells`);
  bez parametru list. Na page 0 odpověď obsahuje i `footer`, pokud viewer
  implementuje `renderGridFooter()`. Viz `docs/viewer-grid.md` §3
- `sort=<colId>:<asc|desc>` — řazení gridu (jen s `layout=grid`); colId
  musí být `sortable` sloupec, nevalidní hodnota se tiše ignoruje.
  Viz `docs/viewer-grid.md` §7.1

Odpověď stránky 0 nese navíc, co se mění s hledáním a filtry (#225 D10):
`bottomTabs` `{counts: [{id, count}], active?}` u vieweru, který dává
počty záložek, `header` — blok obsahu nad seznamem — a u gridu `columns`,
když sloupce závisejí na filtru (vše níže → *Záložky vieweru*
a *Obsah nad seznamem*).
- `layout=tree` — stromový render (`renderTreeRow()`, tvar `cells` +
  `parent`, `depth`, `childCount`, `match`); celý strom najednou, `page`
  a `sort` se nečtou, `hasMore` je vždy `false`. Víc vybraných uzlů než
  strop → `tooMany: true` a žádné řádky. Viz `docs/viewer-tree.md` §3

### Stav (skupiny stavů)

Pokud viewer vrací neprázdné `viewGroups` v meta odpovědi, lišta má jako
první prvek tlačítko stavu s nabídkou (`ViewerViewGroupMenu`, #213 D188;
v úzké liště a na telefonu je stav v panelu filtrů):

| Skupina | Filtr | Popis |
|-----|-------|-------|
| **Aktivní** | `filter[viewGroup]=active` | Koncepty, V opravě, V pořádku |
| **Archív** | `filter[viewGroup]=archive` | Archivované záznamy |
| **Koš** | `filter[viewGroup]=trash` | Smazané záznamy |
| **Vše** | bez filtru | Všechny záznamy |

Přepnutí stavu resetuje stránku a výběr záznamu. Výchozí: Aktivní.

### Záložky vieweru

`bottomTabs` (`{tabs: [...], default: id|null, placement, open}`) — lišta
záložek, kterou definuje viewer přes `TableViewer::getBottomTabs()` a
`getDefaultBottomTab()`. Kontrakt (umístění, počty, výchozí záložka) drží
na serveru `Core\Viewer\ViewerTabs`, na frontendu čisté funkce
`utils/viewerTabs.js` (`tests/Unit/viewerTabs.test.mjs`). Záložka =
`{id, label, newRecordDefaults?, hideEmpty?}`:

- `id` (string i int) je pro frontend **neprůhledné** — posílá se zpět
  nezměněné jako `filter[bottomTab]` a interpretuje ho výhradně
  `selectRows()` daného vieweru. Žádné sdílené sentinely. Frontend id
  porovnává jako text (z odkazu přichází vždy jako string).
- `label` je lokalizovaný serverem.
- `newRecordDefaults` (volitelné) — výchozí hodnoty záznamu založeného
  z aktivní záložky; frontend je slije **přes** `meta.newRecordDefaults`
  vieweru (záložka vítězí) a pošle formuláři jako `defaultData`.
- `hideEmpty` (volitelné) — záložka se ukazuje, jen když má záznamy
  (potřebuje počty); aktivní zůstává vidět i prázdná, ať po vyřízení
  posledního záznamu nezmizí pod rukama (`shownTabs()`).

**Umístění** (`placement`, #225 D10): `bottom` — lišta pod seznamem
(výchozí; číselné řady, šanony) — nebo `top` — nad seznamem, hned pod
lištou vieweru (`TableViewer::getBottomTabsPlacement()`). Obě umístění
kreslí týž snippet `tabStrip` ve `Viewer.svelte`; liší se jen hrana
a strana podtržení. Lišta je ortogonální ke stavu v horní liště
(viewGroup filtruje `docState`) a ukazuje se, když je záložek víc než
jedna; při jedné se filtr aplikuje, ale lišta ne. Úzká lišta roluje do
strany.

**Počty** (#225 D10): viewer, který přepíše
`getBottomTabCounts($search, $filters)` (id záložky → počet, jedním
dotazem pro všechny záložky, filtry bez `bottomTab`), má u každé záložky
číslo. Počty **nejdou s meta**, ale s první stránkou řádků
(`bottomTabs.counts` — seznam `{id, count}`, ne mapa: id je text i číslo)
a s řádkem načteným po výběru v buňce — po rozhodnutí se tak změní bez
nového načtení meta a platí pro aktuální hledání a filtry. Podmínku
záložky má viewer na jednom místě, ze kterého bere řádky i počet; dvě
kopie by se rozešly. Nulový počet je tlumený.

**Která záložka se otevře** (`open`): `default` = `default` z meta (musí
být v seznamu), jinak první. `firstNonEmpty`
(`TableViewer::opensOnFirstNonEmptyTab()`, jen s počty) = frontend pošle
první dotaz na řádky bez `filter[bottomTab]`, controller podle počtů
vybere první záložku zleva, která má záznamy
(`ViewerTabs::firstNonEmpty()`), řádky vybere z ní a řekne ji v
`bottomTabs.active` — meta filtry nezná, proto výchozí záložku určit
nemůže. Odkaz `open_viewer` smí záložku určit klíčem `target.tab`
(`initialTab()` — má přednost, pokud ji viewer má). Přepnutí vieweru stav
resetuje; aktivní záložka se nepamatuje.

Konzumenti:

| Viewer | Záložky | Umístění, počty | `newRecordDefaults` |
|--------|---------|-----------------|---------------------|
| `DocsHeadsViewer` per-type (`ReceivedInvoicesViewer`, `IssuedInvoicesViewer`, …) | číselné řady `$scopedDocType` ve stavu V pořádku (`docState = 40`), abecedně; cross-type viewery bez záložek | dole, bez počtů | `{number_series: id}` |
| `RegistryDocumentsViewer` (Spisovna) | Vše (`all`) / živé šanony (id) / Nezařazené (`unfiled`) | dole, bez počtů | u šanonu `{binder: id}` |
| `MapEntriesViewer` (Položky map převodu) | Konflikty (`hideEmpty`) / S návrhem / K výběru / Vybrané / Nepřevádí se / Ostatní | nahoře, s počty, otevírá na první neprázdné | — |

`data-testid`: `viewer-tabs`, `viewer-tab` (atribut `data-tab-id`).

### Obsah nad seznamem

Viewer smí nad řádky — pod lištou a záložkami — ukázat **jeden blok
sdíleného obsahu** (#225 D10): větu, co s položkami záložky, hlášku nebo
tlačítka. Vrací ho `TableViewer::getListHeader($search, $filters)`
(`null` = nic); blok je ze sdílených typů (`DetailContent::SHARED_TYPES`,
víc bloků `composite`) a controller to hlídá — blok mimo kontrakt je
výjimka, tedy chyba vieweru, ne tiše rozbitý blok.

- Jde s **první stránkou řádků** (`header`) a s řádkem načteným po výběru
  v buňce, takže sleduje hledání, filtry i aktivní záložku — i tu, kterou
  vybral server.
- **Viewer tu jen čte.** Co se má stát, je akce v bloku `actions`: akce
  záznamu (i záznamu **jiné tabulky** — chráněná
  `TableViewer::recordActionsOf($table, $record, $recordId)` vrací tytéž
  položky jako detail toho záznamu) nebo navigační. Provede ji sdílený
  spouštěč akcí (níže) jako tlačítko detailu; po akci se seznam načte
  znovu.
- Kreslí ho `ContentBlock` v obalu `shpd-viewer__list-header`
  (`data-testid="viewer-list-header"`) nad seznamem i tabulkou; odpověď
  stromu ho nenese.

**Sloupce gridu podle filtrů**: viewer, jehož sloupce závisejí na filtru
(názvy podle zvoleného záznamu, sloupec navíc bez něj), je vrací z
`getGridColumnsFor($filters)` a controller je pošle s první stránkou gridu
(`columns`); frontend je použije místo `meta.grid.columns`
(`docs/viewer-grid.md` § 3.5).

První uživatel je seznam Položky map převodu: věta pod záložkou, tlačítko
**Schválit návrhy (N)** mapy a upozornění na sloučené účty
(`docs/import-converter.md` § 7).

### Lišta vieweru (`ViewerBar.svelte`)

Nad seznamem i detailem leží jedna lišta přes celou šířku vieweru (#213
D187–D201), stejná pro seznam, tabulku i strom: **stav · akce · hledání ·
přepínače · tlačítka filtrů · „+ Filtr“**. Sloupec seznamu pod ní nese jen
řádky a záložky vieweru. Vzhled a pravidla jsou v
[`design-system.md`](design-system.md) §8 *Lišta vieweru a filtry*; tady
je kontrakt.

Stav drží `Viewer.svelte` (aktivní skupina stavů, text hledání, hodnoty
filtrů, popisky hodnot) a lištu jen kreslí `ViewerBar` — dostává
`viewGroups`, `actions`, `searchText`, `filters`, `values`, popisky
a zpětná volání. Co se dá spočítat bez komponenty, je v čistých funkcích
`utils/viewerFilters.js`, `utils/viewerToolbar.js`,
`utils/viewerBarLayout.js` a `utils/viewerKeywords.js` (testy v
`frontend/tests/Unit/`). Pole hledání je `ViewerSearchField` — umí
i filtry psané slovem, *Klíčová slova v hledání* níže.

**Akce lišty jsou akce seznamu.** `meta.toolbar` =
`TableViewer::getToolbarActions()` a výběrem řádku se nemění: metoda
vrací `create` a `edit` vždy, bez ohledu na parametr vybraného řádku.
Frontend dává akci Otevřít (`edit`) `disabled`, dokud není vybraný řádek,
jehož detail `edit` ve svém `toolbar` nese (zamčený záznam ho nemá) —
`listToolbarActions()`. Akce, která se týká jednoho záznamu, patří do
`detailActions()` (*Akce detailu* níže), ne do lišty. Hlavička draweru
úzkého vieweru nese z `toolbar` detailu jen Otevřít a to, co lišta nemá
(`recordToolbarActions()`).

Lišta smí nést i **navigační akci** (#225 D9): položka `meta.toolbar`
s `kind` z `NAV_ACTION_KINDS` (`open_page`, `open_viewer`, …) a `target`
jde přes sdílený spouštěč akcí (`actionHost.run()`), ne přes pevný seznam
id — tak se seznam vrací na stránku, ze které byl otevřen (Položky map →
Převod dat). Jiný druh akce v liště spouštěč neprovede.

**Tři režimy** (`data-bar-mode` na `[data-testid=viewer-bar]`):

| Režim | Kdy | Co je vidět |
|---|---|---|
| `full` | plná lišta se vejde | vše v jedné řadě |
| `compact` | plná lišta je širší než viewer | akce · hledání · přepínače · tlačítko **Filtr** s počtem → bublina s panelem filtrů (stav je v něm) |
| `phone` | `layoutStore.isMobile` | řádek hledání + tlačítko filtrů s odznakem, štítky aktivních filtrů, panel zdola `ui/BottomSheet` s tlačítkem Hotovo; akce nese horní pruh |

Mezi `full` a `compact` rozhoduje měření, ne breakpoint: lišta kreslí
neviditelnou kopii plné podoby (`inert`, `aria-hidden`, bez `data-testid`)
a `ResizeObserver` porovnává její šířku s obalem — `nextCompact()` vrací
na plnou až s rezervou `2rem`.

Testovací značky: `viewer-bar`, `viewer-view-group` (+ položky
`viewer-view-group:<id>`), `viewer-action:<id>`, `viewer-search`
(+ `-menu`, `-option`, `-note`, `-hint`),
`viewer-filter` s `data-filter-id`, `viewer-filter-popover`,
`viewer-filter-clear`, `viewer-filter-more` (+ `-popover`),
`viewer-filter-reset`, `viewer-filter-toggle`, `viewer-filter-panel`,
`viewer-filter-chip`, `viewer-filter-sheet`, `viewer-filter-done`.

### Filtry vieweru

Viewer deklaruje filtry v PHP přes `TableViewer::getFilters()`; meta
endpoint je vrací jako `filters`. Hodnoty se posílají jako
`filter[id]=value`, prázdná hodnota filtr ruší. Změna filtru resetuje
stránkování; přepnutí vieweru filtry vrací na výchozí hodnoty.

```php
public function getFilters(): array
{
    return [
        // Období — vždy první; definici skládá trait UsesFiscalPeriods.
        $this->fiscalPeriodFilter('fiscal_year', $this->sharedText('period', 'Period'),
            ['month', 'quarter', 'year']),
        ['id' => 'partner', 'label' => 'Partner', 'type' => 'lookup',
         'keyword' => 'partner',
         'placement' => ViewerFilter::PLACEMENT_BAR,
         'lookup' => ['table' => 'base_persons_persons', 'filter' => null]],
        ['id' => 'person_type', 'label' => 'Typ osoby', 'type' => 'select',
         'keyword' => 'type',
         'placement' => ViewerFilter::PLACEMENT_BAR,
         'options' => [['value' => '2', 'label' => 'Firma']]],
        ['id' => 'account', 'label' => 'Účet', 'type' => 'text',         // pod „+ Filtr“
         'keyword' => 'account'],
        ['id' => 'only_errors', 'label' => 'Jen chyby', 'type' => 'checkbox',
         'keyword' => 'errors'],
        ['id' => 'source_kind', 'label' => 'Zdroj', 'type' => 'select',
         'placement' => ViewerFilter::PLACEMENT_HIDDEN, 'options' => […]],
    ];
}
```

Klíče definice — konstanty a pravidla drží `Core\Viewer\ViewerFilter`:

| Klíč | Význam |
|---|---|
| `id` | jméno v `filter[id]`; význam zná jen `selectRows()` vieweru |
| `label` | popisek tlačítka, lokalizovaný serverem (katalog modulu, `columnLabel()`, `sharedText()` — ne literál) |
| `type` | `select`, `text`, `checkbox`, `lookup`, `period` |
| `placement` | `bar` = vlastní tlačítko lišty, **nejvýš tři na viewer**; `more` (výchozí) = pod „+ Filtr“; `hidden` = v nabídce není, nastaví ho jen proklik (`open_viewer` s `filters`) |
| `keyword` | anglický klíč filtru pro hledání (`type`, `due-within`; malá písmena, číslice a pomlčky). **Povinný u každého filtru mimo `hidden`.** Do `meta.filters` jde jako `keywords` — viz *Klíčová slova v hledání* níže |
| `options` | `[{value, label, parent?}]` u `select` |
| `default` | výchozí hodnota (string; `'1'` u `checkbox`) |
| `parentFilter` | závislý `select` — `options` se omezí na `parent === hodnota rodiče`, bez rodiče je neaktivní a změna rodiče ho ruší |
| `lookup` | u typu `lookup`: `{table, filter}` jako u pole formuláře |
| `fiscalYears`, `granularities` | u typu `period` (níže) |

Typy:

- **select** — nabídka voleb; „vše“ je zrušení filtru, ne volba (žádná
  položka `all` v `options`).
- **text** — pole v bublině; použije se po krátké prodlevě psaní, Enter
  hned. Sémantiku (prefix / contains) určuje `selectRows()`.
- **checkbox** — přepínací tlačítko, posílá `'1'`.
- **lookup** — hledání záznamu velké tabulky týmž `LookupInput` a týmž
  endpointem `GET /_ui/lookup/{table}/search` jako pole formuláře (tabulka
  musí mít registrovaný `TableLookup`). Hodnota je **id záznamu**.
- **period** — výběr období sdílený s reporty (`reports/PeriodGrid`).
  Definice nese `fiscalYears` (`[{id, name, months}]`, nejnovější první)
  a `granularities` (podmnožina `month`, `quarter`, `halfYear`, `year`).
  Hodnota: `""` = Vše, `"<id roku>"` = celý rok, `"<id roku>:<od>-<do>"` =
  interval běžných měsíců roku (pořadí 1…n). Definici skládá
  `UsesFiscalPeriods::fiscalPeriodFilter(id, label, granularities,
  výchozí letošní rok)`, hodnotu čte `parsePeriod()` → `?PeriodSelection`
  (neplatná hodnota, cizí rok i nepovolená granularita = `null` = Vše,
  nikdy výjimka) a podmínku dává `PeriodSelection::condition(sloupec
  roku, sloupec měsíce)`: celý rok `rok = id` (včetně otevíracího
  a uzávěrkového období), interval `měsíc IN (id měsíců)`. Viewer bez
  sloupců roku a měsíce si z výběru odvodí rozsah dat sám (Prodejky
  evidence tržeb).

Historický typ `enum` zanikl (#213 U14) — filtr neznámého typu frontend
nekreslí a `ViewerFilterPlacementTest` hlídá nad všemi deklarovanými
viewery platný typ, platné umístění, nejvýš tři filtry `bar` a klíč
`keyword` u každého filtru mimo skryté.

**Popisek hodnoty — `filterLabels`.** Tlačítko aktivního filtru ukazuje
hodnotu slovy. Frontend ji umí sám u období, u volby z `options` a u
záznamu, který uživatel právě vybral; ostatní (lookup po znovunačtení,
skrytý filtr z prokliku nesoucí id) dodává server: odpověď `rows` nese na
stránce 0 `filterLabels` (`{id filtru: text}`, jen aktivní filtry, bez
`viewGroup` a `bottomTab`) z `TableViewer::filterValueLabels(array
$active)`. Základ vrací label z `options`; viewer ji přepíše pro hodnoty,
které jsou id (`DocsHeadsViewer` jméno partnera, `JournalViewer` název
majetku a zakázky). Filtr bez popisku ukáže syrovou hodnotu. Pořadí
v `filterValueLabel()`: výběr uživatele → období → `options` →
`filterLabels` → hodnota.

**Výchozí hodnota — `default`.** Backend ji jen pošle v `meta.filters`;
`initialFilterValues()` z ní při otevření vieweru sestaví hodnoty a první
dotaz jde už s ní. Precedence: **`pendingFilters` z akce `open_viewer` >
`default`** (`{...defaults, ...pending}`) — volající, který chce jinou
hodnotu, ji posílá výslovně a prázdnou hodnotou default ruší. Default
závislého selectu platí, jen když má rodič hodnotu. „Zrušit všechny
filtry“ vrací výchozí hodnoty (`defaultValues()`), ne prázdné, a nabízí
se, jen když se od nich hodnoty liší (`differsFromDefaults()`). Letošní
fiskální rok jako výchozí období (rok obsahující dnešek, jinak
nejnovější) dává `fiscalPeriodFilter(…, true)` — deník a saldokonto;
doklady mají výchozí Vše.

Kdo filtry má: deník (`JournalViewer` — období, účet a partner v liště,
variabilní symbol, středisko a jen chyby pod „+ Filtr“; majetek a zakázka
skryté z prokliku), saldokonto, všechny
dokladové viewery (`DocsHeadsViewer` — Období, Partner, skrytý Zdroj),
Osoby (Typ osoby), Prodejky evidence tržeb, Upozornění a další — úplný
výčet prochází `ViewerFilterPlacementTest`.

### Klíčová slova v hledání

Filtr jde nastavit i napsáním do pole hledání (#214 D202–D209):
`typ:firma`, `obdobi:2026/4q`, `partner:alfa`, `je:po-splatnosti`,
`je:archiv`. Slovo se známým klíčem nastaví filtr nebo stav, **z pole
zmizí** a rozsvítí se tlačítko filtru — jednosměrně, tlačítko se do textu
zpátky nepřepisuje. Zbytek textu se hledá jako dřív. Rozklad a převod
hodnot dělá **frontend** nad `meta.filters`; server jen dodá klíče
a hledání (`search`) se nemění. Vzhled a chování pro uživatele jsou
v [`design-system.md`](design-system.md) §8 *Klíčová slova v hledání*.

**Server — klíče.** Viewer uvede u filtru `keyword` = anglický klíč.
`ViewerController::meta()` definice rozbalí přes
`ViewerFilter::withKeywords()`: filtr dostane `keywords` =
`[slovo v jazyce požadavku, anglický klíč]` (bez duplicit) a `keyword`
z odpovědi zmizí; filtr `hidden` klíče nedostane. Slovo jazyka je
v katalogu cfgItem — plochý tvar `{"<anglický klíč>": {"name": "<anglický
klíč>", "name:cs": "<české slovo>"}}`, vždy bez diakritiky:

- `core.system.filterKeywords` — běžná slova a slova modulů jádra;
- `<id modulu>.filterKeywords` — slova, která dávají smysl jen v jednom
  modulu (doplněk, hosting). Hledá se v katalogu modulu, který viewer
  **deklaruje**, pak v `core.system`.

Bez zkompilovaného katalogu (zdroj dat před `ds-upgrade`) platí jen
anglický klíč. Pravidla hlídá `ViewerFilterPlacementTest` nad všemi
viewery (`ViewerFilter::keywordProblems()`): tvar klíče
(`KEYWORD_PATTERN`), jedinečnost ve vieweru, vyhrazené `je` / `is`, klíč
zaškrtávacího filtru nesmí být slovo skupiny stavů (`STATE_KEYWORDS`)
a každý klíč má položku v katalogu. Filtr období má klíč `period` sám
(`PeriodFilter::KEYWORD`), dimenze deníku mapou
`JournalViewer::DIMENSION_KEYWORDS`.

**Zápis.** `klíč:hodnota` bez mezery; hodnota s mezerou v uvozovkách
(`partner:"alfa beta"`). Porovnává se bez velikosti písmen a diakritiky
a vše mimo písmena a číslice je jako pomlčka (`fold()`). Slovo
s neznámým klíčem je obyčejný text.

| Cíl | Zápis | Hodnota |
|---|---|---|
| `select` | `typ:firma` | začátek názvu volby, přesná shoda vyhrává; víc shod = nejednoznačné; `vse` / `all` filtr zruší, pokud tak nezačíná volba; závislý výběr bez rodiče je neplatný |
| `period` | `obdobi:2026`, `2026/4q`, `2026/1p`, `2026/10`, `vse` | rok podle názvu z `fiscalYears`, část roku jen v povolených `granularities` a jen měsíce, které rok má |
| `text` | `ucet:311` | text, jak je |
| `lookup` | `partner:alfa` | dohledá se přes `GET /_ui/lookup/{table}/search`: jedna shoda = nastavit s popiskem, víc = vybrat z nabídky, žádná = neplatné |
| `checkbox` | `je:chyby` | klíč filtru je **hodnota** vyhrazeného klíče `je` / `is` |
| skupina stavů | `je:archiv` | `aktivni` / `archiv` / `kos` / `vse` (`active` / `archived` / `trash` / `all`); datová skupina slovem z popisku (`je:pohledavky`) |

Když totéž slovo za `je:` patří dvěma cílům, rozhoduje pořadí
zaškrtávací filtr → skupina stavů → datová skupina (datové skupiny jsou
řádky z databáze, test na serveru je nevidí); ve vývoji to pole hlásí do
konzole. Viewer s pevnou skupinou ze sidebaru slova stavu nemá.

**Frontend.** Čisté funkce `utils/viewerKeywords.js` (testy
`tests/Unit/viewerKeywords.test.mjs`), bez i18n — slova jazyka dostávají
parametrem `words`:

| Funkce | Co dělá |
|---|---|
| `keywordIndex(filters, viewGroups, words)` | mapa klíč → cíl, hodnoty `je:`, kolize; `empty` = viewer bez klíčových slov, `hasFilterKeys` = má filtr s klíčem |
| `parseSearch(text, cursor, index)` | slova s pozicemi, `query` = text pro hledání **bez** slov se známým klíčem (i nedokončených), `current` = slovo pod kurzorem |
| `resolveKeyword(token, index, ctx)` | `ok` (filtr s hodnotou a popiskem, nebo skupina stavů) · `lookup` · `incomplete` · `invalid` (`noMatch`, `parentFirst`) · `ambiguous` · `text` |
| `resolveLookup(filter, term, items)` | výsledek dohledání záznamu podle počtu shod |
| `suggestions(token, index, ctx)` | řádky nabídky — nejvýš 6 klíčů, 8 hodnot — a vysvětlení |
| `hintExamples(filters, viewGroups, words)` | tři platné příklady pro nápovědný řádek |
| `withoutTokens()`, `replaceToken()` | text pole po použití slova a po výběru v nabídce |

Pole kreslí `viewer/ViewerSearchField.svelte` (v liště místo holého
`<input>`, ve všech třech režimech i v měřicí kopii): kombinované pole
(`role="combobox"` + `listbox`) s nabídkou jako dočasnou vrstvou
zásobníku. Pravidla, která drží:

- **Slovo se použije** mezerou nebo Enterem za úplným slovem, výběrem
  v nabídce a opuštěním pole — **nikdy pauzou v psaní**. Enter bez
  vybrané volby jen použije úplná slova, hledané slovo v klíč nezmění.
- **Nedokončené slovo se nehledá.** `onInput(text, query)` dává vieweru
  text pole a text pro hledání; `Viewer.svelte` posílá dotaz jen při
  změně `query`, takže psaní `typ:f` seznam nepřekresluje a nezahodí
  vybraný řádek.
- **Jedno použití = jeden dotaz.** `onKeywords({filters, viewGroup, raw,
  query})` → `handleSearchKeywords()` složí hodnoty přes
  `changedValues()`, doplní popisky hodnot, případně přepne skupinu
  stavů a pošle jediný dotaz — i pro vložený text s více slovy.
- **Neplatná a nejednoznačná hodnota zůstává v poli** s vysvětlením nad
  nabídkou; nic se nenastaví a nehledá. Vysvětlení přijde až po pokusu
  slovo použít, ne u rozepsané hodnoty.
- **Dohledání záznamu** (`lookup`) použije jen odpověď na právě ten text,
  který v poli je; mezera napsaná před odpovědí na ni počká.
- **Nápovědný řádek** se třemi příklady se ukáže po kliknutí nebo
  tabulátoru do prázdného pole a pod nabídkou — jen u vieweru s filtrem
  s klíčem. Focus z kódu ho otevřít nesmí: pro něj má komponenta
  `focusSilently()` — *Focus v hledání a zkratka „/“* níže.

Testovací značky: `viewer-search` (pole), `viewer-search-menu`,
`viewer-search-option`, `viewer-search-note` (vysvětlení),
`viewer-search-hint` (nápovědný řádek).

### Focus v hledání a zkratka „/“

Viewer otevřený navigací dá po načtení focus do pole hledání a zkratka
`/` do něj skočí odkudkoli ve vieweru (#215 D210–D215,
`tasks/viewer-search-focus.md`). Pravidla pro uživatele jsou v
[`design-system.md`](design-system.md) §8 *Lišta vieweru a filtry*; tady
je, kde co žije.

**Hint navigace.** `navigationStore` drží vedle `pendingRecordId`
jednorázový hint `pendingSearchFocus`:

| Kdo | Co s hintem udělá |
|---|---|
| `navigate(item, { focusSearch = true })` | nastaví ho, **jen když položka otevře viewer** (`type: 'viewer'`) — hint pro stránku nebo dashboard by nikdo nevyzvedl a dostal by ho viewer, na který se uživatel vrátí |
| `ensureDefaultActiveItem()` | nastaví ho, když je výchozí položka po načtení viewer (D212) |
| `navigateToViewer`, `navigateToPanel`, `navigateToReport`, `navigateToPage` | vynulují — proklik focus nedává |
| `enterSettings`, `exitSettings`, `enterAccount`, `exitAccount`, `exitToApp` | vynulují — přepnutí módu je návrat, ne navigace (paleta přepíná mód před `navigate()`) |
| `Viewer.svelte` při inicializaci nového `tab` | vyzvedne a vynuluje (`consumePendingSearchFocus()`, v `untrack()` jako ostatní hinty) |

Volající `navigate()` (sidebar, tři shelly, paleta) se o focus nestarají —
výchozí hodnota parametru stačí. Ve wild shellu nic nenaviguje klik na už
aktivní sekci a přistání na záložce AI asistenta; hint se tam nenastaví.

**Viewer znovu ukázaný bez navigace** se neinicializuje, takže hint by
nikdo nevyzvedl — wild shell při návratu do sekce, jejíž viewer byl
schovaný pod AI záložkou nebo v jiné sekci (`shouldRefocusShownViewer()`),
proto zavolá `navigationStore.requestSearchFocus()`, které zvýší počítadlo
`searchFocusRequest`. (Klik na už aktivní záložku navigaci dělá — nový
objekt položky viewer inicializuje znovu — a hint vyzvedne.) `Viewer.svelte` reaguje na jeho změnu po mountu
stejnou cestou jako po inicializaci (`focusSearchAfterOpen`, stejné
podmínky níže); klik na sekci, která už je vidět, nic nepošle.

**Automatický focus.** `Viewer.svelte` po `fetchMeta()` a `tick()` zavolá
`ViewerBar.focusSearch({ silent: true })`, když to dovolí
`shouldAutoFocusSearch({ pending, touchOnly, activeElement, hasLayer })`.
Podmínky se čtou až v tu chvíli, ne při navigaci:

- `touchOnly` = `isTouchOnly()` — `matchMedia('(hover: none) and
  (pointer: coarse)')`, ne `layoutStore.isMobile`;
- `activeElement` — focus se dá, když je to `body`, nebo prvek, který
  není pole (`INPUT`, `TEXTAREA`, `SELECT`, `contenteditable`) a neleží
  v obsahu aplikace. Obsah je `<main data-content-area>` v
  `ContentArea.svelte` (`CONTENT_AREA_ATTRIBUTE`); cokoli mimo něj je
  navigace, odkud uživatel přišel — sidebar, pás a záložky shellů;
- `hasLayer` = `hasBlockingLayer()` z `utils/layerStack.js` — každá
  vrstva kromě nedočasného panelu (detail v draweru, boční chat), vedle
  kterého se pracuje.

Odpověď `fetchMeta()` navigace, kterou mezitím nahradila další, focus
nedává (pořadové číslo inicializace `initSeq`).

**Zkratka.** Posluchač `keydown` na `document` má jen vykreslený
`Viewer.svelte`: `isSearchShortcut(event, activeElement)` (klávesa
`SEARCH_SHORTCUT_KEY`, bez Ctrl / Alt / Meta, Shift povolený, ne při psaní,
ne `isComposing`, `repeat` ani `defaultPrevented`) a `!hasBlockingLayer()`
→ `ViewerBar.focusSearch()`. `preventDefault()` se volá **jen když pole
focus dostalo** — zastaví rychlé hledání Firefoxu i vepsání znaku; viewer
schovaný pod záložkou AI wild shellu (`display: none`) stisk nechá být.

**Komponenty.** `ViewerBar.focusSearch({ silent })` vrací, zda pole focus
má (`false` = pole není vidět), a volá `ViewerSearchField`:

- `focusSilently()` — tichý focus trvá, dokud uživatel do pole nesáhne
  (klik, psaní, šipka) nebo ho neopustí; návrat do okna prohlížeče
  nabídku neotevře;
- `focusAndSelect()` — jako kliknutí do pole, text se označí.

`bind:this` má jen skutečné pole, ne pole měřicí kopie lišty. Akce,
hledání a přepínače kreslí lišta **mimo větev režimu** (plná ×
kompaktní), takže pole hledání přepnutí režimu přežije i s focusem
a rozepsaným slovem — jinak by ho zahodilo načtení filtrů po otevření.

Čisté funkce jsou v `utils/viewerSearchFocus.js` (test
`viewerSearchFocus.test.mjs` — i že se zkratka nepotká se zkratkami
vyhrazenými nativní aplikaci, [`native-bridge.md`](native-bridge.md)
§2.7).

### Formát řádku (`renderRow()`)

```json
{
    "id": 42,
    "stateStyle": "archive",
    "t1": "Název záznamu",
    "i1": "#kód",
    "t2": [{"text": "IČO: 12345"}, {"text": "V archívu", "class": "muted"}],
    "t3": "email@example.com"
}
```

Pole `t1`, `i1`, `t2`, `i2`, `t3` přijímají string, objekt `{text, class?}` nebo pole objektů. `stateStyle` se mapuje na CSS třídu `docState_{stateStyle}` na řádku. Span se značkou `nativeDevice: "<deviceId>"` se vykreslí jen na zařízení, jehož `deviceId` hlásí most nativní aplikace (štítek „toto zařízení“ v seznamu zařízení, #177 — viz Nativní most → Panel Toto zařízení); bez mostu se nevykreslí nikomu. Dostupné span třídy: `amount`, `muted`, `bold`, `primary`, `success`, `warning`, `danger`. `success` je klidný tón — kreslí se jako tečka před textem, text má barvu řádku (#153 D99); `muted` je `text-secondary` bez průhlednosti (D100). Řádek se `stateStyle` `archive` / `trash` má tlumený text, nic se nepřeškrtává (D101).

**Štítky řádku z modulů** (`rowDecorators` v `module.jsonc`, #172 D18,
#187; deklarace v `docs/modules.md` kap. 5). Modul, který tabulku
nevlastní, přidá do řádku seznamu a stromu spany třídou s rozhraním
`Shipard\Core\Viewer\RowDecorator`:

```php
/** @return array<int, list<array{text: string, class?: string, badge?: string}>> id řádku → spany */
public function decorate(string $table, array $rawRows, ModuleExtensionContext $context): array;
```

`ViewerController::rows()` ho po `renderRow()` zavolá **jednou na stránku
řádků** (`$rawRows` = řádky stránky ze `selectRows()`) — co dekorátor
potřebuje z databáze, načte jedním dotazem pro všechna id, ne dotazem na
řádek. Spany se přidají **na konec `t2`** (`Viewer\RowDecorations`): `t2`
jako řetězec nebo objekt se nejdřív převede na pole, pořadí původních spanů
zůstává, řádek bez `t2` dostane jen spany modulu a řádek bez štítku se
nemění. Výjimka i span mimo kontrakt (`text` povinný, `class` a `badge`
volitelné řetězce) = záznam v logu a přeskočení dekorátoru; řádky se
vykreslí bez něj.

Ve **stromu** (layout `tree`, #187) platí totéž s jiným cílem: dekorátor
se volá **jednou pro celý strom** — `$rawRows` jsou řádky všech uzlů
odpovědi včetně předků dotažených jako kontext — a spany jdou na konec
**stromové buňky**, tedy `cells[<první sloupec stromu>]` (řetězec, objekt
i prázdná buňka se převedou na pole stejně jako `t2`). Nad stropem
(`tooMany`) se dekorátory nevolají. Layout `grid` štítky nemá. Vzhled spanů
ve stromu viz `docs/viewer-tree.md` § 5.2.

**Stav v řádku** skládá jen `TableViewer::rowStateTag(int $docState): ?array` (#153 D98): vrací span `{text, class}`, nebo `null` pro Koncept (`stateStyle` `concept`) a pro stav s `detailBadge: false` („V pořádku“) — viewer ho přidá do `t2` jen když není `null` a vlastní mapu stav → třída nemá. Pravidla: `docs/design-system.md` §4 Stav v řádku seznamu.

Pole `icon` (string, optional) — identifikátor ikony z `iconMap`
(`user`, `company`, `invoice`, …). Když ho `renderRow()` nevrátí,
backend doplní default z `module.jsonc` (`viewers[].icon`). Frontend
přes `resolveIcon()` přeloží na FA icon definition, fallback `iconTable`.

**Pořadové číslo** v každém řádku je čistě frontend záležitost —
`Viewer.svelte` ho počítá z pozice v poli `rows` (1, 2, 3, … souvisle
přes celý načtený seznam). Při infinite scrollu pokračuje (50 → 51 → …),
při změně tabu / filtru / hledání reset na 1.

### Formát detail panelu (`renderDetail()`)

Viewer dostává od `ViewerRegistry::createViewer()` DB, zkompilovanou
konfiguraci, jazyk a `DataSourceConfig` (`setDsConfig()`, nastavuje
`ViewerLoader::load()`) — viewery závislé na státu zdroje dat
(`getCountry()`, pravidla odpisů majetku) ho čtou z `$this->dsConfig`;
v testech může chybět.

Detail skládá **builder** `TableViewer::renderDetail()` (#136 D18) —
viewer `renderDetail()` nepřepisuje, dodává části přes chráněné háčky:

| Háček | Výchozí | Kdy přepsat |
|---|---|---|
| `loadDetailRecord(int $id): ?array` | `loadRecord()` | záznam potřebuje JOINy (jména partnerů, číselníky) |
| `detailHeader(array $record): DetailHeader` | titulek z deklarace `detailHeader.title` ve `viewers[]`, jinak z `displayPattern` tabulky, jinak `#id`; podtitul jen z `detailHeader.subtitle`; ikona `viewers[].icon` — vzory `{sloupec}` vyplňuje `RecordPattern` (prázdná hodnota se vynechá i s oddělovačem, D19) | hlavička mimo vzor (doklad: protistrana, ikona podle typu) |
| `detailBadges(array $record): array` | `[]` | štítky za štítkem stavu (`{label, style}`) |
| `detailTabs(array $record): array` | `[]` | vždy — první tab je Přehled (`propertiesTab($groups)` nad skupinami vlastností, nebo vlastní obsah); co nese hlavička (titulek, části podtitulku, štítky), Přehled neopakuje (#140 D26, `docs/design-system.md` §12) |
| `detailActions(array $record): array` | `[]` | per-record akce (viz Akce detailu); prázdné = klíč `actions` chybí |

Builder sám přidá **štítek stavu** ze sady stavů tabulky
(`docStates.cfgItem`, fallback `$docStatesCfgItem`) — stav s `detailBadge:
false` („V pořádku“, D20) štítek nemá; štítek stavu je vždy první, pak
`detailBadges()`. Přílohy záznamu načte `RecordAttachments` (viz níže).
Nenalezený záznam → `{tabs: []}`. `renderDetail()` je `final` (task B
#136) — každý viewer jde přes háčky, `DetailContractTest` to hlídá u každé
deklarace. Háček `detailHeader()` bez ikony dostane ikonu z deklarace
vieweru; vlastní ikonu dává jen hlavička, u které závisí na záznamu
(Osoby: firma / osoba). Podtitul shodný s titulkem builder vynechá (token
AI bez poznámky má v obou `token_prefix`).

**Taby a štítky z modulů** (`detailExtensions` v `module.jsonc`, #172 D16;
deklarace v `docs/modules.md` kap. 5). Modul, který tabulku nevlastní
(typicky doplněk), přispívá do jejího detailu třídou s rozhraním
`Shipard\Core\Viewer\DetailExtension`:

```php
public function tabs(string $table, array $record, ModuleExtensionContext $context): array;   // jako detailTabs()
public function badges(string $table, array $record, ModuleExtensionContext $context): array; // jako detailBadges()
```

Builder je přidá **za** taby a štítky vieweru — taby modulů před tab
Přílohy, štítky za `detailBadges()` — v pořadí `order`, id modulu,
deklarace. Záznam je ten, který dostávají háčky vieweru
(`loadDetailRecord()`). Sběr dělá `Detail\DetailExtensions` a výsledek
kontroluje: tab je `{id, label, content}` a obsah smí být jen ze sdílených
typů (`DetailContent::SHARED_TYPES`, i ve vnořených blocích `composite`) —
žádné HTML ani typy vázané na viewer; štítek je `{label, style}`. Id tabu
builder prefixuje id modulu (`economy.salesRegistration.sales`), takže
nekoliduje s taby vieweru. Výjimka i výsledek mimo kontrakt = záznam
v logu a přeskočení **celého** poskytovatele; detail se vykreslí bez něj.
Viewer bez tabulky rozšíření nemá. Frontend se nemění — taby kreslí
`ContentBlock.svelte` jako taby vieweru.

Výsledek — hlavička (`title`, `subtitle`, `badges`, `icon`) a taby s obsahem:

```json
{
    "title": "Faktura 2026/0412 — dodávka serverů",
    "subtitle": "Jan Novák <jan@example.com> · Fakturace (FAKT) · 9. 6. 2026 14:32",
    "badges": [{"label": "Nová", "style": "concept"}],
    "icon": "mail",
    "attachments": {"groups": [{"kind": "record", "attachments": [{"id": 12, "name": "scan.pdf", "mime_type": "application/pdf", "file_size": 20480}]}]},
    "tabs": [
        {"id": "overview", "label": "Přehled", "content": {
            "type": "properties",
            "groups": [
                {"title": "Identifikace", "items": [{"label": "IČO", "value": "12345"}]},
                {"title": "Poznámka", "items": [{"label": "", "value": "Volný text přes celou šířku…"}], "wide": true}
            ]
        }},
        {"id": "journal", "label": "Zaúčtování", "content": {
            "type": "table",
            "columns": [{"id": "name", "label": "Název"}, {"id": "amount", "label": "Částka", "align": "right"}],
            "rows": [
                {"name": "Jan Novák", "amount": "6 000,00"},
                {"name": "Σ", "amount": "6 000,00", "_class": "total"}
            ]
        }}
    ]
}
```

Hlavička zůstává viditelná při přepínání tabů; má ji každý detail
(builder), frontend bez `title` hlavičku jen nekreslí (pojistka). Kreslí
ji sdílená `components/ui/DetailHeader.svelte` (#139 D48).
`icon` (klíč z `icons.js`, typicky `viewers[].icon` daného modulu) se
vykreslí ve 40×40 boxu vlevo od title — stejný vizuál jako ikona ve
formulářovém modalu (`shpd-modal__header-icon`). Badge `style` přijímá
obecné varianty (`neutral`, `primary`, `success`, `warning`,
`danger`) i doc-state styly (`concept`, `edit`, `confirmed`, `done`,
`archive`, `trash`, `cancelled`, `error`) — viz `docs/design-system.md`.

**Sdílená komponenta bloků** (#150 D83): jednoduché typy — `properties`,
`table`, `heading`, `composite`, `notice`, `badges`, `empty`, `text`, `code`,
`hint`, `markdown`, `tree`, `actions` (`DetailContent::SHARED_TYPES`) — kreslí
`components/content/ContentBlock.svelte`, tatáž pro detail i pro prvek
formuláře `content` (`docs/edit-forms.md` §4.5). `ViewerDetail` jí snippetem
`other` dodává typy vázané na viewer (`untrusted-html`, `failure`,
`proposal`, `attachment-grid`, `attachments`, `document`, `task-timeline`), i když jsou
vnořené v `composite`; ve formuláři tyto typy backend odmítne.

Typy obsahu:

| Typ | Popis |
|---|---|
| `properties` | skupiny popisek–hodnota: `groups[] {title, items[] {label, value}, wide?}`. Kreslí sdílená `PropertyGroups.svelte` (`docs/design-system.md` §12, #137 D29): skupiny ve dvou sloupcích v pořadí od backendu, pod 30 rem kontejneru v jednom; `wide: true` = skupina přes celou šířku — dává ji viewer skupině s volným textem (poznámka, popis, zpráva), ne krátkým údajům; skupina, která by v řádku zůstala sama (lichá poslední, nebo před `wide`), jde přes celou šířku také (D32, počítá frontend); prázdná hodnota (`null`, `''`; `0` prázdná není) a prázdná skupina se nevykreslí; `label: ''` = hodnota přes oba sloupce. `propertiesTab()` skupiny jen filtruje, `wide` propouští beze změny |
| `table` | tabulka (`columns` + `rows`); `columns[].align: "right"` = číselný sloupec (zarovnání doprava + `tabular-nums`, header i buňky); `rows[]._class` = klasifikace řádku — `error` (červené podbarvení, chybové řádky deníku), `total` (tučný součtový řádek s horní linkou) nebo `muted` (tlumený text — plánované řádky odpisů); `_class` není sloupec, do buněk se nerenderuje. **Buňka-odkaz**: `columns[].link: true` + `rows[]._action` (běžná akce `{id, kind, target}`) = buňka sloupce je odkaz a klik spustí akci řádku přes `onAction` — typicky `kind: "open_detail"` s `target {viewerId, recordId, tabId?}`, který `Viewer.svelte` otevře jako read-only `ViewerDetailModal` (doklady v sekci Pořízení a v tabu Náklady a výnosy karty majetku). `kind: "select_row"` (stejný target) záznam téhož vieweru vybere a přepne na něj detail, mimo načtené řádky padá na náhled (Podřízená místa, `viewer-tree.md` D26). Bez `_action` nebo v hostiteli bez `onAction` zůstává prostý text; náhled jen ke čtení (`ViewerDetailModal`) pouští z odkazů jen navigační druhy, a jen když mu je hostitel zapne (`onNavigate`, #225 D24 — níže → Odkaz z náhledu) |
| `notice` | hláška `{tone, title?, text? \| items?}` — `tone` `info` / `success` / `warning` / `danger`, `items` seznam textů; kreslí sdílená `Notice` (`docs/design-system.md` §8 Hlášky a pruhy, #137 D30, D40) — stav zaúčtování s hlášeními enginu (`Core\Accounting\AccountingStatusContent`) |
| `badges` | řada štítků `{items: [{label, style}]}` — tytéž styly jako `detail.badges`, kreslí `Badge`; stav zaúčtování (warning / success / danger) |
| `actions` | řada tlačítek s akcemi `{items: [akce…]}` (#197 U21) — akce má tvar akce detailu `{id, label, kind, target?, variant?, icon?, confirm?}`, druhy `open_form`, `open_detail`, `open_viewer`, `open_panel`, `open_report`, `open_page`, `record_action`, varianty `primary` / `secondary` (výchozí) / `danger`. Blok skládá jen `Core\Viewer\Detail\ActionsContent::block()` (tvar akce hlídá, cíl podle druhu ne — to dělá hostitel). Kreslí ho `ContentBlock` řadou `Button` (`components/content/contentActions.js`), klik jde přes `onAction` hostitele i s potvrzením; **bez hostitele (`onAction`) se blok nevykreslí** — formulář ho proto neukáže a náhled detailu z něj kreslí jen navigační tlačítka, když mu je hostitel zapne (`accepts`, #225 D24). Hostitelé: detail záznamu (`ViewerDetail`, potvrzení a zablokování po dobu akce jako u hlavičky, prop `isBusy`) a stránka modulu (`PageCard`, `PageItemRow`; `open_form` stránka zatím neumí). Id akce v obsahu nesmí kolidovat s pevnými id `Viewer.handleDetailAction` — modul je prefixuje (`economy.accounting.addRule`, záložka Účtování) |
| `empty` | prázdný stav tabu `{text}` — odstavec body šedě; text z katalogu `*.viewerDetailLabels` sekce `texts` přes `TableViewer::detailText()` (cs + en), ne natvrdo v PHP |
| `text` | prostý text `{text}` — odstavec body, zalomení z obsahu zůstávají (`white-space: pre-wrap`), dlouhé řetězce se lámou; tělo došlé pošty bez HTML, odeslaná pošta, AI shrnutí Spisovny. Čistý text bez `htmlspecialchars` — frontend ho vkládá jako text |
| `markdown` | formátovaný text `{text, template?}` (#192 D9) — `text` je zdroj v Markdownu, ne HTML; kreslí ho `ui/MarkdownView.svelte` stejným parserem jako editor, bez `{@html}` (`docs/markdown.md`). `template: true` = text je šablona Twig: značky `{{ … }}`, `{% … %}`, `{# … #}` se vypíšou beze změny a zvýrazní; texty tisků, tělo odeslané zprávy |
| `hint` | nápověda `{text}` (#150 D84) — odstavec body šedě (`--shpd-color-text-secondary`), zalomení z textu, bez tučného zvýraznění; vysvětlující věta ve formuláři (prvek `content`), smí ji nést i detail |
| `code` | strojový výpis `{text, copy?}` — `<pre>` neproporcionálním písmem (`--shpd-font-family-mono`), velikost meta, dlouhý řádek roluje v bloku; JSON akcí a kontextu upozornění, příkazy pro terminál. Nepovinné **`copy: true`** (#191 D41, výchozí `false`; blok skládá `CodeContent::block()`) = nad výpisem tlačítko **Kopírovat**, které přes `navigator.clipboard.writeText()` vloží do schránky **přesně `text` bloku** a na 2 s se změní na „Zkopírováno“. Bez `navigator.clipboard` (nezabezpečený kontext — http mimo `localhost`) se tlačítko neukáže. Rozhodují čisté funkce `content/codeCopy.js`; jiná hodnota `copy` než boolean je porušení kontraktu (`DetailContent::blockProblems()` — stránka modulu, rozšíření detailu, prvek `content` formuláře) |
| `tree` | strom jen pro čtení `{columns, rows, expandDepth}` (#194 D6) — tvar stromu vieweru (`docs/viewer-tree.md` § 5.5): `columns[]` `{id, label, tree?, width?, align?}` se stromovým sloupcem na prvním místě (`width` = px jako u sloupců vieweru, nebo zápis v rem `"8rem"`), `rows[]` v pořadí průchodu do hloubky `{id, parent, depth, childCount, cells}`, buňka je text nebo spany `{text, class?}` / `{text, badge}`. Blok skládá jen `Core\Viewer\Detail\TreeContent::block()` nad `TreeRowsBuilder` (celý strom, chybějící rodič = kořen); nad 5 000 řádků vrací místo stromu blok `notice` — strom se neořezává. Kreslí ho `content/ContentTree.svelte` nad `ViewerTree.svelte` s `readOnly` (bez výběru a akcí řádku); rozbalení drží komponenta lokálně, výchozí = uzly s dětmi a `depth < expandDepth`, nad stromem Rozbalit vše / Sbalit vše |
| `untrusted-html` | **jediné HTML v kontraktu** (#137 D30: typ `html` zanikl — backend HTML se vzhledem neposílá; seznam typů `Core\Viewer\Detail\DetailContent::TYPES` hlídají unit `DetailContractTest` a integrační `ViewerDetailContractTest`). HTML z nedůvěryhodného zdroje (tělo e-mailu); renderuje se v sandboxovaném `<iframe srcdoc>` bez `allow-scripts` (`SandboxedHtml.svelte`): izolace skriptů i CSS oběma směry, odkazy do nového tabu (`<base target="_blank">`, whitelist protokolů — `javascript:` apod. se zahazuje), odstranění `meta refresh`, auto-height dle obsahu. **Nikdy nerozšiřovat sandbox o `allow-scripts`** — s `allow-same-origin` by skript z e-mailu četl Bearer token z localStorage |
| `heading` | mezititulek sekce (`text`) |
| `attachment-grid` | plochý grid příloh (`attachments`: `id`, `name`, `mime_type`, `file_size` v bajtech); volitelné `title` (text, ne HTML) = nadpis bloku, který si blok kreslí sám `SectionHeading` s přepínačem miniatury / velké náhledy v řádku nadpisu (bez `title` má přepínač vlastní lištu) — nadpis patří do bloku, ne do samostatného `heading` před ním: v širokém detailu s náhledem přílohy se blok z obsahu prvního tabu vyjímá celý (#202 U3); režim náhledů drží sdílený store `attachmentView.svelte.js` |
| `composite` | seznam `blocks[]` — každý blok je libovolný z ostatních typů, renderuje se rekurzivně touž komponentou |
| `attachments` | tab Přílohy záznamu (`{type: "attachments"}`, bez dalších polí) — frontend kreslí `detail.attachments.groups` sdílenou `DetailAttachments.svelte`; přidává ho builder u vieweru s `detailAttachments: "tab"`, jen má-li záznam přílohu |
| `proposal`, `document` | doménové typy: dokumentový návrh zprávy (tab „Návrh" — jedna karta s typem, pásmem/verdiktem a akcemi Použít/Zamítnout/Zobrazit detail), textový detail dokladu (`DocumentDetail` — skládá sdílené části dokladu `PartyCard` / `PropertyGroups` / `DocRows` / `DocTotals` z `components/document/` přes adaptér `documentParts.js`, #139 D48; kontrakt obsahu beze změny, vzhled a složený řádek pod `36rem` v `docs/design-system.md` §12; hlavička dokladu je nad taby — titulek protistrana, číslo · text dokladu v podtitulku, štítek jen stav mimo V pořádku, typ nese ikona, #135 D13–D14, #136 D20; klíč `header` se v contentu neposílá, přílohy dokladu nese `detail.attachments`, ne content). Písmo detailu podle typografických rolí: `design-system.md` §11–§12. V `document` contentu je jméno partnera klikatelné (klíč `person_id` přidává backend jen na partnerské straně podle `trade_dir` — vlastní firma ho nedostane) a popis řádku s vazbou na Položku též (`item_id` se posílá jen když položka v DB existuje, včetně archivu a koše; tehdy má řádek i badge `item_state: {label, style}`). Klik volá `onAction` s generickou akcí `kind: open_form` — otevře `FormDialog` osoby (`base_persons_persons`) / položky (`economy_items`), po uložení se detail i seznam refreshnou. Opravný daňový doklad (#92 U10) nese volitelný klíč `correction` `{title, items: [{label, value, action?}]}` — `DocumentDetail` ho kreslí jako třetí skupinu `PropertyGroups` za Daty a Platbou, položka s `action` (původní doklad, `kind: open_detail`) je odkaz na read-only náhled; texty posílá server z `docs.core.viewerLabels`. Původní faktura s opravnými doklady má obsah `composite` [`document`, `heading`, `table` s odkazy `open_detail`] |
| `task-timeline` | časová osa úkolu (#199 U7, jen viewer Úkolů): `{taskId, items[], composer, labels, aside}`. `items[]` od nejstarší — první je vždy popis úkolu `{id: "description", kind: "description", author, initials, at, atText, text, label, emptyText?}`, pak komentáře `{id, kind: "comment", author, initials, at, atText, text, edited, canEdit}` a události `{id, kind: "event", icon, author, at, atText, text}`. `text` popisu a komentáře je Markdown, `text` události hotová věta bez rodu („řešitel: Petr Svoboda“); `at` je čas strojově, `atText` čas pro obrazovku. `composer` `{canComment, actions[] {id, close? \| reopen?, label, labelWithText}, submitLabel, placeholder}` popisuje pole pro komentář — otevřený úkol nabízí uzavření (`close` = `resolved`, druhá akce `closeNotPlanned` s `close` = `notPlanned`, #199 D20), uzavřený znovuotevření. **První akce `actions[]` je hlavní, další jdou do nabídky děleného tlačítka** (`ui/SplitButton`, `docs/design-system.md` §8 → Dělené tlačítko); jediná akce je obyčejné tlačítko. Popisek obou míst se s rozepsaným textem mění na `labelWithText`; `labels` `{edited, edit, save, cancel}`; `aside` je blok `properties` s údaji úkolu. **Všechny texty jsou ze serveru** (`TaskTimelineBuilder`, katalog `tasks.core.viewerDetailLabels`). Kreslí `components/tasks/TaskTimeline.svelte`: osa vlevo, `aside` vpravo, na úzkém panelu `aside` nad osou (`flex-wrap: wrap-reverse`); zapisuje přes `api/tasks.js` a po úspěchu volá `onRefresh({silent: true})`; bez `onRefresh` (modal jen ke čtení) pole pro komentář ani Upravit neukáže |

**Tiché načtení detailu a rozepsaný text** (#199 U7): `ViewerDetail` volá
`onRefresh(opts?)` — s `{silent: true}` hostitel (`Viewer.svelte`,
`fetchDetail(id, {silent})`) detail načte znovu **bez vyprázdnění panelu**,
takže obsah zůstane připojený a jen dostane nová data (osa úkolu po
odeslání komentáře; pole pro komentář se neodmontuje). Odpověď pro mezitím
opuštěný záznam se zahodí. Nepovinná prop `onDirtyChange(dirty)` (přes
`ViewerDetail` i `ViewerDetailDrawer`) hlásí hostiteli rozepsaný text
v obsahu detailu: `Viewer.svelte` se pak při kliku nebo dvojkliku na jiný
řádek a při zavření draweru zeptá (`ConfirmDialog` Zahodit / Zůstat, texty
`form.unsaved*`) a obnovu detailu po akci záznamu nebo po uložení formuláře
téhož záznamu udělá potichu. Přepnutí stavu, filtr, hledání
a navigace jinam se nehlídají — rozepsaný text se při nich ztratí.

### Přílohy záznamu (`detail.attachments`)

Přílohy záznamu dodává builder obecně podle `tableId` tabulky vieweru
(`Core\Viewer\Detail\RecordAttachments`: `core_attachments_files`,
`is_deleted = 0`, pořadí `att_order`; #136 D21). Tvar:

```json
{"groups": [
    {"kind": "mail", "sourceViewerId": "core.mail.incoming", "message_id": "MSG-20260601-0007",
     "message_code_short": "260601-0007", "received_at": "1. 6. 2026", "message_ndx": 11,
     "attachments": [{"id": 101, "name": "faktura.pdf", "mime_type": "application/pdf", "file_size": 2048}]},
    {"kind": "record", "attachments": [{"id": 301, "name": "smlouva.pdf", "mime_type": "application/pdf",
     "file_size": 4096, "send_with_record": true}]}
]}
```

Skupiny skládá služba jádra `RecordAttachmentSection` (#202 U7) — tatáž
pro detail i pro panel náhledu v editačním formuláři
(`docs/edit-forms.md` kap. 29): nejdřív skupiny poskytovatelů
`attachmentGroups` z modulů (dnes zdrojová pošta dokladu, `kind: "mail"` —
`docs/modules.md` kap. 5), pak skupina `record` s vlastními přílohami
záznamu bez těch, které poskytovatel vyloučil. Viewer vlastní háček na
skupiny nemá. `send_with_record: true` jen u přílohy se značkou „Odeslat
s dokladem“ (#94 D6). Bez příloh klíč chybí. Umístění řídí `detailAttachments`
v deklaraci vieweru:

- `overview` (výchozí) — `ViewerDetail.svelte` kreslí `DetailAttachments`
  na konci **prvního tabu** (Přehled), pod ním sekci Odeslaná pošta
  (`detail.sentMessages` od controlleru; D22 — pod ostatními taby se
  nekreslí). `ViewerDetailModal` s `tabId` jiného než prvního tabu obojí
  zahodí;
- `tab` — navíc tab `{id: "attachments", content: {type: "attachments"}}`
  na konci (popisek `core.system.viewerDetailLabels.tabs.attachments`);
  karta majetku. Bez příloh tab není;
- `content` — builder přílohy nenačítá, viewer si je kreslí ve svém obsahu
  (`attachment-grid` u Došlé a Odeslané pošty; Spisovna přešla na
  `overview`, #140 D27).

**Široký detail** (#202): detail široký aspoň `70rem` s přílohou, kterou
jde zobrazit (PDF, obrázek), kreslí přílohy ve sloupci náhledu vedle údajů
místo sekce na konci Přehledu — u `overview` z `detail.attachments.groups`,
u `content` z bloků `attachment-grid` prvního tabu; viewer s umístěním
`tab` se nerozděluje. Kontrakt detailu se tím nemění, rozhoduje frontend
(`components/viewer/detailPreview.js`); pravidla v
[`design-system.md`](design-system.md) §12 *Široký detail s náhledem
přílohy*. Sloupec náhledu je sdílená `AttachmentPreviewColumn.svelte` —
kreslí ho i editační formulář (Layout → Formulář s náhledem přílohy).

### Akce detailu (`detail.actions`)

`renderDetail()` může vedle `tabs` vrátit i `actions` — řádek per-record
tlačítek nad taby (vzor `AlertsViewer::buildDetailActions`). **Sem patří
každá akce nad jedním záznamem** — lišta vieweru nese jen akce seznamu
a výběrem řádku se nemění (#213 D196; Zařadit do Spisovny a Znovu
analyzovat u Došlé pošty jsou proto tady, ne v liště):

```json
{"id": "reaccount", "label": "Přeúčtovat", "kind": "button", "variant": "secondary",
 "confirm": "Opravdu?"}
```

- `kind: "button"` (default) — obsluhu řeší `Viewer.svelte::handleDetailAction`
  podle `action.id` (sdílený slovník id: `snooze`, `dismiss`, `unsnooze`,
  `recheck`, `reaccount`, `depreciation_run`, `accountFiling`,
  `createCorrectiveDoc`, …). **Seznam pevných id je uzavřený** (#172 D19):
  stávající akce se nepřevádějí, ale nová akce se sem nepřidává — jde přes
  `kind: "record_action"` níže. Po úspěchu `refreshAfterAction()`
  (detail i seznam), chyba → `alert(translateError(...))`. `accountFiling`
  (podání DPH, `api/vat.js`) a `createCorrectiveDoc` (Vystavit opravný doklad
  z detailu potvrzené faktury vydané, `api/docs.js` → `POST /_docs/corrective`,
  #92 D6) po úspěchu navíc otevřou založený koncept ve `FormDialog`
  (`formTable = 'docs_core_heads'`); `createCorrectiveDoc` je po dobu volání
  zablokovaná (`busyActionId` → `ViewerDetail` prop → `Button disabled`),
  aby dvojklik nezaložil dva koncepty, a chyby applieru (`error.details[]`)
  skládá do alertu čistý helper `viewer/detailActionResult.js`. `depreciation_run`
  (viewer Majetek, `target.assetId`; v toolbaru bez karty) otevírá
  `AssetsDepreciationRunDialog` (options → preview → run přes
  `api/assets.js`), po úspěchu refresh.
- `kind: "dropdown"` — `items: [{label, value}]`, výběr položky volá akci
  s hodnotou (bez confirm).
- `kind: "open_form"` — otevře `FormDialog` dle `target.{table, mode, id, preset}`.
  Stejný handler využívá i `DocumentDetail` pro klikatelného partnera a položky
  řádků — akce nejde z `detail.actions`, ale komponenta ji skládá sama a volá
  `onAction('open_record', …)`; id `open_record` není ve sdíleném slovníku
  vestavěných akcí, takže propadá na generickou obsluhu podle `kind`.
- `kind: "open_viewer"` — cross-viewer navigace: `viewerId` + `recordId` →
  `navigationStore.navigateToViewer()` (cílový viewer záznam předvybere
  přes `pendingRecordId`; focus do hledání proklik nedává — *Focus
  v hledání a zkratka „/“* výše). Volitelně `viewGroup` (chip, na kterém se má
  cílový viewer otevřít — `pendingViewGroup`) a `filters` (`{filterId:
  value}` custom filtrů cílového vieweru — `pendingFilters`; viewer je
  slije s výchozími hodnotami filtrů (`default`, pending vítězí) do
  `activeFilters`, takže jsou v panelu filtrů viditelné a uživatel je
  může uvolnit, a použije je pro první fetch). Cílový viewer s výchozím
  filtrem (období) může `recordId` z jiného období schovat ze seznamu —
  detail se otevře, řádek ne; volající proto posílá i období
  (`fiscal_year`). Všechny tři hinty jsou jednorázové a manuální navigace
  je maže. Používá deník pro odkaz na zdrojový doklad a saldokonto
  (viewer případů → „Pohyby případu" otevře pohyby s chipem saldokonta,
  obdobím případu a filtry partner / VS / SS).

- `kind: "open_page"` — přechod na stránku modulu (`target.pageId`,
  #194); stejně jako `open_panel`, `open_report` a `open_detail` ho
  provede sdílený spouštěč akcí (níže).

- `kind: "record_action"` — **akce záznamu s obsluhou v modulu** (#172
  D12–D14; deklarace `recordActions` v `module.jsonc`, viz
  [modules.md](modules.md) kap. 5). Jedna obecná obsluha pro všechny akce
  všech modulů, bez komponenty a bez endpointu na míru:

  ```json
  {"id": "economy.salesRegistration.uploadCertificate", "kind": "record_action",
   "label": "Nahrát certifikát", "variant": "secondary", "icon": "upload",
   "confirm": null,
   "dialog": {"title": "Nahrát certifikát", "intro": "…", "submitLabel": "Nahrát", "fields": [
       {"id": "certificate", "type": "file", "label": "Certifikát", "required": true, "accept": ".p12", "maxBytes": 1048576},
       {"id": "password", "type": "password", "label": "Heslo", "required": true},
       {"id": "paidAt", "type": "datetime", "label": "Čas platby", "required": true, "default": "now"},
       {"id": "info", "type": "notice", "text": "Certifikát nahradí stávající."}
   ]},
   "target": {"table": "economy_sales_registration_registrations", "recordId": 42}}
  ```

  `id` je globální id akce (`<id modulu>.<id>`), `variant` `primary` /
  `secondary` / `danger`, `icon` nepovinná. `confirm` (text) a `dialog`
  se vylučují; obojí `null` = akce se provede rovnou.

  **Backend.** Builder `renderDetail()` přidá akce modulů **za akce
  vieweru** (tisk a Odeslat z `ViewerController` až za ně) v pořadí `order`,
  id modulu, deklarace — sběr `Core\RecordAction\RecordActions`. Akce dostává
  holý řádek tabulky (`loadRecord()`), ne záznam háčků vieweru. Akci
  `admin: true` vidí jen správce: uživatele vieweru předává
  `ViewerController::detail()` přes `setRecordActionUser()`; bez něj (jiné
  volání `renderDetail()`) se akce modulů nevypisují vůbec. Výjimka
  z `available()` / `describe()` i popis mimo kontrakt = záznam v logu
  a vynechaná akce, detail se vykreslí (D19).

  **Frontend.** Akci provádí sdílený spouštěč akcí
  `components/actions/ActionHost.svelte` (níže), kterému
  `Viewer.svelte::handleDetailAction` předá každou akci, již sám nezná —
  stejná cesta pro detail v panelu, v draweru i na telefonu (read-only
  `ViewerDetailModal` akce nemá) a pro stránku modulu:
  - s `dialog` otevře `viewer/RecordActionDialog.svelte` (nad `Modal`
    a vstupy z `components/ui/`: `password` s `autocomplete="new-password"`,
    `datetime` jako `Input type="datetime-local"`, `file` jako nativní
    vstup s `accept`, `notice` přes `Notice`); `default: "now"` u `date` /
    `datetime` se doplní při otevření; povinná pole a velikost souboru se
    kontrolují už v prohlížeči (server kontroluje znovu); chyby polí z 422
    se kreslí u polí — **u každého typu pole, i u zaškrtávátka** (pod
    řádkem, svázané přes `aria-describedby`, #225 D23) —, chyby bez vazby
    na pole (`_form`) nad nimi; **po neúspěšném odeslání dialog odroluje
    na první pole s chybou a dá mu fokus**, chyba bez pole odroluje na
    začátek (které místo to je, říká čistá `errorTarget()`; platí pro
    chyby z prohlížeče i ze serveru); po dobu volání je odeslání
    zablokované a dialog nejde zavřít; hodnoty se při zavření zahazují;
  - dialog s **potvrzením před odesláním** (`dialog.confirm`, #225 D23)
    po kontrole v prohlížeči neodesílá, ale otevře nad sebou
    `ui/ConfirmDialog` s titulkem, textem a řádky ze serveru (prop
    `items`). Zrušit okno zavře a nic neodešle ani nepřepočítá; potvrzení
    odešle hodnoty a **vedle nich jméno potvrzení** (`requestBody(…,
    confirm)` → `{values, confirm}`). Odmítne-li server potvrzené odeslání
    živého dialogu, dialog si vyžádá nový popis a nese-li ten jiné
    potvrzení (`asksAgain()` — stav se mezitím změnil), otevře okno znovu
    s novým textem; jinak ukáže chybu. Rozbor popisu drží čistá
    `confirmOf()` ve `viewer/liveDialog.js`;
  - s `confirm` otevře `ui/ConfirmDialog` — `ViewerDetail` pro tento `kind`
    `window.confirm` přeskakuje;
  - jinak volá rovnou; po dobu volání je tlačítko zablokované
    (`busyActionId`), dvojklik akci nespustí dvakrát.

  Volání jde přes `api/recordActions.js` → `POST
  /_ui/record-action/{table}/{recordId}/{id}` — JSON `{values}`, se
  souborem `FormData` (`api/client.js` `postForm()`: stejná auth, refresh
  tokenu a toast `DS_READ_ONLY` jako JSON). Výchozí hodnoty, sestavení těla
  a převod `details[]` na chyby polí drží čistý helper
  `viewer/recordActionRequest.js` (testy
  `tests/Unit/recordActionRequest.test.mjs`). **Výsledek** (D14):
  `{message, level}` → oznámení `noticeStore.show(message, {level})`
  (`GlobalToast` se značkou úrovně), vždy `refreshAfterAction()` — detail
  i seznam — a **hned i obnova stavového řádku**
  (`statusItemsStore.refresh()`, #185 D60): akce mohla spustit úlohu na
  pozadí. Platí pro každou akci záznamu; pořadí drží čistá funkce
  `applyActionResult()`. **Výsledek s obsahem** (`content`, #220 D7) se
  neoznamuje: `actionResultWindow()` z něj složí `{title, message, level,
  content}` (titulek = popisek akce) a `ActionHost` ho ukáže v
  `viewer/RecordActionResultDialog.svelte` — zpráva jako `Notice` podle
  úrovně, bloky sdílenou `ContentBlock` (blok `code` s `copy` má tlačítko
  Kopírovat), tlačítko Zavřít. Obsah drží jen stav `ActionHost` po dobu
  otevření okna — do žádného store ani `localStorage` nejde; obnova
  pohledu a stavového řádku běží stejně, hned po akci. Chyba mimo 422 → `alert(translateError(...))`; u 409
  `RECORD_ACTION_NOT_AVAILABLE` a 404 se navíc zavře dialog a obnoví
  detail. Obecné texty dialogu a kódy chyb polí jsou v `i18n/cs.js` /
  `en.js` (`recordAction.*`, `error.RECORD_ACTION_*`); texty akce posílá
  modul.

### Sdílený spouštěč akcí

Akce, které posílá server, provádí **jedna obsluha** pro detail záznamu
(`Viewer.svelte`) i stránku modulu (`ContentPage.svelte`) —
`components/actions/ActionHost.svelte` (#194 D4). Hostitel drží instanci
(`bind:this`) a volá `run(action)`; `false` = spouštěč akci nezná
a hostitel ji řeší sám (pevná id detailu, `open_form`, `select_row`).

| `kind` | Co spouštěč udělá |
|--------|-------------------|
| `open_viewer`, `open_panel`, `open_report`, `open_page` | navigace — `utils/navActions.js` → `runNavAction()` |
| `open_detail` | read-only náhled záznamu v `ViewerDetailModal` nad hostitelem (`target {viewerId, recordId, tabId?}`); navigační odkazy z jeho obsahu provede spouštěč (níže → Odkaz z náhledu) |
| `record_action` | akce záznamu z modulu: s `dialog` `RecordActionDialog`, s `confirm` `ConfirmDialog`, jinak rovnou volání |

- **Kterou cestou akce půjde**, říká čistá `actionHandler()`
  v `components/actions/actionDispatch.js`; tamtéž `actionKey()` (klíč
  běžící akce `id|klíč=hodnota…` z primitivních hodnot cíle — tatáž akce
  u víc záznamů na jedné stránce), `detailTarget()` a `actionFailure()`
  (chyba → texty + příznak „pro záznam už neplatí“). Testy
  `tests/Unit/actionDispatch.test.mjs`.
- **Navigační druhy** překládá čistá `navCall()` v `utils/navActionCall.js`
  na volání `navigationStore` (`NAV_ACTION_KINDS`): `open_viewer` čte cíl
  z `target` i z plochých polí akce (akce detailu je nesou naplocho),
  `open_page` volá `navigateToPage(pageId)` — položku `page:<pageId>` hledá
  v navigačním stromu, takže stránka, kterou uživatel v navigaci nemá, se
  neotevře (`false`). Stejnou funkcí jdou akce stavového řádku.
- **Stav běžící akce:** prop `busyActionId` (bindable) nese klíč právě
  volané akce — hostitel jím blokuje tlačítko a dokud něco běží, další
  akce záznamu se nespustí. Klíč dává `keyOf` (výchozí `action.id`,
  stránka modulu `actionKey`).
- **Po akci:** oznámení (`noticeStore`) — u výsledku s obsahem okno
  výsledku `RecordActionResultDialog` (#220 D7) —, `onChanged()` — hostitel
  načte svůj pohled znovu — a obnova stavového řádku
  (`applyActionResult()`). Chyba mimo 422 → `alert(translateError(...))`;
  u `RECORD_ACTION_NOT_AVAILABLE`, `RECORD_ACTION_NOT_FOUND`
  a `RECORD_NOT_FOUND` se navíc zavře dialog a volá `onChanged()`.

**Nový druh akce patří sem**, ne do hostitele — detail i stránka ho pak
umí oba. Týmž spouštěčem jdou i akce z obsahu nad seznamem a **akce řádku
gridu** (`rowAction`, `docs/viewer-grid.md` § 3.3): `Viewer.svelte`
(`handleRowAction()`) řeší sám jen `open_form`, zbytek předá `run()`.

**Náhled z dialogu akce** (#225 D12): řádek tabulky v obsahu dialogu
(`side`) smí nést odkaz na jiný záznam (`_action` druhu `open_detail`).
`RecordActionDialog` ho hostiteli hlásí propem `onPeek` a spouštěč náhled
otevře **nad dialogem** — `ViewerDetailModal` je v šabloně až za dialogem.
Dialog zůstává otevřený s rozepsanými hodnotami.

**Odkaz z náhledu** (#225 D24): `ViewerDetailModal` má nepovinný prop
`onNavigate(action)`. S ním jsou **navigační** odkazy z obsahu náhledu
(`open_viewer`, `open_page`, `open_panel`, `open_report` — buňka-odkaz
tabulky i tlačítko bloku `actions`) živé: náhled se zavře a akci předá
hostiteli. Čtecí zůstává — akce záznamu, `open_form` ani další náhled
(`open_detail`) se v něm dál nekreslí. Zúžení dělá obsah sám:
`ViewerDetail` s `onNavigate` a bez `onAction` předá `ContentBlock`
prop `accepts` (`isNavAction` z `utils/navActionCall.js`) a co hostitel
spustit neumí, zůstane textem, resp. se tlačítko nevykreslí
(`contentActionAllowed()` v `content/contentActions.js`). Zapíná to jen
sdílený spouštěč akcí, a **ne nad otevřeným dialogem akce**
(`detailNavigates()`): odchod by zahodil rozepsané hodnoty. Ostatní
hostitelé `ViewerDetailModal` (dashboard, formulář) prop nepředávají
a chovají se jako dřív.

**Rozložení cílového vieweru** (#225 D9): cíl `open_viewer` smí nést
`layout` (`list` / `grid` / `tree`). `navCall()` ho předá jako pátý
argument `navigateToViewer()`, store ho drží jako jednorázový
`pendingLayout` a `Viewer.svelte` ho při načtení převezme
(`consumePendingLayout()`) — má přednost před volbou uloženou v prohlížeči
a platí jen, když ho viewer umí (`meta.layouts`). Uloženou volbu uživatele
nepřepisuje.

### Živý dialog akce

Dialog akce záznamu, jehož podobu při každé změně pole přepočítá server
(`LiveRecordAction`, #225 D1 — `docs/modules.md` kap. 5 → Pole
`recordActions` → Živý dialog). Kreslí ho týž `RecordActionDialog.svelte`;
popis s `dialog.live: true` ho přepne do živého režimu:

- **Při změně pole** pošle rozepsané hodnoty na
  `POST …/{akce}/describe` (`describeRecordAction()` v
  `api/recordActions.js`) a překreslí se podle odpovědi. Přepínače hned,
  psaná pole po pauze `LIVE_TYPING_DELAY` (300 ms). Heslo a soubor do
  požadavku nejdou.
- **Platí jen poslední odpověď** — požadavky se číslují
  (`createLiveSequence()`), starší odpověď se zahodí.
- **Odeslat jde až s odpovědí na poslední změnu** (`canSubmit()`): ne
  během čekání, ne po chybě popisu (až po dalším úspěšném pokusu) a ne,
  když server pošle `submitDisabled`.
- **Dialog si pamatuje vlastní volby uživatele** pro každé pole, které kdy
  ukázal (`mergeValues()`): zakázané pole (`disabled`) ukazuje hodnotu
  serveru (`field.value`) s důvodem (`disabledReason`) a vlastní volba se
  vrátí, až ho server zase povolí; pole, které dialog právě nemá, hodnotu
  neztrácí.
- **`deferred`** — popis z detailu je jen zástupný; dialog si skutečný
  vyžádá hned při otevření (`describesOnOpen()`), do té doby ukazuje
  „Načítám…“ a odeslat nejde.
- **Rozvržení:** pole se skupinou (`group`) jdou pod společný nadpis
  (`groupedFields()`), `indent` pole odsadí, `meta` je tlumený text vpravo,
  `display: "segmented"` kreslí `select` jako přepínač a
  `display: "radio"` jako **řádky voleb** pod sebou (`ui/OptionRow.svelte`,
  volba smí nést větu `description`; obal `role="radiogroup"`, testid
  `record-action-option-<pole>-<hodnota>`) — platí i v dialogu, který živý
  není. `size: "wide"` =
  široký dialog se dvěma sloupci v těle — pole vlevo, obsah `side` vpravo
  (bloky sdíleného obsahu přes `ContentBlock`); v úzkém okně pod sebou.
  Pole `lookup` hledá sdíleným hledáním lookupu jako pole formuláře.
- **Výška** (#225 D17): široký živý dialog má **pevnou výšku** obsahových
  modalů — čistá `dialogSize({wide, live}, contentModalSize(…))` bere
  výšku z `ui/contentModalSize.js`, šířka zůstává `DIALOG_WIDTH_WIDE`.
  Při přepočtu popisu se tak dialog neposouvá; pole a obsah vedle nich
  rolují každý zvlášť a tlačítka zůstávají vidět. Ostatní dialogy akcí
  mají výšku podle obsahu; na telefonu platí pravidla `Modal` beze změny.
- **Odkaz v obsahu vedle polí:** řádek bloku `table` s `_action` druhu
  `open_detail` je ve sloupci s `link: true` odkaz — otevře náhled záznamu
  nad dialogem (výše → Sdílený spouštěč akcí). Bez hostitele, který náhled
  umí (`onPeek`), zůstává prostým textem.

Žádné pravidlo závislostí ve frontendu není — čisté funkce
`viewer/liveDialog.js` drží jen paměť hodnot, pořadí požadavků
a podmínku odeslání (`tests/Unit/liveDialog.test.mjs`).

### Výběr v buňce

Buňka gridu vieweru a buňka bloku `table` smí nést výběr záznamu z velké
tabulky (`{choice: …}`, #225 D9 — `docs/modules.md` kap. 5 → Výběr
v buňce, `docs/viewer-grid.md` § 3.3). Kreslí ji
`components/ui/ChoiceCell.svelte` v `ViewerGrid.svelte` i v
`ContentBlock.svelte`:

- **Nabídka je plovoucí vrstva** (`Popover`) — rolovací oblast tabulky ji
  neořízne. Hledá `createLookupSearch` jako pole formuláře; po otevření
  platí `lookup.prefer` (zúžená nabídka), psaním se hledá ve všech
  záznamech lookupu (`choiceLookup()`).
- **Výběr volá akci záznamu** (`runRecordAction()` s `{values: {<pole>:
  id}}`). Běžící buňka je zakázaná a ukazuje vybranou položku; chyba 422
  se ukáže pod buňkou a buňka se vrátí na hodnotu serveru. Úspěch je
  tichý — oznámení dostane jen výsledek úrovně `warning` a `info`.
- **Po úspěchu se řádek překreslí na místě**: grid si načte jeden řádek
  (`GET /_ui/viewer/{id}/rows/{recordId}?layout=grid`,
  `replaceRowById()`) — bez nového dotazu na seznam, takže řádek, který
  po výběru filtru neodpovídá, nezmizí pod rukama; blok `table` drží
  novou podobu buňky sám (`cellWithOverride()`).
- **Klávesnice:** Tab mezi výběry, Enter / mezerník / šipka dolů otevře
  nabídku, šipky vybírají, Enter potvrdí, Esc zavře a vrátí fokus na buňku
  (klik mimo zavře a fokus buňce nevrací). Po úspěchu jde fokus na další
  nevyřízený výběr téže tabulky (`nextPendingIndex()`,
  `[data-choice-scope]`). Klik do výběru řádek neoznačí.
- **Psaní rovnou do buňky** (#225 D9, U8): znak napsaný na buňce s fokusem
  otevře nabídku a je začátkem hledání. Co klávesa znamená, říká čistá
  `cellKeyIntent()` — znak, mrtvá klávesa (háček, čárka) a vstup přes IME
  = psaní, šipka dolů = otevřít bez textu, zkratka s Ctrl, Alt nebo Cmd
  a pojmenované klávesy = nic; AltGr píše. **Znak komponenta nezapisuje**:
  nabídku vykreslí synchronně (`flushSync()`) a pole hledání dostane fokus
  ještě během stisku, takže znak do něj vloží prohlížeč — nemůže se
  zdvojit a skládaný znak se složí až v poli. První hledání je při psaní
  odložené jako u pole (`search.schedule('')`) a znak ho nahradí hledáním
  textu; zúžená nabídka `prefer` se ukáže, jen když znak nepřijde. Klávesy
  bere tlačítko buňky, ne dokument, a buňka pod jinou vrstvou (dialog,
  paleta, bublina) je nebere vůbec (`coveredByLayer()`). Lomítko na buňce
  píše do buňky, ne do hledání vieweru — jako u pole formuláře.
  **Známá mez** (#225, `tasks/import-decisions-fixes.md`): háček nebo
  čárka jako první klávesa v buňce (ť, ď, ň) může zapsat písmeno bez
  znaménka — hledání diakritiku nerozlišuje, chování se nemění.
- Popisek pro čtečky = název sloupce a řádku (`choiceAriaLabel()`,
  `rowLabelOf()`).

Čisté funkce `ui/choiceCell.js`, testy `tests/Unit/choiceCell.test.mjs`;
vzhled a dotyk `docs/design-system.md` §8 → Výběr v řádku.

### Stránka modulu (`ContentPage`)

Stránku, kterou modul deklaruje polem `pages` ([modules.md](modules.md)
kap. 5 → Pole `pages`, #194), kreslí **jedna komponenta pro všechny
stránky** — `components/page/ContentPage.svelte`. Modul k ní nedodává
komponentu, endpoint ani texty do slovníku frontendu; co na stránce je,
říká odpověď serveru.

- **Navigace:** položka stromu `{id: "page:<pageId>", type: "contentPage",
  pageId, label, icon?}`; `ContentArea` ji kreslí větví `contentPage`
  s `{#key activeItem.pageId}` (přechod mezi dvěma stránkami komponentu
  založí znovu).
- **Data:** `api/pages.js` — `fetchPage(pageId)` (`GET /_ui/pages/{id}`)
  a `fetchPageCard(pageId, cardId)` (`GET …/cards/{karta}`); tvar
  odpovědí [rest-api.md](rest-api.md).
- **Rozložení:** `PageHeader` (titulek; vpravo první akce stránky jako
  tlačítko, ostatní v `KebabMenu`), řádek s podtitulkem a štítky, hlášky
  (`ContentBlock` nad bloky `notice`) a karty pod sebou na plnou šířku.
  Stránka bez karet a hlášek ukáže `page.empty`.
- **Karta** `page/PageCard.svelte` nad sdílenou `ui/Card` (tón → barva
  rámečku, `muted` = tlumená karta bez akcí): hlavička je tlačítko
  s `aria-expanded` — název, podtitul, štítky, vpravo hlavní akce
  a `KebabMenu`; tělo = položky (`page/PageItemRow.svelte`: název —
  s `link` jako odkaz —, štítky, `meta`, akce vpravo — před hlavní akcí
  smí být **vedlejší tlačítko** `secondary`, #225 D11 —, obsah pod řádkem)
  a pod nimi blok obsahu (`content/ContentBlock.svelte`, tytéž bloky jako
  v detailu a formuláři včetně `tree`). Karta bez těla se nerozbaluje.
- **Rozbalení:** výchozí stav dává `card.open`, volba uživatele má
  přednost a přežije obnovu stránky i akci (mapa `userOpen`; volby
  zmizelých karet se zahodí). **Líné tělo** (`lazy: true`) se načte, až je
  karta rozbalená, a po každém novém načtení stránky znovu; chyba těla je
  hláška v kartě s tlačítkem Zkusit znovu, zbytek stránky zůstává.
- **Akce** provádí sdílený spouštěč (výše) — `keyOf={actionKey}`,
  `onChanged` = nové načtení stránky. Akci, kterou spouštěč nezná,
  stránka ignoruje (`console.warn`).
- **Obnova:** `refreshSeconds` z odpovědi naplánuje další načtení
  (`setTimeout`, nejméně 1 s; skrytá záložka prohlížeče nenačítá).
  Selhání **prvního** načtení = hláška `danger` s tlačítkem Zkusit znovu;
  selhání obnovy nechá obsah na místě, ukáže varování `page.refreshFailed`
  a zkusí to znovu v dosavadním intervalu.
- **Čisté funkce** `page/pageState.js` (`isExpandable`, `isOpen`,
  `toggleOpen`, `mergeOpenState`, `cardsToLoad`, `splitActions`,
  `cardTone`, `refreshDelayMs`) — testy `tests/Unit/pageState.test.mjs`.
- **Texty:** stránka posílá vše přeložené; slovník frontendu má jen obecné
  `page.*` (načítání, prázdná stránka a karta, chyby, Zkusit znovu)
  a `error.PAGE_NOT_FOUND` / `error.PAGE_CARD_NOT_FOUND`.
- **`data-testid`:** `content-page` (atribut `data-page-id`),
  `page-main-action`, `page-menu`, `page-card` (`data-card-id`,
  `data-open`), `page-card-toggle`, `page-card-body`, `page-item`
  (`data-item-id`).
- **Telefon:** hlavička karty i řádek položky se zalamují (akce pod
  název), žádný zvláštní režim.

### Registrace vieweru

V `module.jsonc`:

```jsonc
"viewers": [
    {
        "id": "economy.assets.types",
        "name:cs": "Typy majetku",
        "icon": "tags",
        "table": "economy_assets_types",
        "class": "Shipard\\Module\\Economy\\Assets\\AssetTypesViewer",
        // Volitelné: hlavička detailu se vzory {sloupec}; bez deklarace je
        // titulkem displayPattern tabulky (#136 D19).
        "detailHeader": {"title": "{name}", "subtitle": "{code}"},
        // Volitelné: kde se kreslí přílohy záznamu — overview (výchozí) / tab / content (D21).
        "detailAttachments": "overview"
    }
]
```

PHP třída vieweru žije v `modules/{skupina}/{modul}/src/` a dědí
`TableViewer`. Pro podporu stavů dokumentů nastaví `$docStatesCfgItem`;
detail skládá builder, viewer dodá jen taby (a případně záznam s JOINy,
akce, vlastní hlavičku) — `renderDetail()` je `final`, `DetailContractTest`
hlídá, že ji žádná deklarace nepřepisuje. Modul mimo tento repozitář,
který ji dosud přepisoval, převede detail na háčky z tabulky výše:

```php
class AssetTypesViewer extends TableViewer
{
    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    public function selectRows(?string $search, array $filters, int $pageNumber): array { /* ... */ }
    public function renderRow(array $rowData): array { /* ... */ }

    protected function loadDetailRecord(int $recordId): ?array { /* SELECT s JOINy */ }

    protected function detailTabs(array $record): array
    {
        return [$this->propertiesTab([
            ['title' => $this->text('group.identity', 'Identity'), 'items' => $identity],
        ])];
    }
}
```

**Viewer bez tabulky** (`table` v deklaraci chybí, `ViewerDefinition::$table
=== null`): řádky i detail jdou z konfigurace, ne z databáze — vzor
`core.ai.modelCatalog` (`ModelCatalogViewer`, #85 D50). Konstruktor dostane
`''`, `ViewerController` přeskočí `TableAccessGuard` a záznam pro detail
bere z `TableViewer::loadRecord(int $id): ?array`, které viewer přepíše
(syntetický záznam s kladným celočíselným id, null = 404); hlavičku
dodává `detailHeader()` — bez tabulky není `displayPattern`
(`DetailContractTest` to vyžaduje). Takový viewer
nemá formulář (`getToolbarActions()` vrací `[]`), zámky, tisky ani
Odeslanou poštu a do hlavní navigace nevstupuje — patří do `settingsItems`.
Tabulkové viewery `loadRecord()` nepřepisují (výchozí `SELECT … WHERE id`).

Viz také `docs/doc-states.md` — sekce Viewer systém.

### Existující viewery

| Viewer ID | Modul | Třída | Zvláštnosti |
|---|---|---|---|
| `base.persons` | `base.persons` | `PersonsViewer` | Archivační docStates, fulltext search přes full_name/company_id/email/person_id |
| `core.mail.incoming` | `core.mail` | `IncomingMessagesViewer` | Vlastní docStates (`core.mail.docStatesIncoming`), JOIN na schránku, relativní formátování received_at, 4 detail taby (Obsah / Analýzy / Návrh / Originál), přílohy kreslí Obsah (`detailAttachments: "content"`) |
| `tasks.core` | `tasks.core` | `TasksViewer` | Úkoly s časovou osou (#199): záložky Otevřené / Uzavřené s popisky ze serveru, filtry Řešitel (Já / Nepřiřazeno / uživatel) a Vytvořené mnou, hledání i podle čísla (`14`, `#14`), řádek s avatarem řešitele, číslem, počtem komentářů a termínem; detail = tab Úkol s obsahem `task-timeline` a tab Přílohy (`detailAttachments: "tab"`), akce záznamu Přeřadit |
| `economy.accounting.journal` | `economy.accounting` | `JournalViewer` | Read-only (prázdný toolbar, bez docStates, bez formu), custom filtry přes `getFilters()` vč. období (`period`, výchozí letošní rok), detail akce `open_viewer` na zdrojový doklad; filtr dimenze `dim_{id}`: středisko hledá text v popisku (pod „+ Filtr“), majetek a zakázka jsou skryté a nastaví je jen proklik hodnotou `#123` = přesně záznam s tímto id (odkaz „Otevřít v deníku“ z karty majetku; tlačítko filtru pak nese název záznamu z `filterLabels`) |

Nové viewery přidávají moduly přes `module.jsonc.viewers[]` — jakmile je viewer registrován, automaticky se objeví v navigaci (ikona z `iconMap`, fallback `iconTable`).

---

## 7.5 Dashboard

Home obrazovka aplikace — výchozí pohled po loginu (`type: 'dashboard'` jako root-level
leaf v sidebar navigaci). Prioritizovaný feed akčních karet (došlá pošta +
alerty) s generovaným AI shrnutím dne nahoře a plovoucím AI chat launcherem.

Komponenty: `Dashboard.svelte` (top-level fetch + layout), `AiSummaryCard.svelte`,
`Feed.svelte` / `FeedCard.svelte` / `FeedFilter.svelte`, `ChatLauncher.svelte`.
API klient: `api/dashboard.js → fetchDashboard()`, `streamDashboardSummary()`.

Akce karet `open_form` (a toast „Otevřít“) mountují `<FormDialog table recordId>`
rovnou nad dashboardem a po close refetchují **jen pokud došlo k save**
(sledováno přes `wasSaved` flag z `onSaved` callbacku). Detaily v
[`dashboard.md`](dashboard.md).

---

## 8. UI API endpointy

### Implementované

| Endpoint | Popis |
|----------|-------|
| `GET /_ui/navigation` | Navigační strom ze serveru (moduly → skupiny → tabulky/viewery) — vč. Dashboard leaf na začátku |
| `GET /_ui/settings/navigation` | Navigační strom režimu Nastavení (sekce + položky podle `settingsItems[]` napříč moduly) |
| `GET/POST /_ui/settings/page/{pageId}` | Settings page — definice + hodnoty / uložení (viz [`app-settings.md`](app-settings.md)) |
| `GET /_app/info` | Veřejné info aplikace — název, zkrácený název, ikona, logo (titulek, favicon, sidebar, login) |
| `GET /_app/manifest` | Veřejný web app manifest pro PWA instalaci — per-DS jméno, `start_url`/`scope` dle režimu (viz sekce 13) |
| `GET/POST/DELETE /_app/branding/{slot}` | Branding obrázky — GET veřejný s immutable cache, zápis s auth |
| `GET /_ui/dashboard` | Feed akčních karet pro home obrazovku (viz [`dashboard.md`](dashboard.md)) |
| `GET /_ui/viewer/{id}/meta` | Metadata vieweru (name, table, filters, toolbar, viewGroups, bottomTabs) |
| `GET /_ui/viewer/{id}/rows` | Záznamy vieweru (page, search, filter) |
| `GET /_ui/viewer/{id}/detail/{recordId}` | Detail panel záznamu (tabs) |
| `GET /_ui/pages/{id}` | Stránka modulu skládaná serverem — hlavička, hlášky, akce a karty (#194, viz Stránka modulu) |
| `GET /_ui/pages/{id}/cards/{cardId}` | Líné tělo karty stránky modulu |

### Budoucí

| Endpoint | Popis |
|----------|-------|
| `GET /_ui/browser/{table}` | UI-specifická metadata prohlížeče (viditelné sloupce, výchozí řazení, akce) |
| `GET /_ui/form/{table}` | Rozšířená definice formuláře (custom layout, widgety, závislosti mezi poli) |

Zatím prohlížeč i formuláře fungují čistě z `_meta/tables/{table}` — UI endpointy přidají vrstvu přizpůsobení.

---

## 9. Konvence

### Svelte

- Svelte 5 syntax (runes: `$state`, `$derived`, `$effect`)
- Jedna komponenta na soubor
- Props přes `$props()`
- Události přes callback props, ne custom events
- `$effect` nesmí synchronně číst `$state` proměnné, které nemají být sledovány jako závislosti — funkce pro fetch přijímají explicitní parametry

### CSS

- CSS custom properties pro theming (`--shpd-color-primary`, `--shpd-space-md`)
- BEM-like naming: `.shpd-button`, `.shpd-button--primary`, `.shpd-button__icon`
- Scoped styles v Svelte komponentách
- `:global()` pro třídy aplikované dynamicky (např. `docState_concept` na řádcích vieweru)

Detailní dokumentace barevného systému (paleta, doc-state konvence, badge varianty,
focus stavy) je v [`design-system.md`](design-system.md).

### API komunikace

- Vždy přes `api/client.js` (nikdy přímý fetch, kromě auth.js)
- `api/config.js` řeší DS ID prefix automaticky
- Automatický 401 → refresh → retry
- Chyby přes return value, ne exceptions
- **Envelope konvence:** všechny odpovědi mají tvar `{ success, data, meta? }` nebo `{ success, error }`. Data jsou vždy v `res.data`, nikdy přímo v `res`. Např. `res.data.formDefinition`, ne `res.formDefinition`.

### Soubory z API

K adrese v `<img src>`, `<a href>`, `<iframe src>` ani `window.open`
prohlížeč hlavičku `Authorization` nepřipojí a API bez ní vrací 401. Soubor
z API se proto **vždy stáhne přes `getBlob()`** (`api/client.js` — hlavička,
obnova tokenu při 401) a zobrazí nebo uloží z object URL:

| Co | Jak |
|---|---|
| Náhled přílohy | `ui/AttachmentThumb.svelte` (`id`, `width`, `fit`, `icon`, `lazy`) — načte se, až je prvek poblíž viewportu; během načítání točítko, při chybě ikona typu |
| PDF v `<iframe>`, obrázek v plné velikosti | `ui/AttachmentFile.svelte` — object URL předá snippetu `children(url)`, uvolní ho při změně přílohy i při zániku |
| Stažení přílohy | `downloadAttachment(att)` → `saveBlob()` z `utils/download.js` pod názvem přílohy |
| Otevření v nové záložce | `openAttachment(att)` — volat přímo z obsluhy kliknutí |
| Tisk, export reportu | `getBlob()` + object URL v komponentě (`viewer/PrintPreviewDialog.svelte`) / `saveBlob()` |
| Avatar | `stores/avatar.svelte.js` |

Pravidla object URL drží `utils/attachmentObjects.js`:

- **Náhledy** žijí v cache podle `id:šířka` (`utils/objectUrlCache.js`, LRU,
  nejvýš 300 položek nebo 64 MB); při vyřazení se URL uvolní. Cache se celá
  zahodí při odhlášení (`authStore.clearAuth()`) — další přihlášený ve
  stejné záložce nesmí dostat cizí náhled podle čísla přílohy.
- **Plný soubor** drží URL jen po dobu zobrazení; uvolňuje ho ten, kdo si ho
  vyžádal (`AttachmentFile`). Naposledy stažený soubor (jeden blob podle
  id) zůstává v paměti a `loadAttachmentUrl()` nad ním vydá nové URL bez
  stahování (#212): náhled přílohy v detailu se připojuje a odpojuje
  podle šířky detailu — při tažení hrany seznamu, kroku klávesnicí
  i změně okna — a každé připojení by soubor stáhlo znovu. Jiná příloha
  ho nahradí, odhlášení zahodí.
- **Nová záložka**: okno se otevírá synchronně v kliknutí (po `await` by ho
  prohlížeč zablokoval jako vyskakovací), adresa se nastaví po načtení
  blobu a URL se uvolní se zpožděním. Kde okno otevřít nejde (aplikace na
  Macu, blokování oken), soubor se stáhne. Záložka má adresu `blob:`, ne
  název souboru.
- **V nové záložce se otevírá jen PDF a rastrové obrázky**
  (`opensInTab()` v `utils/attachmentTypes.js`) — stránka z adresy `blob:`
  běží v originu aplikace, takže HTML nebo SVG by se dostalo k session.
  Rozhoduje typ staženého souboru, ne údaj ze seznamu; ostatní typy se
  stahují.

Odkaz na soubor je proto **tlačítko s obsluhou kliknutí**, ne `<a href>`.

Adresa API smí do `src` / `href` / navigace jen u výjimek z přihlášení:
`brandingUrl()` (logo a ikona před přihlášením) a `oidcStartUrl()` (start
OIDC). Hlídá to `tests/Unit/apiUrlUsage.test.mjs` v `npm test`: z `api/*.js`
se neexportuje stavitel adresy (`…Url`), cestu `/_attachments/` zná jen
`api/attachments.js` a `API_BASE_URL` se mimo `api/` neimportuje — vždy
kromě vyjmenovaných výjimek s důvodem. Pole `thumbnail_url` v odpovědi
seznamu příloh frontend do `src` nedává.

### Pojmenování

- Soubory komponent: PascalCase (`LoginScreen.svelte`)
- Soubory utilit/stores: camelCase (`auth.svelte.js`)
- CSS třídy: `shpd-{component}` prefix

### Dropdown / popover komponenty

Dropdown menu (např. user menu v patce sidebaru) typicky implementují dva
kódové vzorce: **toggle při kliku na trigger** a **close-on-outside přes
document click listener registrovaný v `$effect`**. Tyhle dva vzorce spolu
mají jednu nepříjemnou interakci, na které se dá lehce spálit.

**Esc si žádná z nich neposlouchá sama.** Otevřená vrstva se zapíše do
zásobníku `utils/layerStack.js` (`openLayer({ kind, transient, onEscape })`
v `$effect`, úklid = `remove`) a jediný posluchač `keydown` na `window` zavře
jen vrstvu naposledy otevřenou — jeden stisk = jedna vrstva (#160 D121).
Vlastní listener v komponentě řeší jen **klik mimo**, a to jen u dočasných
vrstev (D122); postranní panely ho nemají.

**Dočasnost říká vrstva zásobníku výslovně** — `transient: true` (klik mimo
ji zavírá: bublina, nabídka pole, menu, panel vzhledu, paleta) nebo
`transient: false` (modal, detail v draweru, boční chat, drawer sidebaru).
Volba je povinná: bez ní `openLayer()` vyhodí výjimku a
`tests/Unit/layerTransientUsage.test.mjs` zastaví `npm test`. Dokud je
otevřená dočasná vrstva (nad posledním modalem — `hasTransientLayer()`),
zásobník drží na `<html>` atribut `data-transient-layer` a pravidlo ve
`styles/base.css` vypne klepnutí do vložených dokumentů (`<iframe>` — PDF,
text e-mailu, náhledy příloh), takže klepnutí na ně dopadne na stránku
a posluchač kliku mimo vrstvu zavře (D124). Komponenta s `<iframe>` ani
komponenta vrstvy pro to nic nedělá. Pravidla a výjimky:
`docs/design-system.md` §8 → Zavírání vrstev.

Sdílený `ui/Popover.svelte` není nikdy širší než okno bez okrajů: výchozí
strop je `min(22.5rem, 100vw − 1rem)` a pevná šířka z propu `width`
(`25rem` u rozhodnutí v náhledu importu) se na úzkém displeji zúží na
okno. Obsah popoveru proto nesmí počítat s pevnou šířkou — má se zúžit
a zalomit. Bez toho panel na telefonu přesahoval vpravo, protože
vodorovné dorovnání k okraji okna nemá u širšího panelu kam posunout.

#### Past: zavírání menu z handleru položky uvnitř menu

Nechci zavírat menu pomocí `closeMenu()` v handleru položky, která spouští
asynchronní akci (logout, navigace, fetch). Špatně:

```js
function handleLogoutFromMenu() {
  closeUserMenu();        // ❌ synchronně nastaví userMenuOpen = false
  handleLogout();         // ...sem se může nedostat, viz níže
}
```

Sekvence událostí:

1. Click na položku v menu spustí handler.
2. `closeUserMenu()` synchronně nastaví `userMenuOpen = false` a Svelte
   reaktivně odmontuje `{#if userMenuOpen}` blok — položka (target eventu)
   se stává detached elementem.
3. Click event pokračuje bublat k document listeneru.
4. Listener testírá `menuRoot.contains(e.target)` — detached element není
   v DOMu, `contains()` vrátí **false**, listener spadne do větve
   „klik mimo menu“.
5. `$effect` cleanup během stejného microtasku odregistruje listener
   a může zasáhnout do běhu následující asynchronní akce.

Výsledek: menu zmizí, ale akce problému docálu z prvního kliku se ztratí.
Druhý klik už funguje, protože běží s novým `$effect` cyklem.

#### Řešení

Pokud akce stejně změní kontext tak, že menu přestane existovat (logout,
navigace pryč), `closeMenu()` se vůbec nevolá — celý sidebar / komponenta
zmizí sám:

```js
function handleLogoutFromMenu() {
  // Záměrně nezavíráme menu — sidebar zmizí sám,
  // jakmile authStore.clearAuth() přepne na LoginScreen.
  handleLogout();
}
```

Pokud akce kontext nezmění (běžný případ), zavírám menu **až po dokončení
akce**, ne předem:

```js
async function handleAction() {
  await doSomething();
  closeMenu();
}
```

Nebo zavři menu **a počkej jeden tick** než spustíš další akci, aby se
stihl render flush a click bubbling dokončily:

```js
function handleAction() {
  closeMenu();
  setTimeout(doSomething, 0);  // nebo queueMicrotask
}
```

Menu nad sdíleným `ui/Popover` (kebab `ui/KebabMenu`, dělené tlačítko
`ui/SplitButton`) tuhle past nemá:
`Popover` hlídá klik mimo ve fázi **capture**, tedy dřív, než doběhne
handler položky — položka je v tu chvíli ještě v DOM a klik se počítá
jako klik uvnitř. `KebabMenu` proto bublinu zavře a akci zavolá hned
(`run()`), na její dokončení nečeká. Vlastní kebab s vlastním
listenerem se nepíše (#155 D114).

#### Robustní logout / fetch v handleru

Asynchronní akce volané z handlerů, které změní auth state, by měly přežít
i pád API volání. Příklad: `logout` musí úspět z perspektivy uživatele i když
backend fetch selhal (token už neplatný, síť nedostupná atd.):

```js
async function handleLogout() {
  try {
    await logout();
  } catch (err) {
    console.warn('Logout API call failed (continuing):', err);
  }
  authStore.clearAuth();
  onLogout?.();
}
```

### `data-testid` (video-runner, smoke E2E)

Stabilní selektory pro automatizaci — video-runner (`tools/video-runner/`,
zkratka `@name` → `[data-testid="name"]`) a později smoke E2E testy.
Rozhodnutí D11–D14 z #48:

- **Odvozování před vymýšlením.** Kde existuje serverem definované,
  jazykově neutrální id, testid se z něj odvozuje mechanicky — navigace
  má `nav-{node.id}` (např. `nav-viewer:core.mail.incoming`, `nav-dashboard`)
  a `navgroup-{group.id}` na headerech skupin (`NavTree.svelte`). Ručně
  pojmenované testidy jen tam, kde žádné serverové id není — a jen na
  zlaté cestě prvního videa (login, shell, dashboard + feed, viewer,
  paleta), ne plošně.
- **Jmenná konvence `oblast-konkretum`** (`login-name`, `viewer-rows`,
  `palette-input`). Testid identifikuje prvek, ne cestu k němu — žádné
  hierarchie v názvu. Singletony mají unikátní testid; opakované prvky
  nesou typový marker (`viewer-row`, `feed-card`) a konzument si bere
  první / n-tý.
- **Testidy zůstávají v produkčním buildu.** Nestripovat: videa se točí
  proti skutečným buildům a tytéž testidy poslouží smoke E2E.
- **Generické komponenty propouštějí testid propem.** `Button` a `Modal`
  mají volitelný prop `testid` → `data-testid` na kořenovém elementu
  (tlačítko / karta modalu). Zlatá cesta S1 (#48): akční tlačítka feed
  karty `card-action-{action.id}` (odvozeno z id akce, D11), review modal
  `review-modal` + `review-apply-draft` / `review-apply-final` /
  `review-reject` / `review-skip` / `review-close` / `review-total`
  (celková částka), toast `toast` / `toast-open`, FormDialog
  `form-dialog`. `Popover` propouští `testid` stejně.
- **Proklikání datových sad (#103 F7a, `tests/e2e/`).** Rozšíření zlaté
  cesty jen o to, co proklikání potřebuje; vše odvozené ze serverových id
  nebo cest referencí:
  - karta feedu (`FeedCard` i kompaktní `FeedRowCompact`) nese vedle
    `feed-card` atribut `data-card-id` = id karty ze serveru
    (`mail_suggestion:<ndx>`); přepínač pásma ready `feed-ready-toggle`;
  - v kontrole návrhu klikací odznak reference `review-ref:{path}`
    (`supplier`, `customer`, `supplierBank`, `customerBank`, `rows[3].item`,
    `rows[3].vatCode`) s `data-status` = stav (`canCreate` / `ambiguous` /
    `notFound` / `matchedDecided` / …), hromadný odznak položek
    `review-ref-bulk:item`; popover rozhodnutí `review-ref-dialog`, jeho
    panel `review-ref-panel` a tlačítko Vytvořit `review-ref-create:{path}`
    (hromadně bez cesty `review-ref-create`);
  - stav kontroly bez textu: `disabled` na `review-apply-draft` /
    `review-apply-final` je přesně `!canApply`; skrytý marker
    `review-state` navíc nese `data-loaded`, `data-ai-failed`,
    `data-pending-save` a `data-pending-paths` (JSON pole cest, které
    čekají na rozhodnutí); `review-preview` = načtený náhled,
    `review-error` = chyba načtení; Spisovna má `review-apply-registry`.
  Brána `canApply` i klikatelnost odznaků stojí na jednom výčtu
  rozhodovaných referencí v `components/exchange/reviewGate.js`
  (`reviewReferences` → `pendingPaths`, `hasControl`, `REFERENCE_TABLES`).
  **Pravidlo D98 (#103): každá cesta z `pendingPaths` má v náhledu
  ovládání.** Test `tests/Unit/reviewGate.test.mjs` to dokazuje nad
  čistými funkcemi (blokující ⇒ `hasControl` říká klikací, druh má tabulku
  entity) — nová blokující cesta bez ovládání tam padne; že šablona odznak
  pro každou cestu skutečně **vykreslí**, hlídá spec proklikání
  (`apply/disabled` „cesta bez ovládání“), komponentové testy frontend nemá.
- **Vývojářský dashboard — oddíl Videa (#103 F7b).** První testidy
  v dashboardu, stejná konvence `oblast-konkretum` s id scénáře nebo sady
  ze serveru: `videos-refresh`, `videos-tools-missing`, `videos-ds-{sada}`
  + `videos-ds-create-{sada}`, řádek `videos-row-{id}`, akce
  `videos-check-{id}` / `videos-build-{id}` / `videos-play-{id}` /
  `videos-download-{id}`, přehrávač `videos-player-{id}`. Slouží
  headless kontrole stránky při vývoji, žádný scénář je zatím nečte.

---

## 10. Ikony

Aplikace používá **Font Awesome** (SVG/JS varianta) pro ikony napříč celým UI.

### Balíčky

- `@fortawesome/fontawesome-svg-core` — základní knihovna
- `@fortawesome/free-solid-svg-icons` — sada solid ikon

### Architektura

- **`src/icons.js`** — centrální registr. Všechny ikony se importují a re-exportují z jednoho místa. Pojmenování podle *významu* (ne podle vzhledu): `iconAdd`, `iconEdit`, `iconUser`. Obsahuje `iconMap` pro překlad řetězců z API a funkci `resolveIcon(name, fallback)`.
- **`components/ui/Icon.svelte`** — univerzální komponenta. Přijímá FA icon definition a vykreslí inline SVG. Podporuje velikosti (`xs`/`sm`/`md`/`lg`/`xl`) a animaci `spin`.
- **`components/ui/Button.svelte`** — rozšířený o prop `icon`, `iconOnly` a variantu `ghost`; prop `wrap` (opt-in) dovolí dlouhý popisek zalomit (`docs/design-system.md` §14).

### Ikony v navigaci (server-driven)

Navigační položky mohou mít volitelnou ikonu definovanou na serveru v `module.jsonc`. Frontend používá `resolveIcon(item.icon)` s fallbackem na `iconTable`.

### Vlastní ikony

Co Font Awesome Free nemá (úpravy tabulky v editoru textu: řádek nad / pod,
sloupec vlevo / vpravo, smazání řádku a sloupce), je v `icons.js` jako
vlastní definice téhož tvaru (`icon: [šířka, výška, , , cesta]`) — `Icon`
ji kreslí stejně. Vlastní ikona jen tam, kde sada žádnou vhodnou nemá.

### Přidání nové ikony

1. V `icons.js`: import z `@fortawesome/free-solid-svg-icons`, pojmenovaný export (`iconNěco`)
2. Pokud ji server posílá jako string: přidat záznam do `iconMap`
3. V komponentě: importovat z `icons.js` a předat do `<Icon>` nebo `<Button>`

---

## 11. Theme management

Aplikace podporuje tři vzhledy: **Shipard** (`light`), **Tmavý** (`dark`)
a **Vlastní** (`custom` — uživatelská barva sidebaru + světlá/tmavá báze
těla). Vizuální paleta, odvozované tokeny a designové principy jsou
v [`design-system.md`](design-system.md) (sekce *Vzhledy (themes)*).
Tato sekce popisuje **implementaci** — store, bootstrap, panel, přepínač.

Od **Fáze 4** je vzhled dvouúrovňový: **DS default** (`app.theme`, scope
ds) + **user follow/override** (`account.theme`, scope user). Efektivní
vzhled = `follow ? (DS default ?? Shipard) : user override`. Vzhled je
nastavení (ne rychlý přepínač) — **dropdown vzhledu v patce sidebaru
zanikl**, vše se řeší v Nastavení účtu → Základní a Nastavení aplikace →
Aplikace.

Dřívější režim `'auto'` (sledování `prefers-color-scheme`) zanikl —
`loadInitialState()` migruje uloženou hodnotu `'auto'` na `'follow'`
s okamžitým write-backem; bootstrap zachází s neznámými hodnotami jako
s `'follow'` (prázdná DS cache → Shipard light).

### Soubory

| Soubor | Co dělá |
|---|---|
| `frontend/src/styles/variables.css` | Light tokeny v `:root`, dark tokeny v `[data-theme="dark"]`, tokeny `--shpd-color-sidebar-active-bg(-hover)`, hrana `--shpd-color-sidebar-edge` a stín `--shpd-shadow-sidebar` (#221) |
| `frontend/index.html` | Inline `<script>` bootstrap — aplikuje téma před prvním renderem (anti-flash); pro `custom` čte override token cache, pro `follow` DS default cache |
| `frontend/src/stores/theme.svelte.js` | Store s `mode`, `custom`, `follow`, `dsDefault`, `setMode/setCustom/setFollow/setDsDefault/applyFromServer`; efektivní vzhled; persistence (override + DS cache) |
| `frontend/src/stores/appInfo.svelte.js` | Nese DS default (`theme`); po loadu `themeStore.setDsDefault()` (push appInfo → theme) |
| `frontend/src/utils/themeColor.js` | `hexToOklch()`, `hexToOklab()`, `mixOklab()`, `oklabToCss()`, `deriveSidebarTokens()`, `SIDEBAR_TOKEN_NAMES`, `BASE_BG` — OKLab/OKLCH odvozování, bez závislostí |
| `frontend/src/components/layout/themePresets.js` | `THEME_PRESETS` (12 plných barev) + `THEME_GRADIENT_PRESETS` (12 přechodů) |
| `frontend/src/components/settings/ThemeModeSegments.svelte` | Sdílený segmented control Shipard/Tmavý/Vlastní (mode + onSelect) |
| `frontend/src/components/settings/ThemeSwatches.svelte` | Sdílený editor (báze/presety/opacity/picker), controlled — `custom` + callbacky |
| `frontend/src/components/settings/ThemeField.svelte` | User-scope widget: follow přepínač + segmenty + „Upravit barvu" (otevírá ThemePanel) |
| `frontend/src/components/settings/DsThemeField.svelte` | DS-scope widget: segmenty + inline ThemeSwatches, controlled (ukládá přes Uložit) |
| `frontend/src/components/layout/ThemePanel.svelte` | Panel custom tématu (desktop fixed vedle sidebaru, mobil Modal), obsah = `ThemeSwatches` |
| `frontend/src/components/layout/Sidebar.svelte` | Dropdown vzhledu **odstraněn**; jen jazyk + Nastavení účtu/aplikace |
| `frontend/src/components/layout/AppShell.svelte` | Vlastní stav `themePanelOpen`, renderuje `<ThemePanel>`; `onOpenThemePanel` jde do ContentArea (ne Sidebaru) |

### Režimy

- `'light'` — Shipard default; žádný `data-theme` atribut, žádné inline tokeny
- `'dark'` — `data-theme="dark"` na `<html>`, žádné inline tokeny
- `'custom'` — `data-theme` podle `custom.base` (`'dark'` → atribut,
  `'light'` → odebrat); sidebar tokeny z `deriveSidebarTokens(sidebar,
  base, opacity)` se nastaví jako inline custom properties na `<html>`
  (u gradientu včetně `--shpd-sidebar-bg-image`)

Mode platí pro override i pro DS default config. Stav `follow` (default
`true`) rozhoduje, zda se aplikuje DS default, nebo user override. Default
pro nové uživatele: `follow` (efektivně DS default, nebo Shipard když DS
default chybí).

### localStorage — per-DS klíče

Klíče se v dev módu (DS ID v URL path) prefixují přes
`storageKey(name)` → `name:{dsId}`, aby se volby pro různé DS na
stejném originu nemíchaly; v produkci (subdoména per DS) izoluje origin
automaticky.

| Klíč (base) | Obsah |
|---|---|
| `shpd_theme` | `'follow'` (sleduj DS default) / `'light'` / `'dark'` / `'custom'` (override mode) |
| `shpd_theme_custom` | JSON override custom konfigurace (viz níže) |
| `shpd_theme_tokens` | JSON cache override tokenů pro anti-flash bootstrap |
| `shpd_ds_theme` | JSON DS default `{mode, custom}` — follow anti-flash cache (Fáze 4) |
| `shpd_ds_theme_tokens` | JSON cache DS default tokenů (jen když DS default je `custom`) |

Formát `shpd_theme_custom` — navržený jako sdílený pro budoucí úrovně
persistence (server per-user = Fáze 3, DS-wide default = Fáze 4):

```json
{
  "version": 1,
  "base": "light",
  "opacity": 100,
  "sidebar": { "type": "solid", "color": "#6D1F2C" }
}
```

```json
{
  "version": 1,
  "base": "dark",
  "opacity": 85,
  "sidebar": { "type": "gradient", "stops": ["#00345C", "#0E4F5C"] }
}
```

- `opacity` (0–100, default 100) je **top-level** záměrně — přepnutí
  solid ↔ gradient posílá kompletní `sidebar` objekt a opacity nesmí
  být přepsána. Configy z Fáze 1 bez `opacity` normalizuje
  `loadInitialCustom()` na 100.
- `sidebar.type: 'gradient'` má `stops` (pole dvou `#RRGGBB`), nemá
  `color`. Směr je fixně vertikální (180deg); `angle` se do formátu
  doplní až s vlastními gradienty.
- `version` zůstává 1 — rozšíření je čistě aditivní.

Cache `shpd_theme_tokens` zapisuje store při override (mode `custom`)
a maže při built-in. DS cache `shpd_ds_theme(_tokens)` zapisuje store,
kdykoli zná DS default (vč. override-uživatelů — pro pozdější follow).
Bootstrap je jen čte a aplikuje.

**Čtyři synchronizovaná místa** pro localStorage klíče/formáty a DS
detekci: `theme.svelte.js`, bootstrap v `index.html` (duplikuje DS regex,
protože běží před načtením modulů, + čte DS cache klíče), `api/config.js`
(`DS_ID_PATTERN`) a DS default cache klíče `shpd_ds_theme*` sdílené mezi
store a bootstrapem. Při změně kteréhokoli aktualizovat komentáře u všech.

### Anti-flash bootstrap

Před prvním renderem běží krátký inline `<script>` v `index.html`:
detekuje DS ID z URL (stejný regex jako `api/config.js`), přečte mode
z `shpd_theme` (default `'follow'`):
- `'follow'` → přečte DS cache `shpd_ds_theme`; podle `ds.mode` nastaví
  `data-theme` (dark báze) a pro `custom` aplikuje `shpd_ds_theme_tokens`.
  Prázdná DS cache → Shipard light.
- `'dark'` → `data-theme`.
- `'custom'` → `data-theme` podle `cfg.base` + override tokeny ze
  `shpd_theme_tokens`.

Vždy přes `setProperty()` z předpočítaných tokenů — **žádná OKLCH
matematika v inline scriptu**.

Bootstrap je záměrně malý a defenzivní (try/catch okolo localStorage
kvůli private mode / disabled storage), aby selhal tiše s fallbackem
na light, ne aby blokoval render.

### `themeStore` API

```js
import { themeStore } from '../../stores/theme.svelte.js';

themeStore.mode;      // 'light' | 'dark' | 'custom' — override mode (platí když !follow)
themeStore.custom;    // {version, base, opacity, sidebar: {type, color|stops}} — override config
themeStore.follow;    // bool — sleduji DS default?
themeStore.dsDefault; // {mode, custom} | null — DS default z appInfo
themeStore.setMode('dark');                 // override (follow=false) + persistence + apply + push
themeStore.setCustom({ base: 'dark' });     // override merge; implikuje mode 'custom'; push (debounce)
themeStore.setFollow(true);                 // přepne follow/override; první override předvyplní z DS; push
themeStore.setDsDefault({mode, custom});    // nastaví DS default (z appInfo); follow → re-apply; BEZ pushe
themeStore.applyFromServer(accountTheme);   // aplikace account.theme ze serveru (follow tvary) BEZ pushe
```

`pushToServer()` posílá follow tvar: `{follow:true}` nebo
`{follow:false, mode, custom}`. `applyFromServer()` rozpozná
`{follow:true}` / `{follow:false, ...}` / legacy `{mode, custom}`
(= override). `setMode`/`setCustom` implikují override (`follow=false`)
— uživatel aktivně volí.

`applyTheme()` (privátní) při `custom` **nejdřív vyčistí inline
tokeny a pak nastaví nové** (clear-then-set) — derivace nemusí vrátit
všechny tokeny (`--shpd-sidebar-bg-image` má jen gradient) a přepnutí
gradient → solid by jinak nechalo viset starý inline gradient. Poté
zapíše token cache. Při built-in tématech inline tokeny vyčistí
(`removeProperty` přes `SIDEBAR_TOKEN_NAMES`) a cache smaže.

Opacity mixuje barvu/stopy směrem k pozadí báze v OKLab — mix targety
`BASE_BG` v `themeColor.js` **zrcadlí `--shpd-color-bg`** ve
`variables.css` (`:root` a `[data-theme="dark"]`); sync komentáře na
obou místech. Odvozování všech tokenů běží z efektivní barvy (solid =
barva po mixu, gradient = OKLab střed stopů po mixu) — detaily
v [`design-system.md`](design-system.md) sekce 9.

Bootstrap v `index.html` se Fází 2 **nemění** — token cache nese
i `--shpd-sidebar-bg-image` a aplikační loop je generický.

### Per-user persistence (server) — Fáze 3

Vzhled (a jazyk) jsou **per-uživatelské nastavení na serveru**; localStorage
zůstává anti-flash cache. Zdroj pravdy je server, lokální cache jen drží
poslední známý stav pro první render.

- **Klíče v user store** (`core_system_user_settings`, scope `user`):
  `account.theme` (JSON — follow tvar, viz níže), `account.language` (string).
- **Načtení po loginu**: `stores/accountPrefs.svelte.js` `load()` —
  `GET /_ui/settings/page/accountBasic`, z `values` aplikuje
  `themeStore.applyFromServer()` a (liší-li se od cache) `language.setMode()`.
  Volá se z `App.svelte` onSuccess (fresh login) a z `main.js` při
  autentizovaném startu (reload s platným tokenem). Guard `languageApplied`
  brání reload-smyčce.
- **Zápis na server**: `themeStore.setMode/setCustom/setFollow` a
  `language.setMode` pushují přes `api/account.js` (`pushAccountPrefs` →
  `POST /_ui/settings/page/accountBasic`). `setCustom` má debounce ~300 ms
  (color picker `oninput`); `language.setMode` await-uje POST před
  `location.reload()`. Selhání je tiché — lokál platí pro session.
- **Žádný kruhový import**: server push žije v `api/account.js`, ne
  v `accountPrefs` storu (ten importuje `theme`/`language`). `theme`/
  `language` stores importují jen `api/account.js`. **DS default jde
  opačným směrem** — `appInfo` po loadu volá `themeStore.setDsDefault()`,
  takže theme store neimportuje `appInfo`.
- **Cross-device flash**: na novém zařízení s čistou cache je první render
  default Shipard; po `accountPrefs.load()` + `appInfo.load()` se aplikuje
  efektivní vzhled a naplní cache (další reloady bez flashe) — akceptováno.

#### DS default + follow (Fáze 4)

- **DS default** přichází přes `appInfo` (`/_app/info` → `theme`) →
  `themeStore.setDsDefault({mode, custom} | null)`. Store ho drží v
  `dsDefault` a cachuje do `shpd_ds_theme(_tokens)`. Změna DS defaultu
  (uložená správcem) se u follow-uživatele projeví po jeho příštím loadu;
  `SettingsPage` po Uložit volá `appInfoStore.load()`, takže follow-admin
  vidí změnu hned.
- **`account.theme` follow tvar**: `{follow:true}` (sleduj DS default) nebo
  `{follow:false, mode, custom}` (override). Legacy `{mode, custom}` bez
  follow = override. Absence hodnoty = follow (nový uživatel).
- **Efektivní vzhled**: `effectiveConfig()` = `follow ? (dsDefault ??
  Shipard) : {mode, custom}`. `applyEffective()` je jediné místo, které
  píše `shpd_theme` (`'follow'` vs override mode) a synchronizuje cache.
- **Přepínač „Vlastní vzhled"** (`ThemeField`, `setFollow`): vypnuto =
  follow (výběr skrytý + poznámka + mini náhled DS defaultu), zapnuto =
  override. První zapnutí předvyplní override zděděnou DS hodnotou, pokud
  je override ještě „pristine" (Shipard default) — `overrideIsPristine()`.

Volba je dostupná na dvou místech, obě čtou/píší jednu pravdu ve storu:
`ThemePanel` a stránka **Základní** v account módu (`ThemeField`). DS
default edituje `DsThemeField` (Nastavení aplikace, ukládá přes Uložit).
Dropdown vzhledu v patce sidebaru **zanikl**.

### ThemePanel

`ThemePanel.svelte` — props `open`, `onClose`, `leftOffset`. Obsah je
sdílená komponenta **`ThemeSwatches`** (Nastavení): přepínač báze těla
(světlá/tmavá), **stránkovaný** grid preset swatchů (stránka 1 = plné
barvy, stránka 2 = gradienty; šipky po stranách bez wrap-aroundu,
klikatelné tečky pod gridem), opacity slider (0–100, step 5) a nativní
`<input type="color">` s `oninput` (live preview při tažení). Custom
color input je **solid-only** — při aktivním gradientu zobrazuje první
stop a interakce přepne na solid. Panel předává callbacky, které volají
`themeStore.setCustom()` — aplikace okamžitá, žádné tlačítko Uložit.
`ThemeSwatches` je **controlled** (dostane `custom` + callbacky, neimportuje
themeStore) — stejnou komponentu používá i `DsThemeField` (DS default).

- **Desktop**: fixed panel vedle sidebaru (`left` = `leftOffset`, CSS
  délka od aktivního shellu); zavírání ✕ / Esc / klik mimo (klik mimo = document
  listener v `$effect`, stejný vzor jako user menu; Esc přes zásobník
  vrstev).
- **Mobil** (`layoutStore.isMobile`): strukturní přepnutí — obsah se
  renderuje uvnitř `<Modal>` (fullscreen automaticky).

Panel renderuje **AppShell**, ne Sidebar — mobilní drawer má
`transform` (containing block pro `position: fixed`) a `.shpd-sidebar`
má `overflow: hidden`, panel/Modal uvnitř by se ořízl. Panel otevírá
**`ThemeField`** (Nastavení účtu → Základní) přes callback prop
`onOpenThemePanel` probublaný z AppShellu skrz `ContentArea` →
`SettingsPage`. Levý okraj panelu hlásí shell do AppShellu přes
`$bindable` prop `themePanelLeftOffset` (sidebar shell podle stavu
sidebaru — připnutý i vysunutý nastavená šířka, skrytý proužek). Otevření panelu deferujeme za aktuální klik
(`setTimeout 0`) — viz past s click bubbling v sekci *Konvence →
Dropdown / popover komponenty*.

### Implementační poznámka: `state_referenced_locally`

Při mountu modulu se v `theme.svelte.js` volá IIFE `applyInitial()`,
které čte lokální `const` (`initial`, `initialCustom`, `initialDsDefault`),
ne `$state` proměnné. Kdybychom četli přímo `mode`/`follow` (`$state`),
Svelte 5 by hlásilo varování `state_referenced_locally` — čtení `$state`
v top-level modulu zachycuje jen počáteční hodnotu, ne reaktivně. Tady je
to schválně (jednorázová aplikace při mountu); reaktivní updaty následují
přes `setMode/setCustom/setFollow/setDsDefault`. Stejný vzor v
`ThemeSwatches` — `presetPage` init čte prop `custom` přes `untrack()`
(jen počáteční stránka, dál řízeno uživatelem).

---

## 12. Internacionalizace (i18n)

> Vývojářský dashboard (`/_dev/`) má **vlastní** slovník a `t()`
> v `src/dev/i18n/` a volbu v `localStorage` `shpd_dev_language` — viz
> „Vývojářský dashboard“ výše; store aplikace se ho netýká.

Aplikace podporuje češtinu a angličtinu, výběr per-zařízení (volba se ukládá
do localStorage, ne na uživatele). Přihlášený uživatel přepíná v patce
sidebaru pod přepínačem vzhledu, nepřihlášený přímo na LoginScreen
v patce karty. Výběr má tři hodnoty: `cs`, `en`, `auto` (auto čte
`navigator.language`).

> **Pokrytí:** UI chrome komponent (sidebar, viewer, formuláře, browser,
> login, modaly) i server-driven labels (toolbar tlačítka, taby formulářů,
> taby detailu, titulky modulů) jsou lokalizované. Backend čte
> `Accept-Language` a vrací data ve zvoleném jazyce přes cfgItem
> mechanismus (viz níže *Pokrytí a co se nepřekládá v `t()`*). Validační
> chybové kódy mapuje frontend přes `i18n/errors.js` `translateError()`
> na lokalizovaný text, neznámé kódy fallback na server `message`.

### Soubory

| Soubor | Co dělá |
|---|---|
| `frontend/src/stores/language.svelte.js` | Store s `mode`, `current`, `setMode()`, helpery `t()` / `tn()`, ICU formatter cache |
| `frontend/src/i18n/cs.js`, `en.js` | Ploché slovníky s tečkovou notací klíčů |
| `frontend/src/i18n/index.js` | Barrel export — komponenty importují odsud |
| `frontend/index.html` | Inline `<script>` bootstrap — nastavuje `<html lang>` před prvním renderem |
| `frontend/src/api/client.js` | Posílá `Accept-Language: {language.current}` v každém requestu |
| `frontend/scripts/check-i18n.mjs` | Lint — detekuje chybějící klíče mezi cs a en (`npm run check:i18n`) |
| `frontend/src/components/layout/Sidebar.svelte` | UI přepínač v dropdownu patky (přihlášený uživatel) |
| `frontend/src/components/auth/LoginScreen.svelte` | Native `<select>` přepínač v patce login karty (nepřihlášený) |

### Režimy

- `'cs'` / `'en'` — force daný jazyk
- `'auto'` — vezme z `navigator.language` (první 2 znaky), pokud to není
  `cs` / `en`, fallback `en`

Default pro nové uživatele: `'auto'`.

### localStorage

Volba se persistuje pod klíčem `shpd_language`. Hodnoty: `'cs'`, `'en'`,
`'auto'`. **Stejný klíč čte i bootstrap script** v `index.html` — pokud
měníš klíč nebo detekci, musíš změnit obě místa.

### Anti-flash bootstrap

Před prvním renderem běží inline `<script>` v `index.html`, který nastaví
`document.documentElement.lang` na efektivní jazyk. Bez něj by `<html lang>`
zůstal s defaultem (`en`) až do hydratace JS, což by mátlo screen readery
a SEO crawlery, byť jen krátce.

### Reload po přepnutí

`language.setMode()` persistuje volbu do localStorage a okamžitě volá
`location.reload()`. Důvody:

- nulové riziko stale stavu (server-driven názvy v navigaci, viewer
  metadatech, stavech dokumentů)
- jednoduchost — nemusíme udržovat list všech kešovaných API odpovědí
- chování konzistentní s typickými enterprise systémy

Soft refetch lze přidat později, pokud reload bude vadit.

### `language` store API

```js
import { language, t, tn } from '../../i18n/index.js';

language.mode;             // 'cs' | 'en' | 'auto' — uživatelská volba
language.current;          // 'cs' | 'en' — efektivní jazyk po rozbalení 'auto'
language.setMode('cs');    // přepne, persistuje, reloadne stránku

t('common.cancel');        // → 'Zrušit' / 'Cancel'
t('viewer.empty', { table: 'Faktury' });
                           // → 'Tabulka Faktury je prázdná'
t('viewer.recordCount', { count: 3 });
                           // ICU plural: → '3 záznamy'
tn('viewer.recordCount', 3);  // shortcut když je `count` hlavní param
```

### Slovníky

Klíče jsou **ploché s tečkovou notací** (`'sidebar.language'`,
`'viewer.tab.active'`). Žádná hluboká struktura — usnadňuje to grep
a lint script.

Pojmenování klíčů je v **anglické konvenci** (`'common.cancel'`,
`'sidebar.language'`), aby ladilo se zbytkem kódu.

Pluralizace přes ICU MessageFormat:

```js
// v cs.js:
'viewer.recordCount': '{count, plural, one {# záznam} few {# záznamy} many {# záznamů} other {# záznamů}}',
// v en.js:
'viewer.recordCount': '{count, plural, one {# record} other {# records}}',
```

### Fallback chain

`t(klíč)` zkouší v tomto pořadí: aktuální jazyk → `en` → klíč samotný.
Když klíč chybí v obou slovnících, vrátí se holý klíč jako `'sidebar.foo'` —
viditelný signál pro vývojáře, žádný runtime exception. Při chybě formátu
ICU řetězce se warning loguje do konzole a vrací se taky klíč.

### Přidání klíče

1. Přidat řádek do `frontend/src/i18n/cs.js` a do `en.js` (oba!).
2. Spustit `npm run check:i18n` v `frontend/` — musí projít.
3. V komponentě: `import { t } from '../../i18n/index.js'`, použít `{t('můj.klíč')}`.

### `Accept-Language` header

`api/client.js` posílá `Accept-Language: {language.current}` v každém requestu.
Backend `public/index.php` čte hlavičku v `resolveLanguage()` (s fallbackem
`'en'`) a předává do `TableLoader`, `MetaController`, `NavigationController`,
`SettingsController`, `ViewerLoader`, kde `LocalizedFieldResolver` /
`ConfigLocalizer` vyberou správnou variantu z JSONC definic.

### Lint

`npm run check:i18n` zkontroluje, že `cs.js` a `en.js` mají stejnou sadu
klíčů. Vrací exit 1 a vypíše chybějící klíče, jinak 0. Není v CI, volá
se ručně před commitem.

### ICU MessageFormat runtime

Použitý balíček: [`intl-messageformat`](https://www.npmjs.com/package/intl-messageformat)
(repo `@formatjs/intl-messageformat`). Tenké runtime (~12 KB gzip),
vestavěná CLDR pravidla pro plural — funguje pro libovolný jazyk,
takže přidání třetího jazyka je jen otázka nového slovníku, ne rewrite
helperu.

Store si cachuje zkompilované `IntlMessageFormat` instance per
`lang::klíč`, takže opakované rendery stejného klíče nejsou drahé.

### Konvence klíčů

Pojmenování `oblast.komponenta.element` (max tři tečky):

- **oblast** — funkční doména: `viewer`, `form`, `login`, `sidebar`,
  `attachments`, `browser`, `app`, `tabbar`, `subtable`, `common`
- **komponenta / element** — co konkrétně se překládá: typicky `label`,
  `placeholder`, `title`, `empty`, `loading`, `failed`, `confirmDelete`

Pravidlo: **žádné pořadí slov přes konkatenaci**. Vždy přes ICU
placeholder — slovanské jazyky mají jiné pořadí než angličtina:

```js
// Špatně:
{t('viewer.tab.label')} ({count})

// Správně — v slovníku:
'viewer.tab.activeWithCount': '{tab} ({count, plural, one {# záznam} other {# záznamů}})'
// v komponentě:
{t('viewer.tab.activeWithCount', { tab: t('viewer.tab.active'), count })}
```

### Pokrytí a co se nepřekládá v `t()`

`t()` pokrývá UI chrome komponent: sidebar, viewer (taby, hledání,
modaly), formuláře (FormDialog, FormEditor, FormStateBar, AttachmentPanel,
FormSubTable), TableBrowser, app shell (Header, ContentArea, TabBar),
LoginScreen, Modal `aria-label`. Slovníky mají v této chvíli ~96 klíčů.

**Server-driven labels se nepřekládají v `t()`** — generuje je backend
a posílá v API odpovědi v aktuálním jazyce (`Accept-Language` header):

- toolbar tlačítka ve vieweru (`Add` / `Přidat`, `Open` / `Otevřít`) —
  `TableViewer::getToolbarActions()` čte z cfgItem
  `core.system.viewerDefaults.toolbarActions` (obě vrací vždy, výběr řádku
  je nemění — #213 D196). Module-specific override
  (např. mail `New message` / `Nová zpráva`) v `core.mail.viewerDefaults`.
- záložky editačních formulářů (`Contact` / `Kontakt`, `General` / `Obecné`)
  — `JsoncFormLoader` aplikuje `ConfigLocalizer::localize()` na `:cs`/`:en`
  varianty v `forms/{table}.jsonc`. `AutoFormBuilder` čte label syntetického
  General tabu z `core.system.formDefaults.generalTabLabel`.
- detail taby ve vieweru (`Overview` / `Přehled`, `Content` / `Obsah`,
  `Attachments` / `Přílohy`, …) — `TableViewer::detailTabLabel()` /
  `defaultOverviewLabel()` čte z `*.viewerDetailLabels.tabs.*` per-modul
  (`core.system`, `base.persons`, `base.registry`, `core.mail`,
  `core.alerts`, `core.chat`, `core.prints`, `core.units`,
  `economy.accounting`, `economy.accbal`, `economy.bank`,
  `economy.codebooks`, `economy.items`, `economy.exchangeRates`,
  `economy.vat`, `hosting.core`, `tasks.core`); texty detailu (prázdný stav tabu, nadpisy bloků
  Kontextu upozornění, přípona řádku u hlášení účtování) —
  `TableViewer::detailText()` ze sekce `texts` téhož katalogu (`{param}`
  z parametrů, #137 D30); úplnost cs + en všech sekcí hlídá
  `ViewerDetailLabelsCatalogTest`.
- popisky vlastností, štítky a texty řádků seznamu ve vieweru (#133
  D65–D67) — žádný literál jen v jednom jazyce: popisek shodný se sloupcem
  `TableViewer::columnLabel()` (`formLabel ?? name` z lokalizované definice
  tabulky, i z připojené tabulky třetím parametrem), ostatní z katalogu
  modulu (`detailText()` / `labelText()`), text společný třem a více
  modulům `TableViewer::sharedText()` / `yesNoText()` z
  `core.system.viewerDetailLabels` → `texts`. Prefix s hodnotou je celý
  vzor s parametrem (`"IČO: {value}"`), plurály se nepoužívají
  (`"před {n} d"`, `"Řádků: {count}"`). Zdroje viewerů hlídá
  `ViewerSourceTextsTest` — odmítne i dvojjazyčný zápis přímo v PHP
  (text ve větvi `$cs ? … : …` nebo pod klíčem `'cs'` / `'en'`);
  podmínka jazyka smí vybírat jen to, co text není (oddělovač čísla).
- názvy modulů, tabulek, sloupců — `ConfigLocalizer` /
  `LocalizedFieldResolver` z jsonc.

Tyto cfgItems žijí ve `compiled.<jazyk>.json` v adresáři DS (`config/configuration/`)
— generuje je `vendor/bin/shpd-ds ds-upgrade`. Pokud config není
zkompilovaný (čerstvá DS, chybí soubor), `TableViewer` / `AutoFormBuilder`
fallback na anglický řetězec.

### Mapování chybových kódů — `i18n/errors.js`

Server vrací při chybě `{code, message, details?}`. Helper
`translateError(error)` zkusí přeložit `error.code` přes klíč `error.<CODE>`
ve slovníku, jinak fallback na `error.message` (anglicky ze serveru),
v krajním případě `t('common.unknownError')`.

```js
import { translateError } from '../../i18n/errors.js';

if (!result?.success) {
  alert(translateError(result.error));
}
```

Pokrývané kódy v `cs.js` / `en.js`: `VALIDATION_ERROR`, `NOT_FOUND`,
`RECORD_NOT_FOUND`, `TABLE_NOT_FOUND`, `UNAUTHORIZED`, `FORBIDDEN`,
`BAD_REQUEST`, `METHOD_NOT_ALLOWED`, `INTERNAL_ERROR`, `UPLOAD_ERROR`,
`NETWORK_ERROR`. Méně časté kódy z pipeline analýzy pošty a podobně se
nemapují — fallback na server `message` stačí.

`details[].field` (id sloupce) zůstává v anglickém ID podle backendu;
field-level error display ve `FormEditor` zobrazí `details[].message`
přímo — mapování `field` na lokalizovaný název sloupce z
`TableDefinition` je future enhancement.

### Otevřené body

- Volba je per-zařízení; per-uživatel volba (sloupec `preferred_language`
  v `core_system_users`) je odložená — localStorage je dle rozhodnutí
  dostatečná, řeší se až bude potřeba (typicky pro multi-device UX).
- Inline labels v `renderDetail()` content (group titles
  `Identifikace`/`Předmět`/…, column labels v table content
  `Název`/`Funkce`/…) zůstávají v PHP hardcoded česky. Lokalizace přes
  `TableDefinition.column.name` (která je už lokalizovaná) by byla
  natural follow-up; mimo scope Fáze 1C.

### Dnešek a teď v zóně zdroje dat

Datum a čas ze serveru jsou místní čas zdroje dat bez posunu a zobrazují se
bez převodu (`utils/formatDate.js`). Co počítá prohlížeč sám — **výchozí
„dnes“ a „teď“** —, počítá v zóně zdroje dat, ne ve své (#179 D7,
[time-zone.md](time-zone.md) § 6): uživatel v jiné zóně by jinak po půlnoci
místního času zdroje dat předvyplnil včerejšek.

- `GET /_app/info` nese `timeZone` (jméno IANA), store ho drží jako
  `appInfoStore.timeZone`.
- `utils/dsClock.js` — čisté funkce `todayIn(zone, now = new Date())` →
  `YYYY-MM-DD` a `nowLocalIn(zone, now)` → `YYYY-MM-DDTHH:MM` (hodnoty
  `<input type="date">` / `datetime-local`). Bez zóny a s neznámou zónou
  platí zóna prohlížeče. Je to výpočet, ne zobrazení — proto smí
  `Intl.DateTimeFormat` (výjimka v `dateFormatUsage.test.mjs`).
  Pro hodiny, které tikají (#184 U7): `nowSecondsIn(zone, now)` →
  `HH:MM:SS`, `clockDrift(serverMs, sentMs, receivedMs)` → rozdíl hodin
  prohlížeče proti serveru s nejistotou (okamžik serveru patří středu
  dotazu) a `describeDrift()` → `inSync` / `ahead` / `behind` / `unknown`
  s celými vteřinami.
- Kdo je používá: výchozí období reportu a výchozí instance tvrzení DPH
  (`utils/reportPeriodDefaults.js` — `defaultPeriod(fiscalYears, today, …)`,
  `defaultVatPeriod(registrations, typ, today)`, dnešek dává
  `ReportsPage.svelte`) a výchozí hodnota `"now"` polí dialogu akce záznamu
  (`recordActionRequest.js` `initialValues(fields, now, zone)`).
- **Nové místo s výchozím dnešním datem nebo časem volá `todayIn()` /
  `nowLocalIn()`** s `appInfoStore.timeZone`, ne `new Date().toISOString()`
  (den v UTC) ani `getFullYear()` / `getMonth()` (den prohlížeče).
- `new Date()` zůstává tam, kde jde o rozdíl okamžiků (stáří záznamu,
  dočasná id), o datum sběru ze serveru, o nativní most a ve vývojářském
  dashboardu, který běží mimo zdroj dat.

---

## 13. PWA — instalovatelná aplikace

Aplikace jde nainstalovat do telefonu i na desktop jako PWA
(`tasks/pwa-v1.md`, issue #52). V1 je **manifest-only**: žádný service
worker, žádná offline cache, žádná invalidace po deployi. Od ~2023 stačí
Chromu/Edgi pro instalační prompt manifest + HTTPS; Safari umí „Přidat na
plochu" vždy. Service worker přijde až s push notifikacemi (vlastní issue).

### Manifest

Jméno a ikona jsou per-DS, proto manifest **generuje PHP**, ne statický
soubor: `GET /api/v1/_app/manifest` (`AppController::manifest()`, veřejný —
`AuthMiddleware::isExempt()`, prohlížeč ho fetchuje bez tokenu).

- `name`/`short_name` — `app.name`/`app.shortName` s fallbacky jako
  `/_app/info` (sdílený helper `resolveNames()`).
- `id`/`start_url`/`scope` — `/app/` v prod, `/{ds-id}/app/` v dev. Režim
  rozhoduje `ResolvedDataSource::isPathAddressed()` (předává `dispatchApp()`),
  žádné vlastní parsování URL.
- `icons` — **absolutní cesty** s týmž prefixem; relativní by se resolvovaly
  proti URL manifestu (`/api/v1/…`), ne proti `scope`.
- `display: standalone`, `lang` z `defaultLanguage` DS, `theme_color`/
  `background_color` = literály `--shpd-color-primary`/`--shpd-color-bg`
  z `variables.css` (ne runtime derivace).
- `Content-Type: application/manifest+json`, `Cache-Control: public,
  max-age=3600`. `Response::send()` respektuje explicitní Content-Type
  z `withHeader()` — do té doby ho JSON default přepisoval.

### Linky v `index.html`

`frontend/index.html` (ne `public/app/index.html` — to je build artefakt
mimo git) má za bootstrap scripty:

```html
<link rel="manifest" href="../api/v1/_app/manifest" />
<link rel="apple-touch-icon" href="icons/apple-touch-icon.png" />
<meta name="theme-color" content="#005089" />
```

Href jsou **relativní záměrně**: dokument žije vždy přesně na `/app/`
resp. `/{ds-id}/app/` (SPA bez URL routingu), takže míří správně v obou
režimech bez změny nginx. Kdyby někdy přibyl URL routing s hlubšími
cestami, je potřeba `<base>` nebo absolutizace. Vite tyto href nechává
být (neresolvují se na soubor v `frontend/`, ENOENT se polyká).
`theme-color` je statická — přebarvování podle DS vzhledu je mimo scope.

### Ikony

Statická defaultní sada v `frontend/public/icons/` (Vite `publicDir` →
`public/app/icons/`): `icon-192.png`, `icon-512.png` (`purpose: any`,
zaoblené rohy), `icon-maskable-192.png`, `icon-maskable-512.png` (motiv
v 80 % safe zone, pozadí do krajů), `apple-touch-icon.png` 180×180 bez
průhlednosti. Písmeno „S" na Shipard primary, vygenerováno jednorázově
(SVG → `rsvg-convert`). Výměna za skutečné logo = přepsání PNG, žádná
změna kódu.

### Follow-upy (mimo V1)

- per-DS instalační ikony z branding slotu `icon`,
- push notifikace + service worker,
- hosting PWA — PWA je vázaná na origin, DS appky na jiných doménách do
  hosting PWA zabalit nejde (otevřený bod v #52).

---

## 13.5 Nativní most

Webová aplikace mluví s nativní aplikací Shipardu (macOS, iPadOS a iOS,
repo `shipard-app`) přes `window.shipardNative`. Kontrakt — metody, události,
capabilities, chybové kódy — je v [`native-bridge.md`](native-bridge.md);
tady je webová strana (`tasks/native-frontend-bridge.md`, #177 D6, D10,
D21, D29). Vše v `frontend/src/native/` je čisté JS bez `t()` aplikace
a bez `api/client.js` — používá to i vývojářský dashboard (stránka Most)
a testy běží v Node (`tests/Unit/native/`).

### Obálka (`native/bridge.js`)

| Funkce | Co dělá |
|---|---|
| `isNativeAvailable()` | je na stránce most — `typeof window.shipardNative?.call === 'function'`; most se zjišťuje přítomností objektu, ne podle prohlížeče |
| `isNativeMock()` | most je simulace (`__mock`) |
| `nativeCall(method, params)` | volání metody; odmítnutí je **vždy** `NativeBridgeError` (`code`, `message`, `details`) |
| `nativeInfo({refresh})` | `info` s pamětí — souběžná volání sdílejí jeden dotaz, `refresh: true` po `device.sync` |
| `hasCapability(name)` | nad posledním `info`; před prvním `nativeInfo()` `false` |
| `onNativeEvent(name, handler)` | posluchač `shipard:<name>` na `window`, handler dostane `event.detail`; vrací odhlášení |

Dva kódy chyb patří jen frontendu, ne kontraktu: `NOT_AVAILABLE` (most na
stránce není) a `INVALID_RESPONSE` (odmítnutí bez kódu nebo výsledek, který
není objekt). Obrazovka se řídí **capabilities**, ne platformou ani verzí
aplikace.

**Store** `stores/native.svelte.js` — `available`, `mock`, `info`,
`capabilities`, `has(capability)`, `load({refresh})`. `main.js` ho načte
při startu **bez čekání**; start aplikace na mostu nestojí.

### Odběr čteček (`native/scanRouter.js`)

Která obrazovka dostane událost čtečky, rozhoduje webová aplikace (#177 D6).
Odběratelé tvoří **zásobník** (U15): `onScan(handler)` přihlásí odběratele
navrch a vrátí odhlášení; událost dostane poslední přihlášený (obrazovka
navrchu), po jeho odhlášení zase předchozí, bez odběratele se zahodí.
Jeden posluchač `shipard:scan` pro celou aplikaci; `subscriberCount()`
a `onSubscriberCountChange()` pro panel simulace a testy. Obrazovka se
přihlásí při otevření a odhlásí při zavření (`$effect` s úklidem).

První odběratel je prodejní obrazovka kasy (→ Miniaplikace Kasa). Čtečku
v režimu klávesnice most nevidí — událost neposílá a obrazovka ji čte
z kláves sama.

### Validátory kontraktu (`native/contract.js`)

Seznamy `CAPABILITIES`, `METHODS`, `ERROR_CODES`, `PLATFORMS`, `MODES`
(a výčty periferií, limity `print.submit`) a čisté funkce `validateInfo`,
`validatePeripheral`, `validatePeripheralList`, `validateError`,
`validateHostingDataSourcesParams` → seznam nálezů `{path, message}`.
Používá je simulace (sama sebe kontroluje v testech) a stránka Most.
Neznámá capability a neznámý `transport` nález nejsou (kontrakt §2.4),
ostatní výčty se hlásí.

`validateHostingDataSourcesParams(params)` hlídá tvar seznamu zdrojů dat
(kontrakt §3.10): `items` pole do `HOSTING_MAX_DATA_SOURCES` (1000),
položka s `dsId` ve tvaru ID zdroje dat, neprázdným `name` a `role`,
adresou `https` (`isHttpsUrl`) a `stats` `null` nebo objekt s počty
(celé číslo nebo `null`). Pole navíc a neznámá role nález nejsou.

### Seznam zdrojů dat z hostingu (`native/hostingList.js`)

Nativní aplikace drží seznam zdrojů dat sama a položky z hostingu jí
předává **portál hostingu mostem** — metoda `hosting.dataSources`,
capability `hosting` (kontrakt §3.10, #177 D53, U59–U61). Server se kvůli
tomu nemění, portál posílá, co dostal z `my-datasources`.

| Funkce | Co dělá |
|---|---|
| `toBridgeItems(items)` | čistý převod položek `my-datasources`: jen stav `active`, který se neodpojuje (`leaving`), a jen s adresou `https`; `ds_id` → `dsId`, `url_app` → `url`, `stats` beze změny (i s `collected_at`) |
| `publishHostingList(items)` | pošle převedený seznam; volá `PortalContent.svelte` po každém úspěšném načtení, i při pollingu |
| `clearHostingList({timeoutMs})` | pošle prázdný seznam; volá `logout()` v `api/auth.js` souběžně s odhlášením na serveru a čeká na most nejvýš 1 s |

- Obě funkce volají most **jen s capability `hosting`** (`nativeInfo()`
  má paměť) a **nikdy nezamítnou**: chyba mostu se spolkne a vrátí se
  `false`. Seznam je doplněk aplikace — portál i odhlášení fungují dál.
- Seznam je **snímek**: posílá se celý a stejné seznamy po sobě web
  neodfiltrovává, to dělá aplikace.
- Odhlášení posílá prázdný seznam **z každého zdroje dat**; aplikace
  volání odjinud než z přidaného hostingu odmítne `NOT_SUPPORTED`.
- Položka s adresou mimo `https` (vývojový hosting na `http`) se vyřadí
  sama, jinak by aplikace odmítla celý seznam.
- Místní úprava seznamu v portálu (odpojení, nový požadavek) se neposílá —
  pošle ji nejbližší načtení ze serveru.

### Přihlášení přes poskytovatele (`native/externalAuth.js`)

Poskytovatelé identity přihlášení ve vloženém WebView odmítají a navigace
na cizí origin by v aplikaci skončila v Safari. Přihlášení přes
poskytovatele proto v aplikaci otevírá metoda mostu `auth.external`
v systémovém přihlašovacím okně (kontrakt §3.9, #177 U79–U83; server
`docs/auth.md` → Přihlášení v nativní aplikaci).

| Funkce | Co dělá |
|---|---|
| `usesExternalAuth(providerId)` | jde poskytovatel mostem? Most na stránce, capability `auth.external` a poskytovatel není Shipard ID (`HOSTING_PROVIDER_ID`); selhání `info` = ne |
| `createVerifier()` / `challengeOf(verifier)` | 32 náhodných bajtů v base64url (43 znaků) a jejich výzva PKCE S256 přes WebCrypto |
| `parseCallbackUrl(callbackUrl)` | rozbor návratové adresy: `{kind: 'handoff', code, opAuthTxn, miniAppId}`, `{kind: 'error', error}`, nebo `null` — cizí schéma, jiná cesta než `shipard://auth`, chybějící kód i parametry pozvánky |
| `signInExternally({startUrl, exchange})` | výzva → `auth.external` → rozbor → výměna kódu s verifierem; **nikdy nezamítne** |
| `startProviderSignIn({providerId, startUrl, origin, navigate, exchange})` | vstup pro přihlašovací obrazovku: bez mostu naviguje (`navigated`), jinak výsledek `signInExternally` |

- Výsledek je `status`: `navigated`, `signedIn` (s odpovědí výměny
  a návratovými parametry), `cancelled` (uživatel okno zavřel — nic se
  neukazuje), `error` (kód chyby přihlášení pro `login.error.<kód>`)
  a `failed` (chyba mostu nebo adresa mimo kontrakt — obecná hláška).
- **Shipard ID přes most nejde**: vede na portál hostingu, který je
  v aplikaci povolený origin, a navigace ve WebView sdílí jeho relaci.
  Poskytovatelé na portálu (Google při přihlášení do zdroje dat přes
  Shipard ID) mostem jdou — návrat pak nese `op_auth`.
- Adresa pro most je **absolutní na originu stránky** (`origin` + adresa
  startu); verifier v ní není, jen jeho výzva. Verifier žije jen v paměti
  stránky po dobu volání.
- Návratovou adresu čtou stejné funkce jako adresu stránky v prohlížeči
  (`parseOidcRedirect`, `parseSignInReturn` z `api/oidc.js`). Kam po
  přihlášení, říká čistá `signInReturnPath()` v `utils/miniAppRoute.js`
  (`signInReturnUrl()` v `miniApps/route.js`): hlavní aplikace s
  `?op_auth=<txn>`, adresa miniaplikace, nebo hlavní aplikace.
- Modul nezná `api/config.js` ani `t()` — adresu startu, výměnu kódu
  a navigaci dostává od `LoginScreen.svelte`. Rozbor adresy používá
  i stránka Most.
- **Simulace metodu nenabízí** a capability nehlásí: okno prohlížeče se na
  `shipard://` nevrátí, přihlášení v ní jde navigací jako v prohlížeči.
  Stránka Most má kartu, kde jde rozbor `callbackUrl` vyzkoušet ručně;
  celý průběh ověří až aplikace (task 7b v `shipard-app`).
- Připojení účtu z pozvánky (`link-start`) přes most nejde — pozvánka se
  otevírá v prohlížeči.

### Vyhrazené klávesové zkratky

Nativní aplikace si bere několik zkratek s ⌘ (kontrakt §2.7, #177 U64):
⌘O, ⌘1–⌘9, ⌘N, ⌘W, ⌘, ⌘Q, ⌘R, ⌘[ a ⌘], ⌘+, ⌘− a ⌘0. Webová aplikace
tyto klávesy **nepoužívá s `metaKey` ani s `ctrlKey`**; kombinace s ⌥
vyhrazená není (nadpisy v editoru formátovaného textu). Seznam je
`NATIVE_RESERVED_SHORTCUTS` v `native/contract.js` (hodnoty `event.key`)
a `contract.test.mjs` hlídá, že mezi nimi není klávesa palety příkazů
ani klávesa sidebaru (`PALETTE_SHORTCUT_KEY`, `SIDEBAR_SHORTCUT_KEY`
z `utils/shellShortcuts.js`) — ⌘K / Ctrl+K a ⌘B / Ctrl+B patří webové
aplikaci a aplikace je nepoužije.

### Náhled ESC/POS (`native/escpos/`)

`decodeEscPos(bytes, {codePage, columns, columnsSmall})` → `{lines: [{text,
align, bold, size, font}], marks: [{at, kind, data}]}` — čistá funkce nad
pevnou podmnožinou příkazů (kontrakt §9a): inicializace, odřádkování, posun,
zarovnání, tučně, režim tisku `ESC !` (malé písmo, tučně, dvojitá velikost —
vše najednou jako tiskárna), velikost, kódová stránka, `FS .`, ořez, QR,
šuplík. Malé písmo (`font: 'small'`) se láme podle `columnsSmall`; bez volby
`defaultColumnsSmall(columns)` — o čtvrtinu užší (48 → 64, 42 → 56,
32 → 42). Neznámý příkaz je značka `unknown` s hex bajty, náhled nespadne. Kódové stránky `codePages.js`:
CP852 vlastní tabulkou (prohlížeče ji neumí), Windows-1250 přes
`TextDecoder`; čísla pro `ESC t` 18 a 45. Meze: řádek nese styl svého
prvního znaku, přesně plný řádek se láme až dalším znakem.
`buildTestReceipt({codePage, columns, at})` složí zkušební účtenku
(diakritika, čára na šířku, datum a čas, QR, ořez).
`components/native/ReceiptPreview.svelte` kreslí výsledek jako proužek
účtenky jen z tokenů (props `columns`, `columnsSmall` — malé písmo se
zmenší tak, aby se `columnsSmall` znaků vešlo na šířku papíru); texty značek
dostává v `labels`, sám nic neimportuje.
**`EscPosRenderer` na serveru (`docs/prints.md` §13) musí zůstat v téhle
podmnožině, nebo náhled rozšířit i s testem** `escposPreview.test.mjs`.
Hlídají to **společné vzory** `tests/Fixtures/EscPos/` (#177 U33):
`escposFixtures.test.mjs` dekóduje bajty, které složil server, a porovná je
s náhledem, který server vyrobil ze sazby — žádná značka `unknown`.
Profil simulace (`MOCK_PRINTER_PROFILES`) i šířky v testu vzorů musí sedět
na katalog `modules/core/prints/config/printerProfiles.jsonc` (testy to
čtou ze zdroje). Stránka Most má kartu **Náhled ESC/POS**: šířky papíru
pro náhled a zkušební tisk a náhled souboru s bajty z `shpd-ds print-run
--format=escpos` nebo `print-escpos-test`.

### Tisk přes most (`native/printJobs.js`)

Tisk na účtenkovou tiskárnu (#177 U40, U41; server a kontrakt
[prints.md](prints.md) kap. 14, [native-bridge.md](native-bridge.md) §5).
Celý postup jsou čisté funkce se vstřikovanými závislostmi (klient API,
most) — testy `tests/Unit/native/printJobs.test.mjs`; vazbu na skutečného
klienta a most drží `api/printJobs.js`.

| Funkce | Co dělá |
|---|---|
| `submitPrintJob({kind, printId, recordId, role})` | `nativeInfo()` → `POST /_print-jobs` s `deviceId` → `print.submit` → `POST …/result` |
| `retryPrintJob(jobId)` | `GET /_print-jobs/{jobId}` → `print.submit` s `reprint: true` → výsledek |
| `retryFailedPrintJob(failure)` | Zkusit znovu: úloha existuje → `retryPrintJob`, nevznikla → nový `submitPrintJob` téhož požadavku |
| `isRetryable(stage, code)` | jen chyby mostu a tiskárny (`PERIPHERAL_UNAVAILABLE`, `PRINTER_ERROR`, `TIMEOUT`, `NETWORK_ERROR`), ve fázi `server` jen `NETWORK_ERROR` |
| `canPrintPos({available, info, apiBase})` | most nabízí `print.escpos` a zařízení je registrované v tomto zdroji dat |
| `visibleDetailActions(actions, {posPrint})` | akce detailu bez `printPos`, když stránka tisknout nesmí |
| `printJobErrorKey(failure)`, `printJobSuccessKey(kind)`, `printJobFailureTitleKey(failure)` | klíče textů `native.print.*` |

- **Výsledek** je `{ok: true, jobId, warnings}`, nebo `{ok: false, jobId,
  stage, code, message, details, retryable, request}`. `stage` říká, kde
  se tisk zastavil: `server` (úloha nevznikla), `bridge` (most nebo
  tiskárna data nepřevzaly — chyba se zapíše k úloze), `report` (data
  tiskárně odešla, nezapsal se výsledek — úloha zůstane neověřená a **tisk
  se neopakuje**).
- **Akce `printPos`** v detailu záznamu: server ji posílá vždy,
  `ViewerDetail.svelte` ji ukáže jen s `canPrintPos` — filtr je tam,
  protože detail kreslí víc hostitelů. `Viewer.svelte::handleDetailAction`
  ji má mezi pevnými id (posílá ji generický háček jádra jako `print`
  a `send`, ne modul): po dobu volání je tlačítko zablokované, úspěch je
  toast (`noticeStore`), neúspěch dialog.
- **`components/native/PrintJobErrorDialog.svelte`** — důvod slovy podle
  kódu, technický kód drobně pod ním, **Zkusit znovu** jen u `retryable`.
  Opakování dělá dialog sám (`bind:failure`); po dalším neúspěchu ukáže
  novou chybu, po úspěchu zavolá `onSuccess` a zavře se.
- Kód chyby mostu jde do výsledku na server beze změny; kód, který server
  nepřijme (jiný tvar než velká písmena), se hlásí jako `INTERNAL_ERROR`.

### Simulace mostu (`native/mock/`)

Aby šla webová strana vyvíjet bez aplikace i bez tiskárny (#177 D29,
U11–U12; co simulace umí a co ne, je v kontraktu §9a):

- **Zapnutí:** příznak `shpd_native_mock = "1"` v `localStorage` — nastavuje
  ho přepínač na stránce Most ve vývojářském dashboardu (`/_dev/bridge`;
  ve vývoji sdílí origin s aplikací). Vypíná se tamtéž nebo tlačítkem
  **Vypnout simulaci** v panelu.
- **Spuštění:** `main.js` před `mount` — když most chybí a příznak je `"1"`,
  `await import('./native/mock/install.js')` a `install({apiBase, storage,
  fetch, crypto, target})`. Skutečný most má vždy přednost. Kód simulace
  i panel jsou **samostatné chunky** (`install-*.js`, `NativeMockPanel-*.js`)
  — bez příznaku se nestahují; v hlavním chunku jsou jen texty
  `native.mock.*`.
- **Prostředí jde parametrem** (adresa API, úložiště, `fetch`, `crypto`,
  cíl událostí): simulace i podpis zařízení běží v Node bez prohlížeče.
- **Identita zařízení** (`deviceKey.js`) je pro každý zdroj dat zvlášť
  (D33): klíč `shpd_native_mock_device:<adresa API>` drží `deviceId` a pár
  ECDSA P-256 jako JWK — jen pro vývoj. Podpis WebCrypto (r‖s) se převádí
  na DER, veřejný klíč je SPKI. **WebCrypto je jen v zabezpečeném kontextu**
  (https, `localhost`, `127.0.0.1`): na `http://<privátní adresa>` simulace
  capability `device` nenabízí a panel to říká; tisk, periferie a čtečka
  fungují dál. Plnou simulaci dává https vstup vývojového serveru (#183,
  `docs/dev/linux-install.md` oddíl 6) — stránka Most v dashboardu na něj
  na http odkáže.
- **Stav** (`state.js`, klíč `shpd_native_mock_state`): režim pro každý
  zdroj dat, capabilities, stav periferií. Náhledy tisku (posledních 20)
  a paměť posledních 100 `jobId` jsou jen v paměti stránky. Stav nese
  `version`: uložené capabilities nahrazují výchozí, takže capability
  přidanou později (`hosting`, verze 2) dostane starší stav při načtení
  (`CAPABILITIES_SINCE`); vypnutí v panelu uloží aktuální verzi a platí.
- **Seznam zdrojů dat** (#177 U65): `hosting.dataSources` simulace přijme
  **z jakékoli stránky** (hosting nerozlišuje), tvar kontroluje
  validátorem (`INVALID_PARAMS` s `details.findings`) a poslední seznam
  `{at, dataSource, items}` uloží pod vlastní klíč
  `shpd_native_mock_hosting_list` (`loadHostingList` / `saveHostingList`).
  V `localStorage` je proto, že ho čte stránka Most v dashboardu, kde
  simulace neběží.
- **Periferie** jsou pevné: tiskárna `mock-receipt` (80 mm), čtečka
  `mock-scanner` a druhá tiskárna `mock-receipt-58` (58 mm, #177 U43) — na
  dvou tiskárnách jde proklikat jedinečnost role Účtenky. Tiskárna ve
  stavu `error` vrací `PRINTER_ERROR` s `details.paperOut`, ve stavu
  `offline` `PERIPHERAL_UNAVAILABLE`.
- **Profily pro náhled** (`previewProfile`): registrovaná simulace si při
  synchronizaci stáhne katalog podepsaným `GET /_devices/printer-profiles`
  (`profilesFromCatalog`) a šířky i kódovou stránku bere z něj; po novém
  načtení stránky ho panel vyžádá znovu (`controls.ensureProfiles()`).
  Vestavěné `MOCK_PRINTER_PROFILES` platí jen do registrace a při selhání
  stažení — musí sedět na `printerProfiles.jsonc` (hlídá `mock.test.mjs`).
- **Panel** `components/native/NativeMockPanel.svelte` kreslí `App`, jen
  když je most `__mock` — trvalý pruh „Simulace nativní aplikace“ vpravo
  dole (i na přihlášení) a sbalitelný panel: zdroj dat, režim, capabilities,
  stav periferií (přepnutí vyšle `shipard:peripheral`), čtečka (pole + druh
  + Enter vyšle `shipard:scan`; vedle počet odběratelů), **Zkušební
  účtenka** přes `print.submit` na vybranou tiskárnu, řádek o tom, odkud
  jsou profily náhledu, řádek o posledním seznamu zdrojů dat z hostingu,
  náhledy tisku se stažením bajtů. Leží nad
  dialogy (`z-index` 1100), aby šla čtečka poslat i do otevřeného dialogu;
  není vrstva zásobníku, Esc ho nezavírá. Texty `native.mock.*`.

### Panel Toto zařízení (`components/devices/`)

Nastavení → Zařízení → **Toto zařízení** (`panelId` `thisDevice`, modul
`core.devices`, #177 D13): registrace zařízení, na kterém se uživatel dívá,
a jeho stav. Co panel ukazuje a jak registruje, jsou čisté funkce
v `thisDeviceState.js` (testy `tests/Unit/devices/`); `ThisDevicePanel.svelte`
je jen kreslí.

| Stav (`panelState`) | Kdy | Co panel ukáže |
|---|---|---|
| `noBridge` | stránka nemá most | registrovat jde jen z nativní aplikace (nebo ze simulace) |
| `otherDataSource` | `info.dataSource` ≠ `location.origin + API_BASE_URL` | chyba — most patří jinému zdroji dat (D33) |
| `cannotSign` | neregistrováno a chybí capability `device` | simulace mimo zabezpečený kontext nemá klíč |
| `register` / `needsAdmin` | neregistrováno, administrátor / ostatní | formulář (název, režim) / kdo registruje |
| `registered` | `info.mode` `personal` nebo `shared` | údaje, **Synchronizovat**, administrátorovi periferie s rolemi a **Otevřít záznam zařízení**; s capability `print.escpos` **Zkušební tisk** a **Otevřít šuplík** |

- **Registrace** (`registerDevice`, kontrakt §7.3): `POST /_devices/challenge`
  (účel `register`) → `device.register` → `POST /_devices/register` →
  `device.sync` → `nativeStore.load({refresh: true})`. Formulář je vyplněný
  předem — výzva platí 60 s. Chyba synchronizace registraci neruší.
- **Zneplatnění:** `device.sync` skončí `DEVICE_REVOKED`, aplikace identitu
  zahodila a `info` je zpět v `unregistered` — panel ukáže hlášku a formulář
  nové registrace.
- **Zkušební tisk a Otevřít šuplík** (#177 U41) jsou tiskové úlohy druhu
  `test` a `drawer` — stejná cesta a stejný dialog chyby jako tisk záznamu
  (viz Tisk přes most).
- **Data registrovaného zařízení** most nevrací. Administrátor je čte
  generickým seznamem nad tabulkami modulu (`deviceRecordPath`,
  `peripheralsPath`; tabulky jsou `adminOnly`), ostatní vidí jen údaje
  z mostu (#177 U26).
- **Chyby mostu mají vlastní slovník** `devices.bridgeError.<kód>`
  (`bridgeErrorKey`) — `INTERNAL_ERROR` a `NETWORK_ERROR` sdílejí jméno
  s REST chybami, ale znamenají chybu aplikace. Chyby serveru jdou přes
  `translateError` (`error.DEVICE_*`, `error.CHALLENGE_INVALID`, …).
- **Štítek „toto zařízení“ v seznamu zařízení:** server neví, ze kterého
  zařízení se uživatel dívá, proto span řádku nese značku `nativeDevice`
  a `spansForDevice()` (`components/viewer/viewerSpans.js`, volá
  `ViewerRow`) ho nechá jen na zařízení, jehož `deviceId` hlásí most.

### Pole bez automatických oprav

WebKit na Macu i iPadu (Safari i WKWebView) přepisuje v textových polích
kódy, čísla dokladů a jména a zvětšuje první písmeno. Proto (#177 D10,
U14): **každý textový `<input>` nese `autocorrect="off"`,
`autocapitalize="off"` a `spellcheck="false"`** — sdílené `Input`,
`LookupInput`, `ComboInput`, `NumberInput`, `DateInput` i raw pole
(přihlášení, paleta příkazů, hledání a filtry vieweru), v aplikaci
i ve vývojářském dashboardu. Víceřádkový `TextArea` (volný text) opravy
ponechává. Podle druhu sloupce (kód × jméno) se nerozlišuje — jednořádkové
pole v účetní aplikaci nese skoro vždy údaj, ne větu.

Hlídá to `tests/Unit/inputAutocorrectUsage.test.mjs` nad všemi `.svelte`
soubory: každý `<input>`, který není `type` checkbox / radio / file / color
/ range / hidden / password (dynamický `type={…}` se bere jako textový), má
všechny tři atributy. Výjimka jen komentářem těsně před značkou:

```svelte
<!-- autocorrect-ok: otázka asistentovi je věta, ne údaj -->
<input type="text" … />
```

Dnes dvě: pole otázky asistentovi na dashboardu (`ChatLauncher`) a
`OptionRow` (typ je vždy radio nebo checkbox). Výjimku u pole, které ji
nepotřebuje, test odmítne.

---

## 14. Budoucí rozšíření

- **Filtrování v prohlížeči** — toolbar s filtry podle typu sloupce
- **Mazání záznamů** — tlačítko v řádku nebo hromadně
- **Inline editace** — editace přímo v tabulce
- **Enum hodnoty** — Select s options z konfigurační položky (cfgItem)
- **Navigace s filtry** — položky sidebar s předdefinovaným filtrem (Faktury vydané = doc_type:INV)
- **Výběr sloupců** — uživatel si vybere které sloupce vidí
- **Export** — CSV/Excel export z prohlížeče
- **Oprávnění** — skrývání položek navigace podle uživatelských práv
- **Editační formuláře pro doc states** — stavová tlačítka, zamčení readOnly formuláře, badge stavu v hlavičce (Fáze 4 stavů dokumentů)
