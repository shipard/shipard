# Nativní aplikace — task 9a: seznam zdrojů dat z hostingu, originy a zkratky v kontraktu (#177)

**Stav:** hotovo — 2026-12-20 (kontrakt, webová strana, simulace a stránka Most); navazuje task 9b v `shipard-app`

> Task pro Claude Code (3 commity). Design: issue #177, rozhodnutí
> D50–D58 (komentář 2026-12-20). Tady se mění **kontrakt mostu a webová
> strana**: nová metoda `hosting.dataSources`, povolené originy podle
> D52, vyhrazené klávesové zkratky aplikace. Aplikaci pro Apple staví
> navazující task 9b (`shipard_app:tasks/apple-data-sources.md`), který
> smí začít až po tomto tasku (`docs/services.md` §12 — kontrakt se mění
> před implementací klienta).

## Před implementací přečti

- `docs/native-bridge.md` — §1 (Zařízení a zdroje dat, Co je ve verzi 1),
  §2 (vložení, verze, capabilities), §3, §9 (bezpečnost), §9a (simulace),
  §10, §11
- komentář D50–D58 v issue #177 (`gh --repo shipard/shipard issue view 177 --comments`)
- `docs/hosting.md` §6 a §6.3 — portál, `GET /_hosting/portal/my-datasources`
- `src/Api/Controller/HostingPortalController.php` — `myDatasources()`,
  tvar položek
- `frontend/src/components/portal/PortalContent.svelte` — `load()`,
  polling, odpojení, odkaz Vstoupit
- `frontend/src/native/` — `bridge.js` (`nativeCall`, `hasCapability`),
  `contract.js` (výčty a validátory), `mock/install.js`
- `frontend/src/dev/pages/bridge/BridgePage.svelte` — stránka Most
- `frontend/src/api/auth.js` — `logout()`
- `components/layout/AppShell.svelte` — ⌘K / Ctrl+K paleta příkazů

## Kontext

Dnes aplikace otevře portál hostingu a zdroje dat z něj otevírá v dalších
oknech, na iPhonu v listu přes celou obrazovku. Podle D50 bude seznam
zdrojů dat nativní: aplikace přepíná WebView sama, hostingy a samostatné
zdroje dat se přidávají v Nastavení (D51). Povolené originy už nejsou
domény hostingů ze sestavení, ale originy zdrojů dat ze seznamu (D52).

Seznam zdrojů dat přihlášeného uživatele zná jen hosting
(`my-datasources`, scopované na session). Podle D53 ho aplikaci předá
**portál hostingu sám přes most**: když běží v aplikaci, pošle položky
novou metodou `hosting.dataSources`. Aplikace ji přijme jen od hostingu,
který má přidaný, a při startu kvůli obnově načte portál ve skrytém
WebView. Server se tím nemění: `my-datasources` už vrací vše potřebné.

## Upřesnění (schválená 2026-12-20)

- **U59** — Metoda **`hosting.dataSources`**, capability **`hosting`**.
  Parametry `{ "items": [ … ] }` jsou **celý seznam** (snímek, ne
  přírůstek), výsledek je `{}`. Prázdný seznam je platný: uživatel nemá
  žádný zdroj dat nebo se odhlásil. Chyby:
  - `INVALID_PARAMS` (tvar),
  - `NOT_SUPPORTED`, když stránka není portál hostingu, který má aplikace
    přidaný. Rozhoduje aplikace podle adresy API zdroje dat stránky
    (§1 → Zařízení a zdroje dat), ne podle originu: na vývojovém serveru
    sdílí jeden origin víc zdrojů dat.
- **U60** — Položka `{ dsId, name, url, role, stats }`:

  | Pole | Popis |
  |---|---|
  | `dsId` | ID zdroje dat (`xxxx-xxxx-xxxx-xxxx`) |
  | `name` | název z evidence hostingu |
  | `url` | `url_app` — adresa, kterou aplikace otevře; jen `https` |
  | `role` | role uživatele ve zdroji dat (`admin` \| `member`, jak ji vrací `my-datasources`; neznámá hodnota není chyba) |
  | `stats` | `{ alerts, mail }` nebo `null` — odznaky (D54) |

  Webová strana posílá jen položky ve stavu `active`, které se
  neodpojují (`leaving` ne). Rozpracované požadavky na nový zdroj dat
  a odpojované zdroje dat do seznamu nepatří. Nejvýš 1000 položek, víc
  je `INVALID_PARAMS`.
- **U61** — **Kdy webová strana volá:** portál po každém úspěšném načtení
  `my-datasources` (i při pollingu a po odpojení), jen když má
  capability `hosting`. `logout()` pošle `{ items: [] }`, když má
  capability `hosting`, bez ohledu na zdroj dat. Aplikace volání odjinud
  než z hostingu odmítne `NOT_SUPPORTED`. Chyby mostu webová strana
  **tiše ignoruje**, protože jde o doplněk aplikace a portál funguje dál.
  Opakované stejné seznamy neodfiltrovává, to dělá aplikace.
- **U62** — **Povolené originy (D52)** v §2.1 jsou:
  - adresy přidaných hostingů,
  - originy zdrojů dat z jejich seznamů,
  - ručně přidané zdroje dat.

  **Jen `https`**, i ve vývojovém sestavení. Odstavec o ručních `http`
  adresách zanikne. V §1 → Co je ve verzi 1 se řádek „zdroj dat mimo
  hosting s ručně zadanou adresou“ přesune do verze 1. V §1 → Zařízení
  a zdroje dat bude věta, že na hostingu je jeden origin jeden zdroj dat
  a mimo něj platí totéž pravidlo jako ve webové aplikaci.
- **U63** — **Navigace mezi zdroji dat** je chování aplikace, ne metoda
  mostu. `window.open` nebo odkaz s `target=_blank` na zdroj dat ze
  seznamu (např. Vstoupit na portálu) přepne aplikace v témže okně na
  tento zdroj dat. Nové okno ani list neotevře. Navigace hlavního rámce
  (přihlášení přes hosting a návrat) zůstává ve stejném WebView. Webová
  strana se kvůli tomu nemění, v §2.1 přibude odstavec.
- **U64** — **Vyhrazené klávesové zkratky aplikace**, nový §2.7:
  - aplikace bere ⌘O (Otevřít zdroj dat…), ⌘1–⌘9 (připnuté zdroje dat),
    ⌘N (nové okno), ⌘W, ⌘, (Nastavení), ⌘Q, ⌘R, ⌘[ a ⌘] (zpět a vpřed)
    a ⌘+, ⌘− a ⌘0 (zvětšení),
  - webová aplikace je s `metaKey` ani `ctrlKey` nepoužívá,
  - ⌘K / Ctrl+K patří paletě příkazů webové aplikace a aplikace ho
    nepoužije.

  Seznam je v `contract.js` jako `NATIVE_RESERVED_SHORTCUTS` a test
  ověří, že klávesa palety mezi nimi není (pojistka proti budoucí
  kolizi v obou směrech).
- **U65** — **Simulace a stránka Most:** simulace má capability `hosting`
  a `hosting.dataSources` přijme z jakékoli stránky, protože simulace
  hosting nerozlišuje. Poslední seznam si drží ve stavu simulace.
  Stránka Most ve vývojářském dashboardu ho ukáže (čas, počet položek,
  tabulka) a má tlačítko „Poslat zkušební seznam“ se syntetickými
  položkami `test-test-test-test`.

## Rozsah

- Kontrakt `docs/native-bridge.md` podle U59–U64: §1, §2.1, §2.5, nový
  §2.7, nový §3.10 `hosting.dataSources`, §9 (bezpečnost: kdo smí seznam
  poslat a že rozšiřuje povolené originy), §9a, §10 (řádek task 9),
  §11 (historie: přidání metody a capability verzi nemění §2.4; změna
  povolených originů je chování aplikace, verze beze změny).
- `frontend/src/native/contract.js`: `hosting` v `CAPABILITIES`, metoda
  ve výčtu metod, validátor `validateHostingDataSourcesParams(params)`
  (tvar U60, `https`, limit) a `NATIVE_RESERVED_SHORTCUTS`.
- `frontend/src/native/hostingList.js` (nový): `publishHostingList(items)`
  převede položky `my-datasources` na tvar U60 a vyfiltruje je podle U60.
  `clearHostingList()`. Obě volají most jen s capability `hosting` a chyby
  polykají (U61). Čistý převod `toBridgeItems(items)` je samostatná
  funkce kvůli testům.
- `PortalContent.svelte`: po úspěšném `load()` (i pollingu) zavolat
  `publishHostingList`. `api/auth.js` `logout()`: `clearHostingList()`
  před přesměrováním, bez čekání na odpověď mostu déle než 1 s.
- Simulace `mock/install.js` a `mock/state.js` podle U65, stránka Most.
- Server se nemění.

## Testy

- `contract.js`: validátor parametrů (platné, chybějící pole, `http`
  adresa, víc než 1000 položek, neznámé pole navíc = v pořádku podle
  §2.4); `NATIVE_RESERVED_SHORTCUTS` neobsahuje klávesu palety.
- `hostingList.js`: `toBridgeItems` (vyřadí `creating`, `failed`,
  `leaving`, převede `ds_id` → `dsId` a `url_app` → `url`, `stats` beze
  změny); bez capability most nevolá; chyba mostu se nepropaguje.
- Simulace: `hosting.dataSources` uloží seznam a vrátí `{}`; neplatný tvar
  `INVALID_PARAMS`. Simulace sama sebe kontroluje validátory jako dosud.
- `npm test`, `npm run check:i18n`, `npm run build`, kontroly CSS.

## Dokumentace

- `docs/native-bridge.md` podle Rozsahu.
- `docs/frontend.md` kap. 13.5 (most): `hostingList.js`, vyhrazené
  zkratky. Do oddílu o klávesových zkratkách odkaz na §2.7.
- `docs/hosting.md` §6: portál v nativní aplikaci předává seznam mostem
  (jedna věta + odkaz).

## Commity

1. `docs(native): seznam zdrojů dat z hostingu, povolené originy a vyhrazené zkratky v kontraktu (#177 D50–D58, U59–U64)`
2. `feat(native): portál předává seznam zdrojů dat mostem, simulace a stránka Most (#177 U59–U61, U65)`
3. `docs(tasks): task 9a hotový (#177)`. Hlavička Stav +
   `python3 scripts/tasks-index.py` (lze sloučit s commitem 2).

## Hotovo když

- [x] Kontrakt popisuje `hosting.dataSources`, capability `hosting`,
      povolené originy podle D52, navigaci mezi zdroji dat (U63)
      a vyhrazené zkratky (§2.7). Historie změn má řádek.
- [x] Portál se simulací mostu po načtení pošle seznam a stránka Most ho
      ukáže. Odhlášení pošle prázdný seznam.
- [x] Bez mostu (běžný prohlížeč) se portál chová přesně jako dřív.
- [x] `npm test`, `npm run check:i18n`, `npm run build` a kontroly CSS
      prošly.

## Odchylky od zadání

- **`stats` nese i `collected_at`** (proti U60 `{ alerts, mail }`):
  `my-datasources` vrací u počtů i čas snímku a portál odznak ze snímku
  staršího než hodina nekreslí. `toBridgeItems` posílá `stats` beze změny
  a kontrakt §3.10 pole popisuje, aby aplikace neukazovala zastaralé
  odznaky. Validátor `collected_at` nevyžaduje.
- **Položka bez adresy `https` se vyřadí už na webové straně**
  (`toBridgeItems`): vývojový hosting na `http` nebo prázdné `url_app` by
  jinak shodily celý seznam na `INVALID_PARAMS`.
- **Pořadí chyb aplikace** je v §3.10 výslovně: nejdřív stránka
  (`NOT_SUPPORTED`), pak parametry (`INVALID_PARAMS`) — aplikace nečte
  seznam od stránky, které nevěří.
- **§2.7: vyhrazená je klávesa jen s ⌘**, kombinace s ⌥ ne — editor
  formátovaného textu má ⌘⌥2, ⌘⌥3 a ⌘⌥0 (nadpisy, odstavec). V seznamu
  `NATIVE_RESERVED_SHORTCUTS` je vedle `+` i `=` (tatáž klávesa bez
  Shiftu).
- **Klávesa palety** byla literál v `AppShell.svelte`; aby ji měl test
  s čím porovnat, je v novém `utils/paletteShortcut.js`
  (`PALETTE_SHORTCUT_KEY`, `isPaletteShortcut`).
- **`contract.js` má nový výčet `METHODS`** — zadání mluví o „výčtu
  metod“, ten ale držela jen simulace (`KNOWN_METHODS`); teď ho bere
  z kontraktu.
- **Seznam se neposílá po místní úpravě portálu** (odpojení, nový
  požadavek mění `items` bez dotazu na server): U61 říká „po načtení“,
  pošle ho nejbližší načtení (polling po 15 s běží v obou případech).
- **Simulace:** poslední seznam je v `localStorage` pod vlastním klíčem
  `shpd_native_mock_hosting_list` (stránka Most ho čte z úložiště,
  simulace v dashboardu neběží) a uložený stav má `version` — starší stav
  bez capability `hosting` ji dostane při načtení. Panel simulace
  v aplikaci má navíc řádek o posledním seznamu.
- **Tlačítko „Poslat zkušební seznam“** je na stránce Most jen s mostem,
  který nabízí capability `hosting` — v běžném prohlížeči dashboard most
  nemá. Aplikace má z dashboardu odpovědět `NOT_SUPPORTED` (stránka není
  portál hostingu) a stránka to tak vykládá.
- Nad rámec Dokumentace: řádek kontraktu v `CLAUDE.md`, popis stránky
  Most v `docs/frontend.md` a text nápovědy stránky Most (aplikace bere
  jen `https` a origin se nepřidává ručně).
- Commit 3 je sloučený s commitem 2.

Ověřeno: `npm test` (938), `npm run check:i18n`, `npm run build`, tři
kontroly CSS; v headless Chromiu přes `127.0.0.1` portál se simulací
(seznam po načtení i po pollingu, jen aktivní `https` položky), stránka
Most (tabulka, obnova událostí `storage`, zkušební seznam proti maketě
mostu), odhlášení s prázdným seznamem a portál bez mostu beze změny.
Se skutečnou aplikací ověří až task 9b.
