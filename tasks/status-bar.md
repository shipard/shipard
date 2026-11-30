# Stavový řádek místo pruhů nad obsahem (#128 D1–D9)

**Stav:** částečně — kód, testy a dokumentace hotové 2026-11-30 (3 commity, odchylky v Implementačních poznámkách); zbývá průchod v prohlížeči s přihlášením (zdroj `realCopy`, video s pojistkou pošty) a `ds-upgrade` zdrojů dat

> Task pro Claude Code (3 commity). Design: issue #128, komentář
> „Rozhodnutí — stavový řádek místo pruhů“. Nahrazuje pruhy z #56 (jen ke
> čtení), #115 D11 (cron vypnutý), #126 D12 (kopie reálných dat) a #95 D7
> (pojistka pošty), vzhled pruhu z #133 D41 (`PageBanner`). Prvním
> zákazníkem bodu rozšíření je štítek převodu z #185 (D36, D42) —
> samostatný task po tomto.

## Kontext

- **Pruhy dnes:** `frontend/src/components/layout/ContentArea.svelte`
  kreslí v kontejneru `.shpd-content__banners` nad rolovací oblastí
  `ReadOnlyBanner`, `RealCopyBanner`, `CronOffBanner` a u položek odchozí
  pošty `MailSafetyNotice banner` (`utils/mailSafety.js`
  → `isOutboundMailItem`). Všechny kreslí `ui/PageBanner.svelte`, pod
  sebou a celou větou.
- **Údaje:** veřejné `GET /_app/info` (`dsState`, `cronEnabled`,
  `realCopy`, `mailSafety.mode`) → `stores/appInfo.svelte.js`. Načítá se
  při startu a po uložení stránky Aplikace, za běhu ne. `realCopy` počítá
  `dispatchApp` v `public/index.php` (server v režimu `development`
  a třída dat není `free`), režim pojistky dává
  `MailSafetyConfig::forServer($serverConfig)`.
- **Wild shell:** na AI záložce je `ContentArea` skrytý (`display: none`),
  takže pruhy zmizí s ním.
- **Shelly** (`SidebarShell`, `ClassicShell`, `WildShell`) mají každý
  `height: 100vh; height: 100dvh`. `AppShell` kreslí aktivní shell
  a globální vrstvy (`ThemePanel`, `CommandPalette`, `GlobalToast`,
  `ChatPanel`). Módy Nastavení a Účet i telefon jedou vždy
  v `SidebarShell`.
- **Fixní vrstvy u spodního okraje:** `ChatPanel` (`top: 0; bottom: 0`),
  `GlobalToast` (`bottom: var(--shpd-space-lg)`).
- **Vzor pollingu:** badge sekcí — `GET /_ui/section-badges`
  (`DashboardController::sectionBadges`), `stores/sectionBadges.svelte.js`:
  60 s, při focusu okna, skrytá karta se neobnovuje, chyba ponechá
  poslední stav; start a stop v `AppShell`.
- **Vzor bodu rozšíření:** `overviewBlocks` (`docs/modules.md` § Pole
  `overviewBlocks`) — registrace v `module.jsonc`, `ConfigCompiler` složí
  cfgItem (duplicitní id = chyba kompilace), registry staví instance
  bezparametrickým konstruktorem (neexistující třída nebo třída bez
  rozhraní = log a přeskočit — zdroj dat před `ds-upgrade` nesmí dávat
  500), sběr s izolací per blok (`OverviewCollector`), texty z katalogu
  modulu přes `FeedTexts` (`config/overviewTexts.jsonc`, test
  `OverviewTextsCatalogTest`).
- **Read-only:** `src/Api/ReadOnlyPolicy.php` je fail-closed per
  (controller, akce). Nový endpoint bez záznamu by ve zdroji dat jen ke
  čtení vracel 403 — a štítek „Jen ke čtení“ by se nikdy neukázal.
- **Toast:** `noticeStore.show(message, {level})`, úrovně `success`
  / `info` / `warning`. 403 `DS_READ_ONLY` zachytává `api/client.js`.
- **Akce karet feedu** (`docs/alerts.md` §9): navigační druhy
  `open_viewer`, `open_panel`, `open_report` jsou jen volání
  `navigationStore` (`dashboard/Dashboard.svelte`,
  `chat/SectionCards.svelte` → `handleCardAction`).
- **Ikony podle jména:** `iconMap` / `resolveIcon` ve
  `frontend/src/icons.js`.
- **Most** (`docs/native-bridge.md` §3.5, §4): periferie `ready`
  / `offline` / `error`, událost `shipard:peripheral`. Štítek tiskárny
  přijde s tiskem v aplikaci; tady jen API, na které se napojí.

## Rozhodnutí (#128)

- **D1** — Stavový řádek místo pruhů: jeden řádek (cca 1,5 rem),
  neutrální podklad, štítky = ikona + krátký text. Vysvětlení a akce
  v bublině (`Popover`) po kliknutí, dosažitelné klávesnicí.
  `PageBanner` zaniká.
- **D2** — Celá šířka okna, kreslí ho `AppShell` pod shellem — jeden pro
  všechny shelly i módy Nastavení a Účet. Shelly přejdou z `100dvh` na
  flex.
- **D3** — Do řádku patří stav prostředí a zdroje dat, stavy z modulů,
  úlohy na pozadí a toto zařízení. Nepatří věci k vyřízení (badge sekcí,
  Přehled), potvrzení akcí (toast) ani stav jednoho záznamu (`Notice`).
- **D4** — Stav × důsledek: řádek je tichý, důsledek se ukáže tam, kde se
  projeví. Pruh pojistky pošty u položek odchozí pošty zaniká, hláška
  v dialogu Odeslat zůstává.
- **D5** — Klidný stav nevyčnívá: `info` = ikona + text, `warning`
  / `danger` = tónovaný štítek z palety `Badge`; ukazuje se jen odchylka;
  řádek bez položek se nevykreslí. Pořadí: vlevo prostředí → zdroj dat →
  moduly, uprostřed úlohy, vpravo zařízení; při nedostatku místa jen
  ikony, pak „+N“. Kopie reálných dat má jen štítek.
- **D6** — Bod rozšíření: modul deklaruje poskytovatele položek
  v `module.jsonc`; jádro dodá dnešní čtyři stavy stejnou cestou.
  Přihlášený endpoint s pollingem spolu s badge sekcí; `/_app/info` ne.
- **D7** — Položky z klienta (most, připojení) skládá frontend ve stejném
  storu. Store a štítek jsou sdílené i pro miniaplikace (#184).
- **D8** — Telefon: místo řádku ikona v `MobileTopBar` s tečkou podle
  nejvyšší závažnosti, klepnutí otevře seznam položek.
- **D9** — Položka, která přibude nebo se zhorší, se ohlásí přes
  `aria-live`; u `danger` navíc jednou toast.

## Upřesnění (potvrzená 2026-11-30)

- **U1 — Texty položek ze serveru posílá server.** `label` a `text`
  přicházejí už v jazyce uživatele z katalogu modulu (`FeedTexts`,
  cfgItem `<modul>.statusTexts`, vzor `overviewTexts`) a klient je kreslí,
  jak přišly. i18n frontendu jen pro položky z klienta. Mění formulaci D6
  („překlad jako u zámků dokladů: klient podle `id` a `params`“): doplněk
  tak nesahá do i18n jádra a text má jedno místo. Texty dnešních pruhů se
  přesunou do katalogu `core.system.statusTexts`; texty pojistky pošty
  zůstávají i ve frontendu kvůli hlášce v dialogu Odeslat.
- **U2 — Položky jádra:**

  | id | skupina | tón | štítek cs / en | podmínka |
  |----|---------|-----|----------------|----------|
  | `core.realCopy` | `environment` | `warning` | Kopie reálných dat / Real data copy | server `development` a třída dat není `free` |
  | `core.mailSafety` | `environment` | `info` | Pojistka pošty / Mail safety | režim `redirect`, `allowlist` nebo `drop` (text podle režimu) |
  | `core.readOnly` | `dataSource` | `warning` | Jen ke čtení / Read-only | stav zdroje dat `read_only` |
  | `core.cronOff` | `dataSource` | `info` | Cron vypnutý / Cron off | `cronEnabled === false` |

  Plné texty jsou dnešní věty pruhů.
- **U3 — Akce položky** jen navigační druhy z feedu (`open_viewer`,
  `open_panel`, `open_report`, schéma `docs/alerts.md` §9). Jiný druh
  kolektor vynechá s varováním v logu.
- **U4 — Výpadek připojení** jako první položka z klienta: události okna
  `offline` / `online` → `client.offline` (`device`, `warning`, „Bez
  připojení“). Ověří API pro položky zařízení; tiskárna až s tiskem
  v aplikaci (`shipard-app` 5b).
- **U5 — Okamžitá obnova:** po 403 `DS_READ_ONLY` (`api/client.js`) se
  položky hned obnoví — štítek se ukáže s prvním odmítnutým zápisem, ne
  až po dalším pollingu.
- **U6 — `/_app/info` beze změny** (veřejný kontrakt, přihlašovací
  a stavová obrazovka). Nepoužité gettery `appInfoStore` (`readOnly`,
  `cronDisabled`, `realCopy`) se odstraní, `mailSafetyMode` zůstává
  (dialog Odeslat).

## Před implementací přečti

- `docs/design-system.md` §5 Badge (D90, D97), §8 *Hlášky a pruhy*,
  *Akce na telefonu*, *Zavírání vrstev*, *Responzivita*, §10 *Pevné
  rozměry a layout tokeny*
- `docs/frontend.md` §4 *Aplikační shell*, *Mobilní režim*
- `docs/ui-shells.md` §3–§5, §8
- `docs/modules.md` § Pole `overviewBlocks` (vzor), tabulka polí
  `module.jsonc`
- `docs/rest-api.md` (konvence), `docs/ds-state.md` (read-only, cron),
  `docs/alerts.md` §9
- `docs/native-bridge.md` §3.5, §4 (jen aby API položek zařízení sedělo)
- `CLAUDE.md` → Frontend — ikony
- Server: `public/index.php` (`dispatchApp`), `src/Api/Router.php`,
  `src/Api/ReadOnlyPolicy.php`, `src/Api/Controller/AppController.php`
  (`info`), `src/Api/Controller/DashboardController.php`
  (`sectionBadges`), `src/Core/Overview/*`, `src/Core/Config/ConfigCompiler.php`,
  `ModuleDefinition`, `src/Core/Feed/FeedTexts.php`,
  `modules/core/system/config/overviewTexts.jsonc` a jeho test,
  `MailSafetyConfig`, `DataSourceState`, `DataSourceConfig::isFree`
- Frontend: `components/layout/AppShell.svelte`, `ContentArea.svelte`,
  `MobileTopBar.svelte`, `shells/SidebarShell.svelte`,
  `ClassicShell.svelte`, `WildShell.svelte`, `chat/ChatPanel.svelte`,
  `ui/GlobalToast.svelte`, `ui/PageBanner.svelte`,
  `ui/ReadOnlyBanner.svelte`, `ui/RealCopyBanner.svelte`,
  `ui/CronOffBanner.svelte`, `ui/MailSafetyNotice.svelte`,
  `ui/Popover.svelte`, `ui/Badge.svelte`, `ui/KebabMenu.svelte`,
  `icons.js`, `stores/appInfo.svelte.js`, `stores/sectionBadges.svelte.js`,
  `stores/notice.svelte.js`, `stores/layout.svelte.js`, `api/client.js`,
  `utils/mailSafety.js`, `styles/variables.css`

## 1. Položky ze serveru (D6, U1–U3)

- **Rozhraní** (návrh `Shipard\Core\Status\StatusItemProvider`):
  `collect(StatusContext $context): list<StatusItem>`.
- **`StatusContext`** (readonly): `db`, `config` (`ConfigRuntime`),
  `dsConfig` (`DataSourceConfig`), `serverConfig` (`?ServerConfig`),
  `dsState`, `cronEnabled`, `auth` (`AuthContext` — poskytovatel smí
  položku ukázat jen správci), `language`, `tables`;
  `texts(string $cfgItemId): FeedTexts` jako `OverviewContext`.
- **`StatusItem`** (readonly, validace v konstruktoru):
  - `id` — unikátní, s prefixem modulu (`core.readOnly`, …);
  - `group` — `environment` | `dataSource` | `module` | `jobs` (`device`
    patří klientovi a server ho odmítne);
  - `tone` — `info` | `warning` | `danger`;
  - `icon` — jméno z `iconMap`;
  - `label` — krátký štítek (pár slov), `text` — plné vysvětlení;
  - `order` — celé číslo, výchozí 1000;
  - `actions` — U3, volitelně;
  - `progress` — `{done, total}`, volitelně (úlohy na pozadí, #185 D37).
- **Registrace:** pole `statusItems` v `module.jsonc` — `{id, class,
  order?}`. `ModuleDefinition` ho načte, `ConfigCompiler` složí cfgItem
  aktivních modulů (návrh `core.status.providers`, duplicitní id = chyba
  kompilace), registry `fromConfig` po vzoru `OverviewBlockRegistry`.
- **Kolektor** (návrh `StatusItemCollector`): izolace per poskytovatel
  (výjimka → `ErrorLogger` warning, poskytovatel vynechán, ostatní
  položky zůstanou); duplicitní `id` položky → druhá vynechána
  s varováním; neplatná akce (U3) → akce vynechána. Řadí klient.
- **Endpoint** `GET /_ui/status-items` → `{items: [...]}`, jen přihlášený
  uživatel, v `ReadOnlyPolicy` povolený. Dispatcher mu předá `dsState`,
  `cronEnabled` a `ServerConfig` stejně jako `dispatchApp`. Controller
  (návrh `StatusItemsController::index`).
- **Poskytovatel jádra** (návrh
  `Shipard\Module\Core\System\Status\DataSourceStatusProvider`
  v `core.system`): čtyři položky podle U2. Podmínku `realCopy` sdílet
  s `dispatchApp` jednou funkcí, ne kopií výrazu.
- **Katalog** `modules/core/system/config/statusTexts.jsonc` (cs + en)
  a test katalogu po vzoru `OverviewTextsCatalogTest`.
- **Testy:** načtení a kompilace registrací (duplicitní id), registry
  (chybějící třída), kolektor (výjimka poskytovatele, duplicitní id
  položky, neplatná akce, skupina `device`), poskytovatel jádra (kombinace
  stavů, produkce bez kopie reálných dat, text pojistky podle režimu,
  prázdný výsledek), controller (tvar odpovědi), `ReadOnlyPolicy`.
- **Dokumentace:** `docs/modules.md` (tabulka polí + § Pole
  `statusItems` s kontraktem položky a skupinami), `docs/rest-api.md`
  (endpoint).

Commit 1 (`feat(status): položky stavového řádku z modulů a endpoint (#128 D6)`).

## 2. Stavový řádek ve frontendu (D1–D5, D7–D9, U4–U6)

### Store a čisté funkce

- `stores/statusItems.svelte.js`:
  - položky ze serveru s pollingem jako `sectionBadges` (60 s, focus,
    skrytá karta se neobnovuje, chyba ponechá poslední stav), start a stop
    v `AppShell`, `refresh()`;
  - položky z klienta `setClientItem(item)` / `removeClientItem(id)`;
  - odvozené `items` (seřazené) a `worstTone`;
  - nezávislý na `AppShell` — miniaplikace (#184) ho použijí samy (D7).
- `utils/statusItems.js` + `tests/Unit/statusItems.test.mjs`:
  - sloučení položek serveru a klienta;
  - řazení: skupiny `environment` → `dataSource` → `module` vlevo, `jobs`
    uprostřed, `device` vpravo; ve skupině tón `danger` → `warning`
    → `info`, pak `order`, pak `id`;
  - nejhorší tón;
  - rozdíl dvou stavů pro ohlášení (nová položka, zhoršený tón; D9);
  - rozložení podle šířky (D5): plné štítky → jen ikony → „+N“ — vstupem
    jsou změřené šířky, výstupem režim a počet viditelných položek.
- U4: posluchače `online` / `offline` nastaví nebo odeberou
  `client.offline` (text v i18n frontendu).
- U5: `api/client.js` po 403 `DS_READ_ONLY` zavolá `refresh()` storu
  (vedle dnešního toastu).

### Řádek na desktopu

- `components/layout/StatusBar.svelte` v `AppShell` pod shellem. Obal
  aplikace je flex sloupec `100dvh` (fallback `100vh`), shell
  `flex: 1; min-height: 0`; shelly vlastní výšku nenastavují a vyplní
  rodiče. Bez položek se řádek nevykreslí (D5), na telefonu
  (`layoutStore.isMobile`) taky ne (D8).
- Výška layout tokenem (návrh `--shpd-statusbar-height` ve
  `styles/variables.css`, rem). Podklad a linka nahoře z tokenů ploch
  a rámečků — rodina `--shpd-color-alert-*` ne. Ve WebView na iPadu
  `padding-bottom: env(safe-area-inset-bottom)`.
- Fixní vrstvy počítají s řádkem: `ChatPanel` končí nad ním,
  `GlobalToast` je nad ním. `AppShell` nastaví CSS proměnnou s aktuální
  výškou řádku (0, když není).
- **Štítek** `components/ui/StatusChip.svelte` (sdílený, D7) je tlačítko:
  - `info` = ikona + text v roli meta;
  - `warning` / `danger` = ikona v `--shpd-color-{tón}-text` + `Badge
    style={tón}` — tónovaný podklad s textem kreslí jen `Badge` (D90);
  - `progress` jako „3/7“ za textem;
  - režim jen ikona s `aria-label` = `label`;
  - `data-testid="status-item-<id>"`.
- **Bublina:** klik na štítek otevře `Popover` (`placement="top"`) —
  nadpis `label`, `text`, `progress`, akce jako `Button` `secondary` `sm`
  (U3). Navigační druhy obslouží malý helper; `Dashboard`
  a `SectionCards` se nemění. „+N“ otevře bublinu se zbývajícími
  položkami (štítek, text, akce).
- **Přístupnost:** obal `<footer>` s `aria-label` „Stavový řádek“.
  Skrytý `role="status"` ohlásí jen novou nebo zhoršenou položku (D9),
  ne každý polling. U `danger` navíc jednou `noticeStore.show(text,
  {level: 'warning'})` na dvojici id + tón. Štítky jsou dosažitelné
  Tabem, Esc bublinu zavře.

### Telefon (D8)

- `MobileTopBar`: tlačítko s ikonou stavu a tečkou v
  `--shpd-color-{tón}-mark` (D74) podle `worstTone`, jen když jsou
  položky. Klepnutí otevře `Popover` se seznamem položek (štítek, text,
  akce). Místo v liště: vpravo před akcemi obrazovky.

### Úklid

- Pryč: `ReadOnlyBanner`, `RealCopyBanner`, `CronOffBanner`,
  `PageBanner`, režim `banner` v `MailSafetyNotice` (zůstává `Notice` pro
  dialog Odeslat, D4), kontejner `.shpd-content__banners`
  v `ContentArea`, `utils/mailSafety.js` (sloužil jen pruhu), nepoužité
  gettery `appInfoStore` (U6).
- i18n: `dsState.readOnly.banner`, `dsState.cronOff.banner`,
  `dsState.realCopy.banner` pryč (texty jsou v katalogu, U1),
  `dsState.readOnly.toast` zůstává; nové klíče `statusBar.*` v cs i en;
  `npm run check:i18n` projde.
- `scripts/check-css-tokens.py`, pravidlo 2: rodinu `--shpd-color-alert-*`
  smí jen `Notice`.

Commit 2 (`feat(ui): stavový řádek místo pruhů nad obsahem (#128 D1–D5, D7–D9)`).

## 3. Dokumentace a nápověda

- `docs/design-system.md`:
  - §8 *Hlášky a pruhy* — odstavec *Pruh nad obsahem* nahradit
    odstavcem **Stavový řádek** (D1–D5, D8, D9); rozlišení hláška /
    stavový řádek / karta / toast upravit; pravidlo „nový pruh =
    `PageBanner`“ → „nový stav zdroje dat, prostředí nebo zařízení =
    položka stavového řádku (poskytovatel v modulu, `docs/modules.md`)“;
  - zmínky o `PageBanner` v §4 (*Alert severity*) a §8 (*Karty*);
  - tabulka souborů v §14 (`PageBanner` → `StatusBar`, `StatusChip`);
  - nový layout token v §10.
- `docs/frontend.md` §4 — `AppShell` kreslí řádek, shelly vyplňují
  rodiče, fixní vrstvy; *Mobilní režim* — indikátor; store položek.
- `docs/ui-shells.md` §3 a §4 — řádek je mimo shell, shell ho nekreslí.
- `docs/ds-state.md` (read-only, tabulka cronu) — stav se v aplikaci
  ukazuje ve stavovém řádku přes `GET /_ui/status-items`, `/_app/info`
  hodnoty nese dál.
- „Pruh“ → „štítek ve stavovém řádku“: `docs/ai-workflow.md` §7,
  `docs/dev/dev-daily.md` (třída dat), `docs/test-corpus.md` (videa,
  D126).
- `CLAUDE.md` — popis `check-css-tokens.py` bez `PageBanner`.
- Nápověda: `help/posta/odeslana-posta.md` (žlutý pruh nad přehledem
  odeslané pošty → štítek ve stavovém řádku); `grep` v `help/` na další
  zmínky o pruzích; `scripts/help-index.py --check` projde.

Commit 3 (`docs: stavový řádek místo pruhů (#128)`).

## Ověření

Na dev serveru ve zdroji dat `free` (zdroj `realCopy` jen otevřít
a číst):

1. `shpd-ds ds-state` → `read_only`: štítek „Jen ke čtení“ po prvním
   odmítnutém zápisu bez obnovení stránky (U5), jinak nejpozději po
   pollingu; stav vrátit.
2. Cron vypnout a zapnout (`ds-state cron`): štítek přibude a zmizí.
3. Zdroj `realCopy`: štítek „Kopie reálných dat“; zdroj `free` bez něj.
4. Pojistka pošty: štítek na každé obrazovce; dialog Odeslat dál ukazuje
   hlášku.
5. Všechny tři shelly, AI záložka wild shellu, módy Nastavení a Účet,
   sbalený sidebar; zúžené okno, aby štítky přetekly (jen ikony, „+N“).
6. Telefon (šířka ≤ 48 rem): indikátor v horní liště, seznam položek.
7. Offline v devtools: „Bez připojení“; po návratu online štítek zmizí.
8. Chat panel a toast řádek nepřekrývají.
9. Klávesnice: Tab na štítky, Enter otevře bublinu, Esc ji zavře;
   ohlášení jen při změně.
10. Videa (D126): na jednom videu zkontrolovat, jestli štítek pojistky
    pošty neruší — nález zapsat do implementačních poznámek, neschovávat
    potichu.

## Hotovo když

- [x] pole `statusItems` v `module.jsonc`, kompilace, registry, kolektor
      s izolací a endpoint `GET /_ui/status-items` povolený i ve zdroji
      dat jen ke čtení — testy
- [x] poskytovatel jádra vrací čtyři položky podle U2 z katalogu
      `core.system.statusTexts` (cs + en) — testy
- [x] stavový řádek v `AppShell` přes celou šířku ve všech shellech
      a módech, bez položek skrytý, přetečení podle D5
- [x] štítek, bublina s akcemi, ohlášení změn a toast u `danger`; telefon
      s indikátorem v `MobileTopBar`
- [x] položky z klienta (`client.offline`) a obnova po 403 `DS_READ_ONLY`
- [x] pruhy, `PageBanner` a pruh pojistky pošty pryč; dialog Odeslat
      beze změny
- [x] testy čistých funkcí (`tests/Unit/statusItems.test.mjs`)
- [x] dokumentace a nápověda podle kroku 3; `help-index.py --check`
      a `tasks-index.py --check` projdou
- [ ] ověřeno v prohlížeči podle oddílu Ověření
- [x] celá sada PHPUnit, `npm test`, `npm run check:i18n`,
      `npm run build`, `check-css-tokens.py`, `check-css-units.py`
      a `check-contrast.py` lokálně zelené

## Mimo rozsah

- Štítek převodu z doplňku `imports.core` (#185 D36, D42) — samostatný
  task po tomto.
- Tiskárna a čtečky (most, `shipard-app` 5b), úlohy na pozadí
  (#185 D37), „nová verze aplikace“ (verze v API) — přijdou se svými
  tasky na hotové API (D3, D7).
- Miniaplikace (#184) — store a štítek jsou připravené, umístění řeší
  jejich task.
- Realtime brána místo pollingu (#177 D12).
- Vývojářský dashboard (`/_dev/`, #129) má vlastní pruh a zůstává.

## Implementační poznámky

Hotovo 2026-11-30 ve třech commitech (server, frontend, dokumentace).

### Odchylky od zadání

- **`StatusContext` nese `userId` a `isAdmin`, ne `AuthContext`.** `src/Core`
  na `Shipard\Api` nikde nezávisí (stejně `RecordActionContext`); poskytovatel
  dostane totéž, co potřebuje — smí položku ukázat jen správci.
- **Přihlášení hlídá controller.** `AuthMiddleware` požadavek bez hlavičky
  pouští jako anonymní; `StatusItemsController::index` proto vrací 401 sám
  (vzor `OverviewController`). `GET /_ui/section-badges` přihlášení
  nekontroluje vůbec — mimo rozsah, stojí za vlastní issue.
- **Podmínka kopie reálných dat** je `DataClass::showsRealCopy()` — volá ji
  `dispatchApp` i poskytovatel jádra.
- **Výška řádku 1,75 rem** (`--shpd-statusbar-height`), ne 1,5: štítek `Badge`
  má 1,3 rem a s linkou nahoře by v 1,5 rem neměl žádný okraj.
- **Druhý token `--shpd-statusbar-offset`** (výchozí `0rem`, `AppShell` ho
  přepisuje na `<html>`): kontrola CSS tokenů chce definici i u tokenu
  s fallbackem a hodnotu potřebuje i panel simulace mostu, který `AppShell`
  nekreslí.
- **Fixní vrstvy navíc proti zadání:** `ViewerDetailDrawer`, lokální toasty
  Dashboardu a portálu, panel simulace mostu. Fixní podmenu `UserMenu` se
  kotví k tlačítku v shellu, posun nepotřebuje.
- **`PageBanner` měl pátého uživatele** — přepínač panelu simulace mostu
  (`NativeMockPanel`). Kreslí ho teď tlačítko se štítkem `Badge` (D90).
- **Zóny řádku mají šířku obsahu** (okraje `auto`), ne třetiny okna: úlohy
  stojí uprostřed mezi levou a pravou zónou. S třetinami levá zóna přetekla
  dřív, než rozložení přešlo na ikony.
- **Co mizí pod „+N“** zadání neříká: nejdřív klidné stavy (`info`), mezi
  stejnými tóny ty víc vpravo (`splitOverflow`).
- **První načtení se čtečce neohlašuje** — je to výchozí stav stránky, ne
  změna. Toast u `danger` jde i při prvním načtení; položka, která zmizí
  a vrátí se, se ohlásí znovu.
- **U5 přes registraci posluchače** (`onDsReadOnly()` v `api/client.js`),
  ne import storu — store sám volá API, import opačným směrem by byl kruhový.
- **Ikona pojistky pošty** je nová `shield` v `iconMap`; ostatní položky
  jádra berou existující (`database`, `lock`, `clock`, `plug`).
- **Nadpis „Hlášky a pruhy“** v `docs/design-system.md` §8 zůstal — vedou
  na něj odkazy z dalších dokumentů a pruh formuláře existuje dál.
- **Dokumentace mimo seznam v zadání:** `docs/mail/outbound.md`,
  `docs/mail/sent.md`, řádky `docs/ds-state.md` a `docs/mail/outbound.md`
  v `CLAUDE.md`, hláška v `.githooks/pre-commit`.

### Ověření

- **Server naostro** na `4l3j-z0`: `ds-upgrade`, anonym 401 (i ve stavu jen
  ke čtení — `ReadOnlyPolicy` endpoint pouští), controller sestavený jako
  v `public/index.php` s přihlášeným kontextem vrací položky česky i anglicky;
  `ds-state set read_only` a `ds-state cron --off` přidají `core.readOnly`
  a `core.cronOff`, stav vrácen.
- **Prohlížeč headless** (Chromium, odpověď `/_ui/status-items` podvržená
  tvarem ze serveru — přihlášení z Claude Code neprojde): řádek přes celou
  šířku pod všemi třemi shelly a v módu Nastavení, stránka neroluje, tmavý
  vzhled; bublina klikem i klávesnicí (Enter, Esc, fokus zůstává na štítku);
  ohlášení jen při změně; toast u `danger` jednou a nad řádkem; obnova po
  403 `DS_READ_ONLY`; „Bez připojení“ při výpadku sítě a zpět; jen ikony
  a „+N“ při zúžení a 44 položkách; chat panel končí nad řádkem; telefon
  390 px — indikátor s tónem, seznam položek, bez položek zmizí.

### Co zbývá (člověk)

- **Průchod s přihlášením** podle oddílu Ověření: bod 1 naostro (štítek po
  prvním odmítnutém zápisu), bod 3 (zdroj `realCopy`), bod 5 se sbaleným
  sidebarem a AI záložkou wild shellu, bod 8 se šuplíkem detailu vieweru.
- **Bod 10 — video:** na dev serveru je pojistka pošty `drop`, takže každé
  video ponese vlevo dole štítek „Pojistka pošty“ (klidný tón, bez podkladu).
  Video-runner navíc začíná s kurzorem u spodního okraje okna, tedy nad
  řádkem — štítek nemá `title`, tooltip nevznikne, jen podklad při najetí.
  Jestli štítek ruší, je to rozhodnutí do #128, ne tiché schování.
- **`ds-upgrade` zdrojů dat** (cfgItem `core.status.providers`, katalog
  `core.system.statusTexts`) — do té doby je řádek bez položek ze serveru
  a pruhy už nejsou. Upgradovaný je jen `4l3j-z0`.
- Komentář do #128; `GET /_ui/section-badges` bez kontroly přihlášení.
