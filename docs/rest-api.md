# Shipard — REST API

## 1. Přehled

Shipard poskytuje univerzální REST API generované automaticky z JSONC definic tabulek. Každá tabulka s definicí v modulovém systému automaticky získá sadu CRUD endpointů bez nutnosti psát kód pro každou tabulku zvlášť.

API dodržuje standardní REST konvence, používá JSON pro request/response body a poskytuje OpenAPI 3.1 specifikaci pro dokumentaci a generování klientů.

---

## 2. Multitenant architektura

Každý zdroj dat (data source) = jedna firma = jedna databáze = jedna subdoména.

### Mapování subdomény na zdroj dat

```
https://firma1.shipard.cz/api/v1/...  →  data source "firma1"
https://demo.shipard.cz/api/v1/...    →  data source "demo"
```

### Produkční mód — subdoména

Subdoména se mapuje na ID zdroje dat přes konfigurační soubor `/etc/shipard/domains.json`:

```json
{
    "firma1.shipard.cz": "a3f2-b8c1-d4e7-f9a0",
    "demo.shipard.cz": "x9y8-w7v6-u5t4-s3r2"
}
```

URL: `https://demo.shipard.cz/api/v1/{tabulka}`

### Development mód — DS ID v cestě

Pro vývoj bez domén: DS ID je první segment cesty, zbytek je standardní API cesta.
**Adresování cestou řídí režim serveru (`mode` v `server.json`), ne host** (#183 D1) —
v režimu `development` funguje pro jakýkoli host:

```
http://10.12.100.1/abcd-efgh-ijkl-mnop/api/v1/{tabulka}
https://10.12.100.1/abcd-efgh-ijkl-mnop/api/v1/{tabulka}
https://dev.example.com/abcd-efgh-ijkl-mnop/api/v1/{tabulka}
http://localhost/abcd-efgh-ijkl-mnop/api/v1/{tabulka}
                 ├── DS ID ──────────┤├── API cesta ──┤
```

Pro cestu s DS ID není potřeba `domains.json` — resolver ověří existenci adresáře
v `data-sources/`. Cesta, jejíž první segment tvar ID nemá, se i ve vývoji řeší
hostem přes `domains.json` (vlastní jméno pro zdroj dat tak zůstává možné).

Vývojový server má tři druhy vstupu (#183 D3); každý je jiný origin, takže
přihlášení ani nastavení v prohlížeči se mezi nimi nesdílejí:

| Vstup | Certifikát | Kdy |
|---|---|---|
| `http://<IP>/<ID>/` | žádný | vždy |
| `https://<IP>/<ID>/` | self-signed s adresami serveru, vyrobí ho server | volitelně, výchozí v nových instalacích |
| `https://<jméno>/<ID>/` | dodá vývojář | volitelně |

`http://localhost/<ID>/` (WSL) je pro prohlížeč zabezpečený kontext i bez
certifikátu. Vstupy přes https zapíná konfigurace serveru a `shpd-server
dev-https` (`docs/cli.md`, `docs/dev/linux-install.md`).

### Schéma adres

Absolutní adresy, které server skládá (redirect URI přihlášení OIDC, odkaz na
nastavení hesla v e-mailu, `servers` v OpenAPI), berou **schéma a host
z požadavku** — `Request::getScheme()` (`X-Forwarded-Proto`, jinak `HTTPS`)
a hlavička `Host` i s portem — a při adresování cestou prefix `/<ID>`. Jediné
místo je `Shipard\Api\RequestBaseUrl` (#183 D2); schéma se nikdy neodvozuje
z režimu serveru ani z tvaru hostu.

### Porovnání módů

| | Produkce | Development |
|---|---|---|
| URL | `https://demo.shipard.cz/api/v1/users` | `http(s)://<host>/abcd-efgh-ijkl-mnop/api/v1/users` |
| Resolve DS | Subdoména → `domains.json` → DS ID | První segment cesty ve tvaru ID → přímo `data-sources/{id}/`; jinak host → `domains.json` |
| DS ID v cestě | Nepoužije se nikdy (ani pro IP v hostu) | Pro jakýkoli host |
| SSL | Vyžadováno | Volitelné |
| Doména | Nutná | Není potřeba |
| `domains.json` | Nutný | Nepotřebný |

### Nginx konfigurace

Šablony jsou v `docs/nginx/`: `production.conf` (subdoména + SSL),
`development.conf` (http, DS ID v cestě) a `development-https.conf` (https
vstupy vývojového serveru — blok pro IP jako `default_server` na 443 a blok pro
jméno; site soubor z ní generuje `shpd-server dev-https`, jen když má vstup
certifikát). Site soubor `shipard.conf` generuje při instalaci
`scripts/install-packages.sh`. Z checkoutu si site includuje verzované soubory:
`shipard-common.conf`, v produkci `shipard-tls.conf` (parametry TLS + HSTS),
ve vývoji `shipard-tls-params.conf` (bez HSTS) a `development-locations.conf`
(bloky `location` společné pro http i https). Blok PHP zůstává v site souboru —
cesta k socketu FPM se liší podle serveru; vývojové šablony v něm předávají
hlavičku `Host` i s portem (`$http_host`).

### Rozhodnutí v `DataSourceResolver`

Resolver dostává režim serveru, host a cestu:

1. Režim `development` a první segment cesty má tvar DS ID → **adresování cestou**:
   - ověří existenci `data-sources/{id}/config/main.json` (jinak `404 UNKNOWN_DATASOURCE`),
   - odstraní DS ID prefix z cesty a předá zbytek routeru,
   - `ResolvedDataSource::isPathAddressed()` vrací `true` — adresy aplikace nesou prefix `/<ID>`.
2. Jinak (a v režimu `production` vždy) → **host přes `domains.json`**:
   - host se hledá malými písmeny a bez portu; neznámý host = `404 UNKNOWN_HOST`
     (v produkci tedy i host s IP adresou),
   - celá cesta jde do routeru beze změny.

### Entry point

Soubor `/opt/shipard/shpd/public/index.php` — společný pro všechny zdroje dat i oba módy:

1. Přečte `HTTP_HOST` a `REQUEST_URI` z requestu
2. `DataSourceResolver` podle režimu serveru, hostu a cesty určí DS ID
3. Načte `config/main.json` daného zdroje dat
4. Připojí se k databázi zdroje dat
5. Zpracuje API request (s normalizovanou cestou bez DS ID prefixu)

Pozn.: Adresář `data-sources/{id}/www/` zůstává k dispozici pro budoucí statické soubory specifické pro zdroj dat (loga, exporty apod.).

---

## 3. URL struktura

```
# Produkce
https://{subdomena}.shipard.cz/api/v1/{tabulka}

# Development
http://{ip-adresa}/{ds-id}/api/v1/{tabulka}
```

### Konvence

- Verze API v URL: `/api/v1/`
- Název tabulky v URL odpovídá ID tabulky z JSONC definice (snake_case): `core_system_users`, `economy_docs_heads`
- Jednotné číslo se nepoužívá — název je vždy totožný s názvem DB tabulky

### Endpointy pro tabulku

| Metoda | URL | Popis |
|--------|-----|-------|
| `GET` | `/api/v1/{table}` | Seznam záznamů (s filtrováním, řazením, stránkováním) |
| `GET` | `/api/v1/{table}/{id}` | Jeden záznam podle ID |
| `POST` | `/api/v1/{table}` | Vytvoření záznamu |
| `PUT` | `/api/v1/{table}/{id}` | Úplná aktualizace záznamu |
| `PATCH` | `/api/v1/{table}/{id}` | Částečná aktualizace záznamu |
| `DELETE` | `/api/v1/{table}/{id}` | Smazání záznamu |

### Speciální endpointy

| Metoda | URL | Popis |
|--------|-----|-------|
| `GET` | `/api/v1/_meta/tables` | Seznam dostupných tabulek |
| `GET` | `/api/v1/_meta/tables/{table}` | Metadata tabulky (sloupce, typy, indexy) |
| `GET` | `/api/v1/_openapi.json` | OpenAPI 3.1 specifikace |
| `POST` | `/api/v1/_auth/login` | Přihlášení (email + heslo → token) |
| `POST` | `/api/v1/_auth/refresh` | Obnovení tokenu |
| `DELETE` | `/api/v1/_auth/logout` | Odhlášení (invalidace tokenu) |
| `GET` | `/api/v1/_auth/oidc/start?provider=x` | Start OIDC flow — 302 na authorize URL providera; nepovinné `return` (návrat po přihlášení) a `native` (výzva PKCE S256, 43 znaků base64url — přihlášení v nativní aplikaci, [auth.md](auth.md) → Přihlášení v nativní aplikaci); neplatná hodnota obou se ignoruje — **veřejné** |
| `GET` | `/api/v1/_auth/oidc/callback` | Návrat od IdP — 302 na `/app/?login=oidc&code={handoff}`, u připojení pozvánkou `?link_confirm={kód}` nebo `?invite_error={kód}`; přihlášení v nativní aplikaci (start s `native`) vrací na `shipard://auth?login=oidc&code={handoff}`, chyby na `shipard://auth?login_error={kód}` — **veřejné** |
| `POST` | `/api/v1/_auth/oidc/exchange` | Výměna handoff kódu za token (envelope jako login) — `{code}`, u přihlášení v nativní aplikaci `{code, verifier}`; neplatný kód i chybějící nebo neshodný `verifier` 401 `UNAUTHORIZED` a kód tím propadá — **veřejné** |
| `POST` | `/api/v1/_auth/oidc/link-start` | Start připojení účtu poskytovatele pozvánkou — `{token, provider}` → `{url}` (authorize URL, naviguje na ni aplikace); odpověď nastaví cookie `shpd_oidc_link` (vazba připojení na prohlížeč, jediná cookie API); tělo jen `application/json`, jinak 415 `UNSUPPORTED_MEDIA_TYPE`; neznámý poskytovatel 404, neplatná pozvánka 400 `INVALID_TOKEN`, nedostupný poskytovatel 502 `OIDC_PROVIDER_ERROR` — **veřejné** ([auth.md](auth.md)) |
| `POST` | `/api/v1/_auth/oidc/callback/pending` | Čekající připojení účtu pozvánkou — `{code}` z `?link_confirm=` → `{account, user, dataSource, emailMismatch}`; jen `application/json` a jen v prohlížeči s cookie vazby (403 `oidc_link_browser_mismatch`), neznámý nebo prošlý kód 400 `oidc_invalid_state` — **veřejné** ([auth.md](auth.md)) |
| `POST` | `/api/v1/_auth/oidc/callback/confirm` | Potvrzení připojení — `{code}` → připojí účet a vrátí envelope jako login; navíc 409 `oidc_identity_taken`, 400 `oidc_invite_invalid` — **veřejné** |
| `POST` | `/api/v1/_auth/oidc/callback/cancel` | Zrušení čekajícího připojení — `{code}`, pozvánka platí dál — **veřejné** |
| `POST` | `/api/v1/_auth/token-info` | Komu patří odkaz z e-mailu — `{token}` → `{kind, user: {fullName, login}, dataSource: {name}}`, token nespotřebuje; neplatný 400 `INVALID_TOKEN` — **veřejné** |
| `POST` | `/api/v1/_auth/password/forgot` | Zapomenuté heslo — `{identifier}` (login/e-mail), vždy 200 — **veřejné** |
| `POST` | `/api/v1/_auth/password/reset` | Nastavení hesla tokenem z mailu (reset i pozvánka) — **veřejné** |
| `POST` | `/api/v1/_auth/password/change` | Změna hesla — `{currentPassword, newPassword}` (session) |
| `POST` | `/api/v1/_users/{id}/invite` | Poslání pozvánkového mailu (admin, session) — `{status: "ok", delivery}`, kde `delivery` je stav doručení po pokusu o odeslání: `sent` \| `redirected` \| `dropped` (pojistka odchozí pošty) \| `queued` \| `failed`; 404 `NOT_FOUND`, 400 `BAD_REQUEST` (neaktivní nebo systémový uživatel), 400 `NO_EMAIL`, 500 `MAIL_NOT_CONFIGURED` ([auth.md](auth.md) → Pozvánka) |
| `POST` | `/api/v1/_devices/challenge` | Výzva pro podpis zařízení — `{deviceId, purpose}`; účel `register` jen se session administrátora, ostatní jen registrovanému aktivnímu zařízení, **bez session** — přihlášení je u této routy nepovinné ([native-bridge.md](native-bridge.md) §7.2, [auth.md](auth.md) → Výjimky) |
| `POST` | `/api/v1/_devices/register` | Registrace zařízení nativní aplikace (session administrátora, podpis v těle) — 201 |
| `GET` | `/api/v1/_devices/self` | Stav registrace zařízení — **bez session**, ověření podpisem v hlavičkách `X-Shipard-*` |
| `PUT` | `/api/v1/_devices/self/peripherals` | Hlášení periferií zařízení — **bez session**, ověření podpisem |
| `GET` | `/api/v1/_auth/sessions` | Vlastní relace — `{id, created, expires, ip_address, current}` (session) |
| `DELETE` | `/api/v1/_auth/sessions/{id}` | Smazání vlastní relace; cizí id → 404 (session) |
| `POST` | `/api/v1/_auth/sessions/revoke-others` | Odhlášení ostatních zařízení (session) |
| `GET` | `/api/v1/_ui/settings/page/{pageId}` | Definice + hodnoty settings page (auth) |
| `POST` | `/api/v1/_ui/settings/page/{pageId}` | Uložení hodnot settings page (auth) |
| `GET` | `/api/v1/_ui/section-badges` | Badge stavů sekcí navigace — agregace dashboard feedu (auth) |
| `GET` | `/api/v1/_ui/status-items` | Položky stavového řádku — stavy prostředí, zdroje dat a modulů (#128) (auth) |
| `GET` | `/api/v1/_setup/checklist` | Živý setup checklist + hodnoty parametrů vrstvy C (auth) |
| `POST` | `/api/v1/_setup/parameters` | Zápis parametrů vrstvy C + okamžitý běh provisionerů (auth) |
| `GET` | `/api/v1/_setup/vat-registration-prefill` | Návrh hodnot Registrace DPH z vlastní Osoby + vrstvy A (auth) |
| `GET` | `/api/v1/_setup/bank-account-candidates` | Bankovní spojení vlastní Osoby k překlopení do číselníku (auth) |
| `POST` | `/api/v1/_setup/bank-accounts` | Překlop vybraných spojení do číselníku bankovních účtů (auth) |
| `GET` | `/api/v1/_setup/accounting-items-offer` | Nabídka účetních položek dle varianty osnovy (auth) |
| `POST` | `/api/v1/_setup/accounting-items` | Jednorázové vygenerování vybraných účetních položek (auth) |
| `POST` | `/api/v1/_exchange/docs/document/{validate\|preview\|apply}` | Doklad výměnného formátu `shpd.docs.document.v1` jako **pokyn**; s `applyOptions.interpret: true` jako návrh — interpretace papírové podoby (auth; `docs/exchange-format.md` § 11, `docs/document-interpretation.md` § 12) |
| `POST` | `/api/v1/_exchange/docs/document/interpret` | Interpretace papírové podoby dokladu **bez uložení** — `{document, report}`: hotový doklad platný jako pokyn a zpráva včetně záznamů k založení (auth, #166 D55; `docs/document-interpretation.md` § 12) |
| `POST` | `/api/v1/_exchange/content-tags/materialize` | Založení účetní položky pro obsahový štítek (auth) |
| `GET` | `/api/v1/_exchange/content-tags/overview` | Stav mapování taxonomie štítků + reverzní návrhy (auth) |
| `POST` | `/api/v1/_exchange/content-tags/tag-items` | Hromadné otagování položek obsahovými štítky (auth) |
| `GET` | `/api/v1/_app/info` | Název/zkrácený název/ikona/logo aplikace, časová zóna zdroje dat (`timeZone`) — **veřejné** |
| `GET` | `/api/v1/_app/manifest` | Web app manifest pro PWA instalaci (`application/manifest+json`) — **veřejné** |
| `GET` | `/api/v1/_app/branding/{slot}` | Binární obsah branding slotu — **veřejné**, immutable cache |
| `POST` | `/api/v1/_app/branding/{slot}` | Upload obrázku slotu (multipart, pole `file`) — auth |
| `DELETE` | `/api/v1/_app/branding/{slot}` | Smazání obrázku slotu — auth |
| `POST` | `/api/v1/_accounting/reaccount` | Přeúčtování dokladu ve stavu 40 (auth) |
| `POST` | `/api/v1/_docs/corrective` | Vystavit opravný doklad k potvrzené faktuře vydané — založí koncept (auth) |
| `GET` | `/api/v1/_ui/form/{table}/attachment-preview/{id}` | Skupiny příloh záznamu pro náhled vedle polí formuláře (#202) — `{groups}` ve tvaru `detail.attachments.groups`; [edit-forms.md](edit-forms.md) kap. 29 (auth) |
| `POST` | `/api/v1/_ui/record-action/{table}/{id}/{akce}` | Provést akci záznamu z modulu (`recordActions`, #172) — JSON nebo multipart (auth) |
| `POST` | `/api/v1/_ui/record-action/{table}/{id}/{akce}/describe` | Popis dialogu živé akce pro rozepsané hodnoty (#225 D1) — nic nezapisuje (auth) |
| `GET` | `/api/v1/_ui/viewer/{id}/rows/{recordId}?layout=grid` | Jeden řádek gridu vieweru bez ohledu na filtry (#225 D9) — `{row, bottomTabs?, header?}` (auth) |
| `POST` | `/api/v1/_tasks/tasks/{id}/comments` | Komentář úkolu, i s uzavřením nebo znovuotevřením (#199) — `{text?, close?, reopen?}` (auth) |
| `PATCH` | `/api/v1/_tasks/comments/{id}` | Úprava vlastního komentáře úkolu — `{text}` (auth, jen autor) |
| `GET` | `/api/v1/_prints/{printId}/{recordId}` | Tisk nad záznamem — `format=pdf` (výchozí), `json` (jen admin) nebo `receipt` (účtenka jako struktura); nepovinné `language` (auth, práva čtení tabulky tisku) |
| `GET` | `/api/v1/_ui/pages/{id}` | Stránka modulu skládaná serverem (`pages`, #194) — hlavička, hlášky, akce a karty (auth) |
| `GET` | `/api/v1/_ui/pages/{id}/cards/{karta}` | Líné tělo karty stránky modulu (auth) |
| `GET` | `/api/v1/_ui/mini-apps` | Miniaplikace dostupné přihlášenému uživateli (`miniApps`, #184) (auth) |
| `GET` | `/api/v1/_ui/mini-apps/{id}/op/{operace}` | Operace čtení miniaplikace — vstup v query parametrech (auth) |
| `POST` | `/api/v1/_ui/mini-apps/{id}/op/{operace}` | Operace zápisu miniaplikace — vstup v JSON těle (auth) |
| `GET` | `/api/v1/_ui/addons` | Doplňky zdroje dat se stavem, běžící změna a historie (#178) — jen admin |
| `GET` | `/api/v1/_ui/addons/{id}/disable-check` | Nálezy kontrol před vypnutím doplňku a jejich otisk — jen admin |
| `POST` | `/api/v1/_ui/addons/{id}/enable` | Zapnout doplněk na pozadí (202) — jen admin |
| `POST` | `/api/v1/_ui/addons/{id}/disable` | Vypnout doplněk na pozadí (202) — jen admin |
| `POST` | `/api/v1/_ui/addons/{id}/finish` | Dokončit nedokončenou změnu doplňku (202) — jen admin |

**`GET /_ui/section-badges`** — badge stavů sekcí navigace (UI shells
Fáze 3). Bearer auth (stejný režim jako `/_ui/dashboard`). Agreguje
dashboard feed per `navSection` karet (`FeedCollector::sectionBadges()`):
počítají se jen karty `urgent` (severity `danger`) a `review` (`warning`)
s neprázdným `navSection`, sekce = součet + max severity. Odpověď
`{"sections": {"<sectionId>": {"count": N, "severity": "danger"|"warning"}}}`
— jen neprázdné sekce, sentinel `_top` je platný klíč, prázdný feed →
`{}`. Detaily [docs/dashboard.md](dashboard.md) §7.

**`GET /_ui/status-items`** — položky stavového řádku (#128 D6). Jen
přihlášený uživatel (bez přihlášení 401), povolené i ve
zdroji dat jen ke čtení. Sbírá poskytovatele aktivních modulů
(`statusItems` v `module.jsonc`, `StatusItemCollector` s izolací per
poskytovatel). Odpověď `{"items": [{id, group, tone, icon, label, text,
order, actions, progress}]}` — `label`, `text` a popisky akcí už v jazyce
požadavku, `actions` jen navigační druhy (`open_viewer`, `open_panel`,
`open_report`, `open_page`), `progress` je `{done, total}` nebo `null`; klidný stav =
`{"items": []}`. Řazení dělá klient. Veřejné `/_app/info` nese hodnoty
`dsState`, `cronEnabled`, `realCopy` a `mailSafety.mode` dál beze změny
(přihlašovací a stavová obrazovka) a `timeZone` — jméno IANA časové zóny
zdroje dat, podle které klient počítá výchozí „dnes“ a „teď“ (#179 D7,
[time-zone.md](time-zone.md) § 6). Kontrakt položky
[docs/modules.md](modules.md) → Pole `statusItems`.

**`GET /_ui/pages/{globalPageId}`** — stránka modulu skládaná serverem
(`pages` v `module.jsonc`, #194 D1–D5; `PagesController`). Jeden endpoint
pro všechny stránky všech modulů; `globalPageId` je `<id modulu>.<id
stránky>`, jak ho nese položka navigace (`pageId`). Jen přihlášený
uživatel, povolené i ve zdroji dat jen ke čtení (stránka jen čte — co mění
data, je akce záznamu přes `POST /_ui/record-action/…`).

```json
{"title": "Uzávěrka roku", "subtitle": "2026",
 "badges": [{"label": "Otevřeno", "style": "warning"}],
 "actions": [{"id": "…", "kind": "record_action", "label": "…", "target": {"table": "…", "recordId": 1}}],
 "notices": [{"type": "notice", "tone": "info", "text": "…"}],
 "cards": [
   {"id": "inventory", "title": "Inventarizace", "subtitle": "12 účtů",
    "badges": [], "tone": "warning", "muted": false, "open": true,
    "action": null, "actions": [], "lazy": false,
    "items": [{"id": "receivables", "title": "Pohledávky",
               "link": {"id": "open", "kind": "open_viewer", "target": {"viewerId": "economy.accbal.cases"}},
               "meta": "3 ke kontrole", "badges": [], "action": null, "actions": [], "content": null}],
    "content": null},
   {"id": "journal", "title": "Deník", "subtitle": null, "badges": [], "tone": "neutral",
    "muted": false, "open": false, "action": null, "actions": [], "lazy": true}
 ],
 "refreshSeconds": null}
```

Všechny texty jsou už v jazyce požadavku. `tone` karty je `neutral` /
`info` / `success` / `warning` / `danger`; karta s `lazy: true` klíče
`items` a `content` nenese. Akce jsou druhů `record_action`,
`open_viewer`, `open_detail`, `open_page` (odkaz položky `link` jen
navigační a bez `label`), `content` je blok sdílených typů obsahu detailu.
`refreshSeconds` (kladné číslo, nebo `null`) říká klientovi, za kolik
sekund má stránku načíst znovu. Kontrakt po klíčích:
[docs/modules.md](modules.md) → Pole `pages`.

**`GET /_ui/pages/{globalPageId}/cards/{cardId}`** — tělo karty načítané
líně (`lazy: true`): `{"items": [ … ], "content": { … } | null}` ve
stejném tvaru jako u karty s tělem.

| Stav | Kód | Kdy |
|------|-----|-----|
| 401 | `UNAUTHORIZED` | bez přihlášení |
| 404 | `PAGE_NOT_FOUND` | stránku žádný aktivní modul zdroje dat nedeklaruje (i vypnutý modul) |
| 403 | `FORBIDDEN` | stránka `adminOnly` pro ne-správce |
| 404 | `PAGE_CARD_NOT_FOUND` | stránka kartu s tímto id nemá (jen `…/cards/…`) |

**Selhání třídy stránky není chyba odpovědi** (izolace, D5): výjimka při
skládání, chybějící třída i stránka mimo kontrakt se zapíšou do logu
a odpověď je `200` — u stránky titulek z deklarace a jediná hláška
`danger` bez karet, u těla karty `items: []` a `content` s hláškou
`danger`. Podrobnosti chyby v odpovědi nejsou.

**`GET /_ui/mini-apps`** — miniaplikace dostupné přihlášenému uživateli
(`miniApps` v `module.jsonc`, #184 U5; `MiniAppsController`): jen
miniaplikace aktivních modulů zdroje dat, ne-správci bez těch
s `adminOnly`, řazené podle názvu v jazyce požadavku.

```json
[{"id": "clock", "name": "Hodiny", "icon": "clock", "component": "clock"}]
```

`icon` je `null`, když ho deklarace nemá; `component` je klíč komponenty
v klientském registru miniaplikací. Zdroj dat bez miniaplikací vrací `[]`.

**`GET|POST /_ui/mini-apps/{id}/op/{operace}`** — vlastní endpointy
miniaplikace (#184 U4): jeden endpoint jádra pro operace tříd všech
miniaplikací (`MiniAppApi`). `GET` je čtení a vstup bere z query
parametrů, `POST` je zápis a vstup bere z JSON těla (objekt; bez těla
prázdný vstup). Odpověď `data` je pole, které operace vrátila. Která
metoda operaci patří, říká třída miniaplikace.

| Stav | Kód | Kdy |
|------|-----|-----|
| 401 | `UNAUTHORIZED` | bez přihlášení |
| 404 | `NOT_FOUND` | id miniaplikace nebo jméno operace nemá platný tvar |
| 404 | `MINI_APP_NOT_FOUND` | miniaplikaci žádný aktivní modul zdroje dat nedeklaruje (i vypnutý modul) |
| 403 | `FORBIDDEN` | miniaplikace `adminOnly` pro ne-správce |
| 403 | `DS_READ_ONLY` | `POST` ve zdroji dat jen ke čtení — operace se nezavolá |
| 404 | `MINI_APP_OPERATION_NOT_FOUND` | třída operaci nemá (i miniaplikace bez třídy `api`) |
| 405 | `METHOD_NOT_ALLOWED` | operace se volá druhou metodou (hlavička `Allow`); `PUT`, `PATCH` a `DELETE` vždy |
| 422 | `MINI_APP_INVALID` | chyba vstupu, `details[]` = `{field, code, message}` |
| 500 | `MINI_APP_FAILED` | výjimka třídy, chybějící třída nebo výsledek mimo kontrakt — zapsáno v logu, odpověď bez podrobností |

Kontrakt třídy a izolace: [mini-apps.md](mini-apps.md) § 4.

**`GET /_prints/{printId}/{recordId}?format=pdf|json|receipt[&language=…]`**
— tisk nad jedním záznamem ([prints.md](prints.md) §6). Tabulku určuje
deklarace tisku a tisk smí, kdo smí číst její záznamy; ve zdroji dat jen ke
čtení je povolený.

- `pdf` (výchozí) vrací `application/pdf`, jen u tisku do PDF.
- `json` vrací `PrintData`, jen administrátorovi.
- `receipt` vrací účtenku jako strukturu, jen u tisku pro účtenkovou
  tiskárnu (`output: escpos`): `{printId, recordId, language, title,
  fileName, elements[], warnings[]}`. `elements` jsou značky účtenky
  v pořadí šablony — `text` (`text`, `align`), `row` (`left`, `right`),
  `line` (`char`), `feed` (`lines`), `qr` (`data`), `cut`, `drawer`; `text`
  a `row` nesou styl `bold`, `size {w, h}`, `font`. Hodnoty jsou prostý
  text bez náhrad kódové stránky; zalomení určuje klient. Úplný popis:
  [prints.md](prints.md) §13.9.

Formát, který k tisku nepatří (PDF z účtenky, účtenka z tisku do PDF), je
409 `PRINT_FORMAT_UNSUPPORTED`; `html`, `escpos` a `markup` REST nenabízí
(400). Další chyby: 404 `PRINT_NOT_FOUND` / `RECORD_NOT_FOUND`, 409
`PRINT_NOT_AVAILABLE` (stav nebo typ záznamu — koncept, koš) /
`PRINT_DATA_MISSING` / `PRINT_LANGUAGE_NOT_COMPILED`, 503
`RENDER_UNAVAILABLE` a 500 `RENDER_FAILED`.

**`POST /_accounting/reaccount`** — body `{"docId": N}`. Znovu spustí
`AccountingEngine` pro doklad ve stavu 40 (po opravě účtového rozvrhu /
položky). Vrací `{"accountingState": 1|2, "messages": [...]}`. Doklad mimo
stav 40 → `422 INVALID_DOC_STATE`, neexistující → `404`. Účtování při
přechodech stavů běží automaticky přes `documentEventHandlers` — endpoint
je pro ruční přeúčtování (alert / tlačítko v UI od Fáze 3).

**`POST /_docs/corrective`** — body `{"docId": N}` (#92 D6,
`tasks/corrective-doc-exchange.md` U8). K dokladu typu s příznakem
`corrective` (faktura vydaná) ve stavu 40 založí přes `DocumentApplier`
koncept opravného dokladu: řádky původního dokladu se záporným množstvím,
odkaz na původní doklad, jeho číslo a datum plnění, stejný partner, řada,
účet, měna a kurz, prázdný důvod opravy (`CorrectiveDocService`,
`modules/docs/core/src/Corrective/`). Vrací `{"docId": <nový koncept>}`.
Chyby: `400 BAD_REQUEST` bez `docId`, `404 NOT_FOUND`, `422
CORRECTIVE_SOURCE_INVALID` (jiný typ dokladu nebo stav jiný než V pořádku),
`422 CORRECTIVE_APPLY_FAILED` s `details[] {field, code, message, severity}`
= chybové hlášky applieru; read-only režim zdroje dat `403 DS_READ_ONLY`.
Tlačítko **Vystavit opravný doklad** v detailu faktury (`DocsHeadsViewer`)
volá tento endpoint a koncept otevře ve formuláři.

**`/_ui/addons…`** — doplňky zdroje dat, stránka Doplňky v Nastavení
(#178 D1–D12, #216; `AddonsController`, [modules.md](modules.md) §9 →
Stránka Doplňky). Pravidla se ptá kanálem aplikace (`AddonChannel::App`). Jen **přihlášený administrátor**: bez přihlášení `401
UNAUTHORIZED`, ostatní (i API klíč) `403 FORBIDDEN`. `{id}` je ID modulu
(`facility.buildings`).

- **`GET /_ui/addons`** → `{addons[], change, history[], busy, available}`.
  **Vypnutý** doplněk v `addons[]` není, když ho zdroj dat zapnout nesmí
  podle politiky modulů serveru ([modules.md](modules.md) 10.10), když mu
  chybí předpoklad — modul jádra, který zdroj dat nemá (#216 D2) —, nebo
  když se v aplikaci nenabízí (`"offer": "none"`, #216 D5). Zapnutý je
  v seznamu vždy:
  - `addons[]`: `id`, `name`, `description` (jazyk požadavku), `state`
    (`disabled` / `enabled` / `dependency` / `running` / `incomplete`),
    `requiredBy[] {id, name}`, `help[] {title, url}` (stránky nápovědy
    s doplňkem v hlavičce `modules:`, GitHub větev `stable`), **`actions[]`**
    (`enable` / `disable` / `finish` — co s doplňkem teď jde; počítá služba
    pravidel, klient dostupnost ze stavu neodvozuje, D12), **`managed`**
    (`true` = doplněk s `"offer": "none"`, spravuje ho správce serveru
    z konzole — `actions` jsou vždy prázdné, i u nedokončené změny),
    `lastChange`; u `incomplete` navíc `message` a `outputTail`;
  - `change`: běžící změna, nebo `null`; `history[]`: posledních 10 změn
    všech modulů. Změna: `id`, `module`, `moduleName`, `action` (`enable` /
    `disable` / `upgrade`), `source` (`app` / `cli`), `userName`, `osUser`,
    `state` (odvozený — přerušená změna je `failed` nebo `incomplete`),
    `interrupted`, `completedLater`, `forced`, `message`, `created`,
    `finished`;
  - `busy`: běží změna, nebo zámek zdroje dat drží upgrade z nasazení —
    `actions` jsou pak prázdné; `available: false` = zdroj dat ještě nemá
    tabulku evidence změn (čeká na `ds-upgrade`).
- **`GET /_ui/addons/{id}/disable-check`** → `{findings[], modules[],
  blocked, fingerprint}` — nálezy kontrol (`severity` `block` / `warning`,
  `message` v jazyce požadavku, `count`, `module`), moduly, které vypnutím
  přestanou být aktivní, a otisk nálezů.
- **`POST …/enable`**, **`POST …/disable`**, **`POST …/finish`** → `202
  {change}`. Request změnu ověří, založí řádek evidence a spustí odpojený
  `shpd-ds ds-module <akce> <id> --change=<id>`; průběh se sleduje
  opakovaným `GET /_ui/addons`. Tělo `disable`: `{"acknowledgeWarnings":
  true, "fingerprint": "<otisk z disable-check>"}` — varování se potvrzují
  přesně ta, která platí v okamžiku požadavku.

| Status | Kód | Kdy |
|---|---|---|
| 404 | `ADDON_NOT_FOUND` | modul neexistuje nebo není doplněk |
| 409 | `ADDON_CHANGE_RUNNING` | běží jiná změna (i čerstvě založená druhým požadavkem), nebo zámek drží upgrade |
| 422 | `ADDON_RULES` | pravidlo služby: `details[0] {code, module, messages[], requiredBy[], prerequisites[]}`, `code` = `notAllowed` (politika modulů serveru, #201) / `missingPrerequisite` (doplněk potřebuje moduly jádra, které zdroj dat nemá — `prerequisites[] {id, name}`, #216 D2) / `notOffered` (doplněk s `"offer": "none"`; vrací ho `enable`, `disable`, `disable-check` i `finish`, #216 D5) / `alreadyActive` / `wouldNotResolve` / `notEnabled` / `notDirect` / `requiredBy` / … |
| 409 | `ADDON_DISABLE_BLOCKED` | blokující nález kontroly — `details {findings[], fingerprint}`; v aplikaci přebít nejde |
| 409 | `ADDON_DISABLE_UNCONFIRMED` | varování nepotvrzená, nebo se od dialogu změnila — `details {findings[], fingerprint}` |
| 409 | `ADDON_NOT_INCOMPLETE` | `finish` u doplňku bez nedokončené změny |
| 409 | `ADDON_HISTORY_UNAVAILABLE` | zdroj dat nemá tabulku evidence změn |
| 500 | `ADDON_SPAWN_FAILED` | proces změny nešel spustit (řádek evidence je uzavřený jako `failed`) |

Ve stavu `read_only` projde jen čtení; změnové akce nejsou
v `ReadOnlyPolicy` → `403 DS_READ_ONLY`.

**`POST /_tasks/tasks/{id}/comments`**, **`PATCH /_tasks/comments/{commentId}`**
— komentáře úkolů (modul `tasks.core`, #199 D13, D16; `TasksController`
nad službou `TaskComments`). Časovou osu úkolu endpointy nevracejí — nese
ji detail vieweru Úkolů (typ obsahu `task-timeline`, `docs/frontend.md` →
Formát detail panelu); odpověď obou je `{ok: true}` a klient si detail
načte znovu.

- `POST` tělo `{text?: string, close?: "resolved" | "notPlanned", reopen?:
  bool}`: `text` přidá komentář (Markdown), `close` úkol uzavře (stav
  Vyřešený / Uzavřený bez řešení), `reopen` uzavřený úkol znovu otevře.
  Komentář s přechodem je **jedno volání v jedné transakci** — úkol se
  uloží přes svůj dokument, který zapíše komentář a po něm událost;
  neplatný přechod nezapíše nic. Komentovat jde i uzavřený úkol.
- `PATCH` tělo `{text}`: přepíše text komentáře a poznamená čas úpravy.
  Smí jen autor; událost upravit nejde, komentáře se nemažou.
- Chyby: `401`; `403` z `TableAccessGuard` nad tabulkou úkolů
  a `TASK_COMMENT_FORBIDDEN` (cizí komentář); `404` `TASK_NOT_FOUND`,
  `TASK_COMMENT_NOT_FOUND` (i pro událost) a `NOT_FOUND` ve zdroji dat bez
  modulu; `422` `TASK_COMMENT_EMPTY` (prázdný text bez přechodu, prázdná
  úprava), `TASK_COMMENT_INVALID` (neznámé `close`, `close` s `reopen`,
  špatný typ pole), `TASK_TRANSITION_INVALID` (přechod, který stavy úkolu
  nedovolují — typicky úkol mezitím uzavřel někdo jiný) a `TASK_SAVE_FAILED`
  s `details[]` validace úkolu.
- Zdroj dat jen pro čtení obě volání odmítne (`403 DS_READ_ONLY` — routy
  v `ReadOnlyPolicy` nejsou). Do logu jde uživatel, úkol a druh volání,
  nikdy text komentáře.

**`POST /_ui/record-action/{table}/{recordId}/{globalActionId}`** — akce
záznamu s obsluhou v modulu (`recordActions` v `module.jsonc`, #172
D12–D15; `RecordActionController`). Jeden endpoint pro všechny akce všech
modulů; `globalActionId` je `<id modulu>.<id akce>`
(`economy.salesRegistration.uploadCertificate`), jak ho nese
`detail.actions[].id`. Vyžaduje přihlášení (anonym 401).

Vstup — hodnoty polí dialogu z `describe()` akce:

- **JSON** `{"values": {"<id pole>": hodnota, …}}`; akce bez dialogu posílá
  `{"values": {}}` nebo prázdné tělo;
- **multipart/form-data** (dialog se souborem): část `values` s týmž
  objektem jako JSON řetězec a soubory `files[<id pole>]` — jeden soubor na
  pole.
- **Potvrzení před odesláním** (#225 D23): dialog s `confirm` posílá po
  potvrzení v okně jeho jméno **vedle hodnot** — `{"values": {…},
  "confirm": "<jméno>"}`, u multipartu část `confirm`. Mezi hodnoty
  nepatří (tam by bylo neznámým polem). Platí jen jméno shodné s
  `dialog.confirm.name` popisu složeného pro poslané hodnoty; jiné se
  **nepočítá a chybou vstupu není** — rozhoduje akce, která bez potvrzení
  vrátí 422 s chybou `_form`. Hodnota jiného typu než text je 400
  `BAD_REQUEST`. Do logu potvrzení nejde.

Hodnoty podle typu pole: text jako řetězec, číslo jako číslo nebo číselný
řetězec, `date` `YYYY-MM-DD`, `datetime` `YYYY-MM-DDTHH:MM` (místní čas
serveru), `checkbox` `true` / `false`, `select` hodnota z nabídky;
nevyplněné `null`, prázdný řetězec nebo chybějící klíč.

Odpověď `200` — `{"message": "…", "level": "success" | "info" | "warning"}`.
Výsledek s obsahem (#220 D7) nese navíc `content` — seznam bloků sdíleného
obsahu (`[{"type": "code", "text": "…", "copy": true}, …]`), který frontend
ukáže v okně výsledku místo oznámení. Klíč chybí, když akce obsah nevrací.
Do logu jde z výsledku jen úroveň.

| Stav | Kód | Kdy |
|------|-----|-----|
| 404 | `RECORD_ACTION_NOT_FOUND` | akci žádný aktivní modul pro tabulku nedeklaruje |
| 403 | `FORBIDDEN_SYSTEM_TABLE` / `FORBIDDEN_ADMIN_ONLY` / `FORBIDDEN` | bez přístupu k tabulce; akce `admin: true` pro ne-správce |
| 403 | `DS_READ_ONLY` | zdroj dat jen pro čtení — akce je mutace |
| 404 | `RECORD_NOT_FOUND` | záznam neexistuje |
| 409 | `RECORD_ACTION_NOT_AVAILABLE` | `available()` je `false` — záznam se od vykreslení detailu změnil |
| 400 | `RECORD_ACTION_UNKNOWN_FIELD` | vstup nese pole, které dialog nedeklaruje (i hodnota u akce bez dialogu) — nic se tiše nezahazuje |
| 400 | `BAD_REQUEST` | `values` není objekt; `confirm` není text; víc souborů pro jedno pole |
| 413 | `PAYLOAD_TOO_LARGE` | tělo nad limit PHP (`post_max_size`) |
| 422 | `RECORD_ACTION_INVALID` | chyby polí |
| 500 | `RECORD_ACTION_FAILED` | výjimka akce — bez podrobností, detail jen v logu |

Chyby polí (422) mají standardní tvar `details[]` jako validace formuláře:

```json
{"success": false, "error": {"code": "RECORD_ACTION_INVALID", "message": "Record action input is not valid",
  "details": [
    {"field": "password", "code": "required", "message": "This field is required"},
    {"field": "certificate", "code": "file_too_large", "message": "The file is too large"}
  ]}}
```

Kódy obecné validace: `required`, `invalid_value`, `invalid_number`,
`out_of_range`, `invalid_date`, `not_in_options`, `file_too_large`,
`file_upload_failed` — překládá je frontend. Chyba vstupu z akce
(`RecordActionValidationException`) má `code: "invalid"` a text v jazyce
požadavku od modulu; `field: "_form"` je chyba bez vazby na pole. Hodnoty
polí se do odpovědi ani do logu nedostávají.

Zámky záznamu endpoint neuplatňuje — o běhu nad zamčeným záznamem rozhoduje
akce. Deklarace a rozhraní: [modules.md](modules.md) → Pole `recordActions`.

Pole `lookup` (#225 D9) bere **id záznamu** — celé kladné číslo nebo jeho
číselný řetězec, jinak `invalid_value`. Tak akci volá i výběr v buňce
(`{"values": {"<pole>": 15}}`); odpověď pak smí nést `choice` — novou
podobu buňky, ze které byla akce spuštěna.

**`POST /_ui/record-action/{table}/{recordId}/{globalActionId}/describe`**
— popis dialogu **živé akce** pro rozepsané hodnoty (#225 D1; akce
s rozhraním `LiveRecordAction`). Frontend ho volá při každé změně pole
dialogu a při otevření dialogu s `deferred`.

- Vstup `{"values": {"<id pole>": hodnota, …}}` — jen skaláry a `null`;
  hodnoty se **nevalidují** (ani povinnost, ani typ, ani neznámé pole)
  a nelogují. Heslo a soubor se neposílají.
- Odpověď `200` — `{"dialog": {…}}` ve tvaru `detail.actions[].dialog`:
  `title`, `fields[]`, `intro?`, `submitLabel?`, `live: true` a klíče
  živého dialogu `size?` (`wide`), `side?` (bloky sdíleného obsahu),
  `submitDisabled?` a `confirm?` (`{name, title, text, items[],
  submitLabel}` — potvrzení před odesláním pro tyto hodnoty, #225 D23);
  pole navíc `group?`, `indent?`, `meta?`, `display?`
  (`segmented`) a u zakázaného pole `disabled: true` + `value` +
  `disabledReason?`.
- Kontroly a chyby jsou tytéž jako u provedení (401, 403, 404
  `RECORD_NOT_FOUND`, 409 `RECORD_ACTION_NOT_AVAILABLE`); akce bez živého
  dialogu je 404 `RECORD_ACTION_NOT_FOUND`, výjimka akce 500
  `RECORD_ACTION_FAILED`. Do logu jde jen selhání.
- Nic nezapisuje, přesto **ve zdroji dat jen ke čtení zůstává zakázaný**
  (403 `DS_READ_ONLY`) — dialog akce, kterou nejde provést, se neotevírá.

Provedení živé akce skládá popis znovu pro poslané hodnoty a validuje
proti němu: pole, které dialog pro tyto hodnoty nemá, je 400
`RECORD_ACTION_UNKNOWN_FIELD`, u zakázaného pole platí hodnota serveru.

**`GET /_ui/viewer/{viewerId}/rows/{recordId}?layout=grid`** — jeden řádek
gridu vieweru (#225 D9). Frontend jím po výběru v buňce překreslí řádek na
místě. Odpověď `{"row": {…}}` ve tvaru řádku `rows?layout=grid`
([viewer-grid.md](viewer-grid.md) § 3.3) z `TableViewer::gridRecord()` —
**bez ohledu na hledání a filtry**, takže řádek, který po výběru filtru
neodpovídá, se dál vykreslí. Práva jako u `rows`. Jiný layout než `grid`
je 400 `LAYOUT_NOT_SUPPORTED`; viewer bez `gridRecord()` a neexistující
záznam 404 `RECORD_NOT_FOUND`. Hledání a filtry seznamu (`search`,
`filter[…]`) se čtou jen kvůli tomu, co se po výběru mění **okolo** řádku
(#225 D10): odpověď nese i `bottomTabs: {counts}` u vieweru s počty
záložek a `header` u vieweru s obsahem nad seznamem.

**`GET /_ui/viewer/{viewerId}/rows`** — první stránka (`page=0`) nese
vedle `rows` a `hasMore` i to, co závisí na hledání a filtrech (#225 D10;
kontrakt [frontend.md](frontend.md) → Záložky vieweru / Obsah nad
seznamem):

| Klíč | Kdy | Obsah |
|------|-----|-------|
| `bottomTabs.counts` | viewer dává počty záložek | seznam `{id, count}` v pořadí záložek — pro hledání a filtry **bez** aktivní záložky |
| `bottomTabs.active` | viewer otevírá na první neprázdné záložce a požadavek `filter[bottomTab]` nenesl | id záložky, kterou server vybral a ze které jsou řádky |
| `header` | viewer má obsah nad seznamem | jeden blok sdíleného obsahu (`hint`, `notice`, `actions`, `composite`…) |
| `columns` | `layout=grid` a sloupce závisejí na filtru | sloupce gridu místo `meta.grid.columns` |

Meta k tomu říká `bottomTabs.placement` (`bottom` | `top`) a
`bottomTabs.open` (`default` | `firstNonEmpty`). Řádek gridu smí nést
`rowAction` — akci, kterou frontend provede jako akci detailu
([viewer-grid.md](viewer-grid.md) § 3.3).

**`GET /_ui/ds-about`** — backend panelu „O zdroji dat"
(`tasks/ds-about-panel.md`, Issue #41; komponenta `DsAbout.svelte`,
poslední sekce Nastavení na profilu `install.base`). Read-only agregace
`{identity: {dsName, ownPerson: {fullName, companyId, taxId} | null,
mailAddress}, profile: {vatPayer, taxpayerKind, taxpayerKindLabel,
accountChart, accountChartSeed, dsId, created}, storage: {databaseBytes, attachments:
{bytes, files, computedAt}, counts: {documents, incomingMail,
attachmentFiles}}}`. Vidí každý přihlášený uživatel (401 pro anonyma,
žádný admin gate). Existence tabulek cizích modulů se ověřuje přes
registry `$tables` — na hosting profilu (bez `base.persons`, `core.mail`,
`economy.*`, `docs.core`, `core.attachments`) vrací null/nuly, ne 500.
Velikost DB je `SUM(data_length + index_length)` z `information_schema`
za `DATABASE()`; sken `att/` se cachuje v `core_system_settings` pod
klíčem `about.attachmentsSize` (TTL 1 h, přepočet synchronně v requestu;
chybějící adresář = nuly bez zápisu). Jediná mutace endpointu je tento
cache klíč.

**`/_setup` endpointy** — backend panelu `dsSetup`
([docs/ds-setup.md](ds-setup.md) D12/D14). `GET /_setup/checklist` spouští
setup checky **naživo** přes `SetupChecklist` (ne z tabulky alertů) a vrací
`{items, parameters, currencyOptions}` — položky v pořadí
`SetupChecklist::ORDER`, každá s polem `parameters` = seznam klíčů
vrstvy C, které položka ovládá (účtová osnova dva — druh a doplňování
výchozí osnovy, #185 D90; ostatní parametrové položky jeden, položky nad
chybějícím záznamem prázdný seznam); `parameters` na nejvyšší úrovni
obsahuje hodnoty všech klíčů z `LayerCParameters::setupKeys()` včetně
`null` (nerozhodnuto). Položka může nést nepovinné pole
`suggestion: {parameter, value, reason}` — serverový návrh hodnoty
parametru s lokalizovaným zdůvodněním (zatím jen `undecided_vat_agenda`
podle DIČ vlastní Osoby); je to předvolba pro UI, ne uložená hodnota.
`actions` položek jsou **panelová serializace** — controller předřazuje
primární akce s kindy, které existují jen v téhle odpovědi, nikdy
v `core_alerts_alerts` ani ve feedu: `registry_import_own`
(`missing_own_person`), `prefill_vat_registration`
(`missing_vat_registration`, jen s aktivní vlastní Osobou)
a `bridge_bank_accounts` (`missing_own_bank_account`, jen když má vlastní
Osoba aspoň jedno bankovní spojení). Akce z checku zůstává jako sekundární
„Zadat ručně".

**`GET /_setup/vat-registration-prefill`** — návrh hodnot Registrace DPH:
`{values: {vat_id, country, region, name, taxpayer_kind, valid_from: null,
tax_period_kind: null, cs_period_kind: null, rs_period_kind: 1},
periodKindOptions}`.
Zdroj: aktivní vlastní Osoba (`vat_id`, `name`) a vrstva A (`country`);
datum a frekvence registr nevrací, zůstávají na uživateli. Bez vlastní
Osoby → `409 NO_OWN_PERSON`. **Uložení jde přes existující
`POST /_ui/form/economy_codebooks_vat_registrations/save`**, aby se chytil
`afterSave` handler modulu `economy.vat` (`VatRegistrationSeedHandler` →
instance daňových tvrzení vzniknou hned).

**`GET /_setup/bank-account-candidates`** — `{candidates: [{id, name,
accountNumber, iban, bic, currency, source, validFrom, validTo,
existsInCodebook}]}`; `existsInCodebook` se pozná podle IBAN, bez něj podle
čísla účtu. Bez vlastní Osoby → `409 NO_OWN_PERSON`. **`POST
/_setup/bank-accounts`** s body `{"personBankAccountIds": [12, 13],
"defaultId": 12}` vybraná spojení překlopí do
`economy_codebooks_bank_accounts` přes `BankAccountDocument` (kódy `BU1…`
se generují sekvenčně s posunem přes existující, měna se normalizuje,
`is_default` drží per-currency unikátnost z dokumentu). Neznámé id nebo
účet už v číselníku → `422 VALIDATION_ERROR` s `details` a neuloží se nic.

**`GET /_setup/accounting-items-offer`** — nabídka účetních položek pro
sekci „Volitelné" panelu (ds-setup D18/D19 — jednorázová akce, ne
provisioner, ne alert): `{available, chartVariant, candidates: [{code,
name, accountNumber, exists}], unavailableReason}`. Sada se vybírá podle
druhu osnovy `economy.accountChart` (`default`/`npo` mají **stejná čísla pro
jiné účty**, filtr podle existence čísla by byl chyba) bez ohledu na
doplňování výchozí osnovy (#185 D90); nerozhodnuto →
`unavailableReason: 'chart_undecided'`, chybějící
extension `accounting_account` (neaktivní `economy.accounting`) →
`'accounting_inactive'`. **`POST /_setup/accounting-items`** s body
`{"codes": ["UP-BANK", …]}` vybrané položky založí přes `ItemDocument`
(výchozí druh typu účetní položka — `ItemKinds::defaultFor(2)`, #185 D108 —, jednotka `pcs`, `source_kind =
'setup.accountingItems'`); odpověď `{created, skipped: [{code, reason,
accountNumber?}]}` — existující kód a účet chybějící v osnově se přeskočí
s důvodem, zdroj dat bez živého druhu typu účetní položka → `409 ITEM_KIND_MISSING` (nic
nevznikne), nedostupná nabídka → `409 OFFER_UNAVAILABLE`. `POST
/_setup/parameters` s body `{"values": {"economy.accountChart": "npo"}}`
zapíše parametry (`null` = smazání klíče, validace přes
`LayerCParameters::validate()`, neznámý klíč / špatná hodnota → `422
VALIDATION_ERROR` s `details[{field, code, message}]`), pak okamžitě spustí
dotčené provisionery (osnova — jen s rozhodnutým druhem
a `economy.accountChartSeed = true`, #185 D90; fiskální roky — gate na oba
klíče). Hodnota `none` u `economy.accountChart` je `422`. Selhání
provisioneru parametr neodukládá — odpověď je 200 s neprázdným polem
`warnings`. Na DS se `skipProvisioning: true` v `main.json` se provisionery
přeskočí úplně — parametry se uloží a odpověď nese informativní varování,
pokud by některý zapsaný klíč provisioner spustil; seed dorovná `ds-upgrade`
po zapnutí provisioningu. Odpověď má stejný tvar jako GET (+ `warnings`). Auth: přihlášený
uživatel, bez `adminOnly`.

**`/_exchange/content-tags` endpointy** (tasks/content-tag-ui.md D26/D27,
dispatcher `contentTags` → `ContentTagsController`; auth: přihlášený
uživatel, bez `adminOnly`):
**`POST …/materialize`** s body `{tag, account?}` založí účetní položku
pro obsahový štítek — z první položky nabídky aktivní varianty osnovy
nesoucí štítek (`account` = override), štítek bez položky v nabídce
(goods.stock) vyžaduje `account` (kód = číslo účtu, sufix při kolizi,
`content_tags=[tag]`). Odpověď `{itemId, code, name}`; živá otagovaná
položka → `409 ALREADY_MAPPED`, neznámý štítek → `422 UNKNOWN_TAG`,
chybějící účet → `422 ACCOUNT_REQUIRED` / `ACCOUNT_NOT_FOUND`.
**`GET …/overview`** vrací `{available, chartVariant, tags: [{tag, label,
state: mapped|defaultAccount|unmapped, items, defaultAccount}], untagged:
[{id, code, name, account, suggestedTag?, candidateTags?}]}` — reverzní
návrh jen pro účty s právě jedním štítkem v nabídce (kolizní účty nesou
`candidateTags`). **`POST …/tag-items`** s body `{items: [{id, tags}]}`
hromadně otaguje položky (merge s existujícími štítky, zápis přes
`ItemDocument`); odpověď `{updated, failed}`.

**Veřejné endpointy** jsou jen ty, které `AuthMiddleware` vyjmenuje —
úplný výčet s důvody je v [docs/auth.md](auth.md) → Přihlášení v API je
fail-closed. Všechno ostatní vrací bez přihlášení 401.

**Veřejné `/_auth/oidc` endpointy:** všechny OIDC routy jsou výjimky
z autentizace (`AuthMiddleware::isExempt()`) — celý flow běží před vznikem
tokenu. `start`, `exchange`, `link-start` a potvrzení připojení
(`callback/pending`, `/confirm`, `/cancel`) sdílí login-class rate limit
(10/min/IP); `callback` je chráněný single-use state. Session token se do SPA nikdy
nepředává v URL — jen jednorázový handoff kód s TTL 60 s, který
`POST /exchange` vymění za standardní login envelope. Detaily:
[docs/auth.md](auth.md).

**Veřejné `/_auth/password` endpointy:** `forgot`, `reset` a `/_auth/token-info` jsou exempt
(`AuthMiddleware::isExempt()`) a sdílí login-class rate limit (10/min/IP).
Forgot je anti-enumerační — odpověď se neliší pro existující a neexistující
účet (mail jde přes outbox, ne inline SMTP). Chybové kódy: `PASSWORD_POLICY`,
`INVALID_TOKEN`, `NO_LOCAL_PASSWORD`, `NO_EMAIL`, `MAIL_NOT_CONFIGURED`.
Detaily: [docs/auth.md](auth.md).

**Veřejné `/_app` endpointy:** `GET /_app/info`, `GET /_app/manifest`
a `GET /_app/branding/{slot}` jsou výjimky z autentizace
(`AuthMiddleware::isExempt()`) — login obrazovka zobrazuje název/logo,
favicon se načítá bez tokenu a web app manifest si prohlížeč fetchuje sám
z `<link rel="manifest">` bez Authorization hlavičky. Nesmí sem přibýt nic
citlivého. Manifest nese per-DS `name`/`short_name` (`app.name`/`app.shortName`
s fallbacky jako `/_app/info`), `start_url`/`scope`/`id` s DS prefixem v dev
režimu (`/{ds-id}/app/`) a bez něj v prod (`/app/`), statickou sadu ikon
z `/app/icons/` a `Cache-Control: public, max-age=3600`; detaily
[docs/frontend.md](frontend.md) sekce 13. Branding GET posílá `Cache-Control: public, max-age=31536000,
immutable` (URL nese `?h={hash}` pro cache-busting); SVG navíc
`Content-Security-Policy: default-src 'none'` a `X-Content-Type-Options:
nosniff`. Detaily: [docs/app-settings.md](app-settings.md).

---

## 4. Formát odpovědí

Všechny odpovědi používají konzistentní obálku (envelope). Důvody:

- Jednotný formát pro klienty — vždy víš, kde hledat data a kde chyby
- Místo pro metadata (stránkování, celkový počet) bez kolize s daty
- Snadné rozlišení úspěchu a chyby bez parsování HTTP kódu

### Úspěšná odpověď — kolekce

```json
{
    "success": true,
    "data": [
        {"id": 1, "login": "admin", "full_name": "Administrator"},
        {"id": 2, "login": "jan.novak", "full_name": "Jan Novák"}
    ],
    "meta": {
        "total": 42,
        "limit": 20,
        "offset": 0
    }
}
```

### Úspěšná odpověď — jeden záznam

```json
{
    "success": true,
    "data": {
        "id": 1,
        "login": "admin",
        "full_name": "Administrator",
        "email": "admin@example.com"
    }
}
```

### Úspěšná odpověď — vytvoření záznamu (201 Created)

```json
{
    "success": true,
    "data": {
        "id": 43,
        "login": "petra.svobodova",
        "full_name": "Petra Svobodová"
    }
}
```

### Chybová odpověď

Chybový formát vychází z RFC 7807 (Problem Details), adaptovaný pro obálku:

```json
{
    "success": false,
    "error": {
        "code": "VALIDATION_ERROR",
        "message": "Validation failed",
        "details": [
            {
                "field": "email",
                "code": "REQUIRED",
                "message": "Field 'email' is required"
            },
            {
                "field": "login",
                "code": "UNIQUE",
                "message": "Value 'admin' already exists"
            }
        ]
    }
}
```

### HTTP stavové kódy

| Kód | Použití |
|-----|---------|
| `200` | Úspěšný GET, PUT, PATCH |
| `201` | Úspěšný POST (vytvořen záznam) |
| `204` | Úspěšný DELETE (bez těla) |
| `400` | Chybný request (malformed JSON, neplatné query parametry) |
| `401` | Chybí nebo neplatná autentizace |
| `403` | Nedostatečná oprávnění |
| `404` | Záznam nebo tabulka neexistuje |
| `409` | Konflikt (porušení UNIQUE indexu) |
| `422` | Validační chyba (chybějící povinná pole, neplatné hodnoty) |
| `429` | Rate limit překročen |
| `500` | Interní chyba serveru |

### Chybové kódy

| Kód | Popis |
|-----|-------|
| `VALIDATION_ERROR` | Validace vstupních dat selhala |
| `NOT_FOUND` | Záznam nebo tabulka neexistuje |
| `UNAUTHORIZED` | Chybí autentizace |
| `FORBIDDEN` | Nedostatečná oprávnění |
| `CONFLICT` | Porušení UNIQUE constraintu |
| `RATE_LIMITED` | Příliš mnoho požadavků; u `/_devices/challenge` šestá nevyužitá výzva zařízení |
| `DEVICE_UNKNOWN`, `DEVICE_REVOKED`, `DEVICE_EXISTS`, `CHALLENGE_INVALID`, `SIGNATURE_INVALID` | Chyby volání zařízení nativní aplikace (401 / 403 / 409) — [native-bridge.md](native-bridge.md) §7.2; chyby ověření podpisem nenesou podrobnosti |
| `NO_PERIPHERAL_FOR_ROLE`, `PERIPHERAL_NOT_PRESENT`, `ROLE_AMBIGUOUS`, `PROFILE_NO_DRAWER`, `JOB_NOT_FOUND` | Chyby tiskových úloh `/_print-jobs` (409, úloha 404) — [prints.md](prints.md) § 14.3. Nastavení zařízení a tiskárny je 409: napraví ho uživatel v Nastavení, ne opakování požadavku. `DEVICE_UNKNOWN` je u úloh také 409 (ne 401 — `deviceId` je hodnota v těle, ne autentizace) |
| `BAD_REQUEST` | Malformed request |
| `INTERNAL_ERROR` | Neočekávaná chyba serveru |
| `TABLE_NOT_FOUND` | Tabulka neexistuje nebo není přístupná přes API |
| `FORBIDDEN_SYSTEM_TABLE` | Tabulky `core_system_*` vyžadují administrátora (`is_admin`); API klíče nemají přístup nikdy (403) |
| `SENSITIVE_COLUMN` | Sloupec s `"sensitive": true` nelze číst, zapisovat, filtrovat ani podle něj řadit přes generické API (400) |

---

## 5. Filtrování, řazení, stránkování

### Stránkování — offset-based

Pro většinu případů v účetním systému je offset-based stránkování vhodnější než cursor-based:

- Uživatelé potřebují přístup ke konkrétním stránkám ("chci stránku 5")
- Data se nemění tak rychle, aby offset způsoboval problémy
- Jednodušší implementace i použití

```
GET /api/v1/economy_docs_heads?limit=20&offset=40
```

| Parametr | Výchozí | Max | Popis |
|----------|---------|-----|-------|
| `limit` | 20 | 100 | Počet záznamů na stránku |
| `offset` | 0 | — | Přeskočit N záznamů |

Odpověď vždy obsahuje `meta.total` s celkovým počtem záznamů (po aplikaci filtrů).

### Řazení

```
GET /api/v1/economy_docs_heads?sort=issue_date:desc,doc_number:asc
```

Formát: `sort={sloupec}:{asc|desc}` — více sloupců oddělených čárkou. Výchozí řazení: `id:asc`.

Řadit lze pouze podle sloupců, které existují v definici tabulky. Neplatný sloupec → `400 Bad Request`.

### Filtrování

Filtry se zadávají přes query parametry s názvem sloupce a operátorem:

```
GET /api/v1/economy_docs_heads?filter[doc_state]=eq:1&filter[issue_date]=gte:2026-01-01
```

Formát: `filter[{sloupec}]={operátor}:{hodnota}`

| Operátor | Popis | Příklad |
|----------|-------|---------|
| `eq` | Rovná se | `filter[doc_state]=eq:1` |
| `neq` | Nerovná se | `filter[doc_state]=neq:0` |
| `gt` | Větší než | `filter[amount]=gt:1000` |
| `gte` | Větší nebo rovno | `filter[issue_date]=gte:2026-01-01` |
| `lt` | Menší než | `filter[amount]=lt:5000` |
| `lte` | Menší nebo rovno | `filter[issue_date]=lte:2026-12-31` |
| `like` | Obsahuje (bez ohledu na diakritiku a velikost písmen; `%` a `_` jsou literály, ne zástupné znaky) | `filter[full_name]=like:novak` |
| `in` | Hodnota je v seznamu | `filter[doc_state]=in:1,2,3` |
| `null` | Je NULL | `filter[note]=null:true` |
| `notnull` | Není NULL | `filter[note]=null:false` |

Více filtrů se kombinuje logickým AND.

Filtrovat lze pouze podle sloupců z definice tabulky. Neplatný sloupec → `400 Bad Request`.

### Výběr sloupců

```
GET /api/v1/core_system_users?fields=id,login,full_name,email
```

Vrátí pouze vybrané sloupce. Sloupec `id` je vždy zahrnut, i když není uveden. Neplatný sloupec → `400 Bad Request`.

---

## 6. Autentizace

**Přihlášení je povinné.** Požadavek bez hlavičky `Authorization` (nebo
s prázdným Bearer) vrací `401 UNAUTHORIZED` u každé routy kromě výslovně
vyjmenovaných výjimek — přihlášení (`/_auth/login`, `/_auth/oidc/*`),
zapomenuté heslo (`/_auth/password/forgot`, `/reset`), veřejné `/_app/info`,
`/_app/manifest` a čtení brandingu, podepsaná volání zařízení
(`/_devices/self…`, `/_devices/printer-profiles`), protokolové endpointy
hostingu a OpenAPI specifikace při `openApiPublic`. `POST
/_devices/challenge` má přihlášení nepovinné. Nová routa je bez přihlášení
zavřená; výčet výjimek, důvody a postup přidání výjimky jsou
v [docs/auth.md](auth.md) → Přihlášení v API je fail-closed.

API podporuje dva způsoby autentizace.

### API klíče

Statické tokeny pro strojové integrace (M2M). Ukládají se v tabulce `core_system_api_keys`.

```
GET /api/v1/core_system_users
Authorization: Bearer shpd_ak_a3f2b8c1d4e7f9a0...
```

Prefix `shpd_ak_` jednoznačně identifikuje API klíč (odlišení od session tokenu).

Vlastnosti API klíče:
- Vázaný na konkrétní zdroj dat
- Volitelný datum expirace
- Volitelné omezení na IP adresy
- Přiřazen k uživateli (pro audit log)
- Lze deaktivovat bez smazání

### Session token (login)

Pro interaktivní uživatele — přihlášení emailem a heslem, získání krátkodobého tokenu.

**Login:**

```
POST /api/v1/_auth/login
Content-Type: application/json

{
    "login": "jan.novak",
    "password": "heslo123"
}
```

Odpověď:

```json
{
    "success": true,
    "data": {
        "token": "shpd_st_eyJhbGciOiJIUzI1NiJ9...",
        "expires_at": "2026-03-16T15:30:00+01:00",
        "user": {
            "id": 2,
            "login": "jan.novak",
            "full_name": "Jan Novák"
        }
    }
}
```

Prefix `shpd_st_` identifikuje session token.

Token se posílá stejně jako API klíč:

```
GET /api/v1/core_system_users
Authorization: Bearer shpd_st_eyJhbGciOiJIUzI1NiJ9...
```

**Refresh:**

```
POST /api/v1/_auth/refresh
Authorization: Bearer shpd_st_eyJhbGciOiJIUzI1NiJ9...
```

Vrátí nový token s prodlouženou expirací. Starý token se invaliduje.

**Logout:**

```
DELETE /api/v1/_auth/logout
Authorization: Bearer shpd_st_eyJhbGciOiJIUzI1NiJ9...
```

Invaliduje token. Odpověď: `204 No Content`.

### Rozlišení typu tokenu

Server rozpozná typ tokenu podle prefixu:
- `shpd_ak_` → vyhledání v `core_system_api_keys`
- `shpd_st_` → vyhledání v `core_system_sessions`

Neplatný nebo expirovaný token → `401 Unauthorized`; chybějící hlavička
nebo prázdný Bearer mimo výjimky také.

### Tabulka `core_system_api_keys`

Nová tabulka v modulu `core.system`:

| Sloupec | Typ | Popis |
|---------|-----|-------|
| `id` | int (PK) | — |
| `user_id` | int | Uživatel, pod kterým klíč operuje |
| `name` | varchar(100) | Popis klíče ("ERP integrace", "Mobilní app") |
| `key_hash` | varchar(255) | SHA-256 hash klíče (raw klíč se neukládá) |
| `key_prefix` | varchar(12) | Prvních 12 znaků pro identifikaci |
| `expires_at` | datetime | Datum expirace (null = neexpiruje) |
| `allowed_ips` | text | JSON pole povolených IP (null = bez omezení) |
| `is_active` | boolean | Aktivní/deaktivovaný |
| `last_used_at` | datetime | Poslední použití |
| `created` | datetime | — |
| `modified` | datetime | — |

---

## 7. Validace vstupů

API automaticky validuje vstupní data na základě definice tabulky.

### Pravidla odvozená z JSONC definice

| Vlastnost sloupce | Validační pravidlo |
|-------------------|--------------------|
| `nullable: false` (výchozí) | Pole je povinné při POST |
| `type: varchar`, `length: N` | Max délka N znaků |
| `type: int` / `smallint` / `bigint` | Musí být celé číslo v rozsahu typu |
| `type: numeric`, `precision`, `scale` | Musí být číslo, max číslic a desetinných míst |
| `type: boolean` | Musí být `true`/`false` nebo `0`/`1` |
| `type: date` | Formát `YYYY-MM-DD` |
| `type: datetime` | Formát `YYYY-MM-DD HH:MM:SS` nebo ISO 8601 |
| `type: time` | Formát `HH:MM:SS` |
| `type: json` | Musí být platný JSON |
| `type: enumInt` | Hodnota musí existovat v konfigurační položce (`cfgItem`) |
| `type: enumString` | Hodnota musí existovat v konfigurační položce (`cfgItem`) |
| index `type: unique` | Hodnota musí být unikátní (→ `409 Conflict`) |

### Automaticky spravovaná pole

Tato pole se nastavují automaticky a klient je nesmí posílat (budou ignorována):

| Pole | Chování |
|------|---------|
| `id` | Auto-increment, nelze nastavit |
| `created` | Nastaví se při POST na aktuální datetime |
| `modified` | Nastaví se při POST a PUT/PATCH na aktuální datetime |

### Příklad validační chyby

```
POST /api/v1/core_system_users
Content-Type: application/json

{
    "login": "",
    "email": "not-an-email"
}
```

```json
{
    "success": false,
    "error": {
        "code": "VALIDATION_ERROR",
        "message": "Validation failed",
        "details": [
            {
                "field": "login",
                "code": "EMPTY",
                "message": "Field 'login' cannot be empty"
            },
            {
                "field": "full_name",
                "code": "REQUIRED",
                "message": "Field 'full_name' is required"
            },
            {
                "field": "password_hash",
                "code": "REQUIRED",
                "message": "Field 'password_hash' is required"
            }
        ]
    }
}
```

---

## 8. OpenAPI specifikace

API automaticky generuje OpenAPI 3.1 specifikaci z metadat tabulek.

### Endpoint

```
GET /api/v1/_openapi.json
```

### Přístupnost

Konfigurovatelné per data source v `config/main.json`:

```json
{
    "api": {
        "openApiPublic": true
    }
}
```

| Hodnota | Chování |
|---------|---------|
| `true` | OpenAPI spec je přístupná bez autentizace (výchozí pro dev mód) |
| `false` | Vyžaduje platný token (výchozí pro produkční mód) |

### Co se generuje

Pro každou tabulku dostupnou přes API:

- **Paths** — všech 6 CRUD endpointů
- **Schemas** — request/response schémata odvozená ze sloupců
- **Parameters** — filter, sort, limit, offset, fields
- **Security** — Bearer token (API key i session token)
- **Responses** — úspěšné odpovědi i chybové stavy

### Příklad vygenerované specifikace (zkráceno)

```yaml
openapi: "3.1.0"
info:
  title: "Shipard API"
  version: "1.0.0"
servers:
  - url: "https://{subdomain}.shipard.cz/api/v1"
    description: "Produkce (subdoména)"
    variables:
      subdomain:
        default: "demo"
  - url: "http://{host}/{dsId}/api/v1"
    description: "Development (IP + DS ID)"
    variables:
      host:
        default: "10.12.100.1"
      dsId:
        default: "abcd-efgh-ijkl-mnop"

paths:
  /core_system_users:
    get:
      summary: "List core_system_users"
      tags: ["core_system_users"]
      parameters:
        - name: limit
          in: query
          schema: { type: integer, default: 20, maximum: 100 }
        - name: offset
          in: query
          schema: { type: integer, default: 0 }
        - name: sort
          in: query
          schema: { type: string }
        - name: fields
          in: query
          schema: { type: string }
      responses:
        "200":
          description: "Success"
          content:
            application/json:
              schema:
                $ref: "#/components/schemas/core_system_users_list_response"
    post:
      summary: "Create core_system_users"
      requestBody:
        content:
          application/json:
            schema:
              $ref: "#/components/schemas/core_system_users_create"
      responses:
        "201":
          description: "Created"

components:
  schemas:
    core_system_users_item:
      type: object
      properties:
        id: { type: integer, readOnly: true }
        login: { type: string, maxLength: 50 }
        full_name: { type: string, maxLength: 100 }
        email: { type: string, maxLength: 200 }
        is_active: { type: boolean }
        created: { type: string, format: date-time, readOnly: true }
        modified: { type: string, format: date-time, readOnly: true }
    core_system_users_create:
      type: object
      required: [login, full_name, password_hash]
      properties:
        login: { type: string, maxLength: 50 }
        full_name: { type: string, maxLength: 100 }
        email: { type: string, maxLength: 200 }

  securitySchemes:
    bearerAuth:
      type: http
      scheme: bearer
security:
  - bearerAuth: []
```

### Swagger UI

V budoucnu lze přidat Swagger UI na adrese `/api/docs`, které načte OpenAPI spec a zobrazí interaktivní dokumentaci. Pro první verzi stačí endpoint `_openapi.json` — vývojáři si spec mohou importovat do Postmanu, Insomnie nebo jiného nástroje.

---

## 9. Meta endpointy

### Seznam tabulek

```
GET /api/v1/_meta/tables
```

```json
{
    "success": true,
    "data": [
        {
            "table": "core_system_users",
            "name": "Uživatelé",
            "tableId": 1,
            "module": "core.system"
        },
        {
            "table": "economy_docs_heads",
            "name": "Doklady - hlavičky",
            "tableId": 10,
            "module": "economy.docs"
        }
    ]
}
```

### Metadata tabulky

```
GET /api/v1/_meta/tables/core_system_users
```

```json
{
    "success": true,
    "data": {
        "table": "core_system_users",
        "name": "Uživatelé",
        "tableId": 1,
        "module": "core.system",
        "displayPattern": "{full_name} ({login})",
        "columns": [
            {
                "id": "id",
                "name": "ID",
                "type": "int",
                "primaryKey": true,
                "autoIncrement": true
            },
            {
                "id": "login",
                "name": "Login",
                "type": "varchar",
                "length": 50,
                "nullable": false
            },
            {
                "id": "full_name",
                "name": "Celé jméno",
                "type": "varchar",
                "length": 100,
                "nullable": false
            }
        ],
        "columnGroups": [
            {"id": "auth", "name": "Přihlašování"},
            {"id": "profile", "name": "Profil"}
        ],
        "indexes": [
            {"id": "idx_login", "type": "unique", "columns": ["login"]}
        ]
    }
}
```

Meta endpointy vrací lokalizovaná data podle hlavičky `Accept-Language` nebo výchozího jazyka zdroje dat.

---

## 10. HTTP hlavičky

### Request hlavičky

| Hlavička | Povinná | Popis |
|----------|---------|-------|
| `Authorization` | Ano* | `Bearer {token}` — API klíč nebo session token |
| `Content-Type` | Ano** | `application/json` pro POST/PUT/PATCH |
| `Accept-Language` | Ne | Jazyk pro lokalizované odpovědi (`cs`, `en`). Výchozí: `defaultLanguage` ze zdroje dat |

*Kromě login endpointu a OpenAPI spec.
**Pouze pro requesty s tělem.

### Response hlavičky

| Hlavička | Popis |
|----------|-------|
| `Content-Type` | `application/json; charset=utf-8` |
| `X-Request-Id` | Unikátní ID requestu pro debugging |
| `X-RateLimit-Limit` | Max požadavků za okno |
| `X-RateLimit-Remaining` | Zbývající požadavky |
| `X-RateLimit-Reset` | Unix timestamp resetu |

---

## 11. Rate limiting

Omezení počtu požadavků chrání server před přetížením.

| Typ | Limit | Okno |
|-----|-------|------|
| API klíč | 1000 req | 1 minuta |
| Session token | 300 req | 1 minuta |
| Login endpoint | 10 req | 1 minuta (per IP) |
| Bez přihlášení | 60 req | 1 minuta (per IP) |
| Zařízení nativní aplikace | 120 req | 1 minuta (per `deviceId`); navíc strop 1200 req za minutu na IP adresu |

Volání zařízení (`/_devices/challenge`, `/_devices/self`,
`/_devices/self/peripherals`, [native-bridge.md](native-bridge.md) §7)
session nenesou a bez vlastního limitu by všechna zařízení jedné provozovny
sdílela anonymní limit IP adresy. Počítají se podle `deviceId` (hlavička
`X-Shipard-Device`, u výzvy pole těla); ID se v tu chvíli neověřuje, proto
má každá IP adresa ještě společný strop — střídáním vymyšlených ID ho
obejít nejde. Požadavek bez `deviceId` ve tvaru UUID zůstává v anonymním
limitu. Hlavičky `X-RateLimit-*` popisují ten z obou limitů, kterému zbývá
méně.

Při překročení → `429 Too Many Requests`:

```json
{
    "success": false,
    "error": {
        "code": "RATE_LIMITED",
        "message": "Too many requests. Retry after 23 seconds.",
        "details": [
            {"field": "_retry_after", "code": "SECONDS", "message": "23"}
        ]
    }
}
```

---

## 12. CORS

Pro první verzi jednoduchá konfigurace — wildcard pro subdomény Shipard:

```
Access-Control-Allow-Origin: https://*.shipard.cz
Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS
Access-Control-Allow-Headers: Authorization, Content-Type, Accept-Language
Access-Control-Max-Age: 86400
```

Preflight `OPTIONS` requesty se zpracují automaticky.

---

## 13. Architektura PHP tříd

### Nové třídy

```
src/
├── Api/
│   ├── Router.php              # Parsování URL → tabulka + akce + parametry
│   ├── Request.php             # Abstrakce HTTP requestu (query, body, headers)
│   ├── Response.php            # Stavba JSON odpovědí (envelope, chybové formáty)
│   ├── Middleware/
│   │   ├── AuthMiddleware.php          # Ověření tokenu, načtení uživatele
│   │   ├── RateLimitMiddleware.php     # Kontrola rate limitů
│   │   └── CorsMiddleware.php          # CORS hlavičky
│   ├── Controller/
│   │   ├── CrudController.php          # Univerzální CRUD operace nad tabulkou
│   │   ├── MetaController.php          # _meta endpointy (seznam tabulek, metadata)
│   │   ├── AuthController.php          # Login, refresh, logout
│   │   └── OpenApiController.php       # Generování OpenAPI spec
│   ├── Validation/
│   │   └── InputValidator.php          # Validace vstupů podle definice tabulky
│   └── OpenApi/
│       └── SpecGenerator.php           # Generování OpenAPI 3.1 JSON z metadat
├── Core/
│   └── ...                     # Existující třídy (beze změn)
└── ...
```

### Entry point

```
public/index.php                # Front controller
```

### Tok requestu

```
nginx → public/index.php
  → Resolve data source (subdoména → domains.json → DS config)
  → CorsMiddleware (OPTIONS → okamžitá odpověď)
  → AuthMiddleware (ověření tokenu; bez přihlášení 401 mimo vyjmenované výjimky)
  → RateLimitMiddleware
  → Router (URL → controller + akce + parametry)
  → Controller (CrudController / MetaController / AuthController / OpenApiController)
  → Response (JSON envelope)
```

### CrudController — univerzální CRUD

Jeden controller pro všechny tabulky. Přijímá název tabulky z routeru, načte definici tabulky, provede operaci:

- `list()` — SELECT s filtry, řazením, stránkováním
- `show(int $id)` — SELECT WHERE id = ?
- `create()` — INSERT, validace vstupů
- `update(int $id)` — UPDATE (plný), validace
- `patch(int $id)` — UPDATE (částečný), validace
- `delete(int $id)` — DELETE

Používá Dibi pro databázové operace. Sestavuje SQL dynamicky z parametrů requestu a definice tabulky.

---

## 14. Bezpečnost

### SQL injection

Veškeré hodnoty se předávají přes Dibi parametry (prepared statements). Názvy sloupců a tabulek se validují proti definici — do SQL se dostanou pouze sloupce, které existují v JSONC definici.

### Input sanitizace

- Názvy sloupců v `filter`, `sort`, `fields` se kontrolují proti definici tabulky
- Operátory filtrů se kontrolují proti whitelistu
- `limit` a `offset` se přetypují na int s kontrolou rozsahu

### Skryté sloupce

Sloupce typu `password_hash` by neměly být ve výstupu GET. V budoucnu přidáme do definice sloupce volitelné pole `"api": {"readable": false}` nebo `"hidden": true`. Pro první verzi hardcoded seznam: sloupce obsahující `password` v názvu se nevracejí v GET odpovědích.

---

## 15. Mapování typů — JSONC → JSON response

| Typ v JSONC | Typ v JSON odpovědi | Příklad |
|-------------|---------------------|---------|
| `int`, `smallint`, `bigint`, `tinyint` | number (integer) | `42` |
| `numeric`, `float` | number | `1234.56` |
| `varchar`, `text`, `longtext` | string | `"Jan Novák"` |
| `boolean` | boolean | `true` |
| `date` | string (YYYY-MM-DD) | `"2026-03-16"` |
| `datetime` | string (ISO 8601) | `"2026-03-16T14:30:00+01:00"` |
| `time` | string (HH:MM:SS) | `"14:30:00"` |
| `json` | objekt/pole (parsovaný) | `{"key": "value"}` |
| `enumInt` | number | `1` |
| `enumString` | string | `"INV"` |

---

## 16. Budoucí rozšíření (mimo scope první verze)

Tyto funkce se implementují později, ale architektura by je měla umožnit:

- **Dokumentové API** pro ostatní tabulky s řádky — práce s hlavičkou + řádky jako jedním celkem. Doklady ho už mají: `POST /api/v1/_exchange/docs/document/apply` (§ 17 krok 3, `docs/exchange-format.md` § 11)
- **Related data** — `?include=rows` pro dotažení souvisejících záznamů
- **Webhooks** — notifikace o změnách v datech
- **Bulk operace** — `POST /api/v1/{table}/_bulk` pro hromadné vytvoření/aktualizaci
- **Swagger UI** — interaktivní dokumentace na `/api/docs`
- **API oprávnění** — granulární práva per tabulka / per operace pro API klíče
- **Audit log** — záznam všech změn přes API

---

## 17. Příklad kompletní interakce

Příklady ukazují produkční mód (subdoména). V dev módu nahraď base URL:
- Produkce: `https://demo.shipard.cz/api/v1/...`
- Development: `http://10.12.100.1/abcd-efgh-ijkl-mnop/api/v1/...`

### 1. Přihlášení

```
POST https://demo.shipard.cz/api/v1/_auth/login
Content-Type: application/json

{"login": "jan.novak", "password": "heslo123"}
```

→ `200 OK` s tokenem

### 2. Výpis faktur

```
GET https://demo.shipard.cz/api/v1/docs_core_heads?filter[doc_type]=eq:invno&filter[docState]=eq:40&sort=issue_date:desc&limit=10
Authorization: Bearer shpd_st_eyJ...
```

→ `200 OK` s polem vydaných faktur ve stavu V pořádku

### 3. Vytvoření faktury

Doklad se zakládá **ukládacím API dokladů** (pokyn výměnného formátu), ne
generickým CRUD — to hlavičku a řádky neumí uložit jako celek a nejde přes
validaci, výpočet a číslování dokladu. Stačí typ dokladu, odběratel
a položka referencí; zbytek se doplní jako ve formuláři
(`docs/exchange-format.md` § 11 „Doklad skriptem“).

```
POST https://demo.shipard.cz/api/v1/_exchange/docs/document/apply
Authorization: Bearer shpd_st_eyJ...
Content-Type: application/json

{
    "format": "shpd.docs.document",
    "formatVersion": "1.0",
    "source": {"kind": "api", "ref": "ORD-2026-0042"},
    "docType": "invoiceIssued",
    "customer": "@F00001",
    "dates": {"issueDate": "2026-03-16"},
    "rows": [
        {"item": "@SPRAVA-IT", "quantity": 2, "unitPrice": 5000}
    ],
    "applyOptions": {"targetDocState": 40}
}
```

→ `200 OK`; odpověď nese `savedDocId` (id dokladu), přidělené číslo
v `docNumber` a blok `_resolve` — co pokyn doplnil sám (`defaults`)
a případné nálezy (`issues`). Bez `applyOptions.targetDocState` vznikne
koncept. `source.ref` dělá opakování bezpečné: tentýž pokyn podruhé vrátí
existující doklad. Chyba v pokynu (nenalezená reference, doklad neprojde
validací) je `422 validation_failed` s nálezy v `_resolve.issues`.

### 4. Načtení vytvořeného dokladu

```
GET https://demo.shipard.cz/api/v1/docs_core_heads/1234
Authorization: Bearer shpd_st_eyJ...
```

→ `200 OK` s hlavičkou dokladu (číslo, částky, stav)

### 5. Metadata tabulky

```
GET https://demo.shipard.cz/api/v1/_meta/tables/docs_core_heads
Authorization: Bearer shpd_st_eyJ...
Accept-Language: cs
```

→ `200 OK` s definicí sloupců v češtině

### 6. OpenAPI specifikace

```
GET https://demo.shipard.cz/api/v1/_openapi.json
```

→ `200 OK` s kompletní OpenAPI 3.1 specifikací (přístupnost závisí na konfiguraci zdroje dat — viz sekce 8)
