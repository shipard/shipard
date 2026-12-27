# Shipard — Hosting (modul `hosting.core`)

**Designový dokument.** Centrální správa zdrojů dat: portál pro uživatele
s více DS, centrální identita (vlastní minimální OIDC Provider), automatické
zakládání zdrojů dat, automatické napojení na mail-router a AI gateway.
Vychází z myšlenek modulu `hosting` ze starého Shipardu, ale nekopíruje ho —
přebírá pull-based provisioning a princip „hosting je sám Shipard DS",
vynechává fakturaci, helpdesk a HW evidenci.

> **Stav:** **Design D1–D12 kompletně implementován (Fáze 0–5 hotové).**
> **Fáze 0 hotová** (2026-08-05):
> `adminOnly` mechanismus (task 0a), modul `hosting.core` + `install.hosting`,
> tabulky servers / data_sources / ds_users, admin viewery, portálový endpoint
> `/_hosting/portal/my-datasources` + `PortalScreen` (task 0b).
> **Fáze 1 hotová** (2026-08-05): OIDC OP — `OpKeyStore` + CLI
> `hosting-oidc-init`/`hosting-oidc-client`, endpointy discovery/jwks/
> authorize/approve/token, `hosting_core_oidc_codes`, issuer setting
> `hosting.oidc.issuer`, SPA `op_auth` flow (task `hosting-02-oidc-op`).
> **Fáze 2 hotová** (2026-08-05): provisioning agent — endpointy
> `/_hosting/server/reconcile|queue|confirm` + klíče serverů `shpd_hk_`
> (CLI `hosting-server-key`), požadavek na nový DS z admin formuláře
> (beforeSave generuje ds_id/secret/URL, setting `hosting.baseDomain`),
> `shpd-server hosting-sync` + cron slot `two-minutes`, `ds-create
> --ds-id`, `user-create --if-not-exists` + předpropojení identity
> (task `hosting-03-provisioning-agent`).
> **Fáze 3 hotová** (2026-08-05): mail-router — tabulka mail_routers +
> `hosting-router-key`, sdílený `HostingApiKeyAuthenticator`, endpoint
> `/_hosting/mail/lookup` (ETag/304), krok `mail-router-setup --json`
> v agentu + `mail_token` v confirmu (šifrovaně), `lookup-sync` v repu
> `mail_router` (task `hosting-04-mail-router`).
> **Fáze 4 hotová** (2026-08-06): AI gateway — passthrough endpoint
> `/_hosting/ai-gw/v1/messages` s metering, tabulky ai_tokens/ai_usage,
> CLI `hosting-ai-gw-init`/`hosting-ai-token`, ai sekce queue payloadu +
> krok `ai-analyzer-set-key --base-url` (dnes `ai-backend-set-key`) v agentu (task `hosting-05-ai-gateway`).
> **Fáze 5 hotová** (2026-08-06): přehled napříč DS — `shpd-ds
> hosting-stats`, stats krok agenta řízený `stats_wanted` z reconcile,
> tabulka ds_stats (snapshot upsert), badge „k řešení" na portálu
> (task `hosting-06-stats`).
> **Vazby portálu podle identit** (2026-12-14, #44 D12–D14): vazby
> `hosting_core_ds_users` zrcadlí identity hostingu ve zdrojích dat —
> `shpd-ds hosting-identities`, krok agenta řízený `users_wanted`
> a značkou změny, `POST /_hosting/server/ds-users`, odpojení účtu
> z portálu přes agenta; přepínač `hosting.dsUsers.mirror` (výchozí
> vypnuto = jen plán). §5.2 krok 4, §6.3
> (task `hosting-ds-users-mirror`).
> **Portál v app shellu** (2026-08-13): revize D10 — jednotný AppShell pro
> všechny přihlášené, portál = panel `hostingPortal` v hlavní navigaci,
> ne-admin dostává serverem ořezanou navigaci (odvozené `adminOnly`),
> landing = první root leaf; `PortalScreen` a `hasPortal` zanikly
> (task `hosting-07-portal-in-shell`).
> **Dashboard module guards** (2026-08-13): feed zdroje se registrují dle
> přítomnosti modulu + per-source izolace (dashboard nepadá na hosting DS
> bez core.mail), response nese `capabilities {mailUpload, chat}`, Chat
> leaf vyžaduje aktivní core.chat, viewer Upozornění `adminOnly` na
> deklaraci (task `hosting-07b-dashboard-module-guards`).
> **Self-service zakládání DS** (2026-08-13): wizard na portálu —
> `provision_default` na serverech (feature switch), `selfService`
> install moduly, web_id validace + blocklist, portálové endpointy
> create-meta/check-web-id/create-datasource, pending karty s pollingem
> (task `hosting-08-self-service-ds`, sekce 6.1).
> **Report mail-routeru** (2026-12-11): endpoint `/_hosting/mail/report`,
> denní počty příjmu a odmítnutí, pět upozornění `hosting.core.router_*`,
> taby Stav a Příjem v detailu routeru a Pošta v detailu DS
> (task `hosting-mail-router-report`, §5.3a).
> **Registr adresních klíčů a Staré zdroje dat** (2026-12-13, #191
> D22–D31): tabulka `hosting_core_address_keys` + `AddressKeyRegistry`,
> body rozšíření `hostingAddressKeyOwners` / `hostingMailLookupSources`,
> `ds-upgrade` umí uvolnit unikátní index, doplněk `hosting.legacy`
> (import, poštovní klíče, lookup s `target: legacy`), příkazy
> `hosting-address-keys`, `hosting-legacy-import`,
> `hosting-legacy-mail-keys` (task `hosting-legacy-data-sources`, §5.3c).
> **Zahájit převod starého zdroje dat hotové** (2026-12-18, #191 D35–D40):
> sekce `conversion` požadavku na zdroj dat (`Core\Server\ConversionRequest`),
> fronta ji vydá jen agentovi s `capabilities=conversion`, agent zakládá
> zdroj dat v režimu převodu se zapnutým konektorem a spárovaným zdrojem
> převodu, akce **Zahájit převod** a vazba starý ↔ nový v doplňku
> `hosting.legacy` (task `hosting-conversion-start`, §5.2, §5.3d).

---

## 0. Schválená rozhodnutí

| # | Rozhodnutí |
|---|---|
| D1 | Hosting = modul `hosting.core` běžící na běžném DS. Portál = frontend tohoto DS. Kdokoli (např. účetní kancelář) si může rozjet vlastní hosting aktivací modulu. |
| D2 | Centrální identita = **vlastní minimální OIDC Provider (OP)** na hosting DS. Jen authorization code + PKCE, RS256, discovery + JWKS. Žádné externí IdP v deploymentu — jsou náročné na údržbu a jejich funkce nejsou potřeba. |
| D3 | Provisioning DS = **pull agent** `shpd-server hosting-sync` (cron na DS serveru). Polluje hosting, lokálně provede založení, potvrdí zpět. Součástí je rekonciliace (inventura existujících DS + verzí). |
| D4 | Mail-router lookup: `lookup.json` generuje **pull proces na mail-router stroji** z hosting API. Per-DS `shpd_ak_` tokeny mintuje DS server při provisioningu (`mail-router-setup`) a **hlásí je hostingu**; hosting je broker (uložené v `encrypted_text`). |
| D5 | AI gateway na hostingu: PHP endpoint, Anthropic Messages **passthrough** (včetně SSE). V1 = auth + metering (per-DS log tokenů); limity a model allowlist v2, schéma logu na ně připravené. Jen Anthropic. |
| D6 | Vlastní AI klíč zůstává **rovnocennou cestou** — gateway je jen jiná data v `core_ai_backends` (`base_url` = gateway, `api_key` = gateway token). Nulová změna kódu na straně DS — `base_url` respektuje PHP `AnthropicLlmClient`. |
| D7 | Přehled napříč DS = **push agregátů** z DS do hostingu (agent, cron). On-demand fetch lze doplnit kdykoli později. |
| D8 | Portálové účty = `core_system_users` hosting DS. Žádná nová tabulka uživatelů — OP autentizuje proti běžné user bázi hostingu (lokální login, pozvánky/reset z Fáze 0b fungují beze změny). E-maily pozvánek a obnovy hesla jdou frontou odchozí pošty — `install.hosting` proto závisí na modulu `core.mailOutbound` (fronta, odesílatelé, `mail-outbox-run` v cronu, Nastavení → Ostatní → Pošta; `docs/mail/outbound.md`). Výchozí adresu odesílatele (`mail.defaultFrom`) a relay nastavuje správce hostingu — bez adresy pozvánka končí `MAIL_NOT_CONFIGURED`. |
| D9 | **Admin-only tabulky**: definice tabulky může deklarovat `"adminOnly": true`; `TableAccessGuard` to vynucuje plošně (CRUD/viewer/form/lookup → 403 pro ne-admina) stejně jako dnes prefix `core_system_`. Všechny `hosting_core_*` tabulky flag nesou. Malé rozšíření jádra s hodnotou i mimo hosting; nejhrubší stupeň budoucího RBAC. |
| D10 | **Jedno přihlášení** = session na hosting DS. ~~Ne-admin po přihlášení vidí pouze portál~~ *(revize 2026-08-13, task `hosting-07-portal-in-shell`)*: ne-admin vidí **app shell s navigací ořezanou na to, co mu server dovolí** — portálová data jdou dál výhradně přes dedikované endpointy `/_hosting/portal/*` scopované na session uživatele (žádné generické viewery nad hosting tabulkami); admin navíc standardní aplikaci s hosting viewery (= administrace hostingu). OIDC `authorize` používá tutéž session — SSO: uživatel se session proletí na DS bez zastávky. |
| D11 | Hosting DS je **dedikovaný** — install modul `install.hosting`; vlastní agenda provozovatele (účetnictví, pošta…) žije v samostatném běžném DS. Doporučení, ne tvrdý zámek — D9+D10 chrání i smíšený případ. Hosting má jen **odchozí** poštu (`core.mailOutbound`, viz D8); příjem pošty, schránky a analýzu (`core.mail`) nemá. |
| D12 | OIDC **issuer je explicitně uložený v nastavení hostingu**, ne odvozovaný z requestu. `(issuer, sub)` je klíč identit na všech DS — změna domény portálu ho nesmí tiše zneplatnit. Doménu portálu volit s rozmyslem hned na začátku. |
| D13 | **Zrušeno** (#85 D22, 2026-10-10, `tasks/ai-analyzer-removal.md`) — externí AI analyzer se na DS už nenapojuje; analýzu pošty dělá runner v procesu na DS serveru a přes hosting jde jen volání modelu (AI gateway, D5/D6). Původní řešení (task `hosting-10-ai-analyzer`): agent mintoval `analyzer_token` (`ai-analyzer-setup --json`, krok h.), hosting ho brokeroval přes `GET /_hosting/ai-analyzer/lookup` (klíč `shpd_hk_` analyzeru v `hosting_core_ai_analyzers`), analyzer stroj si ho stahoval procesem `sources-sync`. Tabulka a sloupec zůstávají v databázích osiřelé (servisní výmaz = roadmapa M5). |

Vědomě mimo scope (lze přidat později jako samostatné moduly / fáze):
fakturace (partners, invoicingGroups), helpdesk, monitoring (updown.io,
netdata), evidence HW/LXC v plné šíři, automatizace TLS certifikátů
a web-proxy konfigurace, pozastavení/mazání DS lifecycle, RBAC jemnější
než `is_admin`.

**Podoblast:** nastavení čerstvě založeného DS (vlastní Osoba, registrace
DPH, bankovní spojení, účtová osnova) řeší [`ds-setup.md`](ds-setup.md).
Hosting do něj přispívá výhradně přenosem jazyka a země z admin
formuláře do `ds-create` (tam D7); vlastní nastavení probíhá až
v cílovém DS.

---

## 1. Motivace

1. **Noví uživatelé** — ruční zakládání DS je pracné (ds-create, ds-upgrade,
   domain-add, user-create, mail-router-setup, ai-backend-set-key — šest
   ručních kroků na různých strojích).
2. **Napojení na mail-router a AI** je ruční a chybové (editace `lookup.json`
   mail-routeru, distribuce API klíčů).
3. **Portál** — uživatelé s více DS potřebují jeden vstupní bod: seznam svých
   DS, tlačítka pro vstup, přehled „co je kde potřeba řešit".
4. **Centrální autorita pro přihlašování** — RP infrastruktura (authorization
   code + PKCE, `IdentityMapper`, handoff) existuje (`docs/auth.md`), chybí OP.
   `docs/auth.md` s „centrálním Shipard ID" explicitně počítá.

## 2. Co se přebírá ze starého hostingu a co ne

**Přebírá se:**

- *Hosting je sám Shipard DS s modulem* — tabulky, docStates, viewery,
  server-driven UI. Žádná zvláštní aplikace.
- *Pull-based provisioning* — starý `DSCreator.php`: server polluje
  `get-new-data-source-request?serverGID=…` s API klíčem, lokálně provede
  založení, potvrdí `confirm-new-data-source-request`. Firewall-friendly,
  hosting nikam nepotřebuje SSH, výpadek agenta nic nerozbije.
- *Server ví „kam jít"* přes `/etc/shipard/server.json` (staré `useHosting`,
  `hostingDomain`, `hostingApiKey`, `serverGID` → nová sekce `hosting`, §5.1).

**Nepřebírá se:**

- Spojování účtů přes e-mail (starý `dsUsers` + e-mail jako klíč) → nahrazeno
  stabilním `(issuer, sub)` z OIDC.
- Push statistik vlastním protokolem (`HostingUserSummaryUpload`,
  `DSHostingInfoReceiver`) → jednodušší agregát v rámci `hosting-sync`.
- Vše ze sekce „mimo scope" výše.

## 3. Architektura — komponenty

```
                       ┌──────────────────────────────────────────┐
                       │  HOSTING DS  (modul hosting.core)        │
                       │                                          │
   prohlížeč ─────────►│  Portál (frontend hosting DS)            │
                       │  OIDC OP   /_hosting/oidc/*  (D2)        │
                       │  Portál API /_hosting/portal/* (D10)     │
                       │  Server API /_hosting/server/* (D3, D7)  │
                       │  Mail API  /_hosting/mail/lookup|report  │
                       │  AI gateway /_hosting/ai-gw/v1/messages  │
                       └───▲──────────▲──────────▲────────────────┘
                           │          │          │
        pull (cron)        │          │          │        pull (cron)
  ┌────────────────────────┴──┐   ┌───┴──────────┴───────────────┐
  │ DS SERVER                 │   │ MAIL-ROUTER stroj            │
  │ shpd-server hosting-sync  │   │ lookup-sync → lookup.json    │
  │  · založení DS            │   │  (mtime-watch reload beze    │
  │  · rekonciliace, stats    │   │   změny mail_routeru)        │
  │  · mail token → hosting   │   └──────────────────────────────┘
  └───────────────────────────┘
        │ per-DS
        ▼
  DS: auth.providers → OP hostingu (RP strana existuje)
      core_ai_backends → base_url = AI gateway (D5/D6)
```

Všechny integrační směry jsou **pull od klienta k hostingu** — hosting nikdy
aktivně nevolá DS servery ani mail-router. Jediná výjimka: AI gateway volá ven na `api.anthropic.com`
(passthrough).

### 3.1 Endpointy a jejich zařazení

Routy podle precedentu `core.mail`: controllery v `src/Api/Controller/`
(příp. dispatch do `modules/hosting/core/src/`), větve v `src/Api/Router.php`,
funkční jen když je na DS aktivní `hosting.core`. Auth režimy:

| Prefix | Auth |
|---|---|
| `/_hosting/oidc/*` (discovery, jwks, authorize, token) | exempt v `AuthMiddleware` (vzor `/_auth/oidc/*`); authorize vyžaduje session uživatele na hostingu (redirect na login portálu) |
| `/_hosting/portal/*` (my-datasources, create-meta, check-web-id, create-datasource, leave-datasource) | session uživatele hostingu; server vrací a mění **jen řádky daného uživatele** (D10) |
| `/_hosting/server/*` | `shpd_hk_` klíč serveru (vlastní prefix; prefix + SHA-256 hash na `hosting_core_servers`, validuje `HostingServerController` sám — `core_system_api_keys` jsou vázané na uživatele a `AuthContext` identitu klíče nenese) |
| `/_hosting/mail/lookup`, `/_hosting/mail/report` | `shpd_hk_` klíč routeru (stejné schéma jako klíče serverů; prefix + SHA-256 hash na `hosting_core_mail_routers`, sdílená validace `HostingApiKeyAuthenticator`) |
| `/_hosting/ai-gw/*` | gateway token (vlastní tabulka, ne `core_system_api_keys` — jiná audience) |

## 4. Datový model (náčrt — tableId přidělí `next-table-id` v PRD)

Skupina `modules/hosting/core/`, tabulky `hosting_core_*`. DocStates dle
konvence (výjimky: append-only log `ai_usage` a snapshot `ds_stats` je
nemají) a **všechny s `"adminOnly": true`** (D9) —
generické CRUD/viewer/form cesty jsou pro ne-adminy uzavřené, portál jde
výhradně přes `/_hosting/portal/*`.

| Tabulka | Obsah |
|---|---|
| `hosting_core_servers` | DS servery: název, FQDN, stav, příznaky „smí zakládat DS", hash API klíče serveru, last_seen, verze (shpd, OS) z rekonciliace |
| `hosting_core_data_sources` | Evidence DS: ds_id (`xxxx-xxxx-…`), název, web-id slug, server (FK), doména/URL aplikace, install modul, lifecycle stav (požadavek → zakládá se → aktivní → …), mail token (`encrypted_text`, D4), časy; `users_synced_at` = poslední přijatý snímek identit (§5.2 krok 4). Adresní klíče `ds_id` a `web_id` drží registr (§5.3c, #191 D29) |
| `hosting_core_address_keys` | Registr adresních klíčů — každý obsazený klíč (`ds_id`, `web_id`, rezervovaná jména, klíče starých zdrojů dat) s druhem a vlastníkem, unikátní index; jediný zápis služba registru (§5.3c, #191 D29) |
| `hosting_core_ds_users` | Vazba uživatel (FK `core_system_users` hostingu) ↔ DS + role (admin/člen). Zdroj pro portálový seznam „moje DS". **Zrcadlo identit hostingu ve zdroji dat** (#44 D12): `systemManaged`, jediný zápis služba `DsUserMirror`, ruční úprava není (§6.3). `leave_requested_at` + `leave_error` = požadavek na odpojení z portálu a jeho odmítnutí (D14) |
| `hosting_core_mail_routers` | Mail-routery: název, obsluhované domény, hash API klíče, last_seen; snímek posledního reportu `last_report` + `last_report_at` (§5.3a) |
| `hosting_core_mail_router_days` | Denní počty příjmu router × DS × den (UTC): přijato, doručeno, dead letter. Bez docStates, 90 dní, bez osobních údajů (§5.3a) |
| `hosting_core_mail_router_refusals` | Denní počty odmítnutí router × den × verdikt × důvod, bez DS (§5.3a, #208 D11) |
| `hosting_core_ds_stats` | Push agregáty per DS (D7): `alerts_count` + `mail_count` (NULL = modul na DS neaktivní), `collected_at`. Snapshot — jeden řádek per DS (unique `data_source`, upsert, bez historie). Malé, bez osobních dat |
| `hosting_core_ai_tokens` | Gateway tokeny: DS (FK), hash tokenu, aktivní, expirace |
| `hosting_core_ai_usage` | Metering: DS, model, input/output tokeny, timestamp, (rezerva: cache-read tokeny). Schéma připravené na limity v2 |

Poznámky:

- Privátní RS256 klíč OP žije v `secrets/` hosting DS (vedle `secrets.key`),
  ne v DB. Rotace klíčů = v2 (JWKS umí víc klíčů od začátku).
- OIDC OP autorizační kódy / consent transakce: malá tabulka
  `hosting_core_oidc_codes` (obdoba `core_system_auth_transactions` na RP
  straně) — single-use, krátké TTL, oportunistický úklid.
- `hosting_core_data_sources.lifecycle` řídí provisioning frontu (stav
  „požadavek" = ekvivalent starého docState 1100 + `inProgress`).

## 5. Kontrakty

### 5.1 Klientská konfigurace DS serveru

`/etc/shipard/server.json`, volitelná sekce (implementace:
`ServerConfig::getHosting()` → readonly `HostingConfig`):

```jsonc
"hosting": {
    "url": "https://portal.example.com",   // base URL hosting DS (https; http jen localhost dev)
    "serverId": 3,                          // ndx řádku hosting_core_servers (informativní/log)
    "apiKey": "shpd_hk_…"                   // klíč serveru z `shpd-ds hosting-server-key --generate`
}
```

Bez sekce se nic nemění — hosting je plně opt-in. Klíče serverů mají
vlastní prefix `shpd_hk_` (na hostingu jen prefix + SHA-256 hash);
postup připojení serveru: `docs/cli.md` → Workflow scénář 8.

### 5.2 `shpd-server hosting-sync` (D3)

Jeden běh (cron slot `two-minutes`; `--dry-run` = náhled fronty přes
`queue?peek=1` — nepřeklápí stavy a neposílá client_secret — a plán
vazeb z kroku 4, nic se nezapíše):

1. **Rekonciliace** — `POST /_hosting/server/reconcile`, body
   `{version, dataSources: [{ds_id, name, modules}]}`. Hosting
   aktualizuje `last_seen` + `last_version`, rozdíly evidence ↔ realita
   jen loguje (F2).
2. **Provisioning** — `GET /_hosting/server/queue?capabilities=conversion`
   → požadavky serveru
   (`lifecycle` request/creating; servírování = překlopení na `creating`
   + `claimed_at`; `can_provision = false` → prázdná fronta). Parametr
   `capabilities` (seznam oddělený čárkou) říká, co agent umí — dnes jen
   `conversion` (#191 D37, níže **Požadavek s převodem**). Payload
   per item: `{request_id, ds_id, name, install_module, web_id,
   language, country, host, owner: {email, name, sub},
   oidc: {issuer, client_id, client_secret, label}}` — `language`
   a `country` = vrstva A z admin formuláře (ds-setup D1/D7; chybějící
   hodnota = chyba požadavku, agent nedoplňuje default; požadavek může
   vzniknout i self-service z portálu — sekce 6.1, payload beze změny),
   `sub` =
   (string) id vlastníka (přesně co OP dává do id_tokenu), issuer ze
   settingu (D12), secret dešifrovaný (jediné místo, kde opouští
   hosting — https, jednorázově). Pro každý požadavek (chyba jednoho
   nezastaví další): `ds-create --ds-id --language --country --trial`
   (nový zdroj dat z hostingu je **zkušební** — #56 D11,
   [ds-mode.md](ds-mode.md); existující adresář = skip, jeho režim se
   nemění) → `ds-upgrade` → `domain-add` → `clientSecret`
   do `secrets/oidc-shipard-id.client-secret` (`SecretsFileWriter`, #126 D1)
   a merge položky `{id: "shipard-id", label, issuer, clientId,
   autoLinkEmail: false}` **bez tajemství** do `auth.providers` (atomicky,
   0600, vlastník podle adresáře `config/` — ruční běh pod rootem zdroj dat
   nezavře; selhání zápisu tajemství nebo nastavení vlastníka = krok
   `failed` a `main.json` zůstává; U2 — identita se předpropojuje) →
   `user-create --admin --if-not-exists
   --identity-provider shipard-id --identity-issuer … --identity-subject
   {sub}` → `POST /_hosting/server/confirm` `{request_id, ds_id,
   status: "ok"|"failed", error?}`. Confirm `ok` → `lifecycle = active`
   + vazba vlastníka v `hosting_core_ds_users` (role `admin`, U1 —
   `DsUserMirror::ensureOwnerLink()`; identitu vlastníka agent právě
   předpropojil, takže vazba odpovídá i prvnímu snímku);
   `failed` → `lifecycle = failed` + `provision_error`, retry = admin
   přepne zpět na `request`. Za user-create následují: krok f.
   `mail-router-setup --json` (D4, jen s aktivním `core.mail`; token →
   confirm `mail_token`) a krok g. `ai-backend-set-key` (D5, jen s `ai`
   sekcí payloadu a aktivním `core.ai`). Krok h. (token externího AI
   analyzeru, D13) zanikl (#85 D22); `analyzer_token` od staršího agenta
   hosting tiše ignoruje.

   **Požadavek s převodem** (#191 D36, D37) nese navíc sekci
   `conversion: {source, transport, settings, modules}` — kód zdroje
   převodu (`<druh>-<id ve zdroji>`), druh přenosu, jeho nastavení
   (nejvýš 10 skalárních hodnot do 200 znaků) a moduly, které se mají ve
   zdroji dat zapnout (nejvýš 5). Tvar a meze jsou na jednom místě —
   `Core\Server\ConversionRequest` (chyba nese cestu); čte ho dokument
   požadavku, fronta i agent. Sekce jde zapsat jen novému řádku
   `lifecycle = request` a po uložení se nemění
   (`HostingDataSourceDocument`: `conversion_invalid`,
   `conversion_requires_request`, `conversion_immutable`).
   - **Fronta** vydá požadavek se sekcí jen agentovi, který poslal
     `capabilities=conversion`. Agentovi bez ní ho nevydá a rovnou ho
     uzavře jako `failed` s `provision_error` „Server agent does not
     support conversion requests — upgrade Shipard on the server and
     switch the request back to request.“ — starší agent by jinak založil
     běžný zdroj dat s výchozími daty a zapnutým cronem. `peek=1` nic
     nezapisuje, požadavek jen vynechá; položka náhledu sekci nese.
     Uložená sekce, kterou `ConversionRequest` nepřečte, = `failed`.
   - **Agent** s platnou sekcí (neplatná = `failed`, žádný proces):
     `ds-create` dostane místo `--trial` volby `--conversion --no-cron`;
     krok **a2** `shpd-ds ds-mode conversion --yes` běží vždy
     (idempotentní — pokryje
     adresář, který už existoval z nedokončeného pokusu); po `ds-upgrade`
     krok **b2** `shpd-ds ds-module enable <modul>` pro každý modul sekce
     (už zapnutý = v pořádku) a krok **b3** `shpd-ds raw-source set
     <source> --transport=<transport> --setting=<klíč>=<hodnota>…`
     (opakování se stejnými hodnotami projde). Pak pokračují běžné kroky
     (`domain-add`, OIDC, `user-create`, pošta, AI). Modul nepovolený
     politikou modulů serveru (`docs/modules.md` 10.10) = `failed` se
     zprávou `ds-module enable` — po `module-policy allow` správce přepne
     požadavek zpět na `request` a agent pokus dokončí nad existujícím
     adresářem. Požadavek bez sekce jde beze změny.
   - Zdroj dat tak vznikne **v režimu převodu, bez výchozích dat, bez
     periodických úloh a bez odchozí pošty** (`docs/mail/outbound.md`
     § Pojistka zdroje dat) a správce v něm najde stránku Převod dat se
     spárovaným zdrojem. Kdo požadavek se sekcí zakládá, je §5.3d.
3. **Stats push** (D7) — jen když reconcile response nese
   `stats_wanted: true` (hosting ho vrací, když je nejstarší snapshot
   jeho aktivních DS starší než ~10 min nebo žádný nemá; kadenci tedy
   řídí hosting, agent je stateless) nebo běh dostal `--stats`. Pro
   každý lokální DS z inventury `shpd-ds hosting-stats --json` →
   `{"alerts": N|null, "mail": N|null}` (COUNTy se sémantikou feed
   karet, NULL = modul neaktivní; selhání jednoho DS = skip + log).
   Nasbírané jedním `POST /_hosting/server/stats`
   `{stats: [{ds_id, alerts, mail}]}` → upsert do
   `hosting_core_ds_stats` (`collected_at = now`; cizí/neznámé ds_id
   skip + warning), response `{ok, accepted}`. Prázdný sběr se
   neposílá. Bez osobních dat — jen čísla.
4. **Snímky identit a odpojení** (#44 D12–D14) — vazby portálu jsou
   zrcadlo identit hostingu ve zdrojích dat. Krok běží jen proti
   hostingu, jehož reconcile response nese klíč `users_wanted` (starší
   hosting a hosting před `ds-upgrade` ho neposílá — krok se vynechá).
   - **Odpojení z portálu** (D14): reconcile response nese
     `leave: [{ds_id, issuer, sub}]` — požadavky uživatelů portálu na
     zdroje dat tohoto serveru. Agent pro každý lokální zdroj dat pustí
     `shpd-ds user-identity-unlink --issuer=… --subject=… --via=portal
     --yes --json` a čte výsledek `{status: "ok"|"notLinked"|"refused",
     reason?}`. Požadavek s neplatným tvarem a zdroj dat, který na
     serveru není, přeskočí (log); příkaz bez čitelného výsledku se
     nehlásí a zkusí se v dalším běhu. **Cestou `portal` zdroj dat
     odpojí jen účet hostingu** (D16): issuer z požadavku musí být
     přesně issuer provideru `shipard-id`
     (`AuthPolicy::HOSTING_PROVIDER_ID`) z jeho politiky `auth`. Jiný
     issuer i zdroj dat bez tohoto provideru = `refused` s důvodem
     `notHostingAccount`, nic se neodpojí — hosting tak ve zdroji dat
     nedosáhne na účet jiného poskytovatele (Entra, GitHub). Kontrola
     běží ve zdroji dat před hledáním identity; agent dál hlídá jen
     tvar hodnot.
   - **Snímek**: `shpd-ds hosting-identities --json` →
     `{"issuer": <issuer provideru zdroje dat>|null, "users": [{"sub",
     "role": "admin"|"member"}]}` — aktivní ne-systémoví uživatelé
     s identitou tohoto issueru, nic dalšího (žádné jméno ani e-mail).
     Sbírá se ze zdrojů dat se **značkou změny**
     (`tmp/hosting-identities.changed`, zakládá `UserIdentities` při
     připojení a odpojení účtu — `HostingIdentitiesMarker`) a ze všech,
     když reconcile vrátí `users_wanted: true` (některý aktivní zdroj dat
     serveru nemá snímek mladší ~10 min — tak se propíše i změna role)
     nebo běh dostal `--users`. Selhaný sběr = zdroj dat se neposílá
     (prázdný snímek by vazby smazal).
   - **Odeslání**: `POST /_hosting/server/ds-users` po dávkách 50
     `{dataSources: [{ds_id, issuer, users}], leaveResults?: [{ds_id,
     sub, status, reason?}], dryRun?}`; výsledky odpojení jdou s první
     dávkou, i když není co zrcadlit. Response `{ok, mirror, dryRun,
     accepted, added, updated, removed, left, refused, plan?}`. Značka
     se maže až po úspěšném odeslání a jen když se mezitím nezměnila.
   - **Hosting** (`DsUserMirror::apply()`): vazby zdroje dat **nahradí**
     snímkem — přidá, změní roli, smaže; požadavek na odpojení
     a odmítnutí na vazbě nechává. Snímek s jiným issuerem, než je
     `hosting.oidc.issuer`, vazby nemění (zdroj dat se přihlašuje jinde),
     `issuer: null` smaže všechny; `sub` musí být id existujícího
     ne-systémového uživatele hostingu; cizí a neznámé `ds_id`
     a neaktivní zdroj dat = skip + warning. `leaveResults` platí jen
     pro vazbu s čekajícím požadavkem: `ok` a `notLinked` ji smažou,
     `refused` požadavek vynuluje a zapíše `leave_error` (`lastAdmin`,
     jinak `refused` — i pro `notHostingAccount`, karta ukáže obecnou
     větu).
   - **Přepínač** `hosting.dsUsers.mirror` (Nastavení → Hosting,
     výchozí vypnuto): bez něj hosting každý snímek zpracuje jako
     `dryRun` — vrátí `mirror: false` a `plan: [{ds_id, user, change:
     "add"|"role"|"remove"}]`, nic nezapíše a `users_wanted` je vždy
     `false`. Výsledky odpojení se zpracují i při vypnutém přepínači.

### 5.3 Mail lookup (D4) — hotovo (Fáze 3)

`GET /_hosting/mail/lookup` (klíč routeru `shpd_hk_`, CLI
`hosting-router-key`) → **přesně** formát `lookup.json` (žádný success
envelope): `hosts` = domény z řádku routeru, `data_sources` = aktivní DS
(`lifecycle = active`, živý docState) s vyplněným `mail_token`
(dešifrovaný do `api_token`; ds_id i web-id slug → `api_url` z `url_app`).
ETag = sha256 kanonizovaného obsahu, `If-None-Match` shoda → 304 bez body.

**Druh cíle doručení (#208 D26).** Záznam v `data_sources` smí nést
`target`: `"shpd"` (Nový Shipard, `POST <api_url>/api/v1/_mail/incoming`,
`docs/mail/api-contract.md`) nebo `"legacy"` (starý Shipard, surové `.eml`
na `POST <api_url>/papi/mailRouter`, kontrakt v repu `shipard-old`
`modules/wkf/core/docs/mail-router.md`). Chybějící pole = `"shpd"`, takže
dosavadní lookupy platí beze změny. `api_url` je u `legacy` adresa zdroje
dat starého systému a `api_token` jeho poštovní klíč. Jiná hodnota `target`
je chyba celého lookupu (router ho nenačte a jede na posledním platném).
Záznamy `legacy` dodává doplněk `hosting.legacy` jako zdroj záznamů
lookupu (§5.3c, #191 D28, D30) a posílají se všem routerům (#191 D24).

Token mintuje agent v kroku f. provisioningu (`mail-router-setup --json`,
jen s aktivním `core.mail`; retry po pádu rotuje s `--force`) a hlásí ho
v confirm body (`mail_token`) — hosting ho ukládá šifrovaně
(`HostingDataSourceDocument`) a přepisuje nepodmíněně. Ruční backfill
existujícího DS: admin form (opt-in sensitive pole, viz
`docs/operations/mail-router.md`).

Na mail-router stroji oneshot **`lookup-sync`** (repo `mail_router`,
systemd timer à 2 min): validace před zápisem → atomický zápis (temp +
rename) → existující mtime-watch reload. Hosting down ⇒ jede se na stale
lookup, pošta se neztrácí.

### 5.3a Report mail-routeru (#208 D9–D14) — hotovo

Router hostingu hlásí svůj stav a denní počty příjmu. Hosting z nich
hlídá provoz upozorněními a ukazuje je adminovi. Směr zůstává **push od
klienta**, hosting router nikdy nevolá. Tasky:
`tasks/hosting-mail-router-report.md` (hosting, hotovo 2026-12-11) a v repu
`mail-router` `tasks/hosting-report.md` (klient, hotovo 2026-12-11, verze
routeru 0.3.0).

Kód hostingu: `modules/hosting/core/src/MailRouter/` — `RouterReport`
(validace a normalizace payloadu, nálezy s cestou), `RouterReportStore`
(jediný zápis), `RouterSnapshot` (jediné čtení `last_report`),
`RouterIntakeReader` (počty pro viewery); endpoint
`HostingMailController::report()`, upozornění `src/Alerts/Router*Check`.

**Kdo a kdy.** Oneshot `shipard-mail-router-report` s timerem à 5 min
posílá report klíčem routeru `shpd_hk_`. Je to tentýž klíč jako pro
lookup a ověřuje ho `HostingApiKeyAuthenticator` nad
`hosting_core_mail_routers`.

```
POST /_hosting/mail/report
Authorization: Bearer shpd_hk_…
Content-Type: application/json
```

```jsonc
{
    "format": "shpd.mailRouter.report.v1",
    "generatedAt": "2026-12-11T12:00:03Z",      // čas routeru, jen informativně
    "router": {
        "version": "0.3.0",                       // mail_router.__version__
        "revision": "5efde15",                    // commit instalace, null = neznámý
        "schemaVersion": 3                         // user_version databází routeru
    },
    // stav jednotek podle `systemctl is-active`; seznam je otevřený — hosting
    // hlídá každé jméno, nové služby přidává router bez změny hostingu (#208 D20)
    "services": {
        "policy": "active", "receiver": "active", "worker": "active",
        "lookup-sync.timer": "active", "prune.timer": "active"
    },
    "queue": {
        "pending": 0, "inFlight": 0, "inFlightStale": 0, "deadLetter": 0,
        "oldestPendingAge": null                   // sekundy, null = nic nečeká
    },
    "lookup": {
        "valid": true, "hosts": 1, "dataSources": 4,
        "syncConfigured": true,
        "lastSyncOkAt": "2026-12-11T11:58:40Z",   // poslední 200 nebo 304, null = nikdy
        "changedAt": "2026-12-10T08:12:00Z"       // mtime lookup.json
    },
    // dny UTC včetně dneška; hosting v tomto okně řádky routeru nahrazuje celé
    "window": { "from": "2026-12-05", "to": "2026-12-11" },
    "dataSources": [
        { "day": "2026-12-11", "key": "abcd-efgh-ijkl-mnop",
          "accepted": 12, "delivered": 12, "deadLetter": 0 }
    ],
    "refusals": [
        { "day": "2026-12-11", "verdict": "reject", "reason": "unknown_domain", "count": 31 }
    ]
}
```

Význam a pravidla:

- **Klíč DS** (`key`) je klíč z `lookup.json`, tedy `ds_id` nebo web-id
  (lookup nese oba). Hosting ho překládá na řádek
  `hosting_core_data_sources` přes **registr adresních klíčů** (§5.3c,
  #191 D29): klíč vlastníka `dataSources` → řádek DS; řádek v koši klíče
  nedrží, takže jeho klíč je pro report neznámý (do 2026-12-13 se
  překládal bez ohledu na stav). Klíč jiného vlastníka (starý zdroj dat)
  je známý, ale do denních počtů DS nejde. Dva klíče téhož DS v jednom
  dni se sečtou. Neznámý klíč hosting přeskočí a vrátí jejich počet.
- **Počty po DS**: `accepted` = příjemci, které policy přijala (verdikt
  `ok`, podle času verdiktu). `delivered` a `deadLetter` = zprávy přijaté
  ten den podle jejich **současného** stavu. Dead letter, který se později
  doručí, se proto přesune do `delivered`. Řádek s nulami se nemusí
  posílat.
- **Odmítnutí** (D11) jsou jen počty po dnech, verdiktu (`reject`,
  `defer`) a důvodu (`unknown_domain`, `malformed`, `unknown_data_source`,
  `empty_recipient`, `error`). Jdou mimo DS, protože u
  `unknown_data_source` je klíč cizí řetězec z adresy. Neznámý důvod
  hosting uloží, jak přišel (nejvýš 40 znaků).
- **Žádné osobní údaje**: report nenese adresy, Message-ID, předměty ani
  klíč cizího DS.
- **Okno** má nejvýš 14 dní, `from` ≤ `to` a všechny dny v řádcích leží
  v něm. Router posílá 7 dní.

**Co hosting udělá** (jedna transakce):

1. Ověří klíč (401) a payload. Neznámý `format` → 422
   `REPORT_FORMAT_UNSUPPORTED`. Neplatný payload → 422 `VALIDATION_ERROR`
   s cestami nálezů v `details`. Tělo nad 256 KB → 413
   `PAYLOAD_TOO_LARGE` (rozhoduje větší z `Content-Length` a skutečné
   délky těla). Při chybě se z reportu nezapíše nic, ani
   `last_report_at`. `last_seen` routeru zapíše už ověření klíče (sdílený
   `HostingApiKeyAuthenticator`), takže říká „router se ozval“, ne „report
   prošel“.
2. Na řádek routeru zapíše `last_report_at` = **čas hostingu** (ne
   `generatedAt`, kvůli rozjetým hodinám) a `last_report` = `generatedAt`,
   `router`, `services`, `queue` a `lookup` z reportu.
3. Smaže řádky routeru v `hosting_core_mail_router_days`
   a `hosting_core_mail_router_refusals` pro dny okna a vloží nové.
   Opakovaný report je tak idempotentní a den, který z reportu zmizel, má
   nuly.
4. Smaže řádky routeru starší než 90 dní (D10).

Odpověď je v běžné obálce API (`Response::success`, na rozdíl od lookupu):
`{"success": true, "data": {"ok": true, "accepted": {"dataSources": N,
"refusals": N}, "unknownKeys": N}}`. Klient čte `data`.

**Upozornění hostingu** (D12, `alertChecks` modulu `hosting.core`,
interval 5 min, jen živé routery; bez `navSection` — viewer routerů je
v Nastavení, ne v hlavní navigaci, nálezy jsou na dashboardu v sekci
upozornění; akce nálezu otevře detail routeru na tabu Stav):

| Id | Nález | Závažnost |
|---|---|---|
| `hosting.core.router_silent` | `last_report_at` je starší než 15 min. Bez reportu se počítá od založení řádku. | error |
| `hosting.core.router_dead_letter` | `queue.deadLetter` > 0 | error |
| `hosting.core.router_queue_stuck` | `queue.oldestPendingAge` > 30 min | warning |
| `hosting.core.router_service_down` | služba ze `services` není `active` (nález na službu) | error |
| `hosting.core.router_lookup_stale` | `lookup.syncConfigured` a `lookup.lastSyncOkAt` je starší než 1 h nebo chybí | warning |

Poslední čtyři hodnotí snímek z posledního reportu. To, že je snímek
starý, hlásí `router_silent`. Snímek čte jen jedna třída (hodnotový
objekt nad `last_report`), nikdy přímo pole JSON.

Systém upozornění zná závažnosti `info`, `warning` a `error`; „danger“
z původního návrhu je `error`.

**Kde je to vidět** (D13, jen admin hostingu): řádek routeru nese štítek
stáří reportu (zelený do 15 min, jinak oranžový), detail routeru má taby
**Stav** (stav z posledního reportu: report, router, fronta, lookup,
služby) a **Příjem** (příjem za 7 dní po DS a odmítnutí) a detail DS tab
**Pošta** (počty za 7 dní ze všech routerů). Vlastník DS na portálu zatím
nevidí nic. Dny jsou dny UTC.

**Záloha** (D14): e-mailová upozornění routeru zůstávají. Platí pro
případ, kdy nejde report nebo hosting.

### 5.3b AI analyzer lookup — zrušeno (#85 D22)

Endpoint `GET /_hosting/ai-analyzer/lookup`, CLI `hosting-analyzer-key`,
tabulka `hosting_core_ai_analyzers` a sloupec `analyzer_token` zanikly
spolu s externím analyzerem (D13 zrušeno, `tasks/ai-analyzer-removal.md`).
Analýzu pošty dělá runner v procesu na DS serveru; přes hosting jde jen
volání modelu AI gateway (§5.5). Osiřelá tabulka a sloupec v databázích
hostingů zůstávají, `ds-upgrade` je nemaže — servisní výmaz je položka
roadmapy M5. Potvrzení provisioningu od staršího agenta s polem
`analyzer_token` hosting přijme a pole ignoruje.

### 5.3c Staré zdroje dat a registr adresních klíčů (#191 D22–D31) — hotovo (2026-12-13)

Hosting eviduje i zdroje dat, které běží ve starém systému (dnes starý
Shipard), aby jejich poštu mohl doručovat mail-router (§5.3,
`target: "legacy"`). Evidence je **samostatný doplněk `hosting.legacy`**
(D28): vlastní tabulka, vlastní dokument, vlastní příkazy. Jádro hostingu
o ní neví. Tabulka DS, OIDC, provisioning, rekonciliace, statistiky, AI
a portál se jí nedotýkají. Doplněk se zapíná jen na hostingovém zdroji dat
(`shpd-server module-policy allow hosting.legacy <ds>`, pak `shpd-ds
ds-module enable hosting.legacy`) a po dokončení převodů se
vypne. Jádro dodává dvě obecná místa: **registr adresních klíčů** (D29)
a **zdroje záznamů lookupu** (D30). Task:
`tasks/hosting-legacy-data-sources.md` (hotovo 2026-12-13; odchylky od
návrhu na konci kapitoly). Druhá strana v repu `shipard-old`
(`modules/wkf/core/tasks/02-mail-router-key-hashes.md`) zatím není —
hashe se na servery starého Shipardu zapisují ručně a potvrzení se skládá
ručně podle formátu níže. Kód: `modules/hosting/core/src/AddressKeys/`,
`modules/hosting/core/src/MailRouter/MailLookupSource(s).php`,
`modules/hosting/legacy/` (`README.md` tam je mapa tříd).

#### Registr adresních klíčů (D29, `hosting.core`)

Tabulka `hosting_core_address_keys` drží každý obsazený adresní klíč:
řetězec, podle kterého se hledá zdroj dat v adrese pošty a v subdoméně.

- `key` — normalizovaný klíč (malá písmena, `[a-z0-9-]`, nejvýš 60
  znaků), **unikátní index**, porovnání binární (`ascii_bin`).
- `kind` — `dsId`, `webId`, `sourceId`, `alias`, `reserved`.
- `owner` — id vlastníka z registru vlastníků (níže), `owner_id` — id
  řádku vlastníka (u `reserved` 0).
- `created`.

**Jediný zápis** je služba registru (`claim` / `release` / `replace`
klíčů jednoho řádku vlastníka). Volá ji dokument vlastníka v transakci
uložení. Validace dokumentu ohlásí obsazený klíč hezkou chybou na poli
(`DUPLICATE`), unikátní index je poslední autorita. Kontrolu volného
klíče (formulář, portálové `check-web-id`, import) a generátor `ds_id`
dělá jen registr.

- **Uvolnění:** přesun řádku vlastníka do koše klíče uvolní. Obnova
  z koše je znovu získává; obsazený klíč = obnova skončí chybou, žádný
  tichý úspěch. Archiv klíče drží.
- **Tabulka DS** registruje `ds_id` a `web_id` (vlastník `dataSources`).
  Unikátnost `web_id` drží registr: index `unq_web_id` v tabulce DS
  přestane být unikátní, jinak by koš klíč neuvolnil. `unq_ds_id`
  zůstává.
- **Rezervovaná jména** jsou řádky registru s `kind = reserved`
  (vlastník `reserved`): dnešní `RESERVED_WEB_IDS` a navíc `hq` a `old`
  (#191 D9, D14). Zakládá je provisioner modulu, doplněk smí přidat svá.
- **Pravidla tvaru** zůstávají v kódu u registru: formát `web_id`
  (`WEB_ID_PATTERN`) a `web_id` nesmí být jen z číslic
  (`AddressKeyShape::checkWebId()` — pravidla pro každého). Předpony
  `new-` a `old-` jsou rezervované **jen pro samoobsluhu portálu**
  (`AddressKeyShape::checkSelfServiceWebId()`, `check-web-id`
  a `create-datasource`, důvod `reserved`): správce hostingu jimi
  v administraci zakládá adresy převodu — převodní zdroj dat
  `new-<web id>` a po přepnutí starý `old-<web id>` (#191 D9, D18,
  `tasks/conversion-outbound-safety.md` U7). Dokument tabulky zdrojů dat
  (formulář administrace, import, hosting-sync) je proto pustí. Pravidla
  platí jen pro nový klíč nebo při změně. Historické hodnoty projdou jako
  dnes.
- **Vlastníci** se deklarují polem `hostingAddressKeyOwners` v
  `module.jsonc` (`{id, class}` → cfgItem
  `hosting.core.addressKeyOwners`, `docs/modules.md` kap. 5). Třída
  vlastníka (`AddressKeyOwner`) vrací klíče, které mají být obsazené
  (pro kontrolu a obnovu). `hosting.core` registruje `dataSources`
  a `reserved`, doplněk `legacyDataSources`. Pravidla deklarací hlídá
  `AddressKeyOwnerRules` nad stromem modulů.
- **Kontrola:** registr je odvozený z tabulek vlastníků, proto
  `shpd-ds hosting-address-keys check [--json]` (exit 1 při rozdílu)
  a `rebuild [--dry-run]` (doplní chybějící, smaže osiřelé; kolize
  dvou vlastníků jen vypíše a nic nezapíše).
- Hostnames v doméně (budoucí nástroje DNS) jsou možný další druh, teď
  ne.

#### Zdroje záznamů lookupu (D30, `hosting.core`)

`lookup()` skládá záznamy vlastních DS jako dnes (beze změny, ETag
dnešních lookupů se nemění) a přidá záznamy zdrojů z pole
`hostingMailLookupSources` v `module.jsonc` (`{id, class}` → cfgItem
`hosting.core.mailLookupSources`, registr `MailLookupSources::fromConfig()`).
Zdroj (`MailLookupSource::entries(DataSourceConnection, DsSecretCipher,
?ConfigRuntime)`) vrací mapu klíč → záznam (`api_url`, `api_token`,
`target`); konfiguraci dostává kvůli vlastním číselníkům. Pravidla:

- Kolize s klíčem vlastního DS nebo jiného zdroje by znamenala rozbitý
  registr: záznam zdroje se vynechá, zaloguje a vlastní DS mají přednost.
- **Výjimka zdroje = chyba celého lookupu** (503). Router jede dál na
  posledním platném lookupu. Lookup bez záznamů zdroje by router vzal
  vážně a poštu jeho zdrojů dat odmítl jako neznámou.
- Report routeru (§5.3a) překládá klíče přes registr. Klíč vlastníka
  `dataSources` → řádek denních počtů jako dnes. Klíč jiného vlastníka se
  nepočítá jako neznámý (`unknownKeys`) a zatím se nikam nezapisuje.
  Počty po starých zdrojích dat jsou věc doplňku a přijdou později.

#### Doplněk `hosting.legacy` (D28, D22, D23, D25, D27, D31)

Tabulka `hosting_legacy_data_sources`, stavy `core.system.docStatesArchive`.
**Živý je jen stav V pořádku.** Koncept je výsledek importu, který se
teprve čistí; není v lookupu a jde upravit i smazat.

- `system` — klíč cfgItem doplňku `hosting.legacy.systems`. Položka
  nese `name` a `mail` (`legacy`, nebo chybí = systém bez pošty). Klíče
  jsou totožné s id konektorů převodníku (#191 D16).

  ```jsonc
  "oldShipard": {"name": "Old Shipard", "name:cs": "Starý Shipard", "mail": "legacy"}
  ```

- `source_id` — ID zdroje dat ve starém systému, `[A-Za-z0-9-]{1,40}`
  (tvar ID v kódu zdroje převodu, `docs/raw-layer.md` kap. 2). Unikátní
  dvojice (`system`, `source_id`). U starého Shipardu `gid`.
- `name`, `url_app` (`https://…`), `web_id` (nepovinné, pravidla
  registru), `aliases` (další klíče, oddělené čárkou; u starého
  Shipardu `dsId2` a údaje, které nesplní pravidla `web_id`).
- `source_server` — jméno zdrojového serveru, jak ho zná ssh config
  Nového Shipardu (`remote` přenosu `sshGateway`). Jen evidence,
  párování z něj sestaví až #191 D8.
- `admin_email`, `admin_name` — technický správce ve starém systému.
  V betě jen evidence (D31).
- `mail_token` (`encrypted_text`) a `mail_key_deployed_at` — poštovní
  klíč a čas potvrzení, že starý systém zná hash aktuálního klíče.
  Nový klíč čas vynuluje.

**Adresní klíče řádku** (vlastník `legacyDataSources`): `source_id`
(`sourceId`), `web_id` (`webId`), aliasy (`alias`), všechny malými
písmeny. Registr je drží od uložení řádku (i v Konceptu, aby import
odhalil kolize hned), koš je uvolní.

Vazba na nový zdroj dat přijde s #191 D8. Portál, karta starého zdroje
dat a akce Pozvat správce v betě nejsou (D31).

#### Import (D22)

`shpd-ds hosting-legacy-import <soubor> [--dry-run] [--json]`.

```jsonc
{
    "format": "shpd.hosting.dataSourcesImport.v1",
    "system": "oldShipard",                  // klíč hosting.legacy.systems
    "exportedAt": "2026-12-12T20:00:00Z",
    "dataSources": [
        {
            "sourceId": "12345678901234",
            "name": "Example s.r.o.",
            "webId": "example",               // nepovinné, null = bez web id
            "aliases": ["example-old"],       // nepovinné
            "url": "https://example.shipard.app",
            "server": "srv3",                 // nepovinné → source_server
            "admin": {"email": "admin@example.com", "name": "Jana Example"}  // nepovinné
        }
    ]
}
```

- Celý soubor se ověří dřív, než se cokoli zapíše. Jakákoli chyba (tvar,
  neznámý systém, duplicitní `sourceId`, kolize klíčů v souboru nebo
  s registrem, neplatná adresa nebo e-mail) = nic se nezapíše a výpis
  nese cestu (`dataSources.12.url`). Zápis v jedné transakci.
- `webId`, který nesplní pravidla `web_id`, se uloží mezi aliasy
  a výpis to ohlásí varováním. Aliasy se normalizují na malá písmena
  a odstraní se duplicity.
- Páruje se podle (`system`, `sourceId`). Nový řádek vznikne v Konceptu.
  Existující se aktualizuje (název, adresa, server, `web_id`, aliasy,
  správce) a stav si nechá. Řádek v koši se přeskočí a vypíše.
- Řádky systému, které v souboru nejsou, se jen vypíší.
- Soubor nenese tajemství. Nese jména a e-maily správců, proto patří jen
  do hostingu, který smí reálná data (ne do zdroje dat `free`).

#### Poštovní klíče (D23, D25)

`shpd-ds hosting-legacy-mail-keys <akce>`, jen pro systémy s `mail`:

- `generate [--system=<id>]` — řádkům ve stavu V pořádku bez klíče vyrobí
  klíč `shpd_mr_` + 64 hex znaků (`random_bytes(32)`) a uloží ho šifrovaně
  do `mail_token`. Klíč nikam nevypisuje.
- `export --output=<soubor> [--all]` — soubor hashů klíčů, které ještě
  nejsou nasazené (s `--all` všech). Jeden soubor pro všechny servery
  starého systému. Práva `0600`.
- `confirm <potvrzení>…` — nahraje potvrzení ze serverů a nastaví
  `mail_key_deployed_at` řádkům, u kterých hash sedí s aktuálním klíčem.
  Nesouhlasný hash nebo neznámé `sourceId` vypíše.
- `status [--json]` — počty po stavech a seznam řádků, jejichž poštu by
  router po přidání domény odmítl: Koncept, bez klíče, klíč nenasazený
  (D25). Exit 1, když takový řádek existuje.

Hash: `sha256:` + hex SHA-256 celého klíče (shodně se starým Shipardem,
`config/mailRouter.json`).

```jsonc
// hosting → servery starého systému
{
    "format": "shpd.hosting.mailKeyHashes.v1",
    "system": "oldShipard",
    "createdAt": "2026-12-12T20:00:00Z",
    "keys": [{"sourceId": "12345678901234", "keyHash": "sha256:<hex>"}]
}

// server starého systému → hosting
{
    "format": "shpd.hosting.mailKeyReceipt.v1",
    "system": "oldShipard",
    "server": "srv3",
    "createdAt": "2026-12-12T20:10:00Z",
    "deployed": [{"sourceId": "12345678901234", "keyHash": "sha256:<hex>", "result": "written"}],  // written | unchanged
    "notHere": 158                           // položky, jejichž zdroj dat na serveru není
}
```

#### Lookup (D24, D30)

Doplněk je zdroj záznamů lookupu `legacyDataSources`. Řádek systému
s `mail: legacy` do lookupu jde, když je ve stavu V pořádku a má
nasazený klíč. Každý jeho adresní klíč dostane záznam
`{api_url: url_app, api_token: <klíč>, target: "legacy"}`. Lookup se
posílá všem routerům (router je jeden a `target` umí). Nedešifrovatelný
klíč jednoho řádku = řádek se vynechá a zaloguje, ne výjimka zdroje.

#### Odchylky od návrhu (implementace 2026-12-13)

- **Report routeru** (§5.3a): klíče DS v koši jsou nově **neznámé** —
  registr je uvolní. Do té doby `resolveKeys()` hledal v tabulce DS bez
  ohledu na stav.
- **Portálové `check-web-id`**: důvod `reserved` dává i registr (jméno
  rezervované doplňkem), `taken` každá jiná kolize; tvar dál bez databáze
  (`AddressKeyShape::checkWebId()`). Nápověda formuláře říká i „ani být
  jen z číslic“.
- **Přechody stavů přes dokument**: `hosting_core_data_sources`
  i `hosting_legacy_data_sources` mají `stateTransitionsRunDocumentHooks:
  true` — koš a obnova z koše jdou přes `validate()` + `afterPersist()`,
  jinak by registr přechod neviděl. `HostingDataSourceDocument::beforeSave()`
  proto volá `trackStateChange()`.
- **`unq_web_id`** uvolňuje `ds-upgrade` obecnou operací `relax_index`
  (definice `index`, v databázi unikátní index téhož jména →
  `ALTER TABLE … DROP INDEX, ADD INDEX`; `docs/table-definitions.md` §7,
  §10). Opačný směr `ds-upgrade` nedělá.
- **Zdroj lookupu dostává `ConfigRuntime`** (třetí parametr `entries()`)
  — doplněk čte cfgItem `hosting.legacy.systems`.
- **Registr a klíče z číslic**: `gid` starého Shipardu je jako klíč pole
  PHP `int`; registr ho před zápisem vrací na řetězec
  (`AddressKeyRegistry::replace()`).
- **Import**: `webId`, který už párovaný řádek drží v `web_id`, zůstává
  `web_id` i když dnešní pravidla nesplní (jako historická hodnota ve
  validaci dokumentu); `source_id` existujícího řádku se nepřepisuje —
  páruje se bez ohledu na velikost písmen jako unikátní index. Nový řádek
  vzniká v Konceptu, aliasy shodné se `source_id` / `web_id` se vynechají.
- **Poštovní klíče**: `export` je vždy za jeden systém — při více
  systémech s poštou je `--system` povinný; `createdAt` v UTC. `confirm`
  rozlišuje `confirmed` / `alreadyConfirmed` / `mismatched` / `unknown`
  (řádek v koši je pro potvrzení neznámý) a opisuje `notHere`;
  potvrzení klíč nemění. `status` počítá jen řádky systémů s poštou mimo
  archiv a koš; archiv není blokující.
- **Hodnota klíče** nejde do výpisu žádného příkazu, do detailu ani do
  seznamu (viewer vybírá sloupce výslovně, `mail_token` jen jako
  `IS NOT NULL`).
- **Nezměněné tajemství se nešifruje znovu**: přechod stavu přes dokument
  nese celý uložený řádek včetně šifrovaných sloupců; `mail_token`
  (a u tabulky DS i `oidc_client_secret`) shodný s uloženou hodnotou
  zůstává, jak je — bez druhého šifrování a bez vynulování
  `mail_key_deployed_at`. Našlo to ověření na vývojovém hostingu: každý
  přechod stavu přidal vrstvu šifrování a klíč byl „nenasazený“.

#### Ověření na vývojovém serveru (2026-12-13)

Kroky 1–8 z `tasks/hosting-legacy-data-sources.md` prošly na hostingu
`gn5c-m…` (třída `free`) se smyšleným importním souborem a s testovacím
zdrojem dat starého Shipardu `cy90-…`: `ds-upgrade` uvolnil `unq_web_id`
a naplnil registr, `check` = 0 rozdílů; import hlásil kolizi s `web_id`
existujícího DS, `http://`, neplatný e-mail a dvouznakové `webId` jako
alias, po opravě založil Koncepty a druhý běh byl beze změny; `generate`
→ `export` → hash ručně do `config/mailRouter.json` zdroje `cy90-…`
(task 02 v `shipard-old` není) → `confirm` (nesouhlasný hash a neznámé
`sourceId` z cizího potvrzení vypsané, opakované potvrzení
`alreadyConfirmed`) → `status` exit 1 jen kvůli Konceptům; lookup
hostingu nese oba klíče `cy90-…` s `target: "legacy"` a záznamy DS beze
změny, testovací router doručil zkušební zprávu do `cy90-…` (HTTP 201,
`→ legacy`) a report ji počítá jako známý klíč (neznámý zůstal jen
historický klíč bez vlastníka); koš uvolnil klíče z registru i lookupu,
obnova z koše s klíčem obsazeným jiným řádkem skončila `key_taken`
a po uvolnění prošla; `ds-module disable` → lookup bez `legacy`, `check`
15 osiřelých, `rebuild` je smazal, `enable` + `rebuild` je vrátil.
Testovací router má lookup ručně spravovaný (sync proti hostingu by mu
vzal zdroj dat pro zkoušky doručení) — záznamy `legacy` do něj přešly
ručně z odpovědi hostingu.

### 5.3d Zahájit převod starého zdroje dat (#191 D35–D41) — hotovo (2026-12-18)

Převod starého zdroje dat začíná na hostingu jednou akcí: správce hostingu
u starého zdroje dat (§5.3c) zvolí **Zahájit převod**, hosting založí
požadavek na nový zdroj dat a server ho při dalším běhu `hosting-sync`
založí **v režimu převodu**, se zapnutým konektorem a spárovaným zdrojem
převodu (§5.2 → Požadavek s převodem). Příkazy, kterými se pak propojí
servery a povolí zdroj na bráně starého serveru, ukáže detail starého
zdroje dat hotové (Příkazy pro propojení níže). Tasky:
`tasks/hosting-conversion-start.md`, `tasks/hosting-conversion-connect.md`.
Kód: `src/Core/Server/ConversionRequest.php`,
`HostingServerController::queue()`, `HostingSyncRunner::prepareConversion()`,
`modules/hosting/legacy/src/Conversion/`.

#### Čím se systém převádí (D35, D36)

Číselník systémů doplňku (`hosting.legacy.systems`) nese u systému, který
převést jde, sekci `conversion`:

```jsonc
"oldShipard": {
    "name": "Old Shipard",
    "mail": "legacy",
    "conversion": {
        "connectorModule": "imports.oldShipard", "transport": "sshGateway", "remoteSetting": "remote",
        "gateway": {
            "user": "shpd",
            "port": 22,
            "script": "/usr/lib/shipard/tools/raw-export/shpd-raw-export.py",
            "register": "/usr/lib/shipard/tools/raw-export/oldshipard-register.py register {sourceId}"
        }
    }
}
```

Nepovinná sekce `gateway` (D41) nese **údaje brány zdrojového systému** —
uživatele a port SSH, cestu ke skriptu brány a šablonu příkazu, který zdroj
dat na bráně zaregistruje. Co je specifické pro starý Shipard, je tak
v číselníku, ne v PHP. Čte ji `Conversion\SystemGateway` a hlídá tvar:
`user` jméno unixového uživatele, `port` 1–65535, `script` absolutní cesta
z bezpečných znaků, `register` slova oddělená jednou mezerou, první je
absolutní cesta a právě jedno slovo je `{sourceId}`. Systém bez `gateway`
příkazy pro propojení nemá.

Čte ji jen `LegacySystems::conversionOf()` → `Conversion\SystemConversion`
(neplatná sekce je výjimka s klíčem systému — chyba konfigurace, ne tiché
„převést nejde“). **Druh zdroje převodu je klíč systému** — kód zdroje je
`<klíč systému>-<source_id>` a klíč systému proto musí mít tvar druhu
zdroje. `SystemConversion::requestFor()` z řádku složí sekci požadavku:

```json
{
  "source": "oldShipard-<source_id>",
  "transport": "sshGateway",
  "settings": { "remote": "<zdrojový server>" },
  "modules": ["imports.oldShipard"]
}
```

`modules` jmenuje **jen modul konektoru**; jádro převodu si `ds-module
enable` přibere přes jeho závislosti. Doplněk hostingu tak doplněk importu
nejmenuje (jádro a doplňky se navzájem nejmenují, `docs/modules.md` §9).

#### Akce Zahájit převod (D35)

Akce záznamu `hosting.legacy.startConversion` (`recordActions`, jen
správce; `Conversion\StartConversionAction`) je dostupná u řádku
**V pořádku**, jehož systém má sekci `conversion` a který **nemá otevřený
převod** (níže). Dialog je předvyplněný z řádku:

| Pole | Výchozí hodnota |
|---|---|
| Název | název starého zdroje dat |
| Web ID | `new-<web_id>`, bez `web_id` `new-<source_id>` malými písmeny (předpona převodu, §5.3c) |
| Server | server s `provision_default`; nabídka = živé servery s `can_provision` |
| Vlastník | uživatel hostingu se stejným e-mailem jako správce starého zdroje dat (bez ohledu na velikost písmen); žádná nebo víc shod = bez výchozí hodnoty |
| Install modul | jediný install modul serveru, jinak bez výchozí hodnoty |
| Jazyk, Země | `cs`, `cz` |
| Zdrojový server | `source_server` řádku — jméno, pod kterým zdrojový server zná `ssh config` nového serveru |

Bez serveru s provisioningem, aktivního uživatele nebo install modulu
dialog místo polí řekne, co chybí. Provedení v **jedné transakci**:

1. řádek se zamkne a dostupnost se ověří znovu (souběžné druhé provedení
   skončí chybou a nic nezaloží),
2. cestou dokumentu (`HostingDataSourceDocument`) vznikne řádek evidence
   `lifecycle = request` s poli dialogu a sekcí `conversion` — platí pro
   něj vše jako pro požadavek z admin formuláře (generované `ds_id`,
   adresa, klient OIDC, registr adresních klíčů),
3. cestou dokumentu starého zdroje dat se zapíše vazba `conversion_ds`,
   čas `conversion_started_at` a změněný `source_server`.

Chyby dokumentu nového zdroje dat se vracejí jako chyby polí dialogu
(obsazené nebo neplatné Web ID u pole Web ID, neaktivní vlastník u pole
Vlastník, ostatní nad formulářem); chyba kteréhokoli zápisu vrátí oba.
Tvar zdrojového serveru hlídá akce sama (`SOURCE_SERVER_PATTERN` = tvar
aliasu přenosu `sshGateway`, shodu drží test) — hodnota jde do argv agenta.
Akce nic nezakládá na serveru: zdroj dat vznikne až během `hosting-sync`.

#### Vazba starý ↔ nový a otevřený převod (D38)

Starý zdroj dat nese `conversion_ds` (id řádku `hosting_core_data_sources`)
a `conversion_started_at` — systémové sloupce, zapisuje je jen akce.
**Otevřený převod** = vazba na nový zdroj dat, který není v koši
(`Conversion\OpenConversion`, jediné místo pravidla). Dokud trvá, akce
není dostupná; koš nového řádku převod zavírá a akci vrací — nové
zahájení vazbu přepíše. Seznam starých zdrojů dat ukazuje štítek
**převádí se**, detail skupinu **Převod** (název, ID a Web ID nového
zdroje dat, stav založení, chyba založení, čas zahájení) a akci
**Otevřít nový zdroj dat**. Detail nového zdroje dat ukazuje skupinu
Převod s obsahem sekce `conversion`.

#### Ruční kroky (D39)

Hosting nezasahuje do zdrojového serveru ani do politiky modulů nového
serveru. Bez těchto kroků zdroj dat vznikne, ale snímek nenačte (nebo
požadavek skončí `failed` na politice modulů). **Příkazy pro propojení
serverů a pro bránu skládá detail starého zdroje dat** (další oddíl) —
ručně zbývá jen politika modulů nového serveru:

```bash
# nový server: konektor smí zapnout každý zdroj dat (nebo místo '*' ID zdrojů dat)
sudo shpd-server module-policy allow imports.oldShipard '*'
```

Skončil-li požadavek `failed` dřív, než byl konektor povolený, stačí po
`module-policy allow` přepnout požadavek zpět na `request` — agent pokus
dokončí nad existujícím adresářem.

#### Po převodu — spustit ostrý provoz (#56 D13)

Zdroj dat převodu vzniká s vypnutým cronem a nic neposílá ven. Když je
převod hotový a zkontrolovaný, správce serveru ho v adresáři zdroje dat
převede do ostrého provozu jedním příkazem ([ds-mode.md](ds-mode.md) § 5):

```bash
shpd-ds ds-mode live --dry-run   # plán: fronty z převodu, pojistka pošty po přechodu, nálezy modulů
sudo shpd-ds ds-mode live        # uzavře fronty pod pojistkou převodu, ds-upgrade, cron
```

Na co se před potvrzením podívat:

- **Pojistka pošty po přechodu.** Dostal-li zdroj dat během převodu vlastní
  sekci `mail.safety` (pozvánky uživatelům převodu), přechod ji nechává
  a plán na to výrazně upozorní — dokud ji správce neodebere
  (`shpd-ds ds-mail-safety unset`), ostrý zdroj dat neposílá skutečným
  příjemcům.
- **Periodická fakturace.** Plán řekne, kolik splatných období vystaví
  první denní běh po zapnutí cronu.
- **Běžící úloha převodu** přechod blokuje.

Přechod zapíše třídu dat `realCopy`. Selže-li po změně režimu, zdroj dat
zůstane zavřený v údržbě a další `ds-mode live` ho dokončí.

**Hosting o přechodu zatím neví** (#56 D14, D15 a #191 D40 jsou
otevřené): přechod se portálu nehlásí, adresy a poštu nového zdroje dat
ani ukončení starého nepřepíná. Vazba starého zdroje dat na nový
(`conversion_ds`) a otevřený převod na hostingu zůstávají, jak byly — to
jsou dál ruční kroky správce hostingu.

#### Příkazy pro propojení (D41)

Detail starého zdroje dat s **otevřeným převodem** a systémem se sekcí
`gateway` má tab **Propojení**: tři bloky příkazů, každý s tlačítkem
**Kopírovat** (blok obsahu `code` s `copy: true`, `docs/frontend.md`).
Správce je jen pustí — nic neskládá z dokumentace a klíč hostitele
neověřuje přes `ssh-keyscan`.

| Blok | Kde se pouští | Co dělá |
|---|---|---|
| **Propojení serverů** — jednou za dvojici serverů | nový server | vyrobí klíč serveru, když chybí (`raw-ssh-key`), doplní alias zdrojového serveru do `/etc/shipard/ssh/config` a **vypíše příkaz pro starý server** |
| ↳ vypsaný příkaz | starý server | zapíše klíč nového serveru do brány (`key add <klient>`) a **vypíše příkaz pro nový server** s klíčem hostitele starého serveru |
| ↳ vypsaný příkaz | nový server | zapíše klíč hostitele do `/etc/shipard/ssh/known_hosts` |
| **Starý Shipard** — za každý převáděný zdroj dat | starý server | `register` ze šablony brány, `allow <kód zdroje> <klient>`, `check` |
| **Nový Shipard** | nový server, až zdroj dat existuje | `raw-remote-check <alias>` a `raw-fetch <kód zdroje> --dry-run` — nic nestahuje |

Klíč hostitele starého serveru tak přijde **přes přihlášení správce** na
starý server (čte se tam z `/etc/ssh/ssh_host_ed25519_key.pub`), ne ze
sítě — otisk není třeba porovnávat ručně. Veřejný klíč nového serveru jde
opačným směrem stejně. Všechny bloky jsou opakovatelné: alias, klíč v bráně
i řádek `known_hosts` se zapíšou jen jednou.

Skládá je jediná čistá třída `Conversion\ConnectionCommands::compose()`
z údajů, které hosting má:

| Hodnota | Odkud | Tvar |
|---|---|---|
| jméno klienta v bráně | `fqdn` serveru nového zdroje dat, malými písmeny | `CLIENT_RE` brány (`[a-z0-9][a-z0-9.-]{0,62}`) |
| ID nového zdroje dat | `ds_id` řádku evidence | `IdGenerator::ID_PATTERN` |
| alias zdrojového serveru | `source_server` starého zdroje dat | `StartConversionAction::SOURCE_SERVER_PATTERN` |
| ID ve zdrojovém systému | `source_id` | `ConversionRequest::ID_PATTERN` |
| kód zdroje převodu | sekce `conversion.source` požadavku | `<druh>-<source_id>` |
| uživatel, port, skript, registrace | `gateway` číselníku systémů | viz výše |

**Do příkazu jde jen hodnota, která projde svým tvarem.** Hodnota mimo
tvar (`ConnectionCommands::$invalid`) nebo server bez adresy = tab ukáže
hlášku s tím, co opravit (typicky Zdrojový server u starého zdroje dat),
a žádný blok. V příkazech ani v detailu není nic tajného — veřejný klíč
nového serveru a klíč hostitele si příkazy čtou na místě, soukromý klíč
ani heslo se nikde nevypisují. Shodu cest s SSH identitou doplňku importu
(`/etc/shipard/ssh/`) a vzoru klienta s bránou drží testy
(`ConnectionCommandsTest`) — doplněk hostingu na doplňku importu nezávisí.

Blok aliasu v `config`:

```
Host <source_server>
    HostName <source_server>
    User <gateway.user>
    Port <gateway.port>
    HostKeyAlias <source_server>
```

Řádek `known_hosts` je `<source_server> <typ> <klíč>`. `HostKeyAlias` drží
hledání klíče hostitele na jménu aliasu, ať je `HostName` nebo port jaký
chce — správce smí `HostName` v `config` ručně změnit (jiné jméno nebo IP
adresa) a řádek `known_hosts` platí dál. Vlastníka a práva obou souborů
srovná příkaz sám (`chown --reference=/etc/shipard/ssh`, `chmod 600`).

Po propojení v novém zdroji dat **Zkontrolovat spojení** na stránce Převod
dat (totéž co třetí blok) a **Načíst nový snímek**.

#### Starší agent (D37)

Server se Shipardem před touto změnou neposílá `capabilities` a sekci
`conversion` nezná — založil by běžný zdroj dat. Fronta mu proto požadavek
s převodem nevydá a uzavře ho jako `failed` s větou o upgradu (§5.2).
Po upgradu serveru správce přepne požadavek zpět na `request`.

#### Odchylky od zadání

- **`modules` jen modul konektoru** (D36 jmenovalo i jádro převodu):
  strážní test stromu nedovolí, aby jádro nebo jiný doplněk jmenoval
  doplněk importu; `ds-module enable` jádro převodu přibere závislostí.
- **Výsledek akce je jen zpráva** — akce záznamu neumí po provedení
  otevřít jiný záznam; nový zdroj dat otevírá akce detailu **Otevřít nový
  zdroj dat**.
- **Dostupnost akce nekontroluje, že zdroj dat má tabulku požadavků** —
  při vykreslení detailu kontext akce definice tabulek nenese; doplněk na
  `hosting.core` závisí, takže tabulka je vždy.
- `raw-source set` se neměnil — opakování se stejnými hodnotami už
  procházelo, přibyl jen test.
- **`HostKeyAlias` v bloku aliasu** (D41 ho nejmenovalo): řádek
  `known_hosts` ze zadání platí i bez něj, dokud je `HostName` shodný
  s aliasem — OpenSSH při jiném portu zkusí i jméno bez portu (ověřeno
  dočasným `sshd` na vysokém portu). Jakmile správce `HostName` změní,
  hledal by se klíč pod novým jménem; `HostKeyAlias` to drží na aliasu.
- **Vlastník souborů přes `chown --reference`**, ne `fix-permissions`
  (D41): ten se bez `--force` ptá a prochází celý server; příkaz srovná
  jen dva soubory, které sám zapsal.
- **Štítek Převod dat mizí po zamčení zdroje převodu i v režimu převodu**
  (upřesnění #185 D42 říkalo jen „režim převodu bez snímku“): text „čeká
  na první snímek“ by u skončeného převodu nebyl pravda
  (`docs/import-converter.md` § 7).

#### Ověření na vývojovém serveru (2026-12-18)

Hosting `gn5c-m…` (třída `free`), testovací zdroj dat starého Shipardu
`cy90-…`; vývojový server není na hostingu registrovaný, agent proto běžel
pomocným skriptem nad `HostingSyncRunner` s vlastním adresářem zdrojů dat.

- `ds-upgrade` přidal sloupce; akce je dostupná u `cy90-…` a u smyšlených
  řádků v Konceptu ne.
- Dialog: název, Web ID `new-<web_id>`, výchozí server, Jazyk a Země
  předvyplněné; Vlastník bez výchozí hodnoty (správce řádku není uživatel
  hostingu), Install modul bez výchozí hodnoty (server nabízí dva).
- Neplatné Web ID a neexistující vlastník = chyby u obou polí, nic se
  nezaložilo. Platné provedení založilo požadavek se sekcí `conversion`
  a vazbu; akce pak dostupná nebyla.
- Agent nanečisto požadavek ukázal („conversion of …“), ostrý běh
  založil zdroj dat v režimu převodu s vypnutým cronem (`ds-list --json`:
  `conversion: true`, `cron: false`, třída `free`) a skončil na kroku
  `ds-module enable` — konektor není na vývojovém serveru povolený
  politikou modulů. Požadavek je `failed` se zprávou o politice a detail
  starého zdroje dat ji ukazuje. **Povolení politikou a dokončení pokusu
  zůstává na člověku**; párování zdroje převodu a `raw-fetch --dry-run`
  proto ověřené naživo nejsou (pořadí a argumenty kroků kryjí testy
  agenta, opakování `raw-source set` integrační test).
- Koš nového řádku akci vrátil, obnova z koše ji zase skryla.
- Starší agent: jen test fronty bez `capabilities`.

### 5.4 OIDC OP (D2, D12)

**Implementováno ve Fázi 1** (`HostingOidcController`,
`tasks/hosting-02-oidc-op.md`).

- `GET /_hosting/oidc/.well-known/openid-configuration`,
  `GET /_hosting/oidc/jwks`, `GET /_hosting/oidc/authorize`,
  `POST /_hosting/oidc/approve`, `POST /_hosting/oidc/token`. Gating:
  neaktivní modul nebo nevyplněný issuer setting → 404.
- **Issuer je explicitní setting `hosting.oidc.issuer`** (D12, settings
  stránka „OIDC provider", `adminOnly`) — trvalá forma
  `https://{host}/api/v1/_hosting/oidc`; discovery i id_tokeny ho používají
  doslovně, odvození z requestu se nepoužívá. Nesoulad hostname requestu
  vs. issuer = warning do logu. RP porovnává `iss` claim byte-exact.
- Jen authorization code + PKCE S256, `client_secret_post`, RS256 id_token
  (kid v hlavičce — povinný pro RP keyset lookup) s claimy `sub` (= user id
  hostingu, stabilní), `email`, `email_verified: true`, `name`, `nonce`.
  Přesně to, co náš RP validuje — nic navíc.
- Podpisový klíč: `secrets/oidc-op.key` (PEM RSA 3072, 0600, `OpKeyStore`),
  zakládá `shpd-ds hosting-oidc-init`. Nikdy v DB ani logu.
- Klienti (jednotlivé DS) = řádky v `hosting_core_data_sources`
  (client_id = ds_id, `oidc_client_secret` encrypted_text + sensitive,
  `oidc_redirect_uri` exact match). Fáze 1 plní `shpd-ds
  hosting-oidc-client --ds … --redirect-uri … --generate`; Fáze 2 agent.
- **Session bridge (D10):** SPA drží session token v localStorage, browser
  GET na `authorize` tedy hlavičku nenese. `authorize` (exempt) validuje
  požadavek, založí transakci v `hosting_core_oidc_codes` (TTL 10 min)
  a přesměruje na `/app/?op_auth={txn}`; SPA se session zavolá
  `POST /_hosting/oidc/approve` (Bearer, NENÍ exempt) → server naváže
  uživatele, vydá kód (TTL 60 s) a vrátí RP redirect URL; SPA provede
  `window.location`. Bez session SPA nejdřív ukáže LoginScreen (`op_auth`
  přežije login). SSO = tiché schválení bez interakce.
- Kód je single-use (token endpoint řádek smaže před validací), transakce
  single-use (`user IS NULL` guard v approve). Selhání token endpointu →
  400 `{"error":"invalid_grant"}` (OAuth tvar, bez rozlišení důvodu).
- Rate limit: authorize/approve/token v login bucketu (10/min/IP);
  discovery/jwks v defaultu (RP je cachuje).
- Vědomá volba: OP je čistě identitní autorita — kód vydá kterémukoli
  přihlášenému uživateli hostingu bez kontroly `hosting_core_ds_users`.
  O vpuštění do DS rozhoduje RP (`IdentityMapper`: autoLink/JIT/
  `oidc_no_account`). Centrální gating přes ds_users = případný v2 flag.

Výsledný login flow na DS: LoginScreen → „Přihlásit přes {hosting}" →
portál (session tam) → id_token → RP `IdentityMapper` `(issuer, sub)`,
`autoLinkEmail`/`jitProvision` dle politiky DS.

#### Federované přihlašování hostingu (Google, GitHub) — runbook

Hosting DS je sám relying party vůči externím IdP (task
`hosting-09-federated-login`): uživatel se na hosting — a skrze Shipard Id
do všech svých DS — přihlásí bez hesla. Klientské DS se nemění a o federaci
nevědí. Návrat do rozjednané OP transakce po plné navigaci na IdP zajišťuje
`return_to` (`docs/auth.md` → Návrat po loginu).

**Google** (config-only, běžný OIDC provider):

1. Google Cloud Console → OAuth client (typ **Web application**),
   Authorized redirect URI: `https://{hosting-host}/api/v1/_auth/oidc/callback`.
2. Položka `auth.providers` v `config/main.json` hosting DS:

```json
{
    "id": "google",
    "label": "Google",
    "issuer": "https://accounts.google.com",
    "clientId": "<z Google Cloud Console>",
    "autoLinkEmail": true,
    "jitProvision": false
}
```

**GitHub** (`kind: "github"`, viz `docs/auth.md` → GitHub jako provider):

1. GitHub → Settings → Developer settings → **OAuth App**, Authorization
   callback URL: táž jako u Google.
2. Položka `auth.providers`:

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

Provozní poznámky:

- `autoLinkEmail: true, jitProvision: false` (D4 tasku) — externí IdP je
  jen způsob přihlášení **existujících** účtů (pozvánka/self-service),
  nikoli otevřená registrace. Cizí účet skončí `oidc_no_account`.
- Client secret obou providerů jde do `secrets/`, ne do `main.json` (#126 D2):
  `shpd-ds ds-secret set oidc-google.client-secret` /
  `oidc-github.client-secret` (skrytý dotaz nebo stdin).
- Editace `config/main.json` hosting DS = mutace na alfě (per-action
  schválení, provádí David). Restart není třeba — config se čte
  per-request. Před zapnutím: `ds-upgrade` (sloupec `return_to`
  v `core_system_auth_transactions`).
- Lokální login heslem na hostingu zůstává zapnutý; případné
  `local: false` je provozní rozhodnutí, ne součást rolloutu (D5 tasku).

### 5.5 AI gateway (D5/D6) — implementováno

- `POST /_hosting/ai-gw/v1/messages` — klienti si na `base_url` sami
  připojují `/v1/messages`, gateway tedy servíruje přesně tuto cestu
  (`HostingAiGatewayController`); jiné cesty pod `/_hosting/ai-gw/` → 404.
- Ověří gateway token (`x-api-key`, prefix `shpd_gw_` — prefix lookup +
  `hash_equals` nad sha256 celého tokenu v `hosting_core_ai_tokens`,
  `active` + lifecycle DS `active`; selhání → 401 v **Anthropic error
  formátu**) → nahradí ho klíčem organizace ze
  **`secrets/ai-gw-anthropic.key`** (0600, `AiGwKeyStore` — stejné
  zacházení jako privátní klíč OP, nikdy v DB; plní CLI
  `hosting-ai-gw-init --set-key`) → passthrough na `api.anthropic.com`
  včetně SSE streamu → z odpovědi paralelně vytěží `usage`
  (`GwUsageExtractor`: SSE `message_start` + `message_delta`, non-SSE JSON)
  → zápis do `hosting_core_ai_usage` (vždy, i chybové odpovědi
  s `http_status`; selhání meteringu odpověď neshodí).
- Forward headers jsou allowlist (`content-type`, `anthropic-version`,
  `anthropic-beta`) — `authorization`/cookies se nikdy nepropustí; body
  limit 32 MiB; vlastní rate-limit bucket `ai_gw` per token (300/min).
- Provisioning: queue payload nese sekci `ai` (`base_url` odvozená
  z issueru — `HostingUrls::aiGwBaseUrl`, `api_key` = gateway token) jen
  když org klíč existuje. Token se mintuje **lazy při stavbě queue
  payloadu** (existující aktivní token se dešifruje z `token_encrypted`
  — retry-stabilní; jinak nový řádek). Agent (krok g.) na DS s aktivním
  `core.ai` spustí `ai-backend-set-key --backend default --api-key …
  --base-url …`. Ruční backfill: `hosting-ai-token --ds <ndx> --generate`.
- Vlastní klíč = uživatel si připojení přepne/založí jiné (D6) — gateway je
  jen jiná data v `core_ai_backends` (připojení = platforma + adresa +
  klíč; model a ladění drží AI funkce, tasks/ai-functions.md D39), na
  straně DS se nemění žádný kód.
- Vědomý limit v1: streamované proxy spojení drží PHP-FPM worker. Pro
  desítky klientů OK; při růstu se gateway vydělí do samostatného daemonu
  (rozhraní se nemění — je to jen `base_url`).

## 6. Portál a přístupový model (D8–D11)

Frontend hosting DS, žádná zvláštní aplikace. **Jedno přihlášení = session
na hosting DS**; všichni přihlášení dostávají **jednotný app shell**
(sidebar + obsah) — revize D10, task `hosting-07-portal-in-shell`.
Přehled „Moje zdroje dat" je **panel hlavní navigace** (`hostingPortal`
v `panels[]` modulu, `navSection: "_top"`, `navOrder: 10`) — první
root-level leaf na hosting DS, vidí ho i admin. Zobrazuje **jen DS
uživatele** z `hosting_core_ds_users` (název, vstupní tlačítko, agregát
z `hosting_core_ds_stats`); data výhradně z `/_hosting/portal/*`. Vazby
plní agent podle identit ve zdrojích dat a uživatel si svou může
z portálu odpojit (§6.3).

**Portál v nativní aplikaci** předává aplikaci seznam zdrojů dat uživatele
mostem (metoda `hosting.dataSources`, [native-bridge.md](native-bridge.md)
§3.10, #177 D53): po každém úspěšném načtení `my-datasources` pošle
aktivní zdroje dat, které se neodpojují, a odhlášení pošle prázdný seznam.
Server se kvůli tomu nemění; webová strana je v
[frontend.md](frontend.md) → Nativní most.

- **Ne-admin (portálový uživatel)**: navigace je serverem **ořezaná na
  to, co mu server dovolí** — model odvozeného `adminOnly`:
  `NavigationController` ne-adminovi nevrací položky nad tabulkami
  s prefixem `core_system_` nebo s `adminOnly` na `TableDefinition`
  (tentýž zdroj pravdy jako `TableAccessGuard`, D9) ani položky
  s explicitním `adminOnly: true` na deklaraci vieweru/panelu. Na
  dedikovaném hosting DS tak zbývá portál + Dashboard (budoucí hosting
  alerty přes existující feed); root leaf **Chat se ne-adminovi na DS
  s aktivním `hosting.core` nevrací**. Zadarmo tím získává Nastavení
  účtu (heslo, avatar, vzhled, jazyk); „Nastavení aplikace" v user menu
  vidí jen admin. Landing po přihlášení = **první root-level leaf**
  stromu navigace (obecné pravidlo — na hosting DS portál, jinde
  Dashboard). Typický portálový uživatel jinak hosting DS vůbec
  „nepoužívá" — přichází přes OIDC redirect ze svého DS a se session
  proletí bez zastávky (SSO).
- **Admin hostingu**: standardní aplikace s hosting viewery (servery,
  zdroje dat — včetně založení nového: formulář vytvoří řádek ve stavu
  „požadavek", zbytek udělá agent —, mail-routery, AI spotřeba);
  portálový přehled má jako první položku navigace.

Bariéry byly vždy na serveru: `adminOnly` tabulky (D9) + portálové
endpointy scopované na session uživatele (D10) — navigace je nyní jen
zrcadlí. Důsledek pro smíšený DS (D11): ne-admin nově vidí svoji
legitimní agendu (dřív viděl jen portál), ale přichází o Chat —
akceptováno, dedikovaný hosting DS je doporučený stav. Vědomý kompromis
v1: `is_admin` je jediný stupeň — admin hostingu má i `core_system_*`
(uživatelé, API klíče); jemnější RBAC mimo scope.

Branding portálu = existující app-settings (název, logo) — starý
`hostings` číselník není potřeba, jeden hosting DS = jeden hosting.

### 6.1 Self-service zakládání DS (task `hosting-08-self-service-ds`)

Každý přihlášený uživatel hostingu (admin i ne-admin) si může z portálu
založit nový DS. Modal wizard (název, web_id se živou kontrolou, země/jazyk
s defaults cz/cs) vytvoří řádek `hosting_core_data_sources` s `lifecycle =
request` a `owner` = session uživatel — o zbytek se stará existující
provisioning pipeline Fáze 2 (payload i confirm beze změny).

- **Feature switch = default server.** Boolean `provision_default` na
  `hosting_core_servers` („Výchozí pro nové DS"); smí ho mít jen server
  s `can_provision`, nejvýše jeden — uložení řádku s příznakem ostatním
  příznak shodí (`HostingServerDocument::afterPersist`, poslední vyhrává).
  Bez default serveru se tlačítko na portálu nekreslí a create vrací
  `no_server`.
- **Install moduly** pro self-service označuje top-level
  `"selfService": true` v jejich `module.jsonc` (`install.base` ano,
  `install.hosting` ne). Roletka ve wizardu se kreslí jen při >1 nabízeném;
  při jediném se použije implicitně.
  `InstallModuleRegistry::list($language, $selfServiceOnly)` filtruje
  a lokalizuje name/description.
- **web_id**: 3–50 znaků `a-z0-9-`, bez krajních pomlček (subdoména —
  DNS/certifikáty), normalizace trim+lowercase, blocklist rezervovaných
  hodnot (`www`, `mail`, `api`, …) — vše v `HostingDataSourceDocument`
  (platí i pro adminský formulář; kontroly běží jen při novém řádku nebo
  změně hodnoty, editace se zachovaným web_id projde). Sdílená pravidla
  `checkWebIdRules()` používá i živá kontrola. **Jen samoobsluha** má
  navíc rezervované předpony `new-` a `old-`
  (`checkSelfServiceWebIdRules()`): `check-web-id` vrací důvod `reserved`
  a `create-datasource` 422 s chybou pole `web_id` / `RESERVED` dřív, než
  požadavek vznikne. Adminský formulář je pustí — správce jimi zakládá
  adresy převodu (§5.3c).
- **Portálové endpointy** (guard = modul aktivní + session): `GET
  /_hosting/portal/create-meta` (canCreate + reason
  `no_server|open_request|max_owned`, nabídka modulů/jazyků/zemí), `GET
  /_hosting/portal/check-web-id?value=…` (informativní; autorita je
  validace při create), `POST /_hosting/portal/create-datasource` (limity
  znovu, zápis přes `TableGateway::saveDocument`, validace 422
  s per-field detaily).
- **Limity**: max 1 otevřený požadavek (request/creating) na uživatele;
  strop vlastněných DS = setting `hosting.selfService.maxOwned`
  (text field na settings page Hosting; prázdné = 5, 0 = bez limitu).
  Počítají se aktivní zdroje dat, kde je uživatel **vlastník**
  (`owner`), ne vazby — odpojení účtu ani členství v cizím zdroji dat
  limit nemění (#44 D13).
- **Pending karty**: `my-datasources` vrací i vlastní řádky
  request/creating/failed (`state: creating|failed`, bez stats, bez
  vstupu); frontend při existenci creating karty polluje po ~15 s,
  failed se ukazuje bez detailu chyby (detail vidí admin v evidenci,
  retry = admin).

Release kroky: `ds-upgrade` na hosting DS (nový sloupec serverů);
zapnutí = admin označí server příznakem „Výchozí pro nové DS".

### 6.2 Doména portálu

Hosting DS je obyčejný DS — doména se přidá standardně:

```
shpd-server domain-add --host shpd.dev --ds <hosting-ds-id>
```

`domains.json` mapuje hostname (apex funguje), jednotlivé DS zůstávají na
`*.shpd.dev`. DNS + TLS na úrovni nginx/proxy jako dnes. **Doména = issuer**
(D12) — volit s rozmyslem, pozdější změna zneplatňuje `(issuer, sub)`
identity na všech DS.

### 6.3 Vazby podle identit zdrojů dat a odpojení (#44 D12–D14)

**Zdroj pravdy o tom, kdo se do zdroje dat přihlásí Shipard účtem, je
zdroj dat** — jeho identity (`core_system_user_identities`, jediný zápis
`UserIdentities`, `docs/auth.md`). Vazba na portálu je jejich zrcadlo:
karta se objeví, když si uživatel ve zdroji dat připojí účet hostingu
(pozvánkou), a zmizí, když mu ho správce zdroje dat odpojí.

- **Vazby plní jen agent** (§5.2 krok 4) přes `DsUserMirror`
  (`modules/hosting/core/src/DsUsers/`). Tabulka je `systemManaged`,
  formulář nemá (`DsUserLinkDocument` uložení odmítne kódem
  `system_managed`) a viewer **Uživatelé zdrojů dat** je jen ke čtení.
  Jediná výjimka je vazba vlastníka při `confirm` nově založeného
  zdroje dat. Staré zdroje dat (§5.3c, #191 D26) vazby nemají.
- **Role** na vazbě = `is_admin` uživatele ve zdroji dat v době snímku;
  změna role se propíše do ~10 minut (kadence `users_wanted`).
- **Odpojit můj účet** (D14): akce na kartě aktivního zdroje dat →
  potvrzení → `POST /_hosting/portal/leave-datasource {id}` zapíše na
  vlastní živou vazbu `leave_requested_at` (cizí, neaktivní a neznámý
  zdroj dat = 404; opakovaná žádost čas nemění a smaže předchozí
  odmítnutí). `my-datasources` pak u položky vrací `leaving: true` —
  karta je ztlumená se štítkem „Odpojuje se…“ a bez vstupu, portál se
  po ~15 s dotazuje znovu. Agent identitu ve zdroji dat odpojí cestou
  `portal` (evidence událostí identit, uživatel je ve zdroji dat všude
  odhlášen) a vazba zmizí. Pojistka posledního správce zdroje dat
  (`docs/auth.md` D11) odpojení odmítne: požadavek se vynuluje, položka
  nese `leave_error: "lastAdmin"` a karta ukáže, co udělat (předat
  správu, nebo si nastavit heslo). Odpojený účet vrátí jen nová
  pozvánka od správce zdroje dat.
- **Zapnutí na existujícím hostingu**: `ds-upgrade` hosting DS (nové
  sloupce; do té doby reconcile krok agentovi nenabízí a portál odpojení
  neukazuje — `DsUserMirror::schemaReady()`), na serverech nový kód,
  `shpd-server hosting-sync --dry-run` vypíše plán. Vazba v plánu jako
  `remove` patří uživateli, který ve zdroji dat připojený účet nemá —
  buď mu ho správce připojí pozvánkou, nebo vazba zmizí. Teprve pak
  zapnout **Zrcadlit identity zdrojů dat** v Nastavení → Hosting.
- **Důvěra** se nemění: server věří svému hostingu (klíč `shpd_hk_`
  a https), hosting přijímá snímky jen pro zdroje dat tohoto serveru.
  Požadavek na odpojení nese jen `ds_id`, issuer a `sub` — agent z nich
  skládá argumenty příkazu, ne shell, a tvar hlídá před spuštěním.
  Důvěra ale končí u účtu hostingu: komu issuer patří, ověřuje zdroj
  dat sám proti své politice a cizí účet cestou `portal` neodpojí
  (`notHostingAccount`, #44 D16).

## 7. Bezpečnostní poznámky

- Hosting DB drží citlivé hodnoty (mail tokeny DS, gateway tokeny,
  client_secrets) — vše `encrypted_text` (per-DS šifrování
  hostingu).
- API klíče serverů/routerů: jen SHA-256 hash (vzor
  `core_system_api_keys`).
  Gateway tokeny (`shpd_gw_`): prefix + SHA-256 hash pro runtime validaci,
  navíc šifrovaný plaintext (`token_encrypted`) pro opakované servírování
  v queue payloadu.
- OP privátní klíč i klíč organizace pro AI (`ai-gw-anthropic.key`) mimo
  DB, v `secrets/` (0600).
- `adminOnly` tabulky (D9): skutečná bariéra je na serveru
  (`TableAccessGuard` na všech datových cestách — CRUD/viewer/form/lookup),
  UI jen nezobrazuje mrtvé odkazy — stejný princip jako Fáze 0a.
- `hosting_core_ds_stats` záměrně jen čísla — žádné názvy partnerů, částky,
  předměty mailů.
- Rate-limit na OP endpointech (login-class bucket jako u `/_auth/*`).

## 8. Fázování

| Fáze | Obsah | Hotovo když |
|---|---|---|
| **0 — Modul, evidence, přístupový model** | `adminOnly` mechanismus v jádru (`TableAccessGuard` + table-definitions, D9); skeleton `hosting.core` + `install.hosting`, tabulky servers / data_sources / ds_users, admin viewery; `/_hosting/portal/*` + portálová obrazovka pro ne-adminy (D10) | Portál běží na vlastním DS; ne-admin vidí jen svůj seznam DS a proklikne se; admin spravuje evidenci; generické CRUD nad `hosting_core_*` vrací ne-adminovi 403 |
| **1 — OIDC OP** | discovery + JWKS + authorize + token, `hosting_core_oidc_codes`, klíč v secrets, explicitní issuer setting (D12); ruční napojení jednoho DS přes `auth.providers` | Login na DS přes „Přihlásit přes {hosting}" funguje end-to-end proti RP z `docs/auth.md`, včetně SSO průletu se session |
| **2 — Provisioning agent** | `server.json` sekce `hosting`, `shpd-server hosting-sync` (rekonciliace + fronta požadavků + confirm), formulář „nový DS" na portálu | Nový DS vznikne z portálu bez ručního zásahu na serveru, včetně `auth.providers` |
| **3 — Mail-router** | `/_hosting/mail/lookup`, mail token flow v agentovi (mint + report), `lookup-sync` v repu `mail_router` | Nový DS přijímá poštu bez ruční editace `lookup.json` |
| **4 — AI gateway** | ai-gw passthrough + tokeny + metering, krok v provisioningu (backend řádek) | Nový DS má funkční AI (chat, analýza pošty) od založení; hosting vidí spotřebu per DS |
| **5 — Přehled** | Stats push v agentovi, `hosting_core_ds_stats`, agregáty na portálu | Uživatel na portálu vidí, kolik čeho v jednotlivých DS čeká |

**Všechny fáze 0–5 jsou hotové** — data dokončení a rozsah viz stavový
blok v hlavičce dokumentu. Follow-up D13 (napojení nových DS na externí
AI analyzer, task `hosting-10-ai-analyzer`) byl realizován a následně
zrušen spolu s analyzerem (#85 D22) — §5.3b.

Pořadí 1↔2 lze prohodit; OP dřív znamená, že provisioning zapisuje
`auth.providers` od první verze a DS se rodí rovnou s centrálním loginem.

## 9. Dotčené projekty

| Projekt | Dopad |
|---|---|
| `nov_shipard` | Rozšíření jádra: `adminOnly` v table-definitions + `TableAccessGuard` (D9). Nová skupina `modules/hosting/` + `install.hosting`, controllery + routy, `hosting-sync` v `shpd-server`, rozšíření `server.json`, portálový režim frontend |
| `mail_router` | Nový proces/cron `lookup-sync` (fáze 3); běhové jádro beze změny |
| `ai_analyzer` | Oneshot `sources-sync` + systemd timer a path-unit reload (D13) — komponenta i s tímto napojením zrušena (#85 D22–D24), repozitář archivován |
| `shipard_node` | Beze změny ve fázích 0–5; odchozí pošta per DS je samostatné budoucí téma |
