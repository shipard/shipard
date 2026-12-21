# Autentizace — lokální login, OIDC relying party, break-glass

## Přehled

Autentizace má tři cesty vzniku `shpd_st_` session tokenu:

1. **Lokální login** — `POST /_auth/login` (login + bcrypt heslo).
2. **OIDC** — standardní relying party (authorization code + PKCE) vůči
   libovolnému OIDC providerovi (Microsoft Entra, Zitadel, Keycloak, později
   centrální Shipard ID).
3. **Break-glass CLI** — `shpd-ds auth-emergency-login` založí session přímo
   v DB, obchází HTTP vrstvu i auth politiku.

Session mechanika (`shpd_st_`, 24 h TTL, refresh s rotací, logout,
`AuthMiddleware`) je pro všechny cesty stejná — OIDC je jen další způsob, jak
session vznikne. Mintování a invalidaci session drží `SessionService`
(`src/Api/SessionService.php`), který nově plní i `ip_address`.

Čím se uživatel přihlašuje (heslo, účty poskytovatelů), si volí sám na
stránce **pozvánky** (#44 D8) — viz Pozvánka s volbou způsobu přihlášení.
Vazby uživatele na účty poskytovatelů zapisuje jen služba `UserIdentities`
(viz Identity uživatelů a evidence připojení).

## Přihlášení v API je fail-closed

Požadavek **bez hlavičky `Authorization`** (nebo s prázdným Bearer) projde
jen na routu, kterou `AuthMiddleware` výslovně vyjmenuje. Každá jiná routa —
i nově přidaná — vrací `401 UNAUTHORIZED` („Authentication required“) už
v middlewaru: dřív než controller, než kontrola zdroje dat jen ke čtení
i než limit požadavků. Kontroly přihlášení v controllerech zůstávají jako
druhá pojistka, ne jako jediná bariéra.

Middleware zná dva seznamy dvojic controller / akce:

- **výjimky** (`AuthMiddleware::EXEMPT`, čte `exemptRoutes()`) — hlavička se
  u nich nečte vůbec, controller dostane anonymní kontext i s vadnou
  hlavičkou;
- **nepovinné přihlášení** (`AuthMiddleware::OPTIONAL`, čte
  `optionalAuthRoutes()`) — bez hlavičky anonymní kontext, s hlavičkou se
  ověří jako všude jinde.

| Hlavička `Authorization` | Výjimka | Nepovinné přihlášení | Ostatní routy |
|---|---|---|---|
| chybí, prázdný Bearer | anonymní kontext | anonymní kontext | **401** |
| jiný tvar než `Bearer …` | anonymní kontext | 401 | 401 |
| token (`shpd_st_`, `shpd_ak_`) | anonymní kontext | ověří se | ověří se |

Prázdný Bearer je i holé `Bearer` — webový server koncové mezery hlavičky
ořezává.

### Výjimky

| Routy | Cesta | Proč jdou bez přihlášení |
|---|---|---|
| `auth.login`, `auth.oidcStart`, `auth.oidcCallback`, `auth.oidcExchange` | `/_auth/login`, `/_auth/oidc/start`, `/callback`, `/exchange` | přihlášení teprve vzniká |
| `auth.oidcLinkStart` | `POST /_auth/oidc/link-start` | start připojení účtu pozvánkou (#44 D9) — pozvaný session nemá; oprávněním je token pozvánky v těle, ověřuje ho `OidcController` |
| `auth.oidcLinkPending`, `oidcLinkConfirm`, `oidcLinkCancel` | `POST /_auth/oidc/callback/pending`, `/confirm`, `/cancel` | potvrzení připojení účtu pozvánkou (#44 D17) — oprávněním je jednorázový kód v těle a cookie vazby na prohlížeč, ověřuje `OidcController` |
| `password.forgot`, `password.reset` | `/_auth/password/forgot`, `/reset` | zapomenuté heslo a pozvánka — uživatel session nemá |
| `password.tokenInfo` | `POST /_auth/token-info` | komu patří odkaz z e-mailu (#44 D18) — oprávněním je token v těle, ověřuje ho `PasswordController` |
| `app.info`, `app.manifest`, `app.brandingGet` | `/_app/info`, `/_app/manifest`, `GET /_app/branding/{slot}` | přihlašovací obrazovka, favicon a manifest PWA; nesmí nést nic citlivého |
| `openapi.spec` | `/_openapi.json` | jen při `api.openApiPublic` zdroje dat |
| `devices.self`, `devices.peripherals`, `devices.printerProfiles` | `/_devices/self`, `/_devices/self/peripherals`, `/_devices/printer-profiles` | podepsaná volání zařízení — ověřuje `DevicesController` podpisem výzvy (`docs/native-bridge.md` §7.2) |
| `hostingOidc.discovery`, `jwks`, `authorize`, `token` | `/_hosting/oidc/*` | protokolové endpointy OIDC OP; `approve` výjimkou **není** (session uživatele) |
| `hostingServer.reconcile`, `queue`, `confirm`, `stats`, `dsUsers` | `/_hosting/server/*` | klíč serveru `shpd_hk_` ověřuje `HostingServerController` (`dsUsers` = snímky identit zdrojů dat, #44 D12) |
| `hostingMail.lookup` | `/_hosting/mail/lookup` | klíč routeru `shpd_hk_` ověřuje `HostingMailController` |
| `hostingMail.report` | `/_hosting/mail/report` | klíč routeru `shpd_hk_` ověřuje `HostingMailController` (#208 D9) |
| `hostingAiGateway.messages` | `/_hosting/ai-gw/*` | token gateway `shpd_gw_` ověřuje `HostingAiGatewayController` |

**Nepovinné přihlášení** má jediná routa: `devices.challenge`
(`POST /_devices/challenge`). Podepsané účely výzvy session nenesou, ale
účel `register` posílá webová aplikace se session administrátora
a controller ji potřebuje vidět — prostá výjimka by hlavičku zahodila
a registrace zařízení by skončila 401.

Výjimka neznamená „bez ověření“: každá z těchto rout se buď ověřuje jinak
(podpis, klíč serveru, token gateway), nebo vrací jen to, co smí vidět
kdokoli. Anonymní požadavky počítá limit požadavků podle IP adresy
(`docs/rest-api.md` → Rate limiting).

### Jak se přidává výjimka

Nová routa je bez přihlášení zavřená a nic dalšího k tomu není potřeba.
Výjimka je vědomé rozhodnutí, ne oprava hlášení 401:

1. **Rozhodnutí** zapsané v tasku nebo issue: proč routa session ani API
   klíč nést nemůže a čím se volající ověřuje místo toho (nebo proč odpověď
   smí vidět kdokoli).
2. Řádek v `AuthMiddleware::EXEMPT` (případně `OPTIONAL`) s komentářem.
3. Úprava očekávaného výčtu v `AuthMiddlewareTest::
   testExemptRoutesAreAnExplicitList` — test porovnává celý seznam, bez
   úpravy spadne.
4. Řádek v tabulce výše a v `docs/rest-api.md`.
5. Zvážit vlastní bucket v `RateLimitMiddleware` (anonymní limit je 60
   požadavků za minutu na IP adresu) a verdikt v `ReadOnlyPolicy`.

`AuthMiddlewareTest` zároveň drží reprezentativní cesty všech skupin Routeru
(přes skutečný `Router::resolve()`), které bez přihlášení musí vracet 401.

### Soubory z API ve frontendu

K adrese v `<img src>`, `<a href>`, `<iframe src>` ani `window.open`
prohlížeč hlavičku `Authorization` nepřipojí. Soubory z API (přílohy, tisky,
exporty reportů, avatar) se proto stahují přes `fetch` s hlavičkou
(`getBlob()` v `api/client.js`) a zobrazují z object URL — bez cookies a bez
podepsaných adres (jediná cookie API je vazba připojení pozvánkou na
prohlížeč, přihlašovací není — viz Pozvánka s volbou způsobu přihlášení). Adresa API smí do takového atributu jen u výjimek
(branding, start OIDC); hlídá to `frontend/tests/Unit/apiUrlUsage.test.mjs`.
Viz `docs/frontend.md` → Soubory z API.

### Ruční volání API

`curl` bez hlavičky vrátí mimo výjimky 401 i na vývojovém serveru. Token pro
ruční volání vytiskne `shpd-ds auth-emergency-login` (viz Break-glass),
strojové integrace používají API klíč.

## Auth politika per DS

`config/main.json`, volitelný klíč `auth`. Bez něj platí dnešní chování
(jen lokální login):

```jsonc
"auth": {
    "local": true,                       // default true
    "providers": [                       // default []
        {
            "id": "entra",               // stabilní id, [a-z0-9-]+
            "label": "Přihlásit přes Firma a.s.",
            "issuer": "https://login.microsoftonline.com/{tenant}/v2.0",
            "clientId": "...",
            // clientSecret NE sem — soubor secrets/oidc-entra.client-secret
            // (shpd-ds ds-secret set oidc-entra.client-secret, #126 D2)
            "scopes": ["openid", "profile", "email"],   // default tyto tři
            "autoLinkEmail": true,       // default false
            "jitProvision": false        // default false
        }
    ],
    "pin": {                             // politika PINu, default vypnuto
        "enabled": false,
        "minLength": 4,                  // nejméně 4
        "maxLength": 8,                  // nejvýše 8, minLength ≤ maxLength
        "maxAttempts": 5                 // nejméně 1
    }
}
```

- Parsování + validace: `AuthPolicy::fromArray()` / `OidcProviderConfig`
  (`src/Core/Auth/`). Fail-fast: unikátní `id`, `issuer` https URL, neprázdný
  `clientId`/`clientSecret`, `local: false` bez providerů = chyba.
- `clientSecret` žije v `secrets/oidc-<id>.client-secret` (co tajemství, to
  soubor — [operations/secrets.md](operations/secrets.md) §5, #126 D2);
  `DataSourceConfig::getAuthPolicy()` ho providerovi doplní ze souboru.
  Zápis: `shpd-ds ds-secret set oidc-<id>.client-secret` (skrytý dotaz nebo
  stdin), hosting přes `hosting-sync`; `ds-upgrade` starý `clientSecret`
  z `main.json` přesune — hodnota, která v `main.json` zůstala, se ignoruje
  a `doctor` ji hlásí chybou (#126 B2).
  Chybějící tajemství: `… is missing clientSecret (secrets/oidc-<id>.client-secret)`.
- Validuje se **lazy** při prvním použití (`DataSourceConfig::getAuthPolicy()`),
  ne při načtení configu — rozbitá auth sekce nezablokuje CLI (break-glass).
- `local: false` → `POST /_auth/login` vrací **403 `AUTH_METHOD_DISABLED`**
  i při správném heslu; login obrazovka formulář skryje.
- `GET /_app/info` vrací `auth: {local, providers: [{id, label}]}` — nikdy
  clientId/secret/issuer.
- **`auth.pin`** (#177 U7, U21) — politika PINu, kterým se odemyká profil na
  sdíleném pracovišti nativní aplikace ([native-bridge.md](native-bridge.md)
  §8.5): `enabled` (výchozí `false` — PIN se musí výslovně zapnout),
  `minLength` / `maxLength` (počet číslic, 4–8) a `maxAttempts` (po tolika
  chybách jen plné přihlášení). Čte ji `Shipard\Core\Auth\PinPolicy`
  (`AuthPolicy::$pin`, `DataSourceConfig::getPinPolicy()`) a **nikdy
  nevyhazuje výjimku**: neplatná sekce (neznámý klíč, špatný typ, hodnota
  mimo meze) znamená **celé výchozí hodnoty s vypnutým PINem** — i když
  sekce říká `enabled: true` — a chybu v sekci *Data source auth policy*
  příkazu `shpd-server doctor`. Politiku dnes vrací jen podepsané
  `GET /_devices/self`; nastavení, ověření PINu a počítání pokusů přijdou
  s taskem 6.

## OIDC flow

```
Prohlížeč                      nov_shipard                       IdP
    │  GET /_auth/oidc/start?provider=x                           │
    │──────────────────────────────►│  INSERT transakce           │
    │                               │  (state, nonce, PKCE,       │
    │            302                │   TTL 10 min)               │
    │◄──────────────────────────────│                             │
    │  authorize URL (state, nonce, code_challenge S256)          │
    │─────────────────────────────────────────────────────────────►
    │                 … přihlášení u IdP …                         │
    │  GET /_auth/oidc/callback?code=…&state=…                    │
    │──────────────────────────────►│  lookup state (single-use)  │
    │                               │  POST token endpoint ───────►
    │                               │  (code + PKCE verifier +    │
    │                               │   client_secret_post)       │
    │                               │◄──────────── id_token ──────│
    │                               │  validace JWT (JWKS)        │
    │                               │  IdentityMapper.resolve()   │
    │            302                │  createSession()            │
    │◄──────────────────────────────│  UPDATE transakce (handoff, │
    │  /app/?login=oidc&code={handoff}       TTL 60 s)            │
    │  POST /_auth/oidc/exchange {code}                           │
    │──────────────────────────────►│  DELETE transakce           │
    │◄──────────────────────────────│                             │
    │  {token, expires_at, user} — envelope shodný s loginem      │
```

Klíčové vlastnosti:

- **Token nikdy v URL** (D11) — do SPA jde jen jednorázový handoff kód
  s TTL 60 s; `exchange` ho smaže při prvním použití (i expirovaný).
- **State je single-use** — po úspěšném callbacku (naplněný `handoff_code`)
  se replay odmítne jako `oidc_invalid_state`.
- **PKCE S256** vždy; token endpoint `client_secret_post`.
- Transakce flow žijí v `core_system_auth_transactions` (tableId 422);
  expirované řádky uklízí oportunistický DELETE při každém `start`.
- Chybové větve callbacku = 302 na `/app/?login_error={kod}`, u připojení
  účtu pozvánkou `?invite_error={kod}`; kódy viz níže. Přihlášení
  v nativní aplikaci se vrací na `shipard://auth` (viz Přihlášení
  v nativní aplikaci).
- Redirect URI se odvozuje z requestu: dev mód
  `http://{host}/{ds-id}/api/v1/_auth/oidc/callback`, produkce
  `https://{host}/api/v1/_auth/oidc/callback`.

### Návrat po loginu (`return_to`)

`GET /_auth/oidc/start` přijímá volitelný parametr `return` — query-suffix
(tvar `?klic=hodnota&…`), který callback po úspěšném loginu připojí
k handoff redirectu: `/app/?login=oidc&code={handoff}&klic=hodnota`.

- Hodnota se ukládá do transakce (sloupec `return_to`, varchar 200,
  nullable) a validuje **na startu i v callbacku** (defense in depth):
  začíná `?`, délka ≤ 200, jen páry
  `[A-Za-z0-9_-]+=[A-Za-z0-9_-]+` oddělené `&` — žádné cesty, žádná plná
  URL, žádné procentové kódování. Open redirect nemá kudy; nevalidní
  hodnota se ignoruje (start projde, log warn).
- Použití: **OP flow kontinuita** — LoginScreen hostingu při pending
  `opAuth.txn` staví start URL s `return=?op_auth={txn}`, takže rozjednaná
  OP transakce přežije plnou navigaci na externího IdP (in-memory store by
  ji ztratil). `main.js` na kombinovaném příchodu
  `?login=oidc&code=…&op_auth=…` po úspěšném exchange naplní `opAuth`
  store → App zobrazí OpAuthScreen → approve → návrat do klientského DS.
- Budoucí použití ať validační pravidlo rozšiřuje vědomě
  (`OidcController::isValidReturnTo`).

### Přihlášení v nativní aplikaci (`native`, #177 U80–U82)

V nativní aplikaci přihlášení přes poskytovatele neběží ve WebView, ale
v systémovém přihlašovacím okně (metoda mostu `auth.external`,
[native-bridge.md](native-bridge.md) §3.9). Okno se nevrací na adresu
webové aplikace, ale na adresu se schématem `shipard`, kterou aplikace
zachytí a předá stránce. Server pro to má tři odchylky od běžného flow;
tvar výzvy, ověření i návratové adresy drží `Core\Auth\NativeHandoff`:

- **Start:** nepovinný parametr `native` = výzva PKCE S256 —
  base64url(SHA-256(`verifier`)) bez zarovnání, přesně 43 znaků. Uloží se
  do transakce (sloupec `native_challenge`, varchar 64, nullable). Jiný
  tvar se ignoruje s varováním v logu, stejně jako neplatný `return` —
  přihlášení pak končí jako v prohlížeči. Redirect URI k poskytovateli se
  nemění; tahle výzva s PKCE vůči poskytovateli nesouvisí.
- **Callback** transakce s výzvou přesměruje na
  `shipard://auth?login=oidc&code={handoff}` a připojí `return_to` jako
  jinde; chyby jdou na `shipard://auth?login_error={kód}`, i selhání
  discovery už na startu. Schéma je pevné, nikdy z požadavku. Na `/app/`
  zůstává jen chyba, kdy transakce neexistuje (neznámý `state`).
- **Exchange** transakce s výzvou chce v těle `verifier`, jehož otisk se
  výzvě rovná (`hash_equals`). Chybějící nebo neshodný = 401 se stejnou
  zprávou jako neplatný kód; transakce je v tu chvíli už smazaná, druhý
  pokus není. Handoff kód zachycený jinou aplikací nebo stránkou tak bez
  verifieru nikdo nevymění. U běžné transakce se `verifier` nečte.

Kdo `native` posílá, říká webová aplikace: každý poskytovatel kromě
Shipard ID, a jen když most nabízí `auth.external` (viz Frontend).
Připojení účtu pozvánkou (`link-start`) parametr nezná — je vázané na
prohlížeč, ve kterém se pozvánka otevřela.

### GitHub jako provider (`kind: "github"`)

Provider může mít `kind` (default `"oidc"`, chování beze změny). GitHub
nemluví OIDC — bez discovery, id_tokenu a JWKS — identitu skládá
`GithubOauthClient` (`src/Core/Auth/`) z REST API: token exchange →
`GET /user` → `GET /user/emails`.

- **Identita:** `issuer = "https://github.com"` (syntetická konstanta,
  vynucená i při odlišné hodnotě v configu — identity klíč nesmí být věc
  konfigurace), `subject` = numerické `user.id` (login se dá přejmenovat),
  e-mail jen `primary && verified` (jinak `email_verified: false` →
  autoLink nenastane, flow skončí `oidc_no_account`).
- **Bez PKCE a nonce** — GitHub OAuth apps je nepodporují; CSRF drží
  single-use `state` transakce. Default scopes `["read:user", "user:email"]`.
- Všechna API volání s `User-Agent: shipard` (GitHub bez něj vrací 403).
- `IdentityMapper` i navazující flow (session, handoff, return_to) beze
  změny — `fetchIdentity` vrací standardní `OidcIdentity`.

```json
{
    "id": "github",
    "label": "GitHub",
    "kind": "github",
    "clientId": "<z GitHub OAuth App>",
    "autoLinkEmail": true,
    "jitProvision": false
}
```

Client secret z GitHub OAuth App: `shpd-ds ds-secret set oidc-github.client-secret`.

### Validace id_tokenu (`OidcClient::validateIdToken`)

- Podpis proti JWKS providera přes `firebase/php-jwt`.
- Allowlist algoritmů **RS256/ES256** — `none` a HS* se odmítají ještě před
  dekódováním.
- `iss` === issuer z discovery, `aud` obsahuje `clientId`, `exp` povinný,
  `exp`/`iat` s tolerancí ±60 s, `nonce` musí sedět s transakcí.
- Discovery + JWKS cache: `{ds}/cache/oidc/{sha256(issuer)}.{discovery,jwks}.json`,
  discovery TTL 24 h; neznámý `kid` → vynucený refresh JWKS, max 1×/5 min
  (anti-DoS). Jen https, timeout 10 s (`OidcDiscovery`).

### Mapování identit (`IdentityMapper`, D10)

Tabulka `core_system_user_identities` (tableId 421), unikátní klíč
`(issuer, subject)` — id providera v konfiguraci se může přejmenovat, issuer
je stabilní. E-mail u IdP se může měnit, `(issuer, sub)` lookup funguje dál.

1. `(issuer, subject)` nalezeno → kontrola `is_active` (neaktivní →
   `oidc_account_inactive`) → update `last_login` → hotovo.
2. Nenalezeno + `autoLinkEmail: true` + `email_verified` + neprázdný e-mail →
   `SELECT … WHERE email = ? AND is_active = 1`:
   - právě 1 → propojit (INSERT identity);
   - 0 → `jitProvision: true` ? založit uživatele (`login` = e-mail,
     `full_name` = name claim ?: e-mail, `password_hash` **NULL**; kolize
     loginu → `oidc_login_conflict`) : `oidc_no_account`;
   - \>1 → `oidc_email_ambiguous` (e-mail není unique — řeší admin).
3. Jinak → `oidc_no_account`.

JIT uživatelé mají `password_hash NULL` — lokální login vrací 401 se stejnou
hláškou jako špatné heslo (žádný leak existence účtu).

`IdentityMapper` identitu jen hledá a rozhoduje; **zapisuje ji služba**
`UserIdentities` (další oddíl) — propojení e-mailem cestou `autoLink`,
založení uživatele cestou `jit`.

### Identity uživatelů a evidence připojení (`UserIdentities`, #44 D10, D11)

`Shipard\Core\Auth\UserIdentities` je **jediné místo, které identity
zapisuje** — tabulka je `systemManaged`, generické CRUD ani formulář do ní
nepíšou (`UserIdentitiesWriteTest`). Nový kód, který má účet poskytovatele
připojit nebo odpojit, volá službu; vlastní `INSERT` / `DELETE` nad
`core_system_user_identities` do kódu nepatří.

- `link(userId, provider, issuer, subject, emailAtLink, via, actorUserId)`
  → `LinkResult`: `linked` (nová identita), `alreadyLinked` (účet už patří
  témuž uživateli — nic se nezapíše) nebo `takenByOther` (patří jinému —
  nic se nezapíše, rozhodnutí je na volajícím). Souběžné připojení téhož
  účtu rozhodne unikátní klíč `(issuer, subject)`.
- `unlink(identityId, via, actorUserId)` — v jedné transakci smaže
  identitu, zapíše událost a **zneplatní všechny relace uživatele**
  (i ty vzniklé heslem). `UserIdentityNotFoundException`, když identita
  neexistuje nebo ji mezitím odpojil jiný požadavek.
- **Pojistka posledního správce** (D11): `unlink()` hodí
  `LastAdminLoginException`, když je uživatel jediný aktivní administrátor
  zdroje dat, nemá heslo a odpojovaná identita je jeho poslední. Platí pro
  každého volajícího — akci v detailu i příkaz; cesta ven je
  `auth-emergency-login`.
- `touchLogin()`, `find()`, `findByAccount()`, `listForUser()`,
  `listWithLogins()` — čtení a čas posledního přihlášení.
- `snapshotForIssuer(issuer)` — snímek pro hosting (#44 D12): subject
  a příznak správce aktivních ne-systémových uživatelů s účtem daného
  issueru; jméno, login ani e-mail ven nejdou. Vypisuje ho
  `shpd-ds hosting-identities --json`.
- **Značka změny pro hosting**: úspěšné `link()` i `unlink()` založí
  nebo posune `tmp/hosting-identities.changed` v adresáři zdroje dat
  (`Core\Server\HostingIdentitiesMarker`, vlastník zdroje dat). Agent
  hostingu podle ní pošle čerstvý snímek hned a značku smaže; nehostovaný
  zdroj dat soubor jen drží. Selhání zápisu značky připojení ani odpojení
  nezastaví (jen log) — hosting si snímek do ~10 minut vyžádá sám. Změna
  `is_admin` a `is_active` uživatele značku nezakládá. Spojení bez
  adresáře zdroje dat (testy) značku nepíše. Viz `docs/hosting.md` §5.2
  krok 4.

**Evidence** `core_system_user_identity_events` (tableId 498,
`systemManaged`, v `keepOnReset`): řádek za každé připojení a odpojení —
`event` (`linked` / `unlinked`, cfgItem `core.system.identityEvents`),
`via`, kopie `provider` / `issuer` / `subject` / `email` (identita po
odpojení zmizí, evidence ji pamatuje), `actor_user_id` (kdo to udělal:
u přihlášení a pozvánky uživatel sám, u akce v detailu správce, `NULL`
u příkazu) a `created`. Služba řádky jen přidává.

| `via` | Kdo zapisuje |
|-------|--------------|
| `invite` | `InviteIdentityLinker` — pozvaný se přihlásil účtem z pozvánky |
| `autoLink` | `IdentityMapper` — ověřený e-mail u poskytovatele s `autoLinkEmail` |
| `jit` | `IdentityMapper` — uživatel založený při prvním přihlášení |
| `cli` | `user-create --identity-*`, `user-identity-unlink` |
| `admin` | akce Odpojit účet v detailu uživatele |
| `portal` | uživatel si účet odpojil na portálu hostingu — agent `hosting-sync` volá `user-identity-unlink --via=portal` (#44 D14, `docs/hosting.md` §6.3); touto cestou jde odpojit jen účet s issuerem provideru `shipard-id` (`AuthPolicy::getHostingProvider()`), jiný končí `refused` / `notHostingAccount` (D16) |

Hodnoty drží konstanty `UserIdentities::VIA_*` (cfgItem
`core.system.identityEventVia`). Evidenci aplikace zatím neukazuje —
čte se dotazem nad tabulkou.

### Pozvánka s volbou způsobu přihlášení (#44 D8, D9, D17)

Odkaz pozvánky (`auth_action=invite`, viz Pozvánka níže) otevře stránku,
kde si pozvaný zvolí heslo, nebo účet poskytovatele z politiky zdroje dat.
Heslo jde dosavadní cestou (`POST /_auth/password/reset`). Účet
poskytovatele připojuje běžný OIDC flow, do kterého je vložen token
pozvánky:

```
Prohlížeč                          Server                         IdP
    │  POST /_auth/oidc/link-start {token, provider}              │
    │──────────────────────────────►│  token pozvánky platí?      │
    │                               │  (find — nespaluje)         │
    │      200 {url}                │  INSERT transakce           │
    │      Set-Cookie shpd_oidc_link│  + link_token_id            │
    │◄──────────────────────────────│  + browser_binding (otisk)  │
    │  navigace na authorize URL ─────────────────────────────────►
    │                 … přihlášení u IdP …                         │
    │  GET /_auth/oidc/callback?code=…&state=…  (Cookie)          │
    │──────────────────────────────►│  otisk cookie = transakce?  │
    │                               │  validace jako u přihlášení │
    │                               │  InviteIdentityLinker.check()
    │                               │  UPDATE transakce: pending_identity,
    │            302                │  confirm_code, expires +10 min
    │◄──────────────────────────────│  (účet se NEPŘIPOJÍ)        │
    │  /app/?link_confirm={kód}                                   │
    │  POST …/callback/pending {code}  → co se ke komu připojí    │
    │  … člověk klikne na Připojit …                              │
    │  POST …/callback/confirm {code}  (Cookie)                   │
    │──────────────────────────────►│  DELETE transakce           │
    │                               │  InviteIdentityLinker.link()│
    │                               │   ├ consumeById(token)      │
    │                               │   ├ UserIdentities.link()   │
    │                               │   └ touchLogin()            │
    │      200 login envelope       │  createSession()            │
    │◄──────────────────────────────│                             │
```

- **Připojení vždy potvrzuje uživatel** (#44 D17). Připojil by se účet,
  který je u poskytovatele v prohlížeči právě přihlášený — u hostingu
  tichým SSO bez jediné otázky. Když pozvánku kolegy zkouší správce u sebe
  nebo je počítač sdílený, měl by pozvaný připojený účet cizího člověka
  a ten by se do zdroje dat přihlašoval jako on. Shodu e-mailů vynucovat
  nejde (D2 jiný e-mail dovoluje), proto obrazovka ukáže účet, uživatele
  i zdroj dat, při jiném nebo chybějícím e-mailu varuje a čeká na
  **Připojit** / **Zrušit**. Platí pro všechny poskytovatele.
- **Čekající připojení** žije v transakci: `pending_identity` (JSON jen
  s ověřenou identitou — issuer, subject, e-mail, jméno; tokeny
  poskytovatele se neukládají) a jednorázový `confirm_code` (32 B).
  `expires` se přepíše na 10 minut od callbacku. Opakovaný callback téže
  transakce je `oidc_invalid_state`.
- **Endpointy potvrzení** leží pod cestou callbacku, protože jen tam
  prohlížeč pošle cookie vazby. Všechny berou `{code}` jen jako
  `application/json` (jinak 415) a nejdřív ověří kód v lhůtě
  (`oidc_invalid_state`, 400) a cookie (`oidc_link_browser_mismatch`, 403);
  sdílí limit požadavků třídy login:
  - `pending` → `{account: {provider, name, email}, user: {fullName, login,
    email}, dataSource: {name}, emailMismatch}`. `emailMismatch` = účet
    e-mail nemá, nebo se po oříznutí a bez ohledu na velikost písmen liší.
    Nic nezapíše;
  - `confirm` → nejdřív smaže transakci (kód je tím spálený, ze souběžných
    volání uspěje jedno), pak `InviteIdentityLinker::link()` a relace;
    odpověď je rovnou tělo jako `exchange`. Neprojde-li připojení
    (`oidc_identity_taken` 409, `oidc_invite_invalid` 400), transakce je
    pryč, ale token pozvánky platí dál;
  - `cancel` → smaže transakci. Do evidence identit se nic nepíše
    a pozvánka platí dál.

- **`link-start`** je výjimka z přihlášení (pozvaný session nemá) —
  oprávněním je token pozvánky v těle. Neznámý poskytovatel 404
  `NOT_FOUND`; neplatný, použitý, prošlý nebo jiný než pozvánkový token
  i neaktivní nebo systémový uživatel 400 `INVALID_TOKEN`; nedostupný
  poskytovatel 502 `OIDC_PROVIDER_ERROR`. Sdílí limit požadavků třídy
  login (10 za minutu na IP). Tělo bere jen jako `application/json`,
  jinak 415 `UNSUPPORTED_MEDIA_TYPE` — formulář z cizí stránky takový
  požadavek bez preflightu neodešle, takže oběti nejde podstrčit cookie
  a transakci s cizím tokenem.
- **Připojení je vázané na prohlížeč** (#44 D15). `link-start` vygeneruje
  náhodnou hodnotu (32 B), pošle ji v cookie `shpd_oidc_link` (`HttpOnly`,
  `SameSite=Lax`, `Secure` přes https, `Max-Age` = životnost transakce,
  `Path` = cesta callbacku včetně `/{ds-id}` při adresování cestou —
  jiný požadavek ji nedostane) a do transakce uloží jen její SHA-256
  (`browser_binding`). Callback transakce s `link_token_id` porovná otisk
  cookie z požadavku (`Request::getCookie()`) s transakcí; chybí-li
  transakci otisk, požadavku cookie, nebo se neshodují, končí
  `oidc_link_browser_mismatch` — **dřív, než se zavolá poskytovatel
  a `InviteIdentityLinker`**, takže se token nespálí, identita nevznikne
  a pozvánka platí dál. Tutéž kontrolu mají endpointy potvrzení:
  úspěšný callback proto cookie se stejnou hodnotou prodlouží na lhůtu
  potvrzení (`Max-Age` 600) a smaže ji až `confirm` nebo `cancel`; chyba
  callbacku ji smaže hned. Proč: transakce sama k prohlížeči vázaná není. Bez
  vazby by správce kteréhokoli zdroje dat pozval vlastního uživatele,
  zavolal `link-start` a authorize URL poslal oběti — ta přihlášená na
  hostingu projde tichým SSO (`docs/hosting.md` §5.4) bez jediné otázky
  a její Shipard účet by se připojil k útočníkovu uživateli. U běžného
  přihlášení je totéž neškodné (oběť se přihlásí sama sebou), proto
  `start` cookie nenastavuje a callback bez `link_token_id` ji nečte ani
  nemaže. Dvě připojení rozběhnutá v jednom prohlížeči: druhý
  `link-start` cookie přepíše a první skončí neshodou.
- **Cookie vazby je jediná cookie API a není přihlašovací údaj** —
  relace dál žije jen v `localStorage` a v hlavičce `Authorization`;
  cookie sama nic neotevře, jen dovolí dokončit připojení, které tento
  prohlížeč začal.
- **Transakce nese id tokenu** (`link_token_id`), ne jeho text — v URL
  ani v databázi plaintext pozvánky není.
- **Callback s `link_token_id` nejde přes `IdentityMapper`**: e-mail
  u poskytovatele se s e-mailem uživatele neporovnává, `autoLinkEmail`
  ani `jitProvision` se neuplatní. Komu účet patří, říká pozvánka.
- **Callback předem ověří, že by připojení prošlo**
  (`InviteIdentityLinker::check()` — token přes `findById()`, aktivní
  uživatel, účet nepatří jinému), a nic nezapíše: co by stejně neprošlo,
  se člověka neptá. Rozhoduje až `link()` při potvrzení.
- **Token se spálí až s úspěšným připojením.** `InviteIdentityLinker::link()`
  běží v jedné transakci: spálení tokenu (`consumeById`, rozhodují
  affected rows) → kontrola, že je uživatel dál aktivní a není systémový
  → `UserIdentities::link(…, via: invite)`. Účet jiného uživatele
  (`takenByOther`) = `oidc_identity_taken` a **rollback** — pozvánka
  platí dál a pozvaný zvolí jiný způsob. Token mezitím použitý, prošlý
  nebo nahrazený = `oidc_invite_invalid`.
- Účet, který už témuž uživateli patří, projde (pozvánka se spálí,
  uživatel je přihlášen, nová událost nevzniká).
- Po připojení je pozvaný rovnou přihlášen — `confirm` vrací token relace
  v těle odpovědi, kód `handoff` se nepoužívá.

Stačí jeden způsob; další se doplní novou pozvánkou. Odpojit účet
poskytovatele jde v detailu uživatele (akce záznamu
`core.system.unlinkIdentity`, jen administrátor) nebo příkazem
`user-identity-unlink` — obojí přes `UserIdentities::unlink()`.

### Chybové kódy

Přihlášení: redirect `/app/?login_error={kod}`, frontend překládá přes
`login.error.{kod}`. Připojení účtu pozvánkou: redirect
`/app/?invite_error={kod}`, nebo kód chyby API z endpointů potvrzení;
překlad přes `invite.error.{kod}` (neznámý kód má obecný text):

| Kód | Význam |
|-----|--------|
| `oidc_denied` | Uživatel odmítl na straně IdP (`?error=` v callbacku) |
| `oidc_invalid_state` | Neznámý / expirovaný / už použitý state, u potvrzení připojení kód |
| `oidc_provider_error` | Discovery, code exchange nebo validace id_tokenu selhaly |
| `oidc_no_account` | Identita nemá účet a auto-link/JIT nejsou povolené |
| `oidc_email_ambiguous` | E-mail odpovídá více účtům |
| `oidc_account_inactive` | Propojený uživatel je deaktivovaný |
| `oidc_login_conflict` | JIT: login (= e-mail) už existuje |
| `oidc_identity_taken` | Připojení pozvánkou: účet poskytovatele už patří jinému uživateli — pozvánka platí dál |
| `oidc_invite_invalid` | Připojení pozvánkou: pozvánka mezitím použitá, prošlá nebo nahrazená novou, nebo pozvaný uživatel už není aktivní |
| `oidc_link_browser_mismatch` | Připojení pozvánkou: callback nebo potvrzení v jiném prohlížeči, než který pozvánku otevřel (chybí cookie vazby, neshoduje se, nebo transakce otisk nemá) — pozvánka platí dál (#44 D15) |

### Shipard ID jako provider (hosting OP)

Hosting DS umí vystupovat jako OIDC Provider (`docs/hosting.md` §5.4,
D2/D10/D12) — centrální „Shipard ID" pro ostatní DS. RP strana se nemění:
hosting OP je běžná položka `auth.providers` klientského DS:

```json
{
    "id": "shipard-id",
    "label": "Shipard ID",
    "issuer": "https://portal.example.com/api/v1/_hosting/oidc",
    "clientId": "<ds_id klientského DS>",
    "autoLinkEmail": true
}
```

Secret z `shpd-ds hosting-oidc-client --generate` patří na klientském DS do
`secrets/oidc-shipard-id.client-secret` (`shpd-ds ds-secret set
oidc-shipard-id.client-secret`); agent `hosting-sync` ho tam zapisuje sám.

Dev tvar issueru: `http://127.0.0.1/{hosting-ds-id}/api/v1/_hosting/oidc`
(http je povolené jen pro localhost/127.0.0.1). Redirect URI klienta
registruje na hostingu `shpd-ds hosting-oidc-client` a musí přesně
odpovídat odvození RP: dev
`http://{host}/{ds-id}/api/v1/_auth/oidc/callback`, prod
`https://{host}/api/v1/_auth/oidc/callback`. OP vydává id_token s claimy
`sub`/`email`/`email_verified: true`/`name`/`nonce`, takže `autoLinkEmail`
i `jitProvision` fungují dle politiky DS.

## Frontend

- `main.js` při bootu (před mountem) detekuje `?login=oidc&code=` →
  `exchangeOidc()` → `authStore.setAuth()` → `history.replaceState` (kód
  nesmí přežít reload). `?login_error=` → `loginNotice` store → LoginScreen;
  s platnou relací se přihlašovací obrazovka nevykreslí a chyba jde
  globálním oznámením (`noticeStore`). `?link_confirm=` a `?invite_error=`
  → `authAction` store (`link-confirm`, `invite-error`) → LinkConfirmScreen.
  Kombinovaný příchod `…&op_auth=…` (return_to kontinuita) po úspěšném
  exchange navíc naplní `opAuth` store; při neúspěchu se opAuth nenastavuje
  (txn na hostingu doexpiruje sama).
- `LoginScreen.svelte`: z `appInfoStore.auth` — `local: false` skryje
  formulář; tlačítka providerů (label z konfigurace) navigují na
  `oidcStartUrl(id, returnTo)` (plná navigace, ne fetch); `returnTo`
  = `?op_auth={txn}` při pending OP transakci. Oddělovač
  (`login.providerHint`) jen když je vidět obojí.
- **V nativní aplikaci** (#177 U79, U83) jde tlačítko poskytovatele přes
  `startProviderSignIn()` z `native/externalAuth.js`: bez mostu, bez
  capability `auth.external` a pro Shipard ID naviguje jako výše; jinak
  vytvoří verifier, zavolá `auth.external` s adresou startu a výzvou
  `native`, z `callbackUrl` přečte kód (`parseCallbackUrl()`) a vymění ho
  `exchangeOidc(code, verifier)`. Po úspěchu `authStore.setAuth()` a
  `location.replace()` na `signInReturnUrl()` — hlavní aplikace, hlavní
  aplikace s `?op_auth=…` (start ji přečte jako příchod od OP), nebo adresa
  miniaplikace. Tlačítka poskytovatelů jsou po dobu volání neaktivní;
  zavřené okno (`CANCELLED`) nic neukáže, `login_error` ukáže text
  `login.error.<kód>`, chyba mostu a adresa mimo kontrakt `login.failed`.
  Viz `docs/frontend.md` kap. 13.5.
- Pure helpery `parseOidcRedirect` / `buildOidcStartUrl` /
  `parseSignInReturn` v `api/oidc.js` (bez závislosti na window —
  testovatelné v node:test). Návratové parametry (`op_auth`, `app`) čte
  `parseSignInReturn()` jednou pro adresu stránky (`main.js`) i pro
  `callbackUrl` mostu.
- Stránka pozvánky (`SetPasswordScreen.svelte` v režimu pozvánky, viz
  Frontend (0b)): tlačítko poskytovatele volá `startInviteLink(token,
  providerId)` z `api/auth.js` (`POST …/link-start`) a naviguje na vrácenou
  adresu. Cookie vazby na prohlížeč z odpovědi uloží prohlížeč sám
  (`fetch` na stejný origin, výchozí `credentials`), frontend s ní
  nepracuje. Návrat je `?link_confirm=` nebo `?invite_error=`.
- **`LinkConfirmScreen.svelte`** (#44 D17): účet poskytovatele, komu a kde
  se připojí, varování podle `emailMismatch`, Připojit / Zrušit. Tatáž
  obrazovka ukazuje chyby připojení — text a radu otevřít pozvánku znovu
  dává čistá `inviteErrorView()`; u `oidc_invite_invalid` rada není,
  pomůže jen nová pozvánka. Chyba sítě nebo limitu jde zopakovat.
- **Přednost obrazovek před relací** (#44 D19): kterou obrazovku aplikace
  ukáže, říká čistá `startScreen()` v `api/authActions.js` — odkaz
  z e-mailu, potvrzení připojení i jeho chyby mají přednost před aplikací
  přihlášeného uživatele. `browserSession()` porovná login pozvaného
  s přihlášeným: jiného uživatele obrazovka předem oznámí a po nastavení
  hesla nebo po úspěšném `confirm` ho odhlásí (`stores/signOut.js`, server
  i prohlížeč); nepovedené připojení ho neodhlásí. Preference relace
  (jazyk) se u těchto obrazovek při startu nenačítají — změna jazyka
  stránku načte znovu a token nebo kód, který je jen v paměti, by se
  ztratil. Načtou se při vstupu do aplikace.
- Rám všech přihlašovacích obrazovek (karta, logo, nadpis) je
  `components/auth/AuthScreen.svelte`, styly obsahu `authScreen.css`.

## Admin model — is_admin a ochrana systémových tabulek (Fáze 0a)

Minimální model oprávnění (D16): boolean `is_admin` na `core_system_users`
+ plošný guard — CRUD/viewer/form/lookup akce nad tabulkami `core_system_*`
vyžadují admina, jinak `403 FORBIDDEN_SYSTEM_TABLE`. Plné RBAC mimo scope,
model je s ním dopředně kompatibilní.

- `AuthMiddleware` joinuje session na users: propíše `is_admin` do
  `AuthContext->isAdmin` a session **neaktivního** účtu odmítne (401) —
  deaktivace platí okamžitě, ne až od dalšího loginu.
- **API klíče mají `isAdmin: false` vždy** — integrace do systémových
  tabulek nemají co dělat, provisioning jde přes CLI.
- Odpověď `login` i OIDC `exchange` nese `user.is_admin`; frontend přes
  `authStore.isAdmin` jen nezobrazuje mrtvé odkazy, zdroj pravdy je server
  (`TableAccessGuard` + server-side filtr settings navigace — položky nad
  `core_system_*` se ne-adminovi do stromu vůbec nepošlou).
- CLI: `user-create --admin`, `user-set-admin --login xy [--revoke]`
  s pojistkou proti odebrání posledního aktivního admina (viz `docs/cli.md`).
- Citlivé sloupce (`password_hash`, `key_hash`) mají `"sensitive": true` —
  nikdy neopustí server ani pro admina (viz `docs/table-definitions.md`).
- **Rollout na existující DS**: po `ds-upgrade` spustit `user-set-admin`
  pro adminské účty, jinak systémové tabulky v UI zmizí všem.

## Samoobsluha účtů — pozvánky, reset a změna hesla, relace (Fáze 0b)

Kompletní hygiena lokálních účtů nad odchozí poštou (`docs/mail/outbound.md`)
a admin modelem (0a). Rozhodnutí D19–D21.

### Jednorázové tokeny (D19)

Tabulka `core_system_auth_tokens` (tableId 426, `keepOnReset`): `purpose`
(`invite` | `password_reset`), `user_id`, `token_hash`, `created`, `expires`,
`used_at`. V DB je **jen SHA-256 hash** plaintextu (vzor API klíče) —
plaintext `shpd_pt_` + 32 B base64url jde jednorázově do mailu nebo do
odkazu pozvánky.

Řádky jsou zároveň **evidence** (#220 D10) — tokeny pozvánek se nemažou.
K tomu slouží nullable sloupce:

| Sloupec | Význam |
|---------|--------|
| `created_by` | kdo token vydal; NULL = systém nebo zapomenuté heslo |
| `channel` | jen pozvánka: `email` \| `link` |
| `delivery`, `delivery_at` | jen pozvánka e-mailem: `queued` \| `sent` \| `redirected` \| `dropped` \| `failed` a kdy se stav zapsal |
| `used_via` | jak byl token spálen: `password` \| `identity` |
| `revoked_at`, `revoked_by`, `revoke_reason` | zrušení: `replaced` (nový token téhož účelu) \| `revoked` (Zrušit pozvánku) |

Do tabulky zapisuje jen `Shipard\Core\Auth\AuthTokenService`:

- `issue(userId, purpose, ttl, createdBy, channel)` — čekající tokeny
  stejného purpose+user (nepoužité, nezrušené, neprošlé) **zruší** s důvodem
  `replaced` (platí poslední vydaný) a vloží nový; obojí v jedné transakci.
  Prošlý token zůstává prošlým. Vrací `IssuedToken` — id řádku, plaintext
  a konec platnosti. TTL: reset **1 h** (`RESET_TTL_SECONDS`), pozvánka
  **7 dní** (`INVITE_TTL_SECONDS`).
- `validate(token, purposes)` — neburning kontrola (hash + purpose +
  nepoužitý + nezrušený + neexpirovaný) → user_id. Umožňuje zkontrolovat
  politiku hesla, aniž by chyba spálila token.
- `consume(token, purposes, via)` — atomický `UPDATE … SET used_at,
  used_via` rozhodnutý přes affected rows: single-use i při souběhu. Miss
  větev volá `prune()`.
- `find(token, purposes)` — jako `validate()`, vrací i id a účel tokenu
  (`{id, userId, purpose}`); `findById(tokenId, purposes)` — totéž podle
  id, vrací user_id; `consumeById(tokenId, purposes, via)` — spálení podle
  id se stejnou atomickou kontrolou, bez úklidu. Podle id pracuje připojení
  účtu pozvánkou (#44 D9): transakce OIDC si pamatuje id tokenu, ne text.
- `revoke(userId, purpose, by)` — zruší čekající token (důvod `revoked`),
  vrací, jestli nějaký byl. **Zrušený token neprojde žádnou kontrolou
  platnosti** — `find`, `findById`, `consume` ani `consumeById`.
- `pending(userId, purpose)` — čekající platný token (nejvýš jeden),
  `history(userId, purpose)` — evidence bez `token_hash`, nejnovější první.
- `recordDelivery(tokenId, delivery, at)` / `deliveryOf(tokenId)` — stav
  doručení pozvánky; jen účel `invite`, neznámé id nic nezmění.
- `prune()` — maže jen tokeny **obnovy hesla** prošlé >30 dní (žádný cron
  není potřeba). Pozvánky zůstávají.

Způsob přijetí zapisují volající: `PasswordController::reset()` →
`password`, `InviteIdentityLinker::link()` → `identity`.

Pozvánka je technicky reset s delším TTL a jinou šablonou — obě purposes
konzumuje stejná landing page (`/_auth/password/reset` bere obě).

### Forgot / reset flow (D20 — anti-enumerace)

```
POST /_auth/password/forgot {identifier}     public, vždy 200
POST /_auth/password/reset  {token, password} public
POST /_auth/token-info      {token}           public, token nespotřebuje
```

- Forgot: přesná shoda loginu, jinak všechny účty s daným e-mailem (v mailu
  je uveden login — e-mail sdílený více účty dostane mail per účet).
  Neaktivní, `is_system` a účty bez e-mailu se **tiše přeskočí**; odpověď je
  vždy `{"status":"ok"}` a mail jde přes outbox
  (`MailOutboxService::enqueueAndSend()`), takže se existence účtu nedá
  odvodit ani časově. Selhání enqueue se jen zaloguje.
- Reset: pořadí validace → politika → consume. Chyba politiky (`400
  PASSWORD_POLICY`) token nespálí — uživatel heslo opraví a odešle znovu.
  Neplatný/expirovaný/použitý token → jednotně `400 INVALID_TOKEN`.
  Úspěch nastaví bcrypt hash a **zneplatní všechny sessions** uživatele
  (`SessionService::invalidateAllForUser`).
- **`token-info`** (#44 D18): stránka odkazu se ptá hned při otevření.
  Platný token vrací `{kind: "invite" | "setPassword", user: {fullName,
  login}, dataSource: {name}}` — e-mail ani id uživatele ne. Neplatný,
  použitý, prošlý i nahrazený token a neaktivní nebo systémový uživatel =
  `400 INVALID_TOKEN`. Totéž pravidlo má `reset`
  (`PasswordController::findByToken()`). `kind` říká účel tokenu, ne odkaz.
- Endpointy jsou exempt v `AuthMiddleware` a sdílí login rate-limit
  bucket (10/min/IP) v `RateLimitMiddleware`.

Mailové šablony: `modules/core/system/mail/{cs,en}/{reset,invite}.{txt,html}`,
renderer `Shipard\Core\Mail\MailTemplate` (soubor + `strtr`, subject =
první řádek `Subject:` v `.txt`, fallback jazyka na `en`). Placeholders
`{full_name} {login} {ds_name} {link} {ttl}`; jazyk dle
`DataSourceConfig::getDefaultLanguage()`, `ds_name` = setting `app.name`
?? install name. Link: `{scheme}://{host}{devPrefix}/app/?auth_action=
set-password&token=…` (dev prefix jako u OIDC redirectů) — skládá ho
jedna funkce `Core\Auth\AuthLinkUrl::of(baseUrl, akce, token)` ze základní
adresy zdroje dat (`RequestBaseUrl`); pozvánka má
vlastní akci `auth_action=invite` — stránka s volbou způsobu přihlášení
(#44 D8). Text pozvánky proto neříká „nastavte si heslo“ a poskytovatele
nevyjmenovává. Starší odkaz `set-password` s tokenem pozvánky ukáže
stránku pozvánky — o podobě rozhoduje účel tokenu z `token-info`.

### Pozvánka (invite)

```
POST /_users/{id}/invite    admin only (session)
```

Logika pozvánek je na jednom místě — služba `Shipard\Core\Auth\Invitations`
(#220 D6); endpoint je její tenký obal pro API:

- `send(userId, createdBy, baseUrl)` → `InvitationDelivery` — pozvánka
  e-mailem. Vydání tokenu (kanál `email`, doručení `queued`) a zařazení
  zprávy do fronty jsou **jedna transakce**, pokus o odeslání
  (`MailOutboxService::sendNow()`) běží až po ní. Chybí-li
  `mail.defaultFrom`, předchozí pozvánka platí dál a v evidenci nic
  nepřibude. Výsledek se čte z řádku tokenu.
- `createLink(userId, createdBy, baseUrl)` → `InvitationLink {url,
  expires}` — pozvánka odkazem (kanál `link`), mail neposílá. Odkaz nese
  plaintext tokenu a nikam se neukládá.
- `revoke(userId, by)`, `pending(userId)`, `history(userId)` — nad
  `AuthTokenService` s účelem `invite`.
- `safetyFor(email, serverConfig, dsConfig)` → `InvitationSafety` — co
  výsledná pojistka pošty zdroje dat s pozvánkou udělá (nic / přesměruje
  s cílem / zachytí). Rozhoduje tatáž `MailSafetyGuard`, která zprávu ve
  frontě zpracuje.

Pozvat lze jen aktivního ne-systémového uživatele s e-mailem — e-mailem
i odkazem; jinak `InvitationException` s důvodem (`userNotFound`,
`userNotActive`, `noEmail`). Obě cesty vydávají token téhož účelu, takže
nová pozvánka předchozí čekající ruší.

**Doručení** (#220 D8): zpráva pozvánky nese `origin_ref`
`auth:invitation:<id tokenu>` a co se s ní ve frontě stalo, zapíše na řádek
tokenu posluchač `InvitationDeliveryListener` (`core.system`,
`mailOutboxListeners`): `sent` bez zásahu pojistky → `sent`, přesměrování →
`redirected`, zachycení → `dropped`, vyčerpané pokusy → `failed`, vrácení
do fronty → `queued`. Pojistka odchozí pošty pro pozvánky platí bez
výjimek (D1) — pod pojistkou pozvánku předá odkaz. Obnova hesla
(`auth:password_reset:<id uživatele>`) posluchače nemá.

Zpráva pozvánky i obnovy hesla se zařazuje s příznakem jednorázového
obsahu: po odeslání (i zachycení pojistkou) fronta odkaz s tokenem z těla
odstraní (#220 D5, `docs/mail/outbound.md` → Jednorázový obsah zprávy).

Endpoint: 404 `NOT_FOUND`, `400 BAD_REQUEST` (neaktivní nebo systémový
uživatel), `400 NO_EMAIL`, chybějící `mail.defaultFrom` → `500
MAIL_NOT_CONFIGURED` (na rozdíl od forgotu se chyba adminovi přizná).
Úspěch vrací `{status: "ok", delivery}` — stav doručení po synchronním
pokusu. Aplikace endpoint nevolá — pozvánky obsluhují akce záznamu (níže).
Doporučený onboarding: `user-create` **bez** `--password` (NULL hash = bez
lokálního loginu) → pozvánka.

**Akce v detailu uživatele** (#220 D2–D4, D6) jsou akce záznamu modulu
`core.system` (`recordActions`, jen administrátor, v pořadí před Odpojit
účet) — pevné id `invite` ve `Viewer.svelte` zaniklo a `UsersViewer`
vlastní akce detailu nemá:

| Akce | Kdy je vidět | Co dělá |
|------|--------------|---------|
| `sendInvitation` Poslat pozvánku | aktivní ne-systémový uživatel s e-mailem | `Invitations::send()`. Potvrzení **jen když pojistka pošty zasáhne** (`safetyFor()`): zachycení radí odkaz, přesměrování jmenuje cílovou adresu. Výsledek podle doručení: `sent` úspěch, `redirected` info s adresou, `dropped` varování, jinak „čeká ve frontě“ |
| `createInvitationLink` Vytvořit odkaz pozvánky | totéž | `Invitations::createLink()` s adresou zdroje dat z kontextu akce (`baseUrl`; bez ní `LogicException`, ne odkaz bez adresy). Potvrzení vždy — nová pozvánka ruší čekající. Výsledek nese obsah: blok `code` s odkazem (`copy: true`) a hlášku o platnosti; okno výsledku je **jediné místo**, kde se odkaz ukáže |
| `revokeInvitation` Zrušit pozvánku (`danger`) | uživatel má čekající pozvánku — i neaktivní | `Invitations::revoke()`; nic čekajícího = chyba formuláře |

Společný základ je `Actions\InvitationAction` (podmínka „jde pozvat“,
služba `Invitations` z kontextu akce, texty z katalogu
`core.system.viewerDetailLabels` → `texts`, klíče `invitation.*`).
`InvitationException` (uživatel se od vykreslení detailu změnil)
a chybějící `mail.defaultFrom` končí chybou formuláře 422, ne chybou
serveru. Odkaz pozvánky se neloguje — z výsledku akce server zapisuje jen
úroveň (`docs/modules.md` → Obsah výsledku).

**Tab Pozvánky** (druhý tab detailu, i u neaktivního uživatele) je
tabulka z `AuthTokenService::history()` — nejnovější první, bez odkazu
a bez hashe: Vytvořeno, Vytvořil, Kanál, Doručení (jen u e-mailu), Platí
do, Stav. Stav se odvozuje při čtení (`UsersViewer::invitationState()`):

| Řádek evidence | Stav |
|----------------|------|
| `used_at` + `used_via` `password` / `identity` / prázdné (starší řádek) | Přijata — heslem / Přijata — účtem poskytovatele / Přijata |
| `revoked_at` + `revoke_reason` `replaced` / jinak | Nahrazená / Zrušená |
| `expires` v minulosti | Prošlá |
| jinak | Čeká |

Řádek z doby před evidencí (bez vydavatele, kanálu a doručení) má v těch
sloupcích pomlčku. Texty sloupců, kanálů, doručení a stavů jsou klíče
`invitations.*` téhož katalogu.

Odkaz v e-mailu vede na stránku pozvánky (`auth_action=invite`), kde si
pozvaný zvolí heslo, nebo účet poskytovatele — viz Pozvánka s volbou
způsobu přihlášení (#44 D8). Zdroj dat s vypnutým přihlášením heslem
(`auth.local: false`) tak pozvánkou přijme uživatele, který heslo nikdy
mít nebude.

Detail uživatele ukazuje ve skupině **Přihlášení** heslo jako příznak
a připojené účty poskytovatelů (název z politiky přes
`SignInProviders::label()`, e-mail při připojení, datum připojení,
poslední přihlášení); akce **Odpojit účet** je akce záznamu modulu
(`Actions\UnlinkIdentityAction`, #44 D4, D11).

### Uživatel ↔ Osoba a importovaní uživatelé (#93 D6–D8)

Uživatel (`core_system_users`) a Osoba (`base_persons_persons`) jsou
oddělené entity. Vazbu nese nepovinný sloupec **`person`** u uživatele —
přidává ho rozšíření z `base.persons` (`core.system` na Osobách záviset
nemůže), takže zdroj dat bez Osob (portál hostingu) ho nemá a kód jeho
přítomnost ověřuje přes `TableDefinition`. Ve formuláři uživatele je to
lookup **Osoba** (JSONC `core.system/forms/core_system_users.jsonc`,
element `optional`), detail uživatele ukazuje jméno Osoby. Na přihlašování
vazba vliv nemá.

Migrace ze starého systému zakládá uživatele přes
`POST /_exchange/users/user/apply` (`docs/exchange-format.md` → Uživatelé)
— pro Osoby, které jsou autorem dokladu nebo záznamu spisovny. Takový
uživatel je **neaktivní, bez hesla a bez práv admina** a přihlásit se
nemůže žádnou cestou:

- lokální login: `is_active = 0` a `password_hash NULL`;
- OIDC auto-link hledá jen aktivní účty, takže ho nepropojí; s `jitProvision`
  skončí přihlášení stejným e-mailem na `oidc_login_conflict` (login = e-mail
  už existuje) — do aktivace je to žádoucí stav, ne chyba;
- pozvánku neaktivnímu účtu poslat nejde.

**Aktivace je ruční akce admina** (D8): Nastavení → Ostatní → Systém →
Uživatelé, zaškrtnout **Aktivní**. Potom funguje pozvánka (`Poslat
pozvánku` v detailu) i auto-link OIDC podle e-mailu. Neaktivní uživatel
dál smí být autorem dokladu (`docs_core_heads.author`) — v nabídce pole
Vystavil se ukáže jen jako aktuální hodnota s poznámkou „neaktivní“.

### Politika hesel (D21)

`Shipard\Core\Auth\PasswordPolicy`: min. **12 znaků** a heslo ≠ login
(case-insensitive). Nic dalšího — komplexitní pravidla jsou security
theater. Reset zneplatní všechny sessions; změna hesla všechny kromě
aktuální.

### Změna hesla a relace

```
POST   /_auth/password/change          session — {currentPassword, newPassword}
GET    /_auth/sessions                 session — vlastní relace
DELETE /_auth/sessions/{id}            session — jen vlastní; cizí id → 404
POST   /_auth/sessions/revoke-others   session — odhlásí ostatní zařízení
```

- Change: `password_hash NULL` (OIDC/JIT účet) → `400 NO_LOCAL_PASSWORD`;
  špatné současné heslo → 401; pak politika; úspěch →
  `invalidateOthers` (aktuální session žije).
- Sessions list vrací `{id, created, expires, ip_address, current}` —
  `current` podle tokenu z `AuthContext`, **token se nikdy nevrací**.
  Delete cizí session → `404 NOT_FOUND` bez leaku existence.
- Login envelope (login i OIDC exchange) nese `user.has_password` —
  frontend podle něj skrývá panel změny hesla.

### Frontend (0b)

- `main.js` boot: `?auth_action=set-password&token=` nebo
  `?auth_action=invite&token=` (parser `api/authActions.js`, pure) →
  in-memory `authAction` store + `history.replaceState` →
  `SetPasswordScreen`. Ta se zeptá `token-info` (#44 D18): platný odkaz
  ukáže, pro koho je, neplatný rovnou hlášku bez formuláře, chyba sítě jde
  zopakovat. Úspěch → flash `loginNotice` (typ `success`) na LoginScreen.
- **Stránka pozvánky** je táž obrazovka v režimu `invite` (#44 D8): co
  ukáže, říká čistá `tokenScreenContent(kind, auth)` v
  `api/authActions.js` z politiky v `appInfoStore.auth` — formulář hesla
  jen při `local`, tlačítko za každého poskytovatele, oddělovač jen když
  je vidět obojí, hláška místo prázdné stránky u zdroje dat bez jediného
  způsobu. Odkaz na reset hesla (`set-password`) ukazuje vždy jen heslo.
- Odkaz otevřený v prohlížeči s přihlášenou relací má přednost před
  aplikací — viz Frontend → Přednost obrazovek před relací.
- LoginScreen: odkaz „Zapomenuté heslo?“ (jen při `auth.local`) → inline
  forgot form; odpověď je vždy „Pokud účet existuje…“.
- Nastavení účtu → **panel Zabezpečení** (`accountSecurity`): změna hesla
  (skrytá při `has_password === false`) + moje relace. Panel je nový druh
  nav položky `panel` — registrace `panels[]` + `accountItems[]` v
  `module.jsonc`, vykreslení mapou panelId → komponenta v
  `ContentArea.svelte` (viz `docs/app-settings.md`).

## Break-glass (D9/D15)

```bash
cd /opt/shipard/data-sources/{id}
vendor/bin/shpd-ds auth-emergency-login --login jan.novak
```

Najde aktivního uživatele, `SessionService::createSession()` přímo do DB,
vytiskne token + návod (localStorage / curl). Funguje bez ohledu na auth
politiku — `local: false`, nedostupný IdP i rozbitá `auth` sekce configu.
Každé použití zaloguje warning (`ErrorLogger`).

## Vývoj a test s Keycloakem v dockeru

```bash
docker run -d --name keycloak -p 8080:8080 \
  -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e KC_BOOTSTRAP_ADMIN_PASSWORD=admin \
  quay.io/keycloak/keycloak:latest start-dev
```

1. Admin konzole `http://localhost:8080` → nový realm `shipard-dev`.
2. Clients → Create: `Client ID` = `shipard`, Client authentication **On**,
   Standard flow **On**. Valid redirect URI:
   `http://127.0.0.1/{ds-id}/api/v1/_auth/oidc/callback`.
3. Credentials tab → zkopírovat Client secret.
4. Users → založit uživatele s e-mailem (Email verified **On**), nastavit heslo.
5. Do `config/main.json` DS:

```jsonc
"auth": {
    "providers": [{
        "id": "keycloak-dev",
        "label": "Keycloak (dev)",
        "issuer": "http://localhost:8080/realms/shipard-dev",
        "clientId": "shipard",
        "autoLinkEmail": true,
        "jitProvision": true
    }]
}
```

6. Client secret z kroku 3 do `secrets/` (skrytý dotaz; `main.json` tajemství
   nenese, #126 D2):

```bash
cd /opt/shipard/data-sources/<ds-id> && shpd-ds ds-secret set oidc-keycloak-dev.client-secret
```

**Pozn.:** issuer musí být https; jedinou výjimkou je `http://localhost` /
`http://127.0.0.1` (dev Keycloak bez TLS proxy) — viz
`OidcProviderConfig::isAllowedIssuerUrl()`. Stejné pravidlo vynucují i
skutečná HTTP volání v `OidcDiscovery`/`OidcClient`.

Smoke bez prohlížeče:

```bash
curl -s http://127.0.0.1/{ds-id}/api/v1/_app/info | jq .data.auth
curl -si "http://127.0.0.1/{ds-id}/api/v1/_auth/oidc/start?provider=keycloak-dev" | grep -i location
```

## Soubory

| Soubor | Role |
|--------|------|
| `src/Api/Middleware/AuthMiddleware.php` | Ověření tokenu, fail-closed bez přihlášení, seznam výjimek (`EXEMPT`, `OPTIONAL`) |
| `tests/Unit/Api/Middleware/AuthMiddlewareTest.php` | Výčet výjimek jako výslovné očekávání, chráněné cesty všech skupin Routeru |
| `src/Api/SessionService.php` | Mintování/invalidace `shpd_st_` sessions (login, OIDC, break-glass) + hromadné invalidace (reset/change) |
| `src/Core/Auth/AuthTokenService.php`, `IssuedToken.php` | Jednorázové tokeny pozvánka/reset (hash v DB, single-use; `find` s účelem pro `token-info`, `findById` / `consumeById` pro připojení účtu pozvánkou) a jejich evidence: rušení, kanál, doručení, způsob přijetí |
| `src/Core/Auth/Invitations.php`, `InvitationDelivery.php`, `InvitationLink.php`, `InvitationSafety.php`, `InvitationException.php` | Služba pozvánek: e-mailem, odkazem, zrušení, čekající pozvánka, historie, pojistka pošty pro adresu |
| `src/Core/Auth/AuthLinkUrl.php` | Odkaz s jednorázovým tokenem — pozvánka i obnova hesla |
| `modules/core/system/src/InvitationDeliveryListener.php` | Posluchač fronty pošty: doručení pozvánky na řádek tokenu |
| `src/Core/Auth/PasswordPolicy.php` | Politika hesel (≥12 znaků, ≠ login) |
| `src/Api/Controller/PasswordController.php` | Forgot/reset/change, token-info, invite, sessions endpointy |
| `src/Core/Mail/MailTemplate.php` | Minimální renderer mailových šablon (strtr) |
| `modules/core/system/src/UsersViewer.php` | Settings viewer uživatelů: způsoby přihlášení v Přehledu, tab Pozvánky (historie a stav pozvánek) |
| `modules/core/system/src/Actions/InvitationAction.php`, `SendInvitationAction.php`, `CreateInvitationLinkAction.php`, `RevokeInvitationAction.php` | Akce záznamu Poslat pozvánku, Vytvořit odkaz pozvánky a Zrušit pozvánku (`recordActions`, jen administrátor) |
| `modules/core/system/src/Actions/UnlinkIdentityAction.php` | Akce záznamu Odpojit účet (`recordActions`, jen administrátor) |
| `modules/core/system/src/SignInProviders.php` | Název poskytovatele z politiky pro detail a dialog |
| `src/Core/Auth/AuthPolicy.php`, `OidcProviderConfig.php` | Politika + validace konfigurace |
| `src/Core/Auth/OidcDiscovery.php` | Discovery + JWKS file cache, throttlovaný refresh |
| `src/Core/Auth/OidcClient.php` | Authorize URL, code exchange, validace id_tokenu |
| `src/Core/Auth/IdentityMapper.php` | `(issuer, sub)` → user_id, auto-link, JIT (zápis přes `UserIdentities`) |
| `src/Core/Auth/UserIdentities.php`, `LinkResult.php` | Jediný zápis identit: připojení, odpojení, evidence událostí, pojistka posledního správce |
| `src/Core/Auth/InviteIdentityLinker.php` | Připojení účtu tokenem pozvánky: `check()` v callbacku, `link()` při potvrzení (token + identita v jedné transakci) |
| `src/Core/Auth/OidcException.php`, `OidcIdentity.php` | Doménová chyba s kódem, DTO identity |
| `src/Core/Auth/NativeHandoff.php` | Přihlášení v nativní aplikaci: tvar výzvy, ověření verifieru, adresy `shipard://auth` |
| `src/Api/Controller/OidcController.php` | Endpointy start/callback/exchange/link-start a potvrzení připojení, cookie vazby na prohlížeč |
| `src/Command/DataSource/AuthEmergencyLoginCommand.php` | Break-glass CLI |
| `src/Command/DataSource/UserIdentityListCommand.php`, `UserIdentityUnlinkCommand.php` | CLI `user-identity-list` / `user-identity-unlink` |
| `modules/core/system/tables/core_system_user_identities.jsonc` | Mapovací tabulka (421), `systemManaged` |
| `modules/core/system/tables/core_system_user_identity_events.jsonc` | Evidence připojení a odpojení (498) |
| `modules/core/system/tables/core_system_auth_transactions.jsonc` | OIDC transakce (422), u připojení pozvánkou `link_token_id`, otisk cookie `browser_binding`, čekající účet `pending_identity` a kód `confirm_code`, u přihlášení v nativní aplikaci výzva `native_challenge` |
| `frontend/src/api/authActions.js` | Parser odkazu z e-mailu a čisté funkce obrazovek: `startScreen`, `browserSession`, `tokenScreenContent`, `inviteErrorView` |
| `frontend/src/components/auth/SetPasswordScreen.svelte`, `LinkConfirmScreen.svelte` | Stránka odkazu z e-mailu; potvrzení připojení účtu a jeho chyby |
| `frontend/src/stores/signOut.js` | Odhlášení na serveru i v prohlížeči |
| `frontend/src/api/oidc.js`, `api/auth.js` | Pure helpery, `exchangeOidc`, `oidcStartUrl` |
| `frontend/src/stores/loginNotice.svelte.js` | Chybový kód pro login obrazovku |
