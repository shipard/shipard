# Pozvánka s volbou způsobu přihlášení a připojení účtu

**Stav:** částečně — kroky 1 (služba identit, evidence událostí, CLI), 2 (připojení účtu pozvánkou na serveru, e-mail pozvánky), 3 (stránka pozvánky, nápověda) a 4 (způsoby přihlášení a Odpojit účet v detailu uživatele) hotové 2026-12-14; zbývá krok 5 (`docs/auth.md`, `docs/cli.md`, `CLAUDE.md`) a průchod se skutečným poskytovatelem v prohlížeči (#44 D8–D11; task jádra, hosting D12–D14 v samostatném tasku)

> Task pro Claude Code (5 commitů). Issue #44, rozhodnutí D1–D7 (komentář
> 2026-12-10) a D8–D14 (komentář 2026-12-14). Tento task je **obecná věc
> jádra** — o hostingu nic neví a funguje pro každý provider z `auth.providers`
> (Shipard účet, Entra, GitHub …). Navazuje task hostingu (D12–D14: snímek
> identit od agenta, vazby na portálu, odpojení z portálu), který použije
> službu a CLI z kroku 1.

## Problém

- Pozvánka (`POST /_users/{id}/invite`) umí jen nastavení hesla. Připojit
  Shipard účet (nebo jiný účet poskytovatele) jde jen v CLI
  `user-create --identity-*`, které zná `(issuer, subject)` předem — pro
  dalšího uživatele zdroje dat ho nikdo nezná.
- Provider `shipard-id` má `autoLinkEmail: false` (hosting U2), přihlášení
  účtem bez identity končí `oidc_no_account` s hláškou „Kontaktujte správce“,
  ale správce nemá čím pomoct.
- Správce v aplikaci nevidí, jaké účty jsou k uživateli připojené, a nemůže
  je odpojit. Připojení ani odpojení se nikam nezapisuje.
- Do `core_system_user_identities` dnes zapisují dvě místa
  (`IdentityMapper::linkIdentity()`, `UserCreateCommand`).

## Rozhodnutí (potvrzená 2026-12-14, #44)

- ✓ **D2** — Shipard účet je způsob přihlášení (identita), ne druh uživatele.
  Politiku způsobů nese stávající sekce `auth` v `main.json` (`local`
  + `providers`); nová politika se nezavádí.
- ✓ **D3** — účet poskytovatele se připojuje jen pozvánkou od správce, pro
  nového i existujícího uživatele; přihlášení s platným tokenem pozvánky je
  souhlas. Shoda e-mailu se nevyžaduje.
- ✓ **D4** — správce vidí, který účet se připojil, a může ho odpojit;
  připojení i odpojení se zapisují.
- ✓ **D8** — pozvánka nabízí všechny způsoby z politiky: heslo (je-li
  `local`) a tlačítko pro každý provider.
- ✓ **D9** — volba provideru založí OIDC transakci se záměrem připojení;
  token pozvánky se při startu jen ověří, spálí se v callbacku atomicky se
  zápisem identity. Účet připojený k jinému uživateli = chyba, pozvánka
  platí dál; připojený k témuž uživateli = úspěch beze změny. Po připojení
  je člověk přihlášený. Text e-mailu pozvánky je neutrální.
- ✓ **D10** — append-only evidence událostí identit (připojeno / odpojeno,
  kdo, jakou cestou, e-mail účtu v té chvíli); odpojená identita se z
  `core_system_user_identities` maže.
- ✓ **D11** — detail uživatele ukazuje způsoby přihlášení a akci Odpojit;
  odpojení zneplatní všechny relace uživatele; poslednímu aktivnímu správci
  nejde odebrat poslední způsob přihlášení.

## Před implementací přečti

- `docs/auth.md` — celé: OIDC flow, `IdentityMapper`, chybové kódy, Fáze 0b
  (tokeny, pozvánka, `SetPasswordScreen`), fail-closed výjimky
- `docs/hosting.md` §5.2 (krok e. agenta) a §5.4 — jen pro kontext, nic se
  tam nemění
- `docs/modules.md` kap. 5 → Pole `recordActions`; vzor
  `modules/core/devices/src/Actions/RevokeDeviceAction.php`
- `docs/table-definitions.md` (nová tabulka, `keepOnReset`)
- `docs/help-authoring.md` (nová stránka nápovědy)
- kód: `src/Api/Controller/OidcController.php`,
  `src/Api/Controller/PasswordController.php`,
  `src/Core/Auth/AuthTokenService.php`, `src/Core/Auth/IdentityMapper.php`,
  `src/Command/DataSource/UserCreateCommand.php`,
  `modules/core/system/src/UsersViewer.php`,
  `src/Api/Middleware/AuthMiddleware.php`, `RateLimitMiddleware.php`,
  `frontend/src/components/auth/SetPasswordScreen.svelte`,
  `frontend/src/api/authActions.js`

## 1. Služba identit a evidence událostí (D10)

**Tabulka** `core_system_user_identity_events` (tableId z
`shpd-server next-table-id`; prefix `core_system_` = jen pro správce;
přidat do `keepOnReset` v `modules/core/system/module.jsonc` vedle
identit). Bez docStates, append-only:

| Sloupec | Typ | Poznámka |
|---|---|---|
| `id` | int AI | |
| `user_id` | int | uživatel zdroje dat |
| `event` | enumString(10) | `linked` / `unlinked` — cfgItem `core.system.identityEvents` |
| `via` | enumString(12) | `invite` / `autoLink` / `jit` / `cli` / `admin` / `portal` — cfgItem `core.system.identityEventVia`; `portal` použije až task hostingu |
| `provider` | varchar(50) | id provideru z politiky v té chvíli |
| `issuer` | varchar(255) | |
| `subject` | varchar(255) | |
| `email` | varchar(200) null | e-mail účtu při připojení (u odpojení z řádku identity `email_at_link`) |
| `actor_user_id` | int null | kdo akci provedl (správce u `admin`; u `invite` / `autoLink` / `jit` sám uživatel; `cli` null) |
| `created` | datetime | místní čas zdroje dat |

Index `idx_user_id`. Osobní údaj je jen e-mail účtu — stejně jako
`email_at_link`.

**Služba** `Shipard\Core\Auth\UserIdentities` — **jediný zápis do
`core_system_user_identities`** (i do evidence událostí):

- `link(int $userId, string $provider, string $issuer, string $subject, ?string $email, string $via, ?int $actorUserId): LinkResult`
  — existující `(issuer, subject)` u téhož uživatele = `alreadyLinked`
  (nic nezapisuje, ani událost), u jiného uživatele = `takenByOther`
  (nic nezapisuje); jinak INSERT identity + událost `linked`. Volající
  si drží transakci (krok 2 ji potřebuje se spálením tokenu).
- `unlink(int $identityId, string $via, ?int $actorUserId): void` —
  pojistka posledního správce (níže), DELETE identity, událost `unlinked`,
  `SessionService::invalidateAllForUser()`. Neexistující id = výjimka.
- `listForUser(int $userId): array` — řádky identit pro detail a CLI.
- **Pojistka (D11):** odpojení odmítne (`LastAdminLoginException`), když
  je uživatel aktivní správce, je posledním aktivním správcem zdroje dat
  (stejný dotaz jako `user-set-admin`) a po odpojení by mu nezůstalo heslo
  ani jiná identita.

Převést na službu oba stávající zápisy: `IdentityMapper::linkIdentity()`
(`via` = `autoLink`, JIT = `jit`; chování a chybové kódy beze změny)
a `UserCreateCommand` (`via` = `cli`; dnešní chybová hláška při identitě
připojené k jinému uživateli zůstává). Test nad stromem
(`UserIdentitiesWriteTest`): žádný jiný zdroj v `src/` ani `modules/`
nezapisuje do `core_system_user_identities` (INSERT / UPDATE / DELETE,
`insertRow` / `deleteWhere` s názvem tabulky).

**CLI** `shpd-ds` (jádro, `src/Command/DataSource/`):

- `user-identity-list [--login=<login>] [--json]` — identity (id,
  login, provider, issuer, subject, e-mail při připojení, připojeno,
  poslední přihlášení).
- `user-identity-unlink <id> [--yes]` — `via` = `cli`; neinteraktivně
  bez `--yes` nic nemění; pojistka posledního správce platí i tady
  (break-glass zůstává `auth-emergency-login`).

Commit: `feat(auth): služba identit uživatelů a evidence připojení (#44)`

**Odchylky při implementaci (2026-12-14):**

- Do tabulky identit zapisoval i `IdentityMapper` při každém přihlášení
  (`last_login`) — služba má proto i `touchLogin()`. `link()` poslední
  přihlášení nezapisuje; kdo účet připojil přihlášením, volá `touchLogin()`.
- Tabulka identit byla otevřená generickému CRUD (položka Nastavení bez
  `systemManaged`). Identity i evidence mají `systemManaged` a všechny
  sloupce `system`; hlídá to `UserIdentitiesWriteTest` spolu se zdroji.
- `DataSourceConnection::transactional()` — transakce služby nad spojením
  (uvnitř `NestedTransaction`), aby ji náhrada spojení v testech uměla
  provést sama; krok 2 ji použije pro spálení tokenu se zápisem identity.
- Souběh v `IdentityMapper` (účet mezitím připojený jinému uživateli)
  končí `oidc_invalid_state` místo chyby databáze.

## 2. Připojení účtu pozvánkou — server (D8, D9)

**Odkaz pozvánky** dostane vlastní akci: `…/app/?auth_action=invite&token=…`
(reset hesla dál `set-password`). Rozpozná ji `api/authActions.js`; staré
odkazy `set-password` s tokenem pozvánky dál fungují jako nastavení hesla.

**Start připojení** — `POST /_auth/oidc/link-start` `{token, provider}`
(nová akce `OidcController::linkStart`, výjimka v `AuthMiddleware::EXEMPT`
pod `auth` — **řádek v `AuthMiddlewareTest::testExemptRoutesAreAnExplicitList`
a tabulka v `docs/auth.md`**; login bucket v `RateLimitMiddleware`):

1. Provider musí být v politice, jinak 404 `NOT_FOUND` (jako `start`).
2. Token: nová metoda `AuthTokenService::find(token, purposes)` → id
   tokenu a `user_id`, bez spálení — jen purpose `invite`; neplatný,
   použitý nebo prošlý = 400 `INVALID_TOKEN`. Uživatel musí být aktivní
   a ne-systémový, jinak také `INVALID_TOKEN`.
3. Transakce v `core_system_auth_transactions` jako `start` + nový sloupec
   `link_token_id` (int null, id řádku `core_system_auth_tokens` —
   **plaintext tokenu se nikam neukládá**). Společnou část `start`
   a `linkStart` vytáhnout do privátní metody.
4. Odpověď `{url}` = authorize URL providera; SPA na ni naviguje
   (`window.location`). Token tak nejde v URL na IdP ani do logu.

**Callback** — transakce s `link_token_id`:

- Po ověření id_tokenu se **nevolá `IdentityMapper`**, ale
  `InviteIdentityLinker` (nová třída v `src/Core/Auth/`) v jedné DB
  transakci: spálit token podle id (`AuthTokenService::consumeById()` —
  atomický UPDATE s `used_at IS NULL AND expires > now`, rozhodují
  affected rows) → `UserIdentities::link(…, via: 'invite',
  actorUserId: userId)`. `takenByOther` = rollback (token zůstane
  nespálený) a chyba `oidc_identity_taken`; nespálitelný token =
  `oidc_invite_invalid`; `alreadyLinked` = úspěch (token se spálí).
- Úspěch pokračuje stejně jako běžný login: session, handoff kód,
  redirect `/app/?login=oidc&code=…` — člověk je přihlášený.
- `email_verified` se nevyžaduje (D3); do identity i události jde
  e-mail z id_tokenu, je-li.
- Nové kódy `oidc_identity_taken`, `oidc_invite_invalid` do
  `OidcException`, tabulky chybových kódů v `docs/auth.md` a `i18n`.

**E-mail pozvánky** (`modules/core/system/mail/{cs,en}/invite.{txt,html}`):
neutrální text — pozvánka do zdroje dat `{ds_name}` pro `{full_name}`
(`{login}`), na stránce odkazu si zvolí heslo nebo přihlášení účtem, který
správce zdroje dat povolil; platnost `{ttl}`. Žádný výčet providerů v mailu.
Odkaz s `auth_action=invite`. Šablona resetu beze změny.

Commit: `feat(auth): připojení účtu poskytovatele pozvánkou (#44)`

**Doplnění při implementaci (2026-12-14):**

- `link-start` při nedostupném poskytovateli (discovery) vrací 502
  `OIDC_PROVIDER_ERROR`; token zůstává platný.
- `InviteIdentityLinker` po spálení tokenu znovu ověří, že pozvaný
  uživatel je aktivní a ne-systémový — mezi startem a návratem od
  poskytovatele ho správce mohl deaktivovat. Jinak `oidc_invite_invalid`
  a vše se vrátí.
- Úspěšné připojení zapíše i poslední přihlášení (`touchLogin`), také
  u účtu, který už připojený byl.
- Frontend v tomto kroku jen rozpozná akci `invite` a otevře dosavadní
  obrazovku nastavení hesla (odkaz z e-mailu tak funguje mezi commity)
  a zná texty obou nových chyb; stránka s volbou způsobu je krok 3.
- Tabulky výjimek a chybových kódů v `docs/auth.md` a řádek
  v `docs/rest-api.md` jsou součástí tohoto kroku (pravidlo o výjimkách
  přihlášení); souvislý popis zůstává na krok 5.

## 3. Stránka pozvánky — frontend (D8, D9)

- `auth_action=invite` otevře stránku pozvánky (rozšířit
  `SetPasswordScreen.svelte` režimem pozvánky, nebo nová
  `InviteScreen.svelte` se sdíleným formulářem hesla — rozhodni podle kódu).
- Obsah podle `appInfoStore.auth` (`/_app/info`, už dnes veřejné):
  formulář nového hesla jen při `auth.local`; pod ním (nebo jako jediný
  obsah) tlačítko pro každý provider s jeho `label`. Oddělovač a texty
  jako na `LoginScreen`. Nadpis „Pozvánka do {název zdroje dat}“, krátká
  věta, že stačí jeden způsob a druhý jde doplnit později novou pozvánkou.
- Tlačítko providera: `POST /_auth/oidc/link-start` → `window.location =
  url`; chyba `INVALID_TOKEN` = stejná hláška jako u neplatného odkazu
  na nastavení hesla. Tlačítko během volání zablokované.
- Čistá funkce pro výběr obsahu stránky (heslo ano/ne, seznam providerů)
  s testem v `npm test`.
- Hláška `login.error.oidc_no_account` nově: účet není k tomuto zdroji
  dat připojený, požádejte správce o pozvánku. Nové
  `login.error.oidc_identity_taken` (účet už patří jinému uživateli
  zdroje dat — požádejte správce) a `login.error.oidc_invite_invalid`
  (pozvánka už neplatí — požádejte o novou). cs + en,
  `npm run check:i18n`.

Commit: `feat(frontend): stránka pozvánky s volbou způsobu přihlášení (#44)`

**Doplnění při implementaci (2026-12-14):**

- Rozšířená `SetPasswordScreen.svelte`, ne nová obrazovka — formulář
  hesla, neplatný odkaz i návrat na přihlášení jsou společné. Co ukázat,
  říká čistá `tokenScreenContent(kind, auth)` v `api/authActions.js`.
- Úvodní věta má tři znění: výběr ze dvou a víc způsobů („stačí jeden“),
  jen heslo, jen poskytovatel. Pozvánka do zdroje dat bez jediného
  způsobu ukáže hlášku místo prázdné stránky.
- Nedostupný poskytovatel (502) má vlastní text `error.OIDC_PROVIDER_ERROR`.
- Nápověda `help/uzivatele.md` vznikla tady (zadání: nejpozději
  s krokem 3); popisuje stav po tomto kroku — přehled připojených účtů
  a odpojení doplní krok 4.
- **Známá mez:** odkaz z e-mailu otevřený v prohlížeči, kde je přihlášený
  jiný uživatel, se neuplatní — aplikace ukáže rozpracovanou relaci
  (platilo už pro nastavení hesla). Řešení je mimo tento task.

## 4. Přehled a odpojení v detailu uživatele (D4, D11)

- `UsersViewer::detailTabs()`: místo řádku „Lokální heslo“ skupina
  **Přihlášení**: Heslo (nastaveno / nenastaveno) a za každou identitu
  položka s názvem provideru z politiky (`label`; provider, který už
  v politice není, = jeho id a poznámka „není v nastavení přihlášení“),
  e-mailem při připojení, datem připojení a posledním přihlášením
  (`formatDate()` / `formatDateTime()`). Texty z
  `core.system.viewerDetailLabels` (`ViewerSourceTextsTest`).
- Akce záznamu `core.system.unlinkIdentity` přes `recordActions`
  v `modules/core/system/module.jsonc` (`table: core_system_users`,
  `admin: true`), třída `Shipard\Module\Core\System\Actions\UnlinkIdentityAction`:
  `available` jen s aspoň jednou identitou; dialog = select identity
  (popisek provider + e-mail) a `notice`, že se uživatel všude odhlásí;
  `execute` volá `UserIdentities::unlink(…, via: 'admin', actorUserId)`,
  pojistka posledního správce = chyba pole s čitelnou větou.
- Akce Poslat pozvánku zůstává (pevná akce `invite`), jen text potvrzení
  ve frontendu neříká „nastavení hesla“.
- Evidence událostí se v tomto tasku v UI nezobrazuje (čte ji CLI
  a později task hostingu).

Commit: `feat(core): způsoby přihlášení a odpojení účtu v detailu uživatele (#44)`

**Doplnění při implementaci (2026-12-14):**

- Název poskytovatele z politiky čte `SignInProviders::label()` — jedno
  místo pro detail i nabídku dialogu. Politika, kterou nejde přečíst
  (poskytovatel bez tajemství), přehled neshodí: účet se pojmenuje jako
  poskytovatel mimo politiku.
- Nabídka dialogu: `<název poskytovatele> — <e-mail při připojení>`, bez
  e-mailu identifikátor účtu u poskytovatele (dva účty téhož
  poskytovatele musí jít rozeznat). První účet je předvybraný — povinný
  výběr nemá prázdnou volbu.
- `execute()` ověřuje, že identita patří uživateli z detailu; cizí
  i mezitím odpojená = „Tento účet už k uživateli připojený není.“
- Text potvrzení pozvánky ve frontendu o hesle nemluvil („Pozvánka byla
  odeslána.“) — změnil se jen komentář u obsluhy akce.
- Nápověda: odpojení účtu, pojistka posledního administrátora a dvě meze
  (heslo odebrat nejde, historii připojení aplikace neukazuje).

## 5. Dokumentace a nápověda

- `docs/auth.md`: pozvánka s volbou způsobu (nový tok vedle OIDC flow,
  sekvence link-start → callback), služba `UserIdentities` jako jediný
  zápis identit, evidence událostí, nové chybové kódy, výjimka
  `oidcLinkStart` v tabulce výjimek, CLI v tabulce souborů.
- `docs/cli.md`: `user-identity-list`, `user-identity-unlink`.
- `CLAUDE.md` → seznam příkazů `shpd-ds` (dva nové příkazy).
- `help/`: nová stránka o uživatelích zdroje dat (přidání uživatele,
  pozvánka, heslo nebo účet poskytovatele, odpojení účtu, co dělat při
  „účet už patří jinému uživateli“). Názvy ověřit ve zdrojích popisků;
  `python3 scripts/help-index.py`.
- Stav tasku, `python3 scripts/tasks-index.py`.

Commit: `docs(auth): pozvánka s volbou způsobu přihlášení (#44)` (nebo
dokumentaci přidat ke kódu po krocích — nápověda nejpozději s krokem 3).

## Testy

- `UserIdentitiesTest` — link nový / už připojený k témuž / k jinému
  (nic nezapsáno), unlink (identita pryč, událost, relace zneplatněné),
  pojistka posledního správce (s heslem projde, s jinou identitou projde,
  bez obojího odmítne; neaktivní nebo ne-admin projde).
- `IdentityMapper` a `user-create` — stávající testy beze změny chování,
  navíc událost s `via` `autoLink` / `jit` / `cli`.
- `OidcController` link-start — neznámý provider, neplatný / použitý /
  prošlý token, token resetu hesla (odmítnut), neaktivní uživatel;
  transakce nese `link_token_id`, ne plaintext.
- Callback s `link_token_id` — úspěch (identita, událost, token spálený,
  session), `takenByOther` (rollback: token nespálený, žádná identita),
  token spálený souběžně (`oidc_invite_invalid`), `alreadyLinked`.
- `AuthMiddlewareTest` — výčet výjimek s `oidcLinkStart`.
- `UserIdentitiesWriteTest` — jediný zápis do tabulky identit.
- Akce `UnlinkIdentityAction` — available / execute / pojistka.
- Frontend: čistá funkce obsahu stránky pozvánky, `authActions` parser
  pro `invite`.

## Ověření (ručně, zdroj dat `free` na vývojovém serveru)

1. Zdroj dat s `auth.local` a providerem (dev Keycloak podle `docs/auth.md`,
   nebo `shipard-id` dev hostingu). Nový uživatel → Poslat pozvánku →
   odkaz z mailu (Odchozí pošta / pojistka) → stránka nabízí heslo
   i provider → přihlášení účtem → uživatel je přihlášený; detail
   uživatele ukazuje připojený účet; `user-identity-list` ho vypíše.
2. Druhý uživatel, pozvánka, přihlášení **týmž** účtem → login obrazovka
   s `oidc_identity_taken`; odkaz pozvánky jde použít znovu (heslem).
3. Odpojit v detailu → relace uživatele padly, přihlášení účtem končí
   `oidc_no_account` s novou hláškou.
4. Poslední správce bez hesla s jedinou identitou → Odpojit odmítne.
5. `auth.local: false` → stránka pozvánky nabízí jen providery.

## Hotovo když

- [x] `UserIdentities` jediný zápis identit, evidence událostí, CLI list / unlink
- [x] link-start + callback s připojením, token spálený jen s identitou
- [x] e-mail a stránka pozvánky s volbou způsobu, nové chybové hlášky
- [x] detail uživatele: způsoby přihlášení, akce Odpojit s pojistkou
- [ ] `docs/auth.md`, `docs/cli.md`, `CLAUDE.md`, nápověda, stav tasku, `tasks-index.py`
- [ ] cílené testy, pak `vendor/bin/phpunit`, `npm test`, `npm run check:i18n`, `npm run build`

## Mimo rozsah

- Vazby na portálu hostingu, snímek identit od agenta, zrušení ručních
  vazeb a odpojení z portálu — task hostingu (#44 D12–D14).
- Žádost uživatele o připojení tlačítkem (D3, další fáze), shoda e-mailu
  jako volitelná politika, podmínky používání (D7).
- Zobrazení evidence událostí v aplikaci.
- Změna `IdentityMapper` pravidel autoLink / JIT.
