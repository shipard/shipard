# Vazby portálu hostingu podle identit zdrojů dat

**Stav:** hotovo — 2026-12-14, #44 D12–D14; navazuje na `users-invite-identity.md`; odchylky a ověření na konci

> Task pro Claude Code (4 commity + dokumentace). Issue #44, rozhodnutí D5 (komentář
> 2026-12-10) a D12–D14 (komentář 2026-12-14). **Předpoklad:** hotový task
> `tasks/users-invite-identity.md` — služba `UserIdentities`, evidence
> událostí identit (cesta `portal` je tam už v číselníku) a CLI
> `user-identity-list` / `user-identity-unlink`.

## Problém

- `hosting_core_ds_users` dnes plní confirm agenta (vazba vlastníka, U1)
  a ruční formulář admina hostingu. Ruční vazba ve zdroji dat nic
  neprovisionuje — uživatel vidí kartu na portálu, ale přihlásit se nemůže
  (případ z popisu #44).
- Po tasku jádra se Shipard účet ke zdroji dat připojuje pozvánkou
  a správce ho může odpojit. Hosting se o tom nedozví: karta na portálu
  chybí, nebo naopak zůstane po odpojení.
- Self-service limit `hosting.selfService.maxOwned`
  (`HostingPortalController`) počítá **všechny** vazby uživatele, ne
  vlastněné zdroje dat. S vazbami podle identit by se do limitu počítaly
  i cizí zdroje dat, kam je člověk jen pozvaný.

## Rozhodnutí (potvrzená 2026-12-14, #44)

- ✓ **D1** — hosting o uživatelích zdroje dat neví; nedostane jejich
  loginy, jména ani e-maily.
- ✓ **D5** — vazby na portálu zrcadlí identity zdrojů dat; plní je jen
  agent; výjimkou zůstává vlastník při založení (U2); odpojení jde z obou
  stran stejným kanálem.
- ✓ **D12** — agent za každý zdroj dat pošle snímek `(issuer, sub, role)`
  aktivních uživatelů s identitou hostingu, role podle `is_admin`. Hosting
  přijme jen svůj issuer a snímkem nahradí vazby zdroje dat. Kadence jako
  u statistik, po změně identity hned.
- ✓ **D13** — ruční přidání vazby zaniká, viewer vazeb je jen ke čtení.
  Vazbu vlastníka zakládá confirm dál. Před nasazením se vypíšou vazby bez
  identity (první snímek by je smazal).
- ✓ **D14** — odpojení z portálu: požadavek na hostingu, agent ho ve zdroji
  dat provede službou z D11 (cesta `portal`), vazba zmizí s dalším snímkem.

## Před implementací přečti

- `docs/hosting.md` §4, §5.2 (agent, stats push jako vzor), §5.4, §6
- `docs/auth.md` → výjimky fail-closed (nová akce `hostingServer`),
  pozvánka a `UserIdentities` (z tasku jádra)
- `docs/table-definitions.md` → `systemManaged`
- kód: `src/Core/Server/HostingSyncRunner.php`,
  `src/Command/DataSource/HostingStatsCommand.php` (vzor příkazu s `--json`),
  `src/Api/Controller/HostingServerController.php` (`reconcile`, `confirm`,
  `stats`, `statsWanted`), `src/Api/Controller/HostingPortalController.php`,
  `modules/hosting/core/src/DsUsersViewer.php`, `DsUsersForm.php`,
  `modules/hosting/core/tables/hosting_core_ds_users.jsonc`,
  `frontend/src/components/portal/PortalContent.svelte`,
  `frontend/src/api/portal.js`

## 1. Snímek identit ve zdroji dat (D12)

**Příkaz jádra** `shpd-ds hosting-identities --json`
(`src/Command/DataSource/HostingIdentitiesCommand.php`, vzor
`hosting-stats`): najde v politice `auth` provider `shipard-id`
(`HostingSyncRunner::PROVIDER_ID` — konstantu sdílet, ne opisovat) a vypíše
jediný JSON objekt:

```json
{"issuer": "https://…/api/v1/_hosting/oidc", "users": [{"sub": "12", "role": "admin"}]}
```

- `users` = identity s issuerem provideru u uživatelů `is_active = 1`
  a `is_system = 0`; `role` = `admin` při `is_admin`, jinak `member`.
  Nic dalšího (login, jméno, e-mail) nejde ven.
- Bez provideru `shipard-id`: `{"issuer": null, "users": []}`.
- Čtení identit přes `UserIdentities` (nová metoda pro snímek podle
  issueru), ne vlastním dotazem.

**Značka změny.** `UserIdentities::link()` a `unlink()` po zápisu založí
prázdný soubor `tmp/hosting-identities.changed` v adresáři zdroje dat
(selhání zápisu značky = jen varování v logu, nikdy chyba připojení).
Změna `is_active` / `is_admin` značku nezakládá — projeví se pravidelným
snímkem.

**Odpojení podle issueru a subjectu** (pro D14):
`user-identity-unlink` z tasku jádra rozšířit o výběr
`--issuer=<…> --subject=<…>` místo id a o `--via=portal` (výchozí `cli`;
jiné hodnoty odmítnout). S `--json` vypíše `{"status": "ok"}`,
`{"status": "notLinked"}` (identita neexistuje — pro agenta úspěch),
nebo `{"status": "refused", "reason": "lastAdmin"}`.

Commit: `feat(auth): snímek identit hostingu a odpojení podle subjectu (#44)`

## 2. Hosting: příjem snímku a vazby (D12, D13)

**Tabulka** `hosting_core_ds_users`:

- `"systemManaged": true` — generické CRUD odmítne založení i smazání.
- Nové sloupce `leave_requested_at` (datetime null) a `leave_error`
  (varchar(40) null) pro D14 (krok 4).
- Unikátní index `unq_user_data_source` už existuje.

**Endpoint** `POST /_hosting/server/ds-users` (akce `dsUsers`
v `HostingServerController`, klíč serveru `shpd_hk_` jako ostatní akce;
výjimka v `AuthMiddleware::EXEMPT` pod `hostingServer` — **řádek
v `AuthMiddlewareTest::testExemptRoutesAreAnExplicitList` a tabulka
v `docs/auth.md`**):

```json
{"dryRun": false,
 "dataSources": [{"ds_id": "…", "issuer": "…", "users": [{"sub": "12", "role": "admin"}]}],
 "leaveResults": [{"ds_id": "…", "sub": "12", "status": "ok|notLinked|refused", "reason": "lastAdmin"}]}
```

Pravidla na jednom místě — služba `Shipard\Module\Hosting\Core\DsUsers\DsUserMirror`
(jediný zápis do `hosting_core_ds_users` vedle `confirm`; `confirm` ji
volá pro vazbu vlastníka):

- Zdroj dat musí patřit ověřenému serveru a mít `lifecycle = active`,
  jinak se přeskočí s varováním v logu.
- `issuer` musí být byte-exact shodný s nastavením `hosting.oidc.issuer`
  (D12 hostingu). Jiný issuer = varování a zdroj dat se přeskočí
  (vazby se nemění). `issuer: null` = zdroj dat bez Shipard účtu →
  všechny jeho vazby pryč.
- `sub` = id uživatele hostingu (řetězec číslic) existujícího
  v `core_system_users` a ne-systémového; jinak se položka přeskočí
  s varováním.
- Nahrazení: chybějící vazba vznikne (role ze snímku), existující dostane
  roli ze snímku, vazba, která ve snímku není, se **smaže** (vazby jsou
  odvozená data; `last_entered` se tím ztrácí — přijato). Vazba
  s `leave_requested_at`, jejíž uživatel ve snímku je, zůstává
  s požadavkem (agent ho ještě neprovedl).
- `dryRun: true` nic nezapíše a vrátí plán: počty a seznam
  `{ds_id, user, change: add|role|remove}`.
- Odpověď `{ok, accepted, added, updated, removed}` (s `dryRun` navíc
  `plan`).

**Kadence** — v `reconcile` odpovědi nový příznak `users_wanted` se
stejným pravidlem jako `stats_wanted` (nejstarší snímek vazeb serveru
starší než `STATS_FRESH_MINUTES`). Čas posledního snímku: sloupec
`users_synced_at` na `hosting_core_data_sources` (zapisuje
`DsUserMirror` i při beze změny).

**Viewer a formulář (D13)**: `DsUsersViewer::getToolbarActions()` → `[]`
a detail bez úprav; registraci `DsUsersForm` z `module.jsonc` odebrat
a třídu smazat. V detailu vazby ukázat `leave_requested_at` /
`leave_error`, jsou-li.

**Limit vlastněných zdrojů dat**: `HostingPortalController` počítá
`max_owned` podle `hosting_core_data_sources.owner` (aktivní, živé), ne
podle vazeb.

Commit: `feat(hosting): vazby portálu podle snímku identit zdrojů dat (#44)`

## 3. Agent (D12, D13)

`HostingSyncRunner::run()` po stats pushi:

- Seznam zdrojů dat ke snímku = všechny z inventury, když
  `users_wanted` nebo `--users`, jinak jen ty se značkou
  `tmp/hosting-identities.changed`.
- Pro každý: `shpd-ds hosting-identities --json` (vzor `pushStats` —
  selhání = přeskočit a log, **nikdy neposlat prázdný snímek za chybu**),
  jedním `POST …/ds-users`. Značku smazat až po úspěšné odpovědi.
- Výsledky požadavků na odpojení (krok 4) jdou v tomtéž volání.
- `--dry-run` agenta: snímek sebere a pošle s `dryRun: true`, vypíše
  plán (bez id uživatelů zdrojů dat — jen `ds_id`, id uživatele hostingu
  a změna). Tím se před nasazením vypíšou vazby bez identity (D13).
- Nová volba `--users` (vynutit snímek všech), nápověda příkazu
  a `docs/cli.md`.

Commit: `feat(hosting): agent posílá snímek identit a plní vazby portálu (#44)`

## 4. Odpojení z portálu (D14)

- Portál: na kartě aktivního zdroje dat akce **Odpojit můj účet**
  s potvrzením (věta: přestanete se do zdroje dat přihlašovat Shipard
  účtem, vrátit to jde jen novou pozvánkou od správce zdroje dat).
  `POST /_hosting/portal/leave-datasource` `{id}` (session, `portalGuard`;
  jen vlastní vazba) nastaví `leave_requested_at`, vynuluje `leave_error`.
  Karta s požadavkem se ukazuje ztlumeně s textem „Odpojuje se…“ bez
  vstupu; s `leave_error` = karta normálně a hláška (poslední správce:
  „Jste posledním správcem zdroje dat — předejte správu jinému
  uživateli, nebo si nastavte heslo.“).
- Hosting: `reconcile` odpověď nese `leave: [{ds_id, issuer, sub}]`
  pro vazby serveru s `leave_requested_at`.
- Agent: pro každou položku `shpd-ds user-identity-unlink --issuer=…
  --subject=… --via=portal --yes --json` ve zdroji dat; výsledek do
  `leaveResults` (krok 3). Úspěch (`ok`, `notLinked`) vazbu smaže,
  `refused` vynuluje požadavek a zapíše `leave_error = lastAdmin`.
  Značka změny zajistí čerstvý snímek hned.
- Texty portálu cs + en (`npm run check:i18n`).

Commit: `feat(hosting): odpojení zdroje dat z portálu (#44)`

## 5. Dokumentace a nápověda

- `docs/hosting.md`: §4 (vazby = snímek, sloupce, `systemManaged`),
  §5.2 nový krok 4 agenta (snímek, značka, `users_wanted`, odpojení),
  kontrakt `POST /_hosting/server/ds-users` a `leave` v `reconcile`,
  §6 portál (odpojení, limit podle vlastníka), poznámka „vazby plní jen
  agent“ (výjimka confirm vlastníka; staré zdroje dat #191 D26 odložené).
- `docs/auth.md`: výjimka `hostingServer.dsUsers`.
- `docs/cli.md` + `CLAUDE.md`: `hosting-identities`, rozšíření
  `user-identity-unlink`, `hosting-sync --users`.
- Nápověda z tasku jádra: odstavec o Shipard účtu a portálu.
- Stav tasku, `python3 scripts/tasks-index.py`.

## Testy

- `HostingIdentitiesCommand` — jen aktivní ne-systémoví s issuerem
  provideru, role, bez provideru `issuer: null`; výstup nenese nic navíc.
- Značka změny — link / unlink ji založí, selhání zápisu nevyhodí.
- `user-identity-unlink` podle issueru a subjectu — ok / notLinked /
  refused, `--via=portal` v evidenci událostí.
- `DsUserMirror` — přidání, změna role, smazání, cizí server, neaktivní
  lifecycle, jiný issuer (beze změny), `issuer: null` (vše pryč),
  neznámý `sub`, `dryRun` nic nezapíše, vazba s požadavkem na odpojení,
  `confirm` jde přes službu.
- `HostingSyncRunner` — výběr zdrojů dat podle `users_wanted` / značky,
  selhání příkazu = zdroj dat se neposílá, značka smazaná jen po úspěchu,
  `--dry-run` posílá `dryRun: true`, odpojení a `leaveResults`.
- Portál — `leave-datasource` jen vlastní vazba, karta s požadavkem
  a s chybou, `max_owned` podle vlastníka.
- `AuthMiddlewareTest`, generické CRUD nad vazbami = 405.

## Ověření (vývojový server, hosting a zdroje dat `free`)

1. Před nasazením kroku 2 na hostingu: `hosting-sync --dry-run` (po
   kroku 3) vypíše plán; vazby „remove“ bez identity srovnat pozvánkou.
2. Pozvánka z tasku jádra → připojení Shipard účtu → po dalším běhu
   agenta (značka) je karta na portálu s rolí podle `is_admin`.
3. Správce zdroje dat účet odpojí → karta zmizí po dalším běhu.
4. Odpojit můj účet na portálu → po běhu agenta identita ve zdroji dat
   chybí (událost `portal`) a karta zmizela; poslední správce bez hesla
   → karta zůstala s hláškou.
5. Viewer vazeb bez Přidat; generické `POST` na tabulku = 405.

## Hotovo když

- [x] `hosting-identities`, značka změny, odpojení podle subjectu
- [x] `POST /_hosting/server/ds-users`, `DsUserMirror`, `users_wanted`, `systemManaged`, bez `DsUsersForm`
- [x] agent posílá snímky (kadence + značka, `--users`, `--dry-run` s plánem)
- [x] odpojení z portálu přes agenta, hláška posledního správce
- [x] `max_owned` podle vlastníka
- [x] `docs/hosting.md`, `docs/auth.md`, `docs/cli.md`, `CLAUDE.md`, nápověda, stav tasku, `tasks-index.py`
- [x] cílené testy, pak `vendor/bin/phpunit`, `npm test`, `npm run check:i18n`, `npm run build`

## Implementace (2026-12-14) — odchylky od zadání

- **Přepínač `hosting.dsUsers.mirror`** (Nastavení → Hosting, výchozí
  vypnuto): bez něj hosting každý snímek zpracuje jako `dryRun` — vrátí
  plán, nic nezapíše a `users_wanted` je `false`. Nasazení kódu tak samo
  žádnou vazbu nesmaže; zapíná se až po kontrole plánu z
  `hosting-sync --dry-run`. Výsledky odpojení se zpracují i při vypnutém
  přepínači.
- **Hosting mezi nasazením a `ds-upgrade`** (`DsUserMirror::schemaReady()`):
  bez nových sloupců reconcile neposílá `users_wanted` ani `leave`,
  `ds-users` a `leave-datasource` vracejí 404 a `my-datasources` sloupce
  odpojení nečte. Agent krok identit pouští jen proti hostingu, který
  klíč `users_wanted` vrací — starší hosting pozná stejně.
- **Formulář vazeb** nahradila třída dokumentu `DsUserLinkDocument`
  (uložení odmítne kódem `system_managed`) — bez ní by tabulka dostala
  automatický formulář. `systemManaged` samo zavírá jen generické CRUD.
- **Agent čte celý stdout příkazu** zvlášť od stderr (do 4 MiB) — snímek
  většího zdroje dat by se do dosavadního konce výstupu nevešel.
- **Čerstvost snímku** se počítá jen nad aktivními zdroji dat, které
  server v reconcile ohlásil; `users_synced_at` se zapíše i u snímku
  s jiným issuerem (jinak by ho hosting chtěl každý běh znovu).
- **Odpojení**: `leaveResults` mění jen vazbu s čekajícím požadavkem;
  požadavek na zdroj dat, který na serveru není, zůstává a agent ho
  loguje; po odpojení jde čerstvý snímek zdroje dat v tomtéž běhu
  (značka změny). Dávka `ds-users` nese nejvýš 50 zdrojů dat.
- **Odmítnutí odpojení** zůstává na kartě, dokud uživatel nepožádá znovu
  (žádost ho smaže). Jiný důvod než poslední správce se ukládá jako
  `refused` a karta ukáže obecnou větu.
- **Důvěra** beze změny: agent issuer z požadavku na odpojení neověřuje
  proti poskytovateli zdroje dat — hlídá jen tvar (`ds_id`, URL issueru,
  číselný `sub`) a skládá argumenty příkazu bez shellu.

## Ověřeno na vývojovém serveru (2026-12-14)

Hosting `gn5c` a zdroj dat `vlm9` (oba `free`); agent v procesu nad
vlastním adresářem zdrojů dat (server nemá sekci `hosting`
v `server.json`), požadavky portálu přes controller v procesu.

1. Přepínač vypnutý: snímek se značkou → hosting vrátil plán (1 `add`),
   nic nezapsal, značka smazaná.
2. Přepínač zapnutý: vazba druhého uživatele vznikla s rolí člen;
   `user-set-admin` + `hosting-sync --users` → role správce.
3. `user-identity-unlink <id>` ve zdroji dat → značka → vazba zmizela.
4. Odpojit z portálu (jeden ze dvou správců) → identita ve zdroji dat
   pryč s událostí `portal`, vazba smazaná; cizí a neznámý zdroj dat 404.
5. Poslední správce bez hesla → `refused` / `lastAdmin`, vazba zůstala
   s chybou a `my-datasources` ji vrací.

Karta portálu (akce, potvrzení, „Odpojuje se…“, hláška posledního
správce) v headless prohlížeči na šířce 1280 a 390 px s podvrženým API.
Přihlášený průchod portálem v prohlížeči a běh agenta z cronu se sekcí
`hosting` v `server.json` zbývá na člověku.

## Mimo rozsah

- Žádost uživatele o připojení tlačítkem z portálu (D3, další fáze).
- Pozvánky na hosting od správců zdrojů dat a otevřená registrace (D6).
- Podmínky používání a evidence souhlasu (D7).
- Vazby starých zdrojů dat (`hosting.legacy`, #191 D26 odložené D31).
- Centrální gating přihlášení přes vazby (OP zůstává čistě identitní,
  `docs/hosting.md` §5.4).
