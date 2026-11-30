# Přihlášení v API fail-closed — bez hlavičky jen výjimky (bezpečnostní oprava)

**Stav:** částečně — kód, testy a dokumentace hotové 2026-11-30 (3 commity); ověřeno: body 1–3 na zdroji dat `free`, proklikání sady s přihlášením (`dataset-e2e`, 20 karet), v headless prohlížeči feed, mřížka a panel příloh; zbývá ruční ověření v Chromu / Safari / aplikaci na Macu (body 4–6: nová záložka, obnova tokenu, odhlášení, simulace mostu) a nasazení; veřejná issue až po nasazení (D5)

> Task pro Claude Code (3 commity). **Bezpečnostní oprava — přednost před
> ostatními tasky.** Pořadí commitů je záměrné: nejdřív frontend (přílohy
> přes `fetch`), pak middleware — každý commit sám o sobě funguje.
> Veřejná issue vznikne až po nasazení (D5); do té doby se na chybu
> v issues ani komentářích neodkazuje.

## Problém

- `AuthMiddleware::handle()` vrací `AuthContext::anonymous()` pro požadavek
  **bez hlavičky `Authorization`** (a pro prázdný Bearer) u **jakékoli**
  routy, nejen u výjimek v `isExempt()`. Globální kontrola přihlášení
  v `public/index.php` chybí; přihlášení kontrolují jen controllery, které
  si to udělají samy (`overview`, `statusItems`, `mcp`, registrace
  zařízení, `printJobs`, příjem pošty a import odeslané pošty přes API
  klíč, portál hostingu…). Takhle se to chová od zavedení REST API.
- Ověřeno 2026-11-30 na vývojovém serveru ve zdroji dat `free`, bez
  hlavičky:
  - `GET /base_persons_persons` → 200 se záznamy;
  - `GET /_ui/dashboard`, `/_ui/navigation`, `/_ui/settings/navigation`,
    `/_ui/section-badges` → 200;
  - `DELETE /base_persons_persons/999999999` → 404 — požadavek dojde až
    k logice mazání;
  - `GET /_attachments/1/download` → 200 (PDF),
    `GET /_attachments/1/thumbnail` → 200 (JPEG) — přílohy jdou stáhnout
    podle pořadového čísla.
- **Frontend na tom závisí.** Přílohy načítá přímou adresou, tedy bez
  hlavičky: `thumbnailUrl`, `downloadUrl`, `inlineUrl`
  (`frontend/src/api/attachments.js`) a `attachmentUrl`
  (`frontend/src/api/exchange.js`) v `<img src>`, `<a href>`,
  `window.open` a `<iframe>` — `form/AttachmentPanel.svelte`,
  `viewer/AttachmentGrid.svelte`, `dashboard/FeedCardAttachment.svelte`,
  `exchange/PdfViewerPanel.svelte`. Tisky a reporty už jdou správně přes
  `getBlob()` (`api/client.js`, `fetch` s hlavičkou) do object URL
  (`viewer/PrintPreviewDialog.svelte`), stejně avatar
  (`stores/avatar.svelte.js`). Branding (`brandingUrl`) je veřejný záměrně
  (výjimka `app.brandingGet`).
- **`POST /_devices/challenge`** má jít bez session záměrně: podepsané
  účely zařízení session nenesou (`docs/native-bridge.md` §7.2); účel
  `register` controller pouští jen se session administrátora
  (`DevicePurpose::requiresAdminSession()`). Dnes funguje jen díky chybě
  výše — ve výjimkách není.
- Komentář v `public/index.php` (§6.5 „anonym dostane 401 dřív než
  informaci o stavu DS“) popisuje záměr, který kód neplní.

## Rozhodnutí (potvrzená 2026-11-30)

- **D1 — Middleware fail-closed.** Chybějící hlavička nebo prázdný Bearer
  u routy mimo `isExempt()` → 401 `UNAUTHORIZED`. Anonymní kontext jen pro
  výjimky; seznam výjimek je jediné místo, nová routa je bez přihlášení
  zavřená.
- **D2 — `devices.challenge` mezi výjimky.** Účel `register` dál jen se
  session administrátora (kontroluje controller) — test.
- **D3 — Přílohy v prohlížeči přes `fetch` s hlavičkou a object URL**
  (vzor tisky a avatar): náhledy, stažení, PDF v iframe, otevření v nové
  záložce. Bez cookies a bez podepsaných URL. Náhledy v malé cache,
  object URL se uvolní, když komponenta zmizí.
- **D4 — Testy proti návratu chyby:** middleware (výjimky projdou,
  reprezentativní cesty všech skupin Routeru bez hlavičky 401) a test
  použití ve frontendu (adresa API v `src` / `href` / `window.open` /
  `<iframe>` jen u výjimek, vzor `escapeUsage.test.mjs`).
- **D5 — Zveřejnění až po opravě:** commity se pushnou s opravou a hned
  nasadí; pak veřejná issue s popisem, rozsahem a datem opravy.

## Před implementací přečti

- `docs/auth.md`, `docs/rest-api.md` (úvod autentizace, veřejné endpointy
  `/_auth/*`, `/_app/*`), `docs/architecture.md` (pipeline, řádek
  `AuthMiddleware`), `docs/mcp-server.md` §2, `docs/native-bridge.md` §7.2,
  `docs/hosting.md` (výjimky hostingu)
- `src/Api/Middleware/AuthMiddleware.php`
  + `tests/Unit/Api/Middleware/AuthMiddlewareTest.php`,
  `src/Api/Middleware/RateLimitMiddleware.php` (anonymní bucket),
  `public/index.php` (§6 Auth, §6.5), `src/Api/Router.php`,
  `src/Api/Controller/DevicesController.php` (`challenge`,
  `requireAdminSession`), `McpController.php`, `StatusItemsController.php`
- Frontend: `api/client.js` (`getBlob`, `tryRefresh`),
  `api/attachments.js`, `api/exchange.js`, `api/app.js`
  (`brandingUrl`, nepoužitý `avatarUrl`), `utils/download.js`,
  `stores/avatar.svelte.js`, `viewer/PrintPreviewDialog.svelte`,
  `form/AttachmentPanel.svelte`, `viewer/AttachmentGrid.svelte`,
  `dashboard/FeedCardAttachment.svelte`, `exchange/PdfViewerPanel.svelte`,
  `tests/Unit/escapeUsage.test.mjs` (vzor testu použití)

## 1. Přílohy přes `fetch` (D3, D4)

- **API:** v `api/attachments.js` místo stavitelů adres funkce, které
  vrátí blob přes `getBlob()` (hlavička, obnova tokenu při 401) — návrh
  `fetchThumbnail(id, width)` a `fetchAttachment(id, {inline})`.
  `thumbnailUrl`, `downloadUrl`, `inlineUrl`, `attachmentUrl`
  (`api/exchange.js`) a nepoužitý `avatarUrl` (`api/app.js`) zaniknou.
- **Object URL na jednom místě** (návrh `utils/attachmentObjects.js`):
  - náhledy v cache podle `id:šířka` s horní mezí (LRU, řádově stovky
    položek), při vyřazení `URL.revokeObjectURL`;
  - plný soubor (PDF v iframe, obrázek v plné velikosti) jen na dobu
    zobrazení — uvolní ho cleanup `$effect`, změna přílohy i zavření.
- **Náhled jako komponenta** (návrh `ui/AttachmentThumb.svelte`):
  `<img>` z object URL, zástupný stav během načítání a chyby jako dnes;
  použijí ho `AttachmentPanel`, `AttachmentGrid` a `FeedCardAttachment`.
- **Stažení** přes `utils/download.js` (blob → soubor pod názvem přílohy)
  místo `window.open(downloadUrl)` a `<a href={downloadUrl}>`; tlačítko
  nebo odkaz s obsluhou kliknutí, přístupný z klávesnice.
- **Otevření v nové záložce** (PDF a obrázky, dnes `href={inlineUrl}`):
  okno otevřít synchronně v obsluze kliknutí (blokování vyskakovacích
  oken), adresu nastavit po načtení blobu; object URL uvolnit se
  zpožděním. Ověřit v Chromu, Safari a v aplikaci na Macu (WKWebView);
  kde nová záložka nejde, spadnout na stažení.
- **PDF v iframe** (`AttachmentGrid` režim `full`, `PdfViewerPanel`):
  `src` = object URL, uvolnit při změně a zániku.
- **Test použití** `frontend/tests/Unit/apiUrlUsage.test.mjs` (D4): projde
  zdroje aplikace (bez `src/dev/`) a hlídá, že
  - z `api/*.js` se neexportuje stavitel adresy API (`export function
    …Url(`) mimo vyjmenované výjimky s důvodem — `brandingUrl` (výjimka
    `app.brandingGet`), `oidcStartUrl` / `buildOidcStartUrl` (navigace na
    `/_auth/oidc/start`, výjimka);
  - řetězec `/_attachments/` se mimo `api/attachments.js` nevyskytuje.
- **Testy čistých funkcí** cache object URL (vyřazení, uvolnění).

Commit 1 (`fix(ui): přílohy se načítají s přihlášením přes fetch (D3, D4)`).

## 2. Middleware fail-closed (D1, D2, D4)

- `AuthMiddleware::handle()`: výjimka → anonymní kontext (beze změny);
  jinak chybějící hlavička nebo prázdný Bearer → 401 `UNAUTHORIZED`
  („Authentication required“). Neplatná hlavička a token beze změny.
- `isExempt()`: přidat `devices.challenge` s komentářem (D2). Ostatní
  výjimky beze změny.
  - **Provedeno jinak:** `devices.challenge` není prostá výjimka, ale routa
    s **nepovinným přihlášením** (`AuthMiddleware::OPTIONAL`) — bez hlavičky
    anonymní kontext, s hlavičkou ověřený. Výjimka hlavičku nečte vůbec
    a účel `register` posílá SPA se session administrátora; controller by
    ji nedostal a registrace zařízení by skončila 401.
  - Výjimky jsou deklarativní konstanta (`EXEMPT`, čte
    `AuthMiddleware::exemptRoutes()`), aby test držel celý výčet.
  - Holé `Bearer` (webový server ořezává koncové mezery) se bere jako
    prázdný Bearer.
  - `tools/video-runner` ověřoval session voláním `/_ui/navigation` bez
    hlavičky — posílá teď token jako aplikace.
- Komentáře, které popisují dnešní chování („AuthMiddleware vrací
  anonymous() bez tokenu, nezamítá“) — `McpController`,
  `StatusItemsController`, `public/index.php` §6 a §6.5 — upravit.
  Kontroly přihlášení v controllerech zůstávají jako druhá pojistka.
- **Testy** (`AuthMiddlewareTest`):
  - `testMissingAuthHeaderReturnsAnonymousContext` → bez hlavičky u běžné
    routy 401; prázdný Bearer totéž;
  - seznam výjimek jako explicitní očekávání (každá dvojice controller /
    akce z `isExempt()` bez hlavičky projde) — nová výjimka je vědomá změna
    testu;
  - reprezentativní routy všech skupin Routeru bez hlavičky → 401: CRUD
    (list, show, create, update, patch, delete), viewer, form, lookup,
    dashboard (index, sectionBadges, summary), `ui.navigation`, settings,
    přílohy (download, thumbnail, upload, patch, delete), chat, pošta,
    reporty, tisky, `printJobs`, `devices.register`, `statusItems`,
    `overview`, `mcp`, exchange, analýza, portál hostingu,
    `hostingOidc.approve`, `app.avatarGet`, `app.brandingUpload`;
  - `devices.challenge` bez hlavičky projde middlewarem; účel `register`
    bez session administrátora controller odmítne (test controlleru).
- Rate limit: anonymní bucket teď počítá jen výjimky — beze změny kódu,
  jen ověřit, že `RateLimitMiddlewareTest` projde.

Commit 2 (`fix(auth): požadavek bez přihlášení odmítne middleware, výjimky jen v isExempt (D1, D2, D4)`).

## 3. Dokumentace

- `docs/auth.md` — nový oddíl **Přihlášení v API je fail-closed**: bez
  hlavičky jen výjimky z `isExempt()` (výčet s důvodem), jak se přidává
  výjimka (rozhodnutí, test, dokumentace), přílohy ve frontendu přes
  `fetch`.
- `docs/rest-api.md` — úvod autentizace (bez hlavičky 401 mimo výjimky),
  `POST /_devices/challenge` mezi veřejnými.
- `docs/architecture.md` (pipeline a řádek `AuthMiddleware`),
  `docs/mcp-server.md` §2, `docs/native-bridge.md` §7.2.
- `docs/frontend.md` — soubory z API (přílohy, tisky, reporty, avatar) se
  načítají přes `getBlob()` do object URL; adresa API v `src` / `href`
  jen u výjimek (test `apiUrlUsage.test.mjs`).
- `CLAUDE.md` — krátké pravidlo: nová routa je bez přihlášení zavřená,
  výjimka = `isExempt()` + test + `docs/auth.md`; ve frontendu žádná
  adresa API v `src` / `href` mimo výjimky.

Commit 3 (`docs(auth): přihlášení v API je fail-closed (D1–D4)`).

## Ověření

Na vývojovém serveru ve zdroji dat `free`:

1. Bez hlavičky → 401 (skript s výpisem tabulky cesta / kód): CRUD list,
   show a delete neexistujícího záznamu (401, ne 404), dashboard,
   badge sekcí, navigace aplikace i Nastavení, přílohy (download,
   thumbnail), stavový řádek, přehled, MCP.
2. Výjimky dál bez přihlášení: `/_app/info`, manifest, branding, login
   (špatné heslo = chyba přihlášení, ne 401 z middlewaru), OIDC start,
   zapomenuté heslo, OpenAPI (je-li veřejné), `POST /_devices/challenge`
   s účelem `self` pro neznámé zařízení (`DEVICE_UNKNOWN`, ne 401).
3. Prázdný Bearer: u výjimek anonymně, jinde 401.
4. Přihlášený v prohlížeči (Chrome, Safari, aplikace na Macu): náhledy
   v panelu příloh, v mřížce a na kartách feedu, PDF v mřížce a v náhledu
   dokladu z pošty, stažení, otevření v nové záložce; po vypršení session
   se token obnoví a náhledy se načtou.
5. Po odhlášení se nic z příloh nenačte.
6. Simulace mostu (`NativeMockPanel`): registrace a synchronizace
   zařízení projdou (výzva je výjimka).
7. Celá sada PHPUnit, `npm test`, `npm run build`, kontroly CSS a i18n.

## Hotovo když

- [x] přílohy (náhledy, stažení, PDF v iframe, nová záložka) jdou přes
      `fetch` s hlavičkou; stavitelé adres příloh a `avatarUrl` zanikli;
      object URL se uvolňují — testy čistých funkcí
- [x] `apiUrlUsage.test.mjs` hlídá adresy API ve frontendu
- [x] middleware bez hlavičky a s prázdným Bearer vrací 401 mimo výjimky;
      `devices.challenge` je výjimka, `register` dál jen se session
      administrátora — testy
- [x] komentáře a dokumentace podle kroků 2 a 3
- [ ] ověřeno podle oddílu Ověření (body 1–6) — body 1–3 hotové;
      body 4–6 v prohlížeči zbývají člověku
- [x] celá sada PHPUnit, `npm test`, `npm run build` a kontroly lokálně
      zelené

## Mimo rozsah

- Cookies, podepsané URL a OAuth pro MCP (D3).
- Oprávnění přihlášených uživatelů uvnitř controllerů (kdo smí co číst
  a měnit) — samostatná revize.
- Pole `thumbnail_url` v odpovědi seznamu příloh zůstává (frontend ho do
  `src` nedává).

## Nasazení a zveřejnění (člověk, D5)

- Pushnout až s opravou (včetně dřívějších nepushnutých commitů) a hned
  nasadit na testovací server a testovací hosting; tam znovu spustit web
  až po nasazení.
- Po nasazení veřejná issue: co bylo špatně, od kdy, čeho se to týkalo,
  oprava a doporučení aktualizovat ostatní instalace.
