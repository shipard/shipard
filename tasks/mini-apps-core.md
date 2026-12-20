# Miniaplikace — obecná vrstva a testovací miniaplikace Hodiny (#184 D1–D6, U1–U9)

**Stav:** hotovo — 2026-12-20 (5 commitů, #184 U1–U9); proklikáno v headless prohlížeči na volném zdroji dat bez doplňku a s podvrženými odpověďmi operací Hodin; zbývá člověk: `sudo shpd-server module-policy allow dev.miniAppDemo <id>` + zapnutí doplňku a proklik naostro (i zdroj dat jen ke čtení, skutečné OIDC), nativní aplikace neověřena

> Task pro Claude Code (4 commity). Design: issue #184 (D1–D15 schválená
> 2026-11-28). Tento task staví obecnou vrstvu miniaplikací a odladí ji na
> testovací miniaplikaci z vývojářského doplňku — skutečné miniaplikace
> (Úhrada dlužných částek, maloobchodní kasa) přijdou později, každá ve
> vlastní issue. PWA miniaplikací (D7) je navazující task
> `mini-apps-pwa.md`; vazba na záznam zařízení (D6 výchozí a povolené
> miniaplikace, kiosk) a nativní aplikace (D8) počkají na nové promyšlení
> nativní aplikace (#177). Displeje (D10–D15) mají vlastní tasky.

## Proč

Shipard nemá nic pro rozhraní mimo hlavní aplikaci: frontend je jedna SPA
na `/app/` bez URL routingu a `App.svelte` staticky importuje `AppShell`.
Skutečné miniaplikace potřebují připravená data a mají vlastní složitost
(doklady, saldokonto, platby, účtenky). Obecnou vrstvu — adresu, hostitele,
přihlášení, rozdělení buildu, deklaraci a vlastní endpointy — proto
postavíme a odladíme na miniaplikaci, která nic z toho nepotřebuje:
hodinách v časové zóně zdroje dat.

## Kontext

- **Vstup frontendu:** `frontend/src/main.js` (boot: simulace mostu,
  návrat z OIDC, `?op_auth`, deep-link reportu, `mount(App)`),
  `frontend/src/App.svelte` (volba obrazovky přes `startScreen()` z
  `api/authActions.js`; `screen === 'app'` → `AppShell`). `GlobalToast`
  a start `statusItemsStore` kreslí / volá `AppShell` —
  `statusItemsStore.start()` je na `AppShell` nezávislý
  (`docs/frontend.md` → Stavový řádek).
- **Build:** `frontend/vite.config.js` — `base: '/app/'`, jeden vstup,
  chunk `vendor`, líně jen editor Markdownu. Komentář o tom, že se
  „code-splitting per obrazovka záměrně nedělá“, tento task mění.
- **nginx:** `docs/nginx/development-locations.conf` — `location /app/`
  s `try_files $uri /app/index.html`, ve vývoji přepis
  `/<ID zdroje dat>/app/…` → `/app/…`; produkce obdobně. Cesta
  `/app/<id>/` tedy dostane `index.html` beze změny konfigurace (D2).
- **Relativní odkazy v `frontend/index.html`:** `<link rel="manifest"
  href="../api/v1/_app/manifest">` a `apple-touch-icon` `icons/…` —
  komentář tam výslovně říká, že platí jen pro dokument přesně na `/app/`.
  Pod `/app/<id>/` vedou jinam (U8).
- **API klient a zdroj dat:** `frontend/src/api/config.js` — `DS_PREFIX`,
  `API_BASE_URL` podle první části cesty.
- **OIDC návrat:** `OidcController::isValidReturnTo()` pouští jen
  `?klíč=hodnota` z `[A-Za-z0-9_-]`; callback přesměruje na
  `appUrl()` = `<base>/app/` + `?login=oidc&code=…` + suffix.
  Frontend: `LoginScreen.svelte` (`returnTo` dnes jen `?op_auth=…`),
  `api/oidc.js` (`parseOidcRedirect`, `parseOpAuth`).
- **Vzor bodu rozšíření se třídou modulu a izolací:** stránky modulů
  (`src/Core/Page/` — `PageDeclaration`, `PageRegistry`, `PageRunner`,
  `PageContract`; deklarace `pages` v `module.jsonc` → cfgItem
  `core.pages`; `docs/modules.md` kap. 5 → Pole `pages`) a akce záznamu
  (`recordActions`, jeden endpoint, chyby 422 s `details[]`).
- **Navigace:** `NavigationController` (položky `contentPage`, `panel`),
  `ContentArea.svelte`, `Sidebar.svelte`.
- **Politika jen ke čtení:** `src/Api/ReadOnlyPolicy.php` (fail-closed per
  routa), přihlášení `AuthMiddleware` (fail-closed).
- **Doplněk s omezením a bez nabídky:** `"restricted": true` (#201,
  `docs/modules.md` 10.10) a `"offer": "none"` (#216) — omezený doplněk
  zdroj dat bez povolení správce serveru nevidí, `offer: "none"` ho
  stránka Doplňky nenabízí.
- **Čas zdroje dat ve frontendu:** `utils/dsClock.js` (čisté funkce, zóna
  z `appInfoStore.timeZone`), zobrazení jen `utils/formatDate.js`.
- **Most:** `stores/native.svelte.js`, `native/bridge.js`.

## Upřesnění (schválená 2026-12-20, číslování #184)

- ✓ **U1 — Rozsah.** Tento task: D1–D5 a z D6 „miniaplikace mluví se
  serverem jen přes vlastní endpointy“. Navazující task `mini-apps-pwa.md`:
  D7. Až po novém promyšlení nativní aplikace (#177): z D6 výchozí
  a povolené miniaplikace na zařízení a kiosk, D8. Displeje zvlášť.
- ✓ **U2 — Id a adresa.** Id miniaplikace je jedno slovo
  `[a-z][a-zA-Z0-9]*` jedinečné napříč moduly (shoda = chyba kompilace
  konfigurace; vzor `navSections`), ne `<id modulu>.<id>` — je v adrese
  `/app/<id>/` (ve vývoji `/<ID zdroje dat>/app/<id>/`) a v návratu
  z OIDC `?app=<id>`, který tak projde dnešním `isValidReturnTo()` beze
  změny. Rezervované id: `assets`, `icons` (adresáře v `public/app/`).
- ✓ **U3 — Deklarace.** Pole `miniApps` v `module.jsonc`:
  `{id, name (+ :cs, :en), icon?, component, api?, adminOnly?,
  navSection?, navOrder?}` → cfgItem `core.miniApps`. `component` = klíč
  v klientském registru, `api` = třída vlastních endpointů (U4). Pole pro
  PWA přidá `mini-apps-pwa.md`, doporučené capabilities mostu přijdou
  s nativní aplikací. Pravidla deklarace (tvar id, rezervovaná id,
  `navSection` existuje, třída `api` existuje a má rozhraní) hlídá
  `MiniAppRules` nad stromem — vzor `ModuleUiExtensionRules`.
- ✓ **U4 — Vlastní endpointy.** Jeden bod rozšíření: třída s rozhraním
  `Core\MiniApp\MiniAppApi` a jeden endpoint jádra
  `GET|POST /_ui/mini-apps/{id}/op/{operace}`. `GET` = čtení (query
  parametry), `POST` = zápis (JSON tělo). Operace a jejich metodu
  vyjmenovává třída; jiná metoda = 405, neznámá operace = 404
  `MINI_APP_OPERATION_NOT_FOUND`, chyba vstupu = 422 `MINI_APP_INVALID`
  s `details[]`. Endpoint ověří, že miniaplikace patří aktivnímu modulu
  zdroje dat a je dostupná uživateli (`adminOnly`), jinak 404
  `MINI_APP_NOT_FOUND` / 403. Izolace jako `PageRunner`: výjimka
  a výsledek mimo kontrakt = log a 500 `MINI_APP_FAILED`, třída chybu
  databáze nechytá. V `ReadOnlyPolicy` je `GET` povolené a `POST`
  odmítnuté (403 `DS_READ_ONLY`) — operace zápisu tak ve zdroji dat jen
  ke čtení neprojde nikdy, bez ohledu na to, co třída dělá.
- ✓ **U5 — Vstup z hlavní aplikace.** Deklarace s `navSection` dá
  v navigaci položku typu `miniApp`; klik otevře miniaplikaci v novém
  okně (`window.open` na adresu aplikace, ne API — pravidlo `apiUrlUsage`
  se netýká). Bez `navSection` se miniaplikace v navigaci neukazuje
  (třeba kasa jen pro zařízení). `GET /_ui/mini-apps` vrací miniaplikace
  dostupné přihlášenému uživateli (`{id, name, icon, component}`
  v jazyce uživatele).
- ✓ **U6 — Hostitel.** Na celou obrazovku: lišta s ikonou a názvem,
  přepínač miniaplikací (jen když jich uživatel má víc), uživatel s
  odhlášením a odkazem „Otevřít Shipard“ (nové okno na `/app/`); pod
  obsahem `StatusBar`, nad vším `GlobalToast`. Vzhled a jazyk podle
  preferencí uživatele jako v aplikaci. Položky stavového řádku jsou
  v miniaplikaci jen k přečtení — navigační akce (`open_page`,
  `open_viewer`, …) se v ní nenabízejí. Neznámá nebo nedostupná
  miniaplikace = obrazovka s hláškou a odkazem do Shipardu. Odhlášení
  z miniaplikace odhlásí i hlavní aplikaci v tomtéž prohlížeči (sdílený
  token originu, D2) — to je záměr.
- ✓ **U7 — Testovací miniaplikace.** Vývojářský doplněk `dev.miniAppDemo`
  v nové skupině `dev` (`modules/dev/miniAppDemo/`) s `"kind": "addon"`,
  `"restricted": true` a `"offer": "none"`: na serveru bez povolení ho
  nikdo nevidí a stránka Doplňky ho nenabízí nikdy. Ve vývoji
  `sudo shpd-server module-policy allow dev.miniAppDemo <id zdroje dat>`
  a `shpd-ds ds-module enable dev.miniAppDemo`. Miniaplikace `clock`
  („Hodiny“, `navSection: "system"`): hodiny s vteřinami a datum
  v časové zóně zdroje dat, název zdroje dat, rozdíl hodin prohlížeče
  proti serveru (operace `GET now` → místní čas zdroje dat, jeho zóna),
  tlačítko „Zkusit zápis“ (operace `POST echo` — vrátí, co dostala,
  nic neukládá; ve zdroji dat jen ke čtení ukáže `DS_READ_ONLY`) a stav
  mostu nativní aplikace (žádný / simulace / platforma z `info`).
- ✓ **U8 — Odkazy v `index.html`.** Dokument teď žije i hlouběji než
  `/app/`. `apple-touch-icon` se zabsolutizuje při startu (z
  `DS_PREFIX`); odkaz na manifest hlavní aplikace hostitel miniaplikace
  odebere — jinak by „Nainstalovat“ z miniaplikace nainstaloval hlavní
  aplikaci se `start_url` `/app/`. Vlastní manifest dá miniaplikaci
  `mini-apps-pwa.md`. Komentář v `index.html` se opraví.
- ✓ **U9 — Rozdělení buildu.** `App.svelte` načte `AppShell` i hostitele
  miniaplikací dynamickým importem; komponenty miniaplikací jsou
  v registru `frontend/src/miniApps/index.js` (`klíč → () => import(…)`,
  vzor `shells/index.js`). Hostitel ani komponenty miniaplikací
  neimportují nic z `components/layout/AppShell.svelte`, `Sidebar`,
  `ContentArea` ani `components/shells/` — hlídá test grafu importů
  v `npm test`. Do hlavního chunku zůstává jen to, co je sdílené
  (přihlášení, API klient, i18n, vzhled, most, stavový řádek).

## Co je potřeba udělat

### Commit 1 — server: deklarace, registr, endpointy

- `src/Core/MiniApp/`: `MiniAppDeclaration` (readonly, `fromArray()`),
  `MiniAppRegistry` (z cfgItem `core.miniApps`, jen aktivní moduly
  zdroje dat), rozhraní `MiniAppApi`, kontext `MiniAppContext`
  (uživatel, `DataSourceConfig`, databáze, jazyk), `MiniAppRunner`
  (izolace, kontrola výsledku — pole serializovatelné do JSON).
- `ConfigCompiler`: pole `miniApps` → cfgItem `core.miniApps`, shoda id
  napříč moduly = chyba kompilace se jmény obou modulů.
- `MiniAppRules` + test nad stromem modulů (U3).
- `MiniAppsController`: `GET /_ui/mini-apps`,
  `GET|POST /_ui/mini-apps/{id}/op/{operace}`; routy v `Router`,
  `ReadOnlyPolicy` (U4), bez výjimky v `AuthMiddleware`.
- `NavigationController`: položka `{type: 'miniApp', miniAppId, label,
  icon}` podle `navSection` / `navOrder`, ořez `adminOnly` stejně jako
  u stránek.
- Dokumentace: nový `docs/mini-apps.md` (pojem, adresa, deklarace,
  endpointy, hostitel, rozdělení buildu, jak přidat miniaplikaci);
  `docs/modules.md` kap. 5 → Pole `miniApps`; `docs/rest-api.md`;
  řádek v tabulce dokumentů v `CLAUDE.md` a krátká odrážka v Modulovém
  systému (vzor odrážky Stránky modulů).

### Commit 2 — frontend: adresa, hostitel, přihlášení, build

- Čistá funkce `utils/miniAppRoute.js`: z `pathname` (s ID zdroje dat
  i bez) → id miniaplikace nebo `null`; neplatné id = `null` → hlavní
  aplikace. Testy v `npm test`.
- `App.svelte`: pro `screen === 'app'` hostitel miniaplikace, nebo
  `AppShell`, obojí dynamickým importem (U9). `StatusScreen`,
  přihlášení a obrazovky tokenů zůstávají společné.
- `components/miniApps/MiniAppHost.svelte` (U6) a registr
  `miniApps/index.js`; `api/miniApps.js` (`list()`, `read(id, op,
  params)`, `write(id, op, body)`).
- Přihlášení: `LoginScreen` v miniaplikaci posílá `returnTo` `?app=<id>`;
  `main.js` po úspěšné výměně kódu s platným `app` přepíše adresu na
  `<DS_PREFIX>/app/<id>/` (`history.replaceState`) ještě před `mount`.
  Kombinace s `?op_auth` nevzniká — `op_auth` má přednost a `app` se
  nepošle.
- `index.html` a start: U8.
- Navigace: položka `miniApp` otevře nové okno (`Sidebar` / jediné místo,
  kde se položka navigace zpracovává; ne `ContentArea`).
- Test grafu importů (U9); `vite.config.js` — komentář o code-splittingu.
- Texty `miniApps.*` v `i18n/cs.js` a `en.js` (`npm run check:i18n`).

### Commit 3 — vývojářský doplněk a Hodiny

- `modules/dev/miniAppDemo/module.jsonc` (U7) se závislostí jen na
  `core.system`, třída `Shipard\Module\Dev\MiniAppDemo\ClockApi`
  (operace `now` a `echo`, `echo` odmítne tělo nad 4 kB chybou 422).
- `frontend/src/miniApps/clock/Clock.svelte` — čas z `dsClock.js`
  (doplnit čistou funkci pro vteřiny, je-li potřeba), datum přes
  `formatDate.js`, překreslení jednou za vteřinu, dotaz `now` při startu
  a jednou za minutu.
- `php scripts/modules-index.php` (nová skupina v `modules/README.md`).
- Skupina `dev` do výčtu skupin v `CLAUDE.md` a `docs/modules.md`
  („vývojářské doplňky — jen s povolením politiky serveru“).
- `docs/dev/` — krátký návod „Testovací miniaplikace“: povolení,
  zapnutí, adresa, co ověřit.

### Commit 4 — stav

- Hlavička `**Stav:**` tohoto tasku, `python3 scripts/tasks-index.py`.

## Testy

- PHP: `MiniAppRules` (tvar id, rezervovaná id, chybějící třída
  a rozhraní), kompilace (shoda id dvou modulů), `MiniAppRegistry`
  (neaktivní modul, `adminOnly`), controller (401 bez přihlášení, 404
  vypnutý modul a neznámá operace, 405 jiná metoda, 403 `adminOnly`,
  izolace výjimky → 500, `POST` ve zdroji dat jen ke čtení → 403
  `DS_READ_ONLY`, `GET` ano), navigace (položka `miniApp`, ořez),
  `ClockApi`. Fixtura `tests/Fixtures/modules/test/miniApps` pro testy
  jádra — testy jádra nesmí záviset na `dev.miniAppDemo`.
- JS: `miniAppRoute` (s ID zdroje dat i bez, neplatné id, `/app/`
  samotné), návrat `?app=` v `main.js` přes čistou funkci, graf importů.
- PHPUnit jen s úzkým `--filter`, `npm test`, `npm run build`, kontroly
  CSS (`check-css-tokens.py`, `check-css-units.py`, `check-contrast.py`).

## Hotovo když

- [ ] Ve vývoji na volném zdroji dat po povolení a zapnutí doplňku je
      v hlavní navigaci (sekce `system`) položka Hodiny, klik otevře
      nové okno `/<ID>/app/clock/` s hodinami v zóně zdroje dat.
      *(Ověřeno jen s položkou navigace a operacemi podvrženými
      v prohlížeči — povolení politiky serveru chce `sudo`.)*
- [x] Přímé otevření adresy bez přihlášení ukáže přihlášení; po přihlášení
      heslem i přes OIDC uživatel zůstane v miniaplikaci. *(Heslem naostro;
      návrat z OIDC s podvrženou výměnou kódu, ne proti poskytovateli.)*
- [x] Při otevření miniaplikace se nestáhne chunk s `AppShell`
      (Network v prohlížeči) a hlavní aplikace nestáhne chunk Hodin.
- [ ] Na zdroji dat jen ke čtení „Zkusit zápis“ ukáže `DS_READ_ONLY`,
      hodiny jdou dál; stavový řádek ukazuje štítek „Jen ke čtení“.
      *(Odpověď 403 podvržená v prohlížeči — hláška a oznámení ano; štítek
      stavového řádku a skutečný `read_only` čekají na zapnutý doplněk.
      Že zápis ve zdroji dat jen ke čtení skončí 403 dřív, než se třída
      vytvoří, drží `ReadOnlyPolicyTest` a `MiniAppsControllerTest`.)*
- [x] `/<ID>/app/neexistuje/` ukáže hlášku s odkazem do Shipardu.
- [x] Zdroj dat bez doplňku: položka v navigaci není, adresa hlásí
      nedostupnou miniaplikaci, `GET /_ui/mini-apps` je prázdný.
- [x] Stránka Doplňky doplněk nenabízí; na serveru bez povolení ho
      `ds-module list` neukazuje. *(Deklarace `restricted` + `offer: none`
      testem `MiniAppDemoModuleTest`; pravidla nabídky drží testy
      `DataSourceAddons`.)*
- [ ] V nativní aplikaci (ruční adresa vývojového serveru) miniaplikace
      ukáže platformu z mostu. *(Jen simulace mostu — „simulace“.)*
- [x] Testy a kontroly výše prošly, dokumentace odpovídá kódu.

## Poznámky k implementaci

- **Přednačítání chunků.** Graf statických importů nestačí: oba dynamické
  importy v `App.svelte` sloučil minifikátor do jednoho výrazu a Vite jim
  dal společný seznam přednačítání — miniaplikace stahovala i `AppShell`.
  Importy jsou v šabloně každý ve své větvi a hotový build čte
  `frontend/scripts/check-chunks.mjs` na konci `npm run build:app`
  (nad rámec zadání; test grafu importů zůstává).
- **`api/client.js` bere `t` přímo ze storu jazyka.** Kruh klient ↔ store
  jazyka vedl přes `i18n/index.js` a po rozdělení buildu dával varování
  Rollupu u každého `t` importovaného z jiného chunku (138×).
- **Položku navigace zpracovává `navigationStore.navigate()`**, ne
  `Sidebar` — volají ho všechny tři shelly i paleta. Položka `miniApp` se
  nestává výchozí položkou po přihlášení ani záložkou shellu wild.
- **Router dává čtení a zápisu operace různé akce** (`read` / `write`),
  protože `ReadOnlyPolicy` rozhoduje podle akce, ne podle metody.
- **Manifest** se při startu absolutizuje spolu s `apple-touch-icon`
  (adresa s neplatným id je hlavní aplikace v hlubší cestě).
- **Operace `now`** vrací vedle místního času a zóny i `epochMs` — rozdíl
  hodin prohlížeče jde spočítat jen z okamžiku nezávislého na zóně.
- Testy jádra doplněk nejmenují (`MiniAppDemoModuleTest`); syntetické
  moduly v nich nesou id `test.*`.

## Známé meze

- Chyba přihlášení přes OIDC (`?login_error=`) se vrací na `/app/`, ne do
  miniaplikace — callback bez transakce návrat nezná. Uživatel se
  přihlásí znovu a otevře miniaplikaci z navigace.
- Oddělení miniaplikace je jen UX (D6): uživatel miniaplikace má plnou
  session a obecné API. Vynucení na serveru je mimo v1.
