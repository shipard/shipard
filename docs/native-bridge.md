# Nativní aplikace — kontrakt mostu a zařízení

**Status:** verze 1 — webová strana a simulace pro vývoj hotové (task 2), na serveru zařízení, registrace a podepsaná volání (task 3), skládání ESC/POS (task 4a) a tiskové úlohy s tiskem z UI (task 4b); aplikace v repu `shipard-app` — task 5a hotový (okno, most s `info`, registrace a synchronizace zařízení; ověřeno na Macu, iPadu a iPhonu), tisk z aplikace (5b) a PIN neimplementovány (#177); stav v [§10](#10-stav-implementace)
**Verze:** 1 (2026-11-27) — viz [Historie změn](#11-historie-změn)
**Implementace:** web `frontend/src/native/` (task 2); server `core.devices`
(task 3 — `modules/core/devices/README.md`, endpointy
`src/Api/Controller/DevicesController.php`), `core.prints` (tasky 4a a 4b —
tiskové úlohy `src/Api/Controller/PrintJobsController.php`), PIN
a zamčení (task 6); aplikace `shipard_app:apple/` (task 5)

Zdroj pravdy pro obě strany: webová aplikace a server žijí v tomto repu,
nativní aplikace v repu `shipard/shipard-app`. Změna kontraktu se zapisuje
sem **před** implementací klienta ([services.md](services.md) §12).

## 1. Přehled

Nativní aplikace Shipardu (macOS, iPadOS a iOS) je okno s WKWebView, ve kterém
běží běžný Shipard, a k tomu device hub pro periferie — tiskárny účtenek
a čtečky. Webová aplikace s nativní částí mluví přes most
`window.shipardNative`. Nativní část navíc sama volá několik endpointů
serveru; tato volání podepisuje klíčem zařízení.

### Vrstvy a odpovědnosti

| Vrstva | Odpovědnost |
|---|---|
| Webová aplikace (SPA) | UI, kasa a ostatní obrazovky, REST se session uživatele, vznik tiskové úlohy a hlášení jejího výsledku, rozhodnutí, která obrazovka dostane událost čtečky |
| Most `window.shipardNative` | úzké rozhraní mezi JS a nativní částí: volání metod s odpovědí, události z nativní části |
| Nativní aplikace | okno a WebView, profily uživatelů, zámek a zadání PINu, nastavení periferií a přenos dat k nim, klíč zařízení, podepsaná volání serveru |
| Server | `core.devices` (zařízení, periferie, výzvy, zařazení uživatelé, PIN), `core.prints` (tiskové úlohy, skládání ESC/POS, katalog profilů tiskáren), autentizace a session |

**Logika je na serveru, aplikace přenáší.** Skládání ESC/POS, směrování na
periferii podle role i stav tiskových úloh drží server; aplikace doručí
bajty tiskárně a ohlásí, jak to dopadlo. Aplikace funguje **jen online**.

### Režimy zařízení

| Režim | Význam |
|---|---|
| `unregistered` | zařízení server nezná; most funguje, podepsaná volání ne |
| `personal` | registrované zařízení jednoho uživatele, běžné přihlášení |
| `shared` | sdílené pracoviště — víc uživatelů, profily, zamčení a PIN (§8) |

Režim určuje registrace (§7.3). Zneplatnění zařízení administrátorem je
konečné: aplikace zahodí `deviceId` i klíč pro tento zdroj dat a vrací se
v něm do `unregistered`.

### Zařízení a zdroje dat

Identita zařízení — `deviceId` a klíč — i stav registrace platí **pro jeden
zdroj dat** (#177 D33). Osobní zařízení pracuje přes portál hostingu s víc
zdroji dat a v každém má jinou identitu:

- aplikace drží `deviceId`, klíč a registraci pro každý zdroj dat zvlášť;
  zdroj dat rozlišuje podle **adresy jeho API** stejným pravidlem jako
  webová aplikace (`frontend/src/api/config.js`): v produkci origin
  (`https://firma.example.com/api/v1`), ve vývoji origin s ID zdroje dat
  v cestě (`https://10.0.0.5/test-test-test-test/api/v1`);
- `info` a ostatní metody pracují se zdrojem dat **aktuální stránky**;
  `info.dataSource` vrací jeho adresu, aby webová aplikace mohla ověřit, že
  se obě strany shodnou;
- zneplatnění v jednom zdroji dat zruší jen identitu pro tento zdroj dat.

Společný `deviceId` by dovolil propojit zdroje dat různých firem přes jedno
zařízení a zneplatnění v jednom zdroji dat by zrušilo registraci ve všech
ostatních. Sdílené pracoviště (`shared`) patří jednomu zdroji dat.

Na hostingu je jeden origin jeden zdroj dat. Zdroj dat mimo hosting, který
si uživatel přidal adresou (#177 D51), se rozlišuje stejným pravidlem jako
ve webové aplikaci — adresou API. Seznam zdrojů dat drží aplikace sama
(D50); položky z hostingu jí předává portál hostingu mostem
([§3.10](#310-hostingdatasources)).

Stránka mimo zdroj dat (vývojářský dashboard) dostane v `info`
`dataSource` a `deviceId` `null` a `mode` `unregistered`; metody
`device.*` tam vrací `NOT_SUPPORTED`.

### Co je ve verzi 1

| Ve verzi 1 | Mimo verzi 1 |
|---|---|
| lokální cesta: tiskárna a čtečka dosažitelné ze zařízení, na kterém běží webová aplikace | vyzvedávání úloh hubem bez okna, Mac jako hub pro jiná zařízení |
| macOS, iPadOS a iOS | Windows, Android |
| výsledek tisku hlásí webová aplikace přes REST | kanál server → zařízení v reálném čase (realtime brána) |
| zdroje dat na hostingu a zdroj dat mimo hosting s ručně zadanou adresou (#177 D51, D52) | zdroje dat starého Shipardu a miniaplikace jako položky seznamu |
| seznam zdrojů dat a připnutí jen v aplikaci (D58) | synchronizace seznamu přes server |

Kontrakt s tím, co je mimo verzi 1, nesmí být v rozporu: tisková úloha je
záznam na serveru pro obě cesty doručení a periferie hlásí serveru nativní
část sama, takže hub bez okna nepotřebuje webovou aplikaci.

## 2. Most

### 2.1 Vložení

Skript mostu vkládá nativní část na začátek dokumentu, **jen do hlavního
rámce a jen pro povolené originy**. Povolené originy skládá aplikace ze
svého seznamu (#177 D52):

- adresy hostingů přidaných v Nastavení aplikace,
- originy zdrojů dat ze seznamů těchto hostingů
  ([§3.10](#310-hostingdatasources)),
- zdroje dat přidané ručně adresou.

**Jen `https`**, i ve vývojovém sestavení — vývojový server má https vstup
(#183) a jeho certifikát musí být důvěryhodný v systému. Zástupná doména
hostingu a seznam hostingů v sestavení zanikly: zdroje dat jednoho hostingu
nemusí žít pod jednou doménou.

Mimo povolené originy `window.shipardNative` **neexistuje**. Webová
aplikace most zjišťuje přítomností objektu, ne podle prohlížeče.

**Navigace mezi zdroji dat** je chování aplikace, ne metoda mostu (#177
U63). `window.open` nebo odkaz s `target=_blank` na zdroj dat ze seznamu
(tlačítko Vstoupit na portálu hostingu) aplikace přepne **v témže okně**
na tento zdroj dat; nové okno ani list neotevře. Navigace hlavního rámce —
přihlášení přes hosting a návrat — zůstává ve stejném WebView. Webová
strana se kvůli tomu nemění.

### 2.2 Volání

```js
const result = await window.shipardNative.call(method, params);
```

- `method` — název metody (§3), `params` — JSON objekt, lze vynechat.
- Vrací `Promise`; výsledek je JSON objekt.
- Původ volající stránky kontroluje nativní část **u každého volání**.

Most je úzký: nenabízí soubory ani libovolnou síť. Nativní část se připojuje
jen k periferiím, které jsou nastavené v aplikaci, a k serveru.

### 2.3 Chyby

`Promise` se zamítne objektem `{code, message, details?}` — `code` velkými
písmeny jako v REST ([rest-api.md](rest-api.md) §4), `message` je text pro
vývojáře (ne pro uživatele), `details` je nepovinný objekt.

Obecné kódy platí pro každou metodu:

| Kód | Význam |
|---|---|
| `UNKNOWN_METHOD` | aplikace metodu nezná (starší aplikace, překlep) |
| `INVALID_PARAMS` | parametry chybí nebo neodpovídají kontraktu |
| `NOT_SUPPORTED` | metodu aplikace zná, ale tady ji nenabízí — chybí capability nebo to nedovoluje režim zařízení |
| `NOT_REGISTERED` | metoda potřebuje registrované zařízení |
| `DEVICE_REVOKED` | server zařízení zneplatnil; aplikace zahodila `deviceId` i klíč pro tento zdroj dat |
| `NETWORK_ERROR` | server nebo periferie nejsou dosažitelné |
| `SERVER_ERROR` | server odpověděl chybou, kterou kontrakt u metody neuvádí; `details` nese `status` (HTTP) a `code` serveru |
| `CANCELLED` | uživatel nativní dialog zavřel |
| `INTERNAL_ERROR` | neočekávaná chyba aplikace |

Kódy jednotlivých metod jsou u metod (§3). Chybu serveru z §7.2, kterou
kontrakt u metody jmenuje, vrací most pod stejným kódem. Výjimka:
`DEVICE_UNKNOWN` hlásí most jako `NOT_REGISTERED`.

### 2.4 Verze

`apiVersion` je celé číslo, dnes **1**.

- Přidání metody, pole, hodnoty výčtu nebo capability verzi **nemění**.
  Obě strany neznámá pole ignorují a s neznámou hodnotou výčtu se
  vyrovnají (neznámý `transport` periferie není chyba).
- Odebrání metody nebo pole a změna významu = nová verze.
- Webová aplikace se řídí seznamem `capabilities`, **ne** platformou ani
  verzí aplikace — aplikace z App Store může být starší než web.

### 2.5 Capabilities

Seznam vrací `info`. Metodu nebo událost smí webová aplikace použít, jen
když je její capability v seznamu.

| Capability | Metody a události |
|---|---|
| — (vždy) | `info` |
| `device` | `device.register`, `device.sync`, `device.enroll` |
| `peripherals` | `peripherals.list`, událost `shipard:peripheral` |
| `print.escpos` | `print.submit` s formátem `escpos` |
| `print.pdf` | `print.submit` s formátem `pdf` |
| `scanner` | událost `shipard:scan` |
| `profiles` | `session.lock`, `session.take`, událost `shipard:session` |
| `auth.external` | `auth.external` |
| `hosting` | `hosting.dataSources` |

### 2.6 Události

Nativní část posílá události jako `CustomEvent` na `window`: název
`shipard:<událost>`, `detail` je JSON objekt (§4).

- Doručují se jen do **aktivního okna aktivního profilu**.
- Nativní část je **nefrontuje** — kdo neposlouchá, nedostane.
- Kterou obrazovku událost čtečky dostane, rozhoduje webová aplikace.

### 2.7 Vyhrazené klávesové zkratky

Klávesové zkratky aplikace a webové aplikace se nesmí potkat (#177 D55,
U64). Aplikace si bere tyto zkratky s ⌘:

| Zkratka | Co dělá v aplikaci |
|---|---|
| ⌘O | Otevřít zdroj dat… |
| ⌘1–⌘9 | připnuté zdroje dat |
| ⌘N | nové okno |
| ⌘W | zavřít okno |
| ⌘, | Nastavení |
| ⌘Q | ukončit aplikaci |
| ⌘R | načíst stránku znovu |
| ⌘[ a ⌘] | zpět a vpřed |
| ⌘+, ⌘− a ⌘0 | zvětšení |

- **Webová aplikace tyto klávesy nepoužívá** — ani s `metaKey`, ani
  s `ctrlKey` (Ctrl je na ostatních platformách totéž co ⌘ na Macu).
- Vyhrazená je klávesa **jen s ⌘** (a Shiftem, kde ho znak potřebuje).
  Kombinace s ⌥ vyhrazená není a aplikace ji nepoužije: ⌘⌥2, ⌘⌥3 a ⌘⌥0
  jsou v editoru formátovaného textu nadpisy a odstavec
  ([markdown.md](markdown.md)).
- **⌘K / Ctrl+K patří paletě příkazů webové aplikace** a aplikace ho
  nepoužije.
- **⌘B / Ctrl+B patří webové aplikaci** — skrývá a zobrazuje sidebar
  (#218 D218) — a aplikace ho nepoužije.
- Seznam je ve webové části jako `NATIVE_RESERVED_SHORTCUTS`
  (`frontend/src/native/contract.js`) a test hlídá, že klávesa palety ani
  klávesa sidebaru mezi nimi nejsou — pojistka proti kolizi v obou
  směrech. Nová zkratka aplikace
  se zapisuje nejdřív sem.

## 3. Metody

### 3.1 `info`

Capability: žádná, dostupná vždy. Bez parametrů. Webová aplikace ji volá
při startu a po `device.sync`.

```json
{
  "apiVersion": 1,
  "app": { "version": "1.0.0", "build": "17" },
  "platform": "ipados",
  "osVersion": "26.1",
  "dataSource": "https://firma.example.com/api/v1",
  "deviceId": "0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10",
  "keyStorage": "secureEnclave",
  "mode": "shared",
  "profile": { "id": "5d0e7c34-8b1a-4c59-a2f7-3e9b6d4c1f02", "userId": 12 },
  "capabilities": ["device", "peripherals", "print.escpos", "scanner", "profiles"]
}
```

| Pole | Popis |
|---|---|
| `apiVersion` | verze kontraktu (§2.4) |
| `app.version`, `app.build` | verze a číslo sestavení aplikace — totéž, co okno O aplikaci |
| `platform` | `macos` \| `ipados` \| `ios` (iPhone); simulace pro vývoj hlásí `mock` (§9a) |
| `osVersion` | verze operačního systému |
| `dataSource` | adresa API zdroje dat aktuální stránky (§1, Zařízení a zdroje dat); `null` mimo zdroj dat |
| `deviceId` | UUID zařízení pro tento zdroj dat; vzniká při první práci se zdrojem dat, po zneplatnění aplikace vytvoří nové; `null` mimo zdroj dat |
| `keyStorage` | kde je klíč zařízení: `secureEnclave` \| `keychain` (simulátor, §7.1); simulace pro vývoj hlásí `mock` (§9a) |
| `mode` | v tomto zdroji dat: `unregistered` \| `personal` \| `shared` (§1) |
| `profile` | aktivní profil (§8); `null` mimo režim `shared` |
| `profile.id` | UUID profilu na tomto zařízení |
| `profile.userId` | ID uživatele ve zdroji dat; `null`, dokud uživatel profilu není zařazený |
| `capabilities` | co aplikace na tomto zařízení a v tomto režimu nabízí (§2.5) |

**`deviceId` z `info` je nápověda, ne oprávnění.** Hodnotu čte webová
aplikace a smí ji poslat serveru jako obyčejný parametr, aby se obrazovka
zařídila podle záznamu zařízení — tak prodejní obrazovka kasy otevře kasu
zařízení (#222 U22–U24, `modules/economy/pos/README.md` → Kasa na
zařízení). Server ji přitom bere jen jako vodítko: neznámé nebo zneplatněné
zařízení nic neznamená a nic se podle ní nepovoluje ani nezakazuje. Kdo
potřebuje vědět, že volá opravdu toto zařízení, používá podepsaná volání
(§7).

### 3.2 `device.register`

Capability `device`. Podepíše výzvu serveru klíčem zařízení. Volá ji webová
aplikace v průběhu registrace (§7.3). Metoda **jen podepisuje** — stav
aplikace se změní až následným `device.sync`.

Parametry:

```json
{ "challenge": "p3mX0uJ8m1nq2Yb7c5VtR9kLwZ4aQeH6sD0fGiNoPxE" }
```

Výsledek:

```json
{
  "deviceId": "0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10",
  "algorithm": "ES256",
  "publicKey": "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE",
  "signature": "MEUCIQDf"
}
```

| Pole | Popis |
|---|---|
| `challenge` | výzva z `POST /_devices/challenge` s účelem `register` |
| `deviceId` | shodné s `info.deviceId` |
| `algorithm` | vždy `ES256` |
| `publicKey` | veřejný klíč zařízení, SPKI DER v base64 (příklad je zkrácený) |
| `signature` | podpis řetězce s účelem `register` (§7.1), DER v base64 (příklad je zkrácený) |

Chyby: `INVALID_PARAMS`.

### 3.3 `device.sync`

Capability `device`. Bez parametrů. Aplikace:

1. podepsaným `GET /_devices/self` obnoví stav registrace — režim, název,
   zařazené uživatele, politiku PINu, automatické zamčení;
2. pošle aktuální periferie podepsaným `PUT /_devices/self/peripherals`;
3. vrátí aktualizované `info` (tvar §3.1).

Webová aplikace ji volá po registraci a po změně zařízení v Shipardu.
Aplikace sync spouští i sama — při startu a při změně periferií.

Chyby: `NOT_REGISTERED` (v tomto zdroji dat zařízení registrované není —
server odpověděl `DEVICE_UNKNOWN`), `DEVICE_REVOKED`, `NETWORK_ERROR`,
`NOT_SUPPORTED` (stránka mimo zdroj dat).

### 3.4 `device.enroll`

Capability `device`, jen v režimu `shared`. Zařadí přihlášeného uživatele
na zařízení (§8.2). Aplikace otevře **nativní dialog**: `pinSet: false` →
nastavení PINu (zadává se dvakrát), `pinSet: true` → ověření stávajícího
PINu. PIN se zadává jen v nativním UI a do JS se nikdy nevrací.

Parametry:

```json
{ "ticket": "k7Q2f9mVx1Lr8dTzB4nWc6Hy", "user": { "id": 12, "name": "Jana Nováková" }, "pinSet": true }
```

Výsledek:

```json
{ "status": "enrolled" }
```

| Pole | Popis |
|---|---|
| `ticket` | jednorázový lístek z `POST /_devices/enroll-ticket` |
| `user.id` | ID přihlášeného uživatele; aplikace ho uloží k aktivnímu profilu |
| `user.name` | jméno pro nativní dialog a zamčenou obrazovku |
| `pinSet` | z odpovědi `enroll-ticket`: má už uživatel PIN |
| `status` | vždy `enrolled` |

Chyby: `CANCELLED`, `PIN_POLICY` (nový PIN neodpovídá politice),
`PIN_INVALID` (stávající PIN nesouhlasí; `details.attemptsLeft`),
`TICKET_INVALID`, `NOT_SUPPORTED` (mimo režim `shared`).

### 3.5 `peripherals.list`

Capability `peripherals`. Bez parametrů. Vrací periferie nastavené
v aplikaci.

```json
{
  "peripherals": [
    { "id": "p-1a2b", "kind": "printer", "name": "Účtenky – pult", "transport": "tcp", "status": "ready", "profileId": "escpos-80-cp852" },
    { "id": "p-3c4d", "kind": "scanner", "name": "Čtečka u kasy", "transport": "ble", "status": "offline", "reads": ["barcode"] }
  ]
}
```

| Pole | Popis |
|---|---|
| `id` | ID periferie; stabilní v rámci zařízení |
| `kind` | `printer` \| `scanner` |
| `name` | název, který periferii dal uživatel v aplikaci |
| `transport` | `tcp` \| `ble` \| `mfi` \| `usb` \| `serial` |
| `status` | `ready` \| `offline` \| `error` |
| `profileId` | jen tiskárna: ID profilu z katalogu serveru (§6) |
| `reads` | jen čtečka: co čte — `["barcode"]` nebo `["rfid"]` |

Periferie se vyhledávají, párují a nastavují v aplikaci, ne ve webové
aplikaci.

### 3.6 `print.submit`

Capability `print.escpos` nebo `print.pdf` podle formátu. Předá data
tiskové úlohy (§5) periferii.

Parametry:

```json
{ "jobId": "7f3c2a90-1d5e-4b68-8c11-9a0e4d7b2f35", "peripheralId": "p-1a2b", "format": "escpos", "data": "G0BIZWxsbwo=", "copies": 1, "reprint": false }
```

Výsledek:

```json
{ "status": "sent" }
```

| Pole | Popis |
|---|---|
| `jobId` | ID tiskové úlohy ze serveru |
| `peripheralId` | cílová periferie (`peripherals.list`) |
| `format` | `escpos` \| `pdf` |
| `data` | data úlohy v base64; nejvýš 5 MB po dekódování |
| `copies` | počet kopií, 1–10; nepovinné, výchozí 1 |
| `reprint` | `true` = vědomé opakování už poslané úlohy; nepovinné, výchozí `false` |
| `status` | vždy `sent` — data **předaná tiskárně, ne vytištěno** |

| Chyba | Kdy |
|---|---|
| `PERIPHERAL_NOT_FOUND` | aplikace periferii s tímto ID nemá |
| `PERIPHERAL_UNAVAILABLE` | periferie není připojená |
| `UNSUPPORTED_FORMAT` | periferie nebo aplikace formát neumí |
| `DUPLICATE_JOB` | stejné `jobId` už aplikace poslala a `reprint` není `true` |
| `PAYLOAD_TOO_LARGE` | data přes 5 MB |
| `PRINTER_ERROR` | tiskárna ohlásila chybu; `details` může nést `paperOut: true`, `coverOpen: true`, když je tiskárna hlásí |
| `TIMEOUT` | tiskárna data nepřevzala včas |

### 3.7 `session.lock`

Capability `profiles`. Bez parametrů. Zamkne aktivní profil (§8.4).
Výsledek je prázdný objekt `{}`. Mimo režim `shared` `NOT_SUPPORTED`.

### 3.8 `session.take`

Capability `profiles`. Bez parametrů. Vrátí session, kterou aplikace
získala odemčením PINem a webová aplikace si ji ještě nevzala:

```json
{
  "session": {
    "token": "shpd_st_eyJhbGciOiJIUzI1NiJ9",
    "expires_at": "2026-11-27T15:30:00+01:00",
    "user": { "id": 12, "login": "jana.novakova", "full_name": "Jana Nováková" }
  }
}
```

Když žádná nečeká, vrací `{ "session": null }`. Tvar `session` je stejný
jako `data` odpovědi `POST /_auth/login` ([rest-api.md](rest-api.md) §6);
webová aplikace ji uloží stejně jako po přihlášení. Session se vydá
**jednou** — druhé volání vrátí `null`.

Webová aplikace volá `session.take` po události `shipard:session`
**i při startu**: po uspání profilu nebo pádu procesu WebView se stránka
načítá znovu a událost by propadla.

### 3.9 `auth.external`

Capability `auth.external`. Otevře přihlášení v systémovém prohlížeči
(`ASWebAuthenticationSession`) — poskytovatelé identity přihlášení ve
vloženém WebView odmítají.

Parametry:

```json
{
  "url": "https://firma.example.com/api/v1/_auth/oidc/start?provider=google&native=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM",
  "callbackScheme": "shipard"
}
```

Výsledek:

```json
{ "callbackUrl": "shipard://auth?login=oidc&code=Zk3vT8qLm1" }
```

| Pole | Popis |
|---|---|
| `url` | adresa, která se otevře; `https` **na originu volající stránky** (#177 U84) — jiný origin aplikace odmítne `INVALID_PARAMS`, i kdyby byl mezi povolenými (§2.1) |
| `callbackScheme` | schéma návratové adresy; ve verzi 1 vždy `shipard` |
| `callbackUrl` | adresa, na kterou se systémové okno vrátilo, se vším, co k ní server připojil |

Chyby: `CANCELLED` (uživatel okno zavřel), `INVALID_PARAMS`.

Tvar volání je pevný od první verze. Průběh na serveru a ve webové
aplikaci (#177 U79–U83, [auth.md](auth.md) → OIDC flow):

**Kdo jde přes `auth.external`** (U79). Webová aplikace s capability
`auth.external` pošle mostem každého poskytovatele z `auth.providers`
**kromě Shipard ID** (`shipard-id`). Shipard ID vede na portál hostingu,
který je v aplikaci povolený origin, a zůstává navigací ve WebView —
sdílí tak relaci hostingu (#177 D57). Bez capability se nic nemění:
tlačítko poskytovatele naviguje hlavní rámec jako v prohlížeči.

**Průběh:**

1. Webová aplikace vytvoří `verifier` (32 náhodných bajtů, base64url bez
   zarovnání) a **výzvu** = base64url(SHA-256(`verifier`)) — PKCE S256,
   přesně 43 znaků. `verifier` zůstává v paměti stránky.
2. Zavolá `auth.external` s `url` = `GET /_auth/oidc/start` s parametry
   `provider`, `native` = výzva a nepovinným `return` (návrat po
   přihlášení — `?op_auth=…`, `?app=…`).
3. Server výzvu uloží do transakce přihlášení a přesměruje na
   poskytovatele. Redirect URI k poskytovateli se nemění — jeho
   konfigurace o aplikaci neví. `native` jiného tvaru server ignoruje
   a přihlášení pak končí jako v prohlížeči, mimo aplikaci.
4. Po přihlášení server místo adresy aplikace přesměruje na
   `shipard://auth?login=oidc&code={handoff}` a připojí návratové
   parametry (`&op_auth=…`). Chyba jde na
   `shipard://auth?login_error={kód}` (kódy v [auth.md](auth.md) →
   Chybové kódy). Schéma je pevné, nikdy z požadavku. Na adresu webové
   aplikace jde jen chyba, kdy transakce neexistuje (neznámý `state`).
5. Systémové okno se zavře a most vrátí `callbackUrl`. Webová aplikace
   z ní přečte `code` a vymění ho: `POST /_auth/oidc/exchange` s tělem
   `{code, verifier}`. Server kód vymění jen s `verifier`, jehož otisk se
   rovná uložené výzvě; bez něj nebo s jiným vrací 401 jako u neplatného
   kódu a kód tím propadá.
6. Odpověď je stejná jako u přihlášení heslem; webová aplikace relaci
   uloží a pokračuje jako po návratu od poskytovatele v prohlížeči.

`callbackUrl` s `login_error` ukáže webová aplikace stejnou hláškou jako
`?login_error=` v prohlížeči. `CANCELLED` neukáže nic — přihlašovací
obrazovka zůstává. Ostatní chyby mostu a `callbackUrl` mimo tento tvar
jsou obecná chyba přihlášení.

Připojení účtu pozvánkou (`link-start`) přes most nejde: je vázané na
prohlížeč, ve kterém se pozvánka z e-mailu otevřela ([auth.md](auth.md)).

### 3.10 `hosting.dataSources`

Capability `hosting`. Portál hostingu předá aplikaci seznam zdrojů dat
přihlášeného uživatele (#177 D53, U59–U61). Seznam zná jen hosting
(`GET /_hosting/portal/my-datasources`, [hosting.md](hosting.md) §6)
a aplikace se na hostingu sama nepřihlašuje — při startu kvůli obnově
načte portál ve skrytém WebView.

Parametry:

```json
{
  "items": [
    {
      "dsId": "abcd-efgh-ijkl-mnop",
      "name": "Firma, s.r.o.",
      "url": "https://firma.example.com/app/",
      "role": "admin",
      "stats": { "alerts": 2, "mail": 5, "collected_at": "2026-12-20T09:30:00+01:00" }
    }
  ]
}
```

Výsledek je prázdný objekt `{}`.

| Pole | Popis |
|---|---|
| `items` | **celý seznam** — snímek, ne přírůstek; co v něm není, aplikace ze seznamu tohoto hostingu vyřadí. Nejvýš 1000 položek |
| `dsId` | ID zdroje dat (`xxxx-xxxx-xxxx-xxxx`) |
| `name` | název z evidence hostingu; název a ikonu pro seznam si aplikace bere z veřejného `/_app/info` zdroje dat (D54) |
| `url` | adresa, kterou aplikace otevře; jen `https` |
| `role` | role uživatele ve zdroji dat — `admin` \| `member`, jak ji vrací hosting; neznámá hodnota není chyba |
| `stats` | odznaky u ikony (D54), nebo `null`, když hosting snímek nemá |
| `stats.alerts`, `stats.mail` | počty upozornění a nevyřízené pošty; celé číslo, nebo `null` |
| `stats.collected_at` | kdy hosting počty sebral (ISO 8601 se zónou). Portál odznak ze snímku staršího než hodina nekreslí; aplikace se řídí stejně |

- **Prázdný seznam je platný**: uživatel nemá žádný zdroj dat, nebo se
  odhlásil.
- V seznamu jsou jen zdroje dat, které jdou otevřít. Rozpracované
  požadavky na nový zdroj dat a zdroje dat, od kterých se uživatel
  odpojuje, do něj nepatří.
- Seznam **rozšiřuje povolené originy** (§2.1) o originy adres `url`.

**Kdy webová strana volá** — jen s capability `hosting`:

- portál po každém úspěšném načtení seznamu, i při opakovaném dotazu na
  rozpracované požadavky; stejné seznamy po sobě neodfiltrovává, to dělá
  aplikace,
- odhlášení pošle `{ "items": [] }` — z každého zdroje dat, ne jen
  z hostingu; aplikace volání odjinud odmítne.

Chyby mostu webová strana **tiše ignoruje**: seznam je doplněk aplikace
a portál funguje dál.

Chyby:

| Kód | Kdy |
|---|---|
| `NOT_SUPPORTED` | stránka není portál hostingu, který má aplikace přidaný. Aplikace rozhoduje podle **adresy API zdroje dat stránky** (§1), ne podle originu — na vývojovém serveru sdílí jeden origin víc zdrojů dat |
| `INVALID_PARAMS` | tvar parametrů, adresa mimo `https`, víc než 1000 položek |

Aplikace posuzuje **nejdřív stránku, pak parametry**: od stránky, která
není přidaný hosting, vrací `NOT_SUPPORTED`, aniž seznam čte.

## 4. Události

### `shipard:scan`

Capability `scanner`. Čtečka něco načetla.

```json
{ "peripheralId": "p-3c4d", "kind": "barcode", "data": "8594000123456", "symbology": "ean13", "at": "2026-11-27T10:15:42+01:00" }
```

| Pole | Popis |
|---|---|
| `peripheralId` | čtečka (`peripherals.list`) |
| `kind` | `barcode` \| `rfid` |
| `data` | načtená hodnota jako text |
| `symbology` | typ kódu malými písmeny (`ean13`, `ean8`, `code128`, `qr`, …; seznam není uzavřený), `null`, když ho čtečka nehlásí nebo jde o RFID |
| `at` | čas načtení, ISO 8601 se zónou |

Čtečky v režimu klávesnice fungují i bez aplikace a tuhle událost
neposílají — obrazovka, která je chce číst, je rozpozná sama v proudu
kláves ([frontend.md](frontend.md) → Miniaplikace Kasa).

První odběratel události je prodejní obrazovka kasy (#222): načtený kód
hledá jako EAN, kód nebo SKU položky.

### `shipard:peripheral`

Capability `peripherals`. Změnil se stav periferie.

```json
{ "peripheralId": "p-1a2b", "status": "offline" }
```

`status` má hodnoty jako v `peripherals.list`.

### `shipard:session`

Capability `profiles`. Aplikace má po odemčení novou session. `detail` je
prázdný objekt `{}` — událost je jen zvonek, session si webová aplikace
vezme přes `session.take` (§3.8).

## 5. Tisková úloha

Tisková úloha je záznam na serveru. Ve verzi 1 ji doručuje webová aplikace
přes most (lokální cesta):

```
1. SPA  → server   POST /_print-jobs {kind, printId, recordId, deviceId, role}
                   server najde periferii podle role na záznamu zařízení,
                   složí data podle profilu tiskárny a úlohu uloží
        ← server   {jobId, peripheralId, format, data, warnings}
2. SPA  → most     print.submit {jobId, peripheralId, format, data}
        ← most     {status: "sent"} nebo chyba
3. SPA  → server   POST /_print-jobs/{jobId}/result {status, errorCode}

Zkusit znovu (tatáž úloha):
1. SPA  → server   GET /_print-jobs/{jobId}
        ← server   {jobId, kind, state, peripheralId, format, data, attempts, warnings}
2. SPA  → most     print.submit {jobId, peripheralId, format, data, reprint: true}
3. SPA  → server   POST /_print-jobs/{jobId}/result {status, errorCode}
```

| Pole | Popis |
|---|---|
| `kind` | druh úlohy: `print` (tisk záznamu) \| `test` (zkušební účtenka profilu tiskárny) \| `drawer` (otevření šuplíku); nepovinné, výchozí `print` |
| `printId` | ID tisku z deklarace `prints` ([prints.md](prints.md) §2); jen druh `print` |
| `recordId` | záznam, nad kterým tisk vzniká; jen druh `print` |
| `deviceId` | zařízení, na kterém se tiskne (`info.deviceId`) |
| `role` | role periferie; nepovinné, výchozí `receipt` — ve verzi 1 jiná není |
| `jobId` | UUID úlohy |
| `peripheralId` | periferie zařízení s danou rolí (ID z aplikace, jak ho čeká `print.submit`) |
| `format` | `escpos` \| `pdf`; server ve verzi 1 vydává jen `escpos` |
| `data` | data úlohy v base64, vyrenderovaná při vzniku úlohy |
| `warnings` | varování skládání `[{severity, code, text}]` — např. záložní profil tiskárny (§6) |
| `state`, `attempts` | stav úlohy a počet nahlášených výsledků (jen `GET`) |
| `status` (výsledek) | `sent` \| `failed` |
| `errorCode` | u `failed` kód chyby z `print.submit` (velká písmena, nejvýš 64 znaků); u `sent` se nečte |

- **Stavy na serveru:** `created` → `sent` | `failed`. Úloha bez výsledku
  je pro uživatele „neověřeno“; znovu ji pošle jen vědomou akcí
  (`reprint: true`).
- **Ochrana proti dvojímu tisku** je na obou stranách: aplikace si pamatuje
  posledních 100 `jobId` a stejné ID bez `reprint` odmítne
  (`DUPLICATE_JOB`), server drží stav úlohy.
- **Otevření šuplíku** je také úloha — bez papíru (`kind: "drawer"`).
- **Stav je poslední nahlášený výsledek.** Každé hlášení je jeden pokus
  (`attempts`); Zkusit znovu používá tutéž úlohu, novou nezakládá.
- **`DEVICE_UNKNOWN` tu má HTTP 409, ne 401** jako u podepsaných volání
  (§7.2): `deviceId` je hodnota v těle přihlášeného požadavku a 401 by webová
  aplikace četla jako neplatnou session.
- **Formáty:** `escpos` (účtenková tiskárna) a `pdf`; který aplikace umí,
  říkají capabilities `print.escpos` a `print.pdf`.

Směrování podle role, práva, chybové kódy serveru, úklid starých úloh a tisk
z UI popisuje [prints.md](prints.md) kap. 14, skládání ESC/POS kap. 13; tady
je jen tvar, který prochází mostem.

## 6. Periferie a profily tiskáren

- **Popis periferie** je tvar z `peripherals.list` (§3.5). Serveru ho hlásí
  **nativní část sama** podepsaným `PUT /_devices/self/peripherals`
  v rámci `device.sync`. Webová aplikace periferie nehlásí — endpoint se
  session by dovolil přepsat periferie cizího zařízení a hub bez okna
  webovou aplikaci nemá.
- **Role periferie** (`receipt`) se přiřazuje v Shipardu na záznamu
  zařízení, ne v aplikaci.
- **Katalog profilů tiskáren** je na serveru. Aplikace ho čte podepsaným
  `GET /_devices/printer-profiles`, nabízí v nastavení periferie a ukládá
  si jen `profileId`. Server tak skládá ESC/POS podle vlastních dat, ne
  podle parametrů z aplikace.

Profil tiskárny:

```json
{
  "id": "escpos-80-cp852",
  "name": "ESC/POS 80 mm, CP852",
  "columns": 42,
  "columnsSmall": 56,
  "dotsPerLine": 512,
  "codePage": "cp852",
  "features": ["cut", "drawer"],
  "models": []
}
```

| Pole | Popis |
|---|---|
| `id` | ID profilu, které si aplikace ukládá u periferie |
| `name` | název pro výběr v nastavení periferie |
| `columns` | znaků na řádek běžným písmem |
| `columnsSmall` | znaků na řádek malým písmem (font B) |
| `dotsPerLine` | šířka tisku v bodech |
| `codePage` | kódová stránka textu |
| `features` | co tiskárna umí: `cut` (ořez), `drawer` (šuplík), `qr` (QR kód příkazem tiskárny) |
| `models` | modely, na kterých je profil ověřený — prázdné, dokud ho nikdo na konkrétním modelu neověřil |

Katalog verze 1 má dva profily, oba v kódové stránce CP852 a s funkcemi
`cut` a `drawer` (tiskárna bez nože nebo šuplíku příkaz ignoruje):
`escpos-80-cp852` (42 / 56 znaků, 512 bodů) a `escpos-58-cp852` (32 / 42
znaků, 384 bodů). Šířky jsou data katalogu — aplikace je nemá v kódu.

Neznámé `profileId` u periferie: server použije **záložní profil
`escpos-58-cp852`** (nejužší, vejde se na každou tiskárnu) a úlohu označí
varováním. Skládání ESC/POS na serveru popisuje
[prints.md](prints.md) §13.

## 7. Zařízení ↔ server

Podepsaná volání míří na API zdroje dat aktuální stránky (`info.dataSource`,
§1) a nesou identitu zařízení pro tento zdroj dat (`/api/v1`,
[rest-api.md](rest-api.md) §2). Odpovědi mají
běžnou obálku `{success, data}` / `{success, error}`
([rest-api.md](rest-api.md) §4); tvary níže jsou obsah `data`.

### 7.1 Klíč a podpis

| | |
|---|---|
| Algoritmus | ECDSA P-256 se SHA-256 (`ES256`) |
| Veřejný klíč | SPKI DER v base64 |
| Podpis | DER v base64 |
| Podepisovaný řetězec | `shipard-device-v1\|<účel>\|<deviceId>\|<výzva>` (UTF-8) |
| Uložení klíče | Secure Enclave; kde není (simulátor), Keychain — říká to `info.keyStorage` |

Interoperabilitu podpisu hlídají fixtures z WebCrypto (simulace) a z
CryptoKitu (aplikace) v `tests/Fixtures/Devices/` — klíč a podpisy obou
klientů ověřuje `DeviceKeyTest`.

**Výzva** je 32 náhodných bajtů v base64url. Je jednorázová, platí 60 s
a je vázaná na účel a zařízení; zařízení smí mít nejvýš 5 nevyužitých
platných výzev. Každé podepsané volání potřebuje vlastní výzvu.

**Podepsané volání** nese hlavičky:

| Hlavička | Obsah |
|---|---|
| `X-Shipard-Device` | `deviceId` |
| `X-Shipard-Challenge` | výzva |
| `X-Shipard-Signature` | podpis řetězce s účelem endpointu |
| `X-Shipard-App-Version` | nepovinná: verze aplikace (`info.app.version`) — server si ji u zařízení aktualizuje při každém ověřeném volání; hodnotu mimo tvar verze (nejvýš 40 znaků, číslice, písmena a `. + _ -`) ignoruje |

Session uživatele podepsané volání nenese. Výjimka je registrace: podpis
jde v těle požadavku a volá ji webová aplikace se session administrátora.

### 7.2 Endpointy

| Endpoint | Ověření | Účel výzvy |
|---|---|---|
| `POST /_devices/challenge` | viz níže | — |
| `POST /_devices/register` | session administrátora | `register` |
| `GET /_devices/self` | podpis | `self` |
| `GET /_devices/printer-profiles` | podpis | `printer-profiles` |
| `PUT /_devices/self/peripherals` | podpis | `peripherals` |
| `POST /_devices/enroll-ticket` | session uživatele | — |
| `POST /_devices/enroll` | podpis | `enroll` |
| `POST /_devices/pin-login` | podpis | `pin-login` |
| `POST /_devices/lock` | podpis | `lock` |

**`POST /_devices/challenge`** — tělo `{deviceId, purpose}`, odpověď
`{challenge, expiresIn}` (`expiresIn` v sekundách). Účel `register` vydá
server jen se session administrátora. Ostatní účely jen registrovanému
aktivnímu zařízení, bez session — jinak `DEVICE_UNKNOWN` nebo
`DEVICE_REVOKED` a výzva nevznikne. Šestá nevyužitá výzva zařízení končí
`RATE_LIMITED`.

Přihlášení je u výzvy **nepovinné** (`AuthMiddleware::OPTIONAL`,
`docs/auth.md` → Výjimky): bez hlavičky `Authorization` ji server přijme
anonymně, s hlavičkou ji ověří — neplatná nebo prošlá session je 401 i tady.
Aplikace proto k podepsaným účelům hlavičku neposílá. Podepsaná volání
(`self`, `printer-profiles`, `peripherals`) hlavičku nečtou vůbec;
`/_devices/register` bez session administrátora končí 401 už v middlewaru.

**`POST /_devices/register`** — registrovat smí ve verzi 1 jen
administrátor zdroje dat. Tělo:

```json
{
  "deviceId": "0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10",
  "algorithm": "ES256",
  "publicKey": "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE",
  "challenge": "p3mX0uJ8m1nq2Yb7c5VtR9kLwZ4aQeH6sD0fGiNoPxE",
  "signature": "MEUCIQDf",
  "name": "Pokladna 2",
  "mode": "shared",
  "platform": "ipados",
  "appVersion": "1.0.0",
  "keyStorage": "secureEnclave"
}
```

`deviceId`, `algorithm`, `publicKey` a `signature` jsou výsledek
`device.register`, `platform`, `appVersion` a `keyStorage` z `info`
(`app.version`, `keyStorage`; `appVersion` a `keyStorage` jsou nepovinné),
`name` a `mode` (`personal` | `shared`) zadává administrátor. Odpověď 201:
`{deviceId, name, mode, state}`.

Chyby: `VALIDATION_ERROR` (422, tělo neodpovídá kontraktu — `details` nese
pole), `SIGNATURE_INVALID`, `CHALLENGE_INVALID`, `DEVICE_EXISTS`
a `DEVICE_REVOKED` — zneplatněné `deviceId` se znovu neregistruje (§7.3).
Bez session `UNAUTHORIZED` (401), bez práv administrátora `FORBIDDEN` (403).

**`GET /_devices/self`** — stav registrace:

```json
{
  "mode": "shared",
  "name": "Pokladna 2",
  "state": "active",
  "users": [ { "id": 12, "name": "Jana Nováková" } ],
  "pinPolicy": { "enabled": true, "minLength": 4, "maxLength": 8, "maxAttempts": 5 },
  "autoLockMinutes": 10
}
```

| Pole | Popis |
|---|---|
| `mode` | `personal` \| `shared` |
| `name` | název zařízení ze záznamu v Shipardu |
| `state` | ve verzi 1 vždy `active` — zneplatněné zařízení dostane `DEVICE_REVOKED`; další hodnoty smí přibýt |
| `users` | uživatelé zařazení na zařízení (zamčená obrazovka, §8.3); mimo režim `shared` prázdné |
| `pinPolicy` | politika PINu zdroje dat (§8.5) |
| `autoLockMinutes` | zamčení po nečinnosti v minutách; `null` = bez automatického zamčení |

Pokladnu odpověď nenese — číselník pokladen patří `economy.codebooks`
a kasa ji čte ze záznamu zařízení.

**`GET /_devices/printer-profiles`** — `{profiles: [...]}`, profil viz §6.

**`PUT /_devices/self/peripherals`** — tělo `{peripherals: [...]}` v tvaru
`peripherals.list` (§3.5), vždy **úplný seznam**. Odpověď `{count}` — počet
přijatých periferií. Periferii, která v hlášení chybí, server nemaže, jen
ji označí jako nepřítomnou; přiřazená role zůstává.

**`POST /_devices/enroll-ticket`** — session uživatele, zařízení v režimu
`shared`. Tělo `{deviceId}`, odpověď `{ticket, expiresIn, pinSet}`: lístek
je jednorázový, platí 5 minut (`expiresIn` v sekundách) a je vázaný na
uživatele a zařízení; `pinSet` říká, jestli uživatel už PIN má.

**`POST /_devices/enroll`** — tělo `{ticket, pin}`. Uživatel bez PINu si ho
tím nastaví, uživatel s PINem ho ověří. Odpověď `{status: "enrolled"}`.

**`POST /_devices/pin-login`** — tělo `{userId, pin}`, odpověď
`{token, expires_at, user}` v tvaru `POST /_auth/login`.

**`POST /_devices/lock`** — tělo `{userId}`, odpověď `{invalidated}` —
počet session uživatele na tomto zařízení, které server zneplatnil.

### Chybové kódy

| Kód | HTTP | Kdy |
|---|---|---|
| `DEVICE_UNKNOWN` | 401 | server zařízení s tímto `deviceId` nezná |
| `DEVICE_REVOKED` | 403 | zařízení je zneplatněné |
| `DEVICE_EXISTS` | 409 | registrace `deviceId`, které už je aktivní |
| `CHALLENGE_INVALID` | 401 | výzva neexistuje, vypršela, už byla použitá, nebo patří jinému účelu či zařízení |
| `SIGNATURE_INVALID` | 401 | podpis nesedí, nebo klíč není P-256 |
| `TICKET_INVALID` | 401 | lístek neexistuje, vypršel, už byl použitý, nebo patří jinému zařízení |
| `PIN_DISABLED` | 403 | zdroj dat nemá PIN zapnutý |
| `PIN_POLICY` | 422 | nový PIN neodpovídá politice |
| `PIN_INVALID` | 401 | PIN nesouhlasí; `details.attemptsLeft` = zbývající pokusy |
| `PIN_LOCKED` | 403 | vyčerpané pokusy — dál jen plné přihlášení |
| `USER_NOT_ENROLLED` | 403 | uživatel není na tomto zařízení zařazený |
| `RATE_LIMITED` | 429 | příliš mnoho nevyužitých výzev, nebo překročený limit požadavků zařízení — 120 za minutu na `deviceId` ([rest-api.md](rest-api.md) §11); `details` nese `_retry_after` v sekundách |

Chyby ověření podpisem nenesou podrobnosti, které by pomohly hádat.

### 7.3 Registrace

```
admin v Shipardu: „Registrovat toto zařízení“ (název, režim)
1. SPA → server   POST /_devices/challenge {deviceId, purpose: "register"}
2. SPA → most     device.register {challenge}
3. SPA → server   POST /_devices/register {… výsledek kroku 2, name, mode, platform, appVersion}
4. SPA → most     device.sync
```

Po kroku 4 vrací `info` nový režim. Zneplatnění je konečné: nová
registrace téhož zařízení v tomto zdroji dat znamená nové `deviceId`
a nový záznam; registrace v jiných zdrojích dat zůstávají.

## 8. Profily, zařazení, PIN, zamčení

Platí pro režim `shared`. Sdílené pracoviště patří jednomu zdroji dat.

### 8.1 Profil

Profil je uživatel na tomto zařízení s **vlastním úložištěm WebView**
(oddělené cookies a `localStorage`). Aktivní je jeden profil. Aplikace
drží živých jen několik WebView, ostatní uspí — uspaný profil se při
návratu načítá znovu, proto webová aplikace volá `session.take` i při
startu.

### 8.2 Zařazení

Uživatel se na zařízení zařadí sám, jedním plným přihlášením:

```
1. plné přihlášení v novém profilu (heslo nebo auth.external)
2. SPA: info říká mode = shared a profile.userId = null
3. SPA → server   POST /_devices/enroll-ticket {deviceId}
4. SPA → most     device.enroll {ticket, user, pinSet}
5. aplikace: nativní dialog PINu
6. aplikace → server   POST /_devices/enroll {ticket, pin}   (podpis)
```

PIN je jeden na uživatele a platí na všech zařízeních, kde je zařazený —
proto druhé zařazení PIN jen ověřuje. Administrátor může uživatele ze
zařízení odebrat.

### 8.3 Odemčení

```
1. zamčená obrazovka: uživatelé z GET /_devices/self
2. uživatel zadá PIN v nativním UI
3. aplikace → server   POST /_devices/challenge, POST /_devices/pin-login (podpis)
4. aplikace podrží session pro profil
5. aplikace → SPA   událost shipard:session
6. SPA → most       session.take
```

PIN ověřuje server spolu s klíčem registrovaného zařízení a jen pro
uživatele zařazené na tomto zařízení.

### 8.4 Zamčení

Spouští ho `session.lock` z webové aplikace, tlačítko v aplikaci nebo
nečinnost (`autoLockMinutes`). Aplikace zavolá `POST /_devices/lock`
a server zneplatní session uživatele s `device_id` tohoto zařízení —
aplikace k tomu nepotřebuje aktuální token, který webová aplikace
průběžně mění. WebView profilu zůstává v paměti pod nativním zámkem.

### 8.5 Session a politika PINu

- **Session** nese `auth_method` (`local`, `oidc`, `pin`, `emergency`)
  a `device_id`. Vynucení plného ověření u citlivých akcí přijde později.
- **Politika PINu** je v auth politice zdroje dat ([auth.md](auth.md)),
  klíč `auth.pin` v `main.json`:

  | Klíč | Výchozí | Popis |
  |---|---|---|
  | `enabled` | `false` | PIN se musí ve zdroji dat výslovně zapnout |
  | `minLength` | 4 | nejmenší počet číslic |
  | `maxLength` | 8 | největší počet číslic |
  | `maxAttempts` | 5 | po tolika chybách na zařízení `PIN_LOCKED` — dál jen plné přihlášení |

## 9. Bezpečnost

| Hrozba | Ochrana |
|---|---|
| XSS ve webové aplikaci | most je úzký — žádné soubory, síť jen k periferiím nastaveným v aplikaci; PIN nikdy neprochází JS |
| Vyzrazený PIN | platí jen na registrovaném zařízení a jen pro uživatele na něm zařazené; počet pokusů omezuje server |
| Zařízení bez dozoru | zamčení zneplatní session na serveru, ne jen zakryje okno |
| Odcizené zařízení | administrátor zařízení zneplatní; klíč uložený v Secure Enclave nejde ze zařízení vynést |
| Propojení zdrojů dat přes zařízení | identita zařízení je pro každý zdroj dat jiná (§1) |
| Přehrání požadavku | výzva je jednorázová, platí 60 s a je vázaná na účel a zařízení |
| Cizí stránka v aplikaci | most jen pro povolené originy, jen v hlavním rámci, původ se kontroluje u každého volání |
| Podvržený seznam zdrojů dat | `hosting.dataSources` přijme aplikace jen od portálu hostingu, který si uživatel přidal a jehož origin potvrdil; zdroj dat ze seznamu jiný hosting ani jiný zdroj dat nepřidá |
| Rozšíření povolených originů seznamem | seznam přidává jen originy `https` a jen hosting, kterému uživatel věří; smazáním hostingu jeho originy zanikají. Most v povoleném originu je dál úzký (první řádek) a identita zařízení je pro každý zdroj dat jiná |
| Odposlech a podvržení stránky po cestě | povolené originy jsou jen `https`, i ve vývojovém sestavení |
| Zachycený kód z `auth.external` | kód z návratové adresy server vymění jen s `verifier`, který zná stránka, jež přihlášení začala (§3.9); jiná aplikace nebo stránka ho bez něj nevymění a neúspěšný pokus kód zneplatní |
| Cizí aplikace na schématu `shipard` | aplikace schéma v systému **neregistruje** — návrat zachytí jen systémové přihlašovací okno, které otevřela; kdyby si schéma zaregistroval někdo jiný, dostane nanejvýš kód bez `verifier` |
| Přihlášení přes most na cizí server | `auth.external` otevře jen adresu na originu volající stránky |
| Doplňky prohlížeče čtoucí session | do aplikace nejdou instalovat |

## 9a. Simulace pro vývoj

Webová aplikace má simulaci mostu v prohlížeči (#177 D29, upřesnění
U11–U13; kód `frontend/src/native/mock/`, popis v
[frontend.md](frontend.md) → Nativní most). Slouží vývoji a testům webové
strany a serveru bez aplikace a bez tiskárny; **do produkce nepatří**
a skutečný most má vždy přednost.

**Zapnutí.** Příznak `shpd_native_mock = "1"` v `localStorage`, který
nastavuje stránka Most ve vývojářském dashboardu (`/_dev/bridge` existuje
jen ve vývoji a sdílí origin s aplikací). Kód simulace je samostatný chunk
načtený jen při zapnutém příznaku a jen když `window.shipardNative`
neexistuje. Zapnutá simulace je v aplikaci vždy vidět (pruh a panel).
Režim serveru `/_app/info` nevystavuje, simulace se podle něj neřídí.

**Hodnoty jen pro vývoj.** Simulace hlásí `platform: "mock"`
a `keyStorage: "mock"` a nese značku `window.shipardNative.__mock === true`.
Server je u zařízení přijímá (task 3); aplikace je nikdy nepošle.

| Metoda / událost | Simulace |
|---|---|
| `info` | podle kontraktu; `dataSource` = `location.origin` + adresa API stránky, `profile` vždy `null` |
| `device.register` | **skutečný** klíč ECDSA P-256 z WebCrypto a podpis podle §7.1 — server ho ověří stejně jako u aplikace |
| `device.sync` | podepsané `GET /_devices/self` a `PUT /_devices/self/peripherals` (dvě výzvy, účely `self` a `peripherals`, hlavička `X-Shipard-App-Version`); režim z odpovědi si uloží. Potom stáhne katalog profilů tiskáren podepsaným `GET /_devices/printer-profiles` (účel `printer-profiles`) — jeho selhání synchronizaci neshodí. Chyby: `NETWORK_ERROR`, `SERVER_ERROR` s `details {status, code}`, `DEVICE_UNKNOWN` → `NOT_REGISTERED`, `DEVICE_REVOKED` smaže identitu tohoto zdroje dat |
| `peripherals.list` | tiskárna `mock-receipt` (`profileId: "escpos-80-cp852"`), čtečka `mock-scanner` (`reads: ["barcode", "rfid"]`) a druhá, úzká tiskárna `mock-receipt-58` (`profileId: "escpos-58-cp852"`) — na dvou tiskárnách jde vyzkoušet jedinečnost role Účtenky |
| `print.submit` | kontrola parametrů a limitů jako aplikace (`INVALID_PARAMS`, `PAYLOAD_TOO_LARGE`, `PERIPHERAL_NOT_FOUND`, `UNSUPPORTED_FORMAT`, `DUPLICATE_JOB` s pamětí 100 `jobId`); tiskárna ve stavu `offline` vrací `PERIPHERAL_UNAVAILABLE`, ve stavu `error` `PRINTER_ERROR` s `details.paperOut: true`; místo tisku náhled účtenky. `TIMEOUT` simulace nevyrábí |
| `shipard:scan`, `shipard:peripheral` | z ovládacího panelu simulace |
| `hosting.dataSources` | capability `hosting`; přijme seznam **z jakékoli stránky** — simulace hosting nerozlišuje, `NOT_SUPPORTED` kvůli stránce nevrací. Tvar kontroluje validátorem (`INVALID_PARAMS`), poslední seznam s časem a zdrojem dat stránky si uloží do `localStorage` (`shpd_native_mock_hosting_list`) a stránka Most ho ukáže (#177 U65) |
| `device.enroll`, `session.lock`, `session.take` | `NOT_SUPPORTED` — doplní task 6 |
| `auth.external` | `NOT_SUPPORTED` a capability `auth.external` simulace **nehlásí** (#177 U83): okno prohlížeče se na `shipard://` nevrátí, přihlášení v simulaci proto jde navigací jako v prohlížeči. Stránka Most má ruční zkoušku rozboru `callbackUrl`; celý průběh se ověřuje v aplikaci |

- **Identita je pro každý zdroj dat zvlášť** (§1): `deviceId` a klíč jako
  JWK v `localStorage` pod klíčem `shpd_native_mock_device:<adresa API>`.
  Ve vývoji sdílejí všechny zdroje dat jeden origin — bez adresy v klíči by
  si je simulace pletla. Klíč v `localStorage` je čitelný pro JS; proto jen
  vývoj.
- **Zabezpečený kontext.** WebCrypto (`crypto.subtle`) prohlížeč nabízí jen
  na `https`, `localhost` a `127.0.0.1`. Na vývojovém serveru přes
  `http://<privátní adresa>` simulace klíč nemá: `info` vrací `deviceId`,
  ale capability `device` chybí a `device.register` i `device.sync` končí
  `NOT_SUPPORTED`. Registraci proti serveru zkoušej přes **https vstup
  vývojového serveru** (`https://<IP>/<ID>/app/` se self-signed
  certifikátem, nebo `https://<jméno>/…`, #183 — zapnutí
  `docs/dev/linux-install.md` oddíl 6, přepnutí tlačítkem s adresou
  v pruhu dashboardu); ve WSL přes `http://localhost/`. Identita
  simulovaného zařízení je vázaná na origin — každý vstup má vlastní.
- Registrované zařízení po přepnutí stavu periferie v panelu samo
  synchronizuje (aplikace sync spouští při změně periferií, §3.3).
- **Profily pro náhled jsou ze serveru** (#177 U43): šířky řádku a kódovou
  stránku bere simulace z katalogu staženého při synchronizaci (po novém
  načtení stránky si ho registrovaná simulace stáhne znovu). Vestavěná
  kopie obou profilů platí jen do registrace a když se katalog stáhnout
  nepovede; panel říká, odkud profily jsou.

### Náhled ESC/POS

Simulace a stránka Most ukazují místo tisku **náhled** — z bajtů úlohy
čitelnou účtenku. Náhled je čistá funkce ve frontendu nad pevnou
podmnožinou příkazů; `EscPosRenderer` na serveru ([prints.md](prints.md)
§13) v ní zůstává — hlídají to společné vzory `tests/Fixtures/EscPos/`,
které skládá server a čte náhled. Kdo podmnožinu opustí, musí náhled
rozšířit i s testem.

| Příkaz | Bajty | Náhled |
|---|---|---|
| inicializace | `ESC @` | reset stylu a kódové stránky |
| odřádkování | `LF` | nový řádek |
| posun o n řádků | `ESC d n` | n prázdných řádků |
| zarovnání | `ESC a n` | `left` / `center` / `right` |
| tučně | `ESC E n` | `bold` |
| režim tisku | `ESC ! n` | bit 0 = malé písmo (`font: small`, šířka `columnsSmall`), bit 3 = tučně, bity 4 / 5 = dvojitá výška / šířka — nastavuje vše najednou, jako tiskárna |
| velikost | `GS ! n` | `size` `{w, h}` |
| zrušení dvoubajtových znaků | `FS .` | bez výstupu |
| kódová stránka | `ESC t n` | přepne dekódování |
| ořez | `GS V …` | značka `cut` |
| QR | `GS ( k …` (uložení dat funkce 80, tisk funkce 81) | značka `qr` s obsahem |
| šuplík | `ESC p …` | značka `drawer` |

Neznámý příkaz dá značku `unknown` s hex bajty a dekódování pokračuje.

Čísla kódových stránek pro `ESC t n` (číslování Epson):

| `codePage` profilu | `n` |
|---|---|
| `cp852` | 18 |
| `windows-1250` | 45 |

## 10. Stav implementace

| Část | Task | Stav |
|---|---|---|
| Kontrakt (tento dokument) | 1 — `tasks/native-bridge-contract.md` | hotovo |
| Most ve frontendu, simulace mostu, testovací stránka v `/_dev/` | 2 — `tasks/native-frontend-bridge.md` | hotovo |
| `core.devices`, registrace, podepsaná volání, hlášení periferií | 3 — `tasks/native-devices-registration.md` | hotovo — `challenge`, `register`, `self`, `self/peripherals`; `self` vrací `users: []` (task 6) |
| Skládání ESC/POS, katalog profilů tiskáren, účtenka prodejky | 4a — `tasks/native-escpos-render.md` | hotovo — `GET /_devices/printer-profiles`, `EscPosRenderer`, tisk `docs.cashRegister.receiptPos`, náhled s `FS .` a `ESC !` ([prints.md](prints.md) §13) |
| Tiskové úlohy, směrování podle role, tisk z UI | 4b — `tasks/native-print-jobs.md` | hotovo — `POST /_print-jobs`, `GET /_print-jobs/{jobId}`, `POST …/result`, akce Tisk na účtenkovou tiskárnu, Zkušební tisk a Otevřít šuplík, přehled Tiskové úlohy ([prints.md](prints.md) kap. 14) |
| Aplikace pro macOS, iPadOS a iOS (`shipard_app:apple/`) | 5 | rozpracováno — 5a `shipard_app:tasks/apple-phase1.md` hotovo (okno s WebView, most s `info`, identita v Secure Enclave, `device.register`, `device.sync`; ověřeno na Macu, iPadu a iPhonu 2026-11-29); 5b síťové tiskárny a 5c Bluetooth a čtečky neimplementováno |
| Profily, zařazení, PIN, zamčení | 6 | neimplementováno |
| `auth.external` — přihlášení přes systémový prohlížeč | 7 | 7a `tasks/native-auth-external.md` — kontrakt, server a webová strana: hotovo (`src/Core/Auth/NativeHandoff.php`, `frontend/src/native/externalAuth.js`, `docs/auth.md`, `docs/frontend.md` kap. 13.5); 7b `shipard_app:tasks/apple-auth-external.md` — aplikace pro Apple: neimplementováno |
| Vydávání (App Store, notarizace, aktualizace) | 8 | neimplementováno |
| Seznam zdrojů dat v aplikaci (#177 D50–D58) | 9 | 9a `tasks/native-data-sources-list.md` hotovo — kontrakt (`hosting.dataSources`, povolené originy, vyhrazené zkratky) a webová strana: portál předává seznam, odhlášení ho maže, simulace a stránka Most ([frontend.md](frontend.md) → Nativní most); 9b `shipard_app:tasks/apple-data-sources.md` — aplikace pro Apple: neimplementováno, začíná po 9a |

## 11. Historie změn

| Verze | Datum | Změna |
|---|---|---|
| 1 | 2026-11-27 | První verze: #177 D21–D32, upřesnění U1–U10, U16, U20. |
| 1 | 2026-11-27 | Identita a registrace zařízení pro každý zdroj dat zvlášť, `info.dataSource` (#177 D33); `DEVICE_UNKNOWN` se na mostu hlásí jako `NOT_REGISTERED`. Před implementací klienta, verze beze změny. |
| 1 | 2026-11-27 | Oddíl Simulace pro vývoj (§9a, #177 U11–U13): hodnoty `mock` u `platform` a `keyStorage`, podmnožina ESC/POS pro náhled a čísla kódových stránek pro `ESC t` (18, 45). Webová strana mostu hotová (task 2). Verze beze změny. |
| 1 | 2026-11-27 | Nepovinná hlavička `X-Shipard-App-Version` u podepsaných volání (§7.1, #177 U25) — verze aplikace na záznamu zařízení se jinak po registraci neměla jak aktualizovat. Před implementací klienta, verze beze změny. |
| 1 | 2026-11-27 | Nepovinné pole `keyStorage` v těle `POST /_devices/register` (§7.2, #177 U24) a výčet chyb registrace. Před implementací klienta, verze beze změny. |
| 1 | 2026-11-27 | Server pro zařízení hotový (task 3): modul `core.devices`, endpointy `challenge`, `register`, `self`, `self/peripherals`, Nastavení → Zařízení s panelem Toto zařízení. Kontrakt beze změny. |
| 1 | 2026-11-27 | Volání zařízení mají vlastní limit požadavků (120 za minutu na `deviceId`, strop na IP adresu) — `RATE_LIMITED` u §7.2 doplněno. Verze beze změny. |
| 1 | 2026-11-28 | Skládání ESC/POS na serveru hotové (task 4a, #177 U27–U35): profil tiskárny má nové pole `columnsSmall` (§6, přidání pole verzi nemění), katalog dvou profilů 42 / 56 a 32 / 42 znaků, záložní profil `escpos-58-cp852`, endpoint `GET /_devices/printer-profiles`; podmnožina náhledu rozšířená o `FS .` a `ESC !` (§9a). Verze beze změny. |
| 1 | 2026-11-28 | Tiskové úlohy hotové (task 4b, #177 U36–U43): `POST /_print-jobs` má nové pole `kind` (`print` \| `test` \| `drawer`, výchozí `print`) a nepovinnou `role` (výchozí `receipt`), odpověď nese `warnings`; nový `GET /_print-jobs/{jobId}` pro Zkusit znovu (§5). Simulace: druhá tiskárna `mock-receipt-58`, `PRINTER_ERROR` u tiskárny ve stavu `error`, katalog profilů ze serveru (§9a). Přidání polí a endpointu verzi nemění. |
| 1 | 2026-11-28 | Platforma `ios` (iPhone, #177 D41) — přidání hodnoty výčtu verzi nemění (§2.4). Před implementací klienta, verze beze změny. |
| 1 | 2026-12-20 | Seznam zdrojů dat v aplikaci (#177 D50–D58, U59–U65): nová metoda `hosting.dataSources` a capability `hosting` (§2.5, §3.10) — přidání metody a capability verzi nemění (§2.4). Povolené originy se skládají ze seznamu aplikace a jsou jen `https`, ruční `http` adresy zanikly (§2.1, mění D37); zdroj dat mimo hosting je ve verzi 1 (§1); navigace mezi zdroji dat v témže okně (§2.1) — chování aplikace, verze beze změny. Nový §2.7 Vyhrazené klávesové zkratky. Před implementací klienta. |
| 1 | 2026-12-20 | Webová strana seznamu zdrojů dat hotová (task 9a): `frontend/src/native/hostingList.js`, portál a odhlášení, simulace s capability `hosting` a karta na stránce Most (§9a). Kontrakt beze změny. |
| 1 | 2026-12-20 | `auth.external` — průběh na serveru a ve webové aplikaci (§3.9, #177 U79–U84): parametr `native` startu (výzva PKCE S256), návrat na `shipard://auth?login=oidc&code=…` nebo `?login_error=…`, výměna kódu s `verifier`, přes most jdou všichni poskytovatelé kromě Shipard ID; `url` jen na originu volající stránky (zpřísnění — dosud povolený origin). Tři řádky v §9. Tvar volání metody se nemění, před implementací klienta, verze beze změny. |
| 1 | 2026-12-20 | Server a webová strana `auth.external` hotové (task 7a): `NativeHandoff` a sloupec `native_challenge` transakce, `frontend/src/native/externalAuth.js` a přihlašovací obrazovka, karta rozboru `callbackUrl` na stránce Most (§9a). Kontrakt beze změny. |
| 1 | 2026-12-21 | ⌘B / Ctrl+B patří webové aplikaci (§2.7, #218 D218 — skrytí sidebaru); aplikace zkratku nepoužije. Seznam vyhrazených zkratek se nemění, verze beze změny. |
| 1 | 2026-12-24 | První obrazovka nad mostem mimo Nastavení — prodejní obrazovka kasy (#222): čte `deviceId` z `info` jako nápovědu pro výběr kasy (§3.1) a odebírá `shipard:scan` (§4); čtečku v režimu klávesnice čte z kláves sama. Kontrakt beze změny. |

---

[← docs/README.md](README.md) · [services.md](services.md) · [rest-api.md](rest-api.md)
