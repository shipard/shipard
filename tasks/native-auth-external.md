# Nativní aplikace — task 7a: přihlášení přes externího poskytovatele v aplikaci, server a web (#177)

**Stav:** hotovo — 2026-12-20 (kontrakt, server a webová strana); celý průběh v aplikaci ověří task 7b v `shipard-app`

> Task pro Claude Code (3 commity). Design: issue #177, kontrakt §3.9
> `auth.external` (tvar volání je pevný od verze 1, průběh na serveru
> doplňuje tento task). Aplikaci pro Apple staví navazující task 7b
> (`shipard_app:tasks/apple-auth-external.md`) a začne až po tomto tasku.

## Před implementací přečti

- `docs/native-bridge.md` §2.1, §2.5, §3.9, §9, §10, §11
- `docs/auth.md` — OIDC flow, Návrat po loginu (`return_to`), GitHub jako
  provider, Chybové kódy, Shipard ID jako provider
- `docs/hosting.md` — Federované přihlašování hostingu (Google, GitHub)
- `src/Api/Controller/OidcController.php` — `start()`, `openTransaction()`,
  `callback()`, `exchange()`, `redirectError()`, `isValidReturnTo()`
- tabulka `core_system_auth_transactions` (definice v modulu `core.system`)
- `frontend/src/components/auth/LoginScreen.svelte` — `startOidc()`
- `frontend/src/api/auth.js` — `oidcStartUrl()`, `exchangeOidc()`
- `frontend/src/main.js` — zpracování `?login=oidc&code=…`, `?login_error=…`,
  `op_auth` a návrat do miniaplikace
- `frontend/src/native/` — `bridge.js`, `contract.js`, `mock/install.js`

## Kontext

V nativní aplikaci nejde přihlášení přes Google ani GitHub. Tlačítko
poskytovatele naviguje hlavní rámec na `/_auth/oidc/start` a server
přesměruje na poskytovatele. To je origin mimo povolené originy, takže ho
aplikace otevře v Safari (D38). Přihlášení pak doběhne v Safari a handoff
kód skončí tam, ne ve WebView aplikace. Google navíc přihlášení ve
vloženém WebView odmítá.

Kontrakt pro to má od verze 1 metodu `auth.external`. Aplikace otevře
adresu v systémovém přihlašovacím okně (`ASWebAuthenticationSession`)
a vrátí adresu, na kterou se okno vrátilo, se schématem `shipard`. Chybí
průběh na serveru: callback dnes vždy přesměruje na `/app/?login=oidc&code=…`.

## Upřesnění (schválená 2026-12-20)

- **U79** — **Které přihlášení jde přes `auth.external`:** webová aplikace
  s capability `auth.external` pošle přes most každého poskytovatele
  z `auth.providers` **kromě Shipard ID** (`AuthPolicy::HOSTING_PROVIDER_ID`
  = `shipard-id`). Shipard ID vede na portál hostingu, který je
  v aplikaci povolený, a zůstává navigací ve WebView kvůli SSO se session
  hostingu (D57). Bez capability (prohlížeč, starší aplikace) se nic nemění.
- **U80** — **Start v režimu aplikace:** `GET /_auth/oidc/start` přijímá
  nepovinný parametr `native` = výzva PKCE (S256, base64url bez
  zarovnání, přesně 43 znaků). Jiný tvar = parametr se ignoruje
  a varování jde do logu, stejně jako u `return`. Výzva se uloží do
  transakce (nový sloupec `native_challenge`, `varchar(64)`, nullable).
  Redirect URI k poskytovateli se nemění, konfigurace Google a GitHub
  zůstává.
- **U81** — **Callback transakce aplikace** přesměruje místo
  `<app>/?login=oidc&code=…` na `shipard://auth?login=oidc&code={handoff}`
  a připojí `return_to` stejně jako dosud. Chyby jdou na
  `shipard://auth?login_error={kód}`. Schéma je pevné (`shipard`, kontrakt
  §3.9), nikdy z požadavku. Na `/app/` zůstávají jen chyby, kdy
  transakce neexistuje (neplatný `state`).
- **U82** — **Exchange s vazbou na volajícího:** transakce s
  `native_challenge` se vymění jen s polem `verifier` v těle
  `POST /_auth/oidc/exchange`, kde base64url(SHA-256(`verifier`)) se rovná
  výzvě (`hash_equals`). Chybějící nebo neshodný `verifier` = 401 se stejnou
  zprávou jako neplatný kód a transakce se smaže (jednorázová). Handoff
  kód zachycený cizí aplikací nebo stránkou tak bez verifieru nikdo
  nevymění. U běžné transakce se `verifier` ignoruje.
- **U83** — **Průběh ve webové aplikaci:**
  1. `startOidc()` s capability vytvoří `verifier` (32 náhodných bajtů,
     base64url) a výzvu (WebCrypto SHA-256). Zavolá `auth.external`
     s `url` = start adresa s `native` a `return` (`op_auth`, návrat do
     miniaplikace, jako dnes) a `callbackScheme: "shipard"`.
  2. Z `callbackUrl` přečte `login`, `code`, `login_error` a návratové
     parametry stejnou funkcí, jakou `main.js` čte adresu stránky
     (vytáhnout do sdílené čisté funkce).
  3. Při úspěchu `exchangeOidc(code, verifier)`, uloží session jako po
     běžném přihlášení a přejde na `<app>/` s návratovými parametry
     (`?op_auth=…`, `?app=…`). Pokračuje tedy stejná cesta jako po
     návratu z poskytovatele v prohlížeči (OpAuthScreen, miniaplikace).
  4. `login_error` ukáže stejnou hláškou jako `?login_error=`.
     `CANCELLED` nic neukáže a login zůstane.
  5. Ostatní chyby mostu ukážou obecnou chybu přihlášení.

  Připojení účtu pozvánkou (`link-start`, vazba na prohlížeč D15) se
  v aplikaci nemění: pozvánka z e-mailu se otevírá v prohlížeči.

## Rozsah

- Tabulka `core_system_auth_transactions`: sloupec `native_challenge`
  (bezpečná změna, `ds-upgrade`).
- `OidcController`: `start()` (U80), `callback()` a cesty chyb (U81),
  `exchange()` (U82). Tvar výzvy a ověření verifieru na jednom místě
  (malá třída v `src/Core/Auth/`, např. `NativeHandoff`), ne inline.
- Frontend:
  - `api/auth.js`: `oidcStartUrl(providerId, returnTo, nativeChallenge)`
    a `exchangeOidc(code, verifier)`,
  - nový `native/externalAuth.js` (verifier, výzva, volání mostu, rozbor
    `callbackUrl`),
  - `LoginScreen.svelte` podle U79 a U83,
  - sdílená čistá funkce pro čtení návratových parametrů v `main.js`.
- Simulace mostu: `auth.external` v simulaci otevře adresu v novém okně
  prohlížeče **nejde** (návrat na `shipard://` by nedorazil). Simulace
  proto capability `auth.external` dál nehlásí a stránka Most má jen
  ruční zkoušku rozboru `callbackUrl`. Celý průběh se ověřuje v aplikaci
  (7b).
- Kontrakt `docs/native-bridge.md` §3.9: parametr `native` startu,
  `callbackUrl` úspěchu i chyby, verifier v `exchange`, kdo jde přes
  `auth.external` (U79), `url` jen `https` na originu volající stránky
  (zpřísnění 7b U84, aplikace jiný origin odmítne `INVALID_PARAMS`),
  bezpečnost v §9 (vazba verifierem, aplikace schéma `shipard` systému
  neregistruje), §10 (task 7), §11 (historie, verze beze změny).
- `docs/auth.md`: OIDC flow — větev pro aplikaci, `native_challenge`,
  exchange s `verifier`.

## Testy

- PHP (úzké `--filter`):
  - start s platnou a neplatnou výzvou,
  - callback transakce aplikace → `shipard://auth?login=oidc&code=…&op_auth=…`,
  - chyba → `shipard://auth?login_error=…`,
  - exchange bez verifieru, se špatným a se správným verifierem,
  - druhý pokus po chybě je neplatný kód,
  - běžná transakce s `verifier` navíc funguje jako dřív,
  - GitHub větev funguje stejně.
- JS:
  - výzva z verifieru odpovídá vektoru z RFC 7636 (příloha B),
  - rozbor `callbackUrl` (úspěch, `op_auth`, `app`, `login_error`,
    cizí schéma a chybějící kód = chyba),
  - `startOidc` bez capability naviguje jako dřív,
  - `shipard-id` nejde přes most.
- `npm test`, `npm run check:i18n`, `npm run build`, kontroly CSS.

## Commity

1. `docs(native): auth.external — průběh na serveru a ve webové aplikaci v kontraktu (#177 U79–U83)`
2. `feat(auth): přihlášení přes externího poskytovatele v nativní aplikaci — start, callback a exchange s verifierem (#177 U80–U82)`
3. `feat(native): přihlašovací obrazovka posílá poskytovatele přes auth.external (#177 U79, U83)`, hlavička Stav + `python3 scripts/tasks-index.py`

## Hotovo když

- [x] Kontrakt §3.9 popisuje celý průběh a §9 vazbu verifierem.
- [x] PHP a JS testy prošly, `ds-upgrade` přidá sloupec.
- [x] V běžném prohlížeči se přihlášení přes Google, GitHub i Shipard ID
      chová přesně jako dřív.
- [ ] V aplikaci (po 7b) jde přihlásit přes Google na hostingu, i když
      začalo přihlášením do zdroje dat přes Shipard ID (`op_auth`) —
      čeká na task 7b.

## Odchylky od zadání

- **Návrat do miniaplikace** jde po výměně kódu rovnou na adresu
  miniaplikace (`/app/<id>/`), ne na `<app>/?app=<id>`: start aplikace
  parametr `app` čte jen spolu s handoff kódem, samotný by ho minul.
  Návrat s `op_auth` jde podle zadání na `<app>/?op_auth=<txn>`. Cíl skládá
  čistá `signInReturnPath()`.
- **Selhání už na startu** (poskytovatel neodpovídá, neznámý poskytovatel)
  se při platném parametru `native` vrací také na `shipard://auth?login_error=…`.
  Zadání mluví jen o callbacku; návrat na `/app/` by nechal systémové okno
  stát na přihlašovací obrazovce. Start s neplatným `native` se chová jako
  bez něj.
- **Tvar verifieru**: server přijme 43–128 znaků base64url (rozsah
  RFC 7636), webová strana posílá vždy 43. Výzva má přesně 43 znaků.
- **Společný rozbor návratových parametrů** je `parseSignInReturn()`
  v `api/oidc.js` (ne v `main.js`) — čistá funkce, kterou volá `main.js`
  i `native/externalAuth.js`; samostatný příchod `?op_auth=` v `main.js`
  dál čte `parseOpAuth()`.
- **Schéma návratové adresy** je na webu konstanta
  `AUTH_EXTERNAL_CALLBACK_SCHEME` v `native/contract.js`; rozbor bere
  schéma bez ohledu na velikost písmen a dovolí lomítko před dotazem.
- **Co se neověřilo naživo**: úspěšná cesta přes skutečného poskytovatele
  se systémovým oknem (bez aplikace to nejde). Server je ověřený přes HTTP
  na ukázkovém zdroji dat pro start s výzvou, chybový callback, neznámý
  `state` a odmítnutou výměnu; úspěšná výměna s verifierem jen unit testy.
  Přihlašovací obrazovka je ověřená v headless prohlížeči s maketou mostu
  (navigace bez mostu a pro Shipard ID, volání mostu s výzvou, výměna
  s verifierem, přechod na `?op_auth=`, zavřené okno, chyba). Přihlášení
  přes skutečný Google a GitHub v prohlížeči se neprocházelo — adresa
  startu bez mostu je znak po znaku stejná jako dřív.
