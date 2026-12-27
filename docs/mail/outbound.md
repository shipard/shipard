# Odchozí pošta — fronta, transporty, senders

Obecná služba odchozí pošty — modul jádra **`core.mailOutbound`**: fronta
v DB s logem doručení, per-sender SMTP transporty a relay fallback. Používá ji auth
flow (pozvánky, reset hesla — Fáze 0b) a odesílání dokladů (Odeslaná
pošta, [sent.md](sent.md)), později alerty. Spec: `tasks/mail-outbound.md`
(rozhodnutí D22–D27). Na dev a testovacích serverech chrání skutečné
příjemce [pojistka](#pojistka-odchozí-pošty-mailsafety) (`mail.safety`, #95).

## Modul `core.mailOutbound`

Odchozí pošta je samostatný modul jádra se závislostí jen na `core.system`.
Má ho každý zdroj dat s agendou pošty (`core.mail` na něm závisí) **i zdroj
dat hostingu** (`install.hosting`) — pozvánky a obnova hesla účtů portálu
potřebují frontu, agendu pošty ne.

| Co | Kde |
|---|---|
| Tabulky `core_mail_outbox`, `core_mail_outbox_log`, `core_mail_senders` | `modules/core/mailOutbound/tables/` |
| Viewer Odesílatelé pošty (`core.mail.senders`), stránka Odchozí pošta (`mail.defaultFrom`) | `module.jsonc`, `src/SendersViewer.php` |
| Příkazy `mail-outbox-run`, `mail-outbox-retry`, `mail-send-test` | `src/Command/` |
| Úloha cronu `mail-outbox-run` (slot `minute`, `order` 100 — první ve slotu) | `module.jsonc` → `cronJobs` |
| Upozornění `core.mail.outbox_health`, katalog `core.mail.safetyActions` | `module.jsonc` |
| Služba, transporty, pojistka | jádro — `src/Core/Mail/` |

**Jména se nezměnila.** Tabulky, viewer, upozornění, katalog a klíč
nastavení nesou `core_mail_*` / `core.mail.*` / `mail.*` z doby, kdy odchozí
pošta patřila modulu `core.mail` — vědomá výjimka z pojmenování
`{skupina}_{modul}_`, bez migrace dat (`docs/table-definitions.md` § 1).
Nové věci modulu se jmenují po něm (`core.mailOutbound.viewerDetailLabels`).

Co služba umí navíc, říkají **aktivní moduly zdroje dat**
(`MailServiceFactory`):

- **Přílohy zprávy** jen se zapnutým `core.attachments`. Modul odchozí
  pošty na něm nezávisí; zpráva s přílohou ve zdroji dat bez něj skončí
  chybou složení zprávy (`MailComposeException`), nikdy tichým vynecháním.
  Pozvánka ani obnova hesla přílohy nemají.
- **Posluchače výsledku transportu** deklarují moduly —
  [níže](#posluchač-výsledku-transportu).

## Architektura

```
volající (auth, alerty, …)
    │  OutboundMessage
    ▼
MailOutboxService ──── enqueue / enqueueAndSend ───▶ core_mail_outbox
    │ attemptSend / processQueue                        │
    ▼                                                   ▼
MailComposer                                     core_mail_outbox_log
    ▼                                                (řádek per pokus)
MailSafetyGuard — výsledná pojistka zdroje dat: beze změny / jiná obálka / nic
    ▼
TransportResolver ──▶ SMTP
    ├─ hit v core_mail_senders → custom SMTP (heslo přes DsSecretCipher)
    └─ miss → relay z konfigurace (DS main.json ?? server.json)
```

Třídy žijí v `src/Core/Mail/` (`Shipard\Core\Mail`), wiring dělá
`MailServiceFactory::create($dsConfig, $db)` — jediné místo, kde se mergí
relay konfigurace (DS override ?? server default), kde služba dostane
výslednou pojistku zdroje dat (`MailSafetyConfig::forDataSource()`) a kde
se podle aktivních modulů připojí přílohy a posluchači. Volající, který má
`ModulePathResolver` (API), ho předá čtvrtým parametrem; ostatním si ho
továrna složí ze `server.json`.

- **Kdo posílá** rozhoduje volající: explicitní `from` v `OutboundMessage`,
  jinak DS default ze settings klíče **`mail.defaultFrom`** (Nastavení →
  Pošta → Odchozí pošta). Bez obojího enqueue vyhodí validační chybu.
- **Kudy** rozhoduje `TransportResolver` lookupem from adresy
  v `core_mail_senders` (case-insensitive, jen `is_active`). Hit → SMTP
  senderu, label v logu `sender:{id}`. Miss → relay, label `host:port`.
  Žádný relay → pokus selže s jasnou hláškou (zpráva zůstává ve frontě).

### Příjemci, kopie, jméno odesílatele

`OutboundMessage` nese vedle adresy odesílatele i jeho jméno a víc příjemců:

| Pole | Sloupec outboxu | Význam |
|------|-----------------|--------|
| `to` (`string` \| seznam) | `email_to` | „Komu“ — jedna adresa nebo seznam |
| `cc` (seznam) | `email_cc` | kopie; prázdné = NULL |
| `fromName` | `email_from_name` | jméno v hlavičce From; o transportu dál rozhoduje jen adresa |

Seznamy se ukládají jako text s adresami oddělenými čárkou — skládá a rozebírá
ho výhradně `Shipard\Core\Mail\AddressList` (duplicitní adresy bez ohledu
na velikost písmen jen jednou). `enqueue` validuje každou adresu zvlášť
a zprávu s neplatnou adresou odmítne celou (`MailValidationException`);
ze jména odesílatele odstraní konce řádků. Volající s jednou adresou
v `to` fungují beze změny.

### Odesílatel záznamu (`SenderResolver`)

Odeslání záznamu (doklad, #90 D39) nevolí adresu volným textem — smí jen
z **povolených adres**: `mail.defaultFrom` a `email_from` aktivních
záznamů `core_mail_senders` (`AllowedSenders`). Z jiné adresy by pošta
neprošla SPF / DKIM domény.

`SenderResolver::resolve($table, $record, $chosen)`:

1. adresa zvolená při odeslání (dialog, CLI) — mimo povolené adresy
   `SENDER_NOT_ALLOWED`;
2. odesílatel podle záznamu — `RecordSenderProvider` registrovaný pro
   tabulku (`recordSenderProviders` v `module.jsonc`, jeden na tabulku).
   Doklady: `NumberSeriesSenderProvider` čte volbu „Odesílat z“ na číselné
   řadě (`docs_core_number_series.email_from`, NULL = automaticky). Uložená
   adresa, která už není povolená, je `SENDER_NOT_ALLOWED` — žádný tichý
   přechod na výchozí;
3. `mail.defaultFrom`;
4. jinak `NO_SENDER`.

Jméno odesílatele: podle záznamu (číselná řada `email_from_name`), jinak
název vlastní firmy (osoba s `is_own`), jinak žádné. Neúspěch není výjimka
— `SenderResolution` nese `errorCode` a text z cfgItemu
`core.mail.sendLabels`, návrh odeslání ho ukáže uživateli.

`GET /_mail/sender-addresses` → `{addresses: [{email, source: default|sender}],
default}` — nabídka povolených adres pro dialog Odeslat. Smí ji číst
**každý přihlášený uživatel**, i když tabulka odesílatelů je jen pro
správce (viz Práva níže): odpověď nese jen adresy, nic ze SMTP nastavení,
a bez ní by ne-správce doklad neodeslal.

## Práva

Fronta (`core_mail_outbox`), její log (`core_mail_outbox_log`) a odesílatelé
(`core_mail_senders`) jsou **jen pro správce** — `adminOnly` v definici
tabulky, takže generické CRUD, viewer i formulář vrací ne-správci 403
`FORBIDDEN_ADMIN_ONLY` a položky v Nastavení nevidí:

- **Fronta a log**: tělo zprávy pozvánky a obnovy hesla nese do odeslání
  odkaz s tokenem v čitelné podobě (v `core_system_auth_tokens` je jen
  hash); po odeslání ho fronta odstraní — viz
  [Jednorázový obsah zprávy](#jednorázový-obsah-zprávy-220-d5-d9).
- **Odesílatelé**: záznam určuje, kudy pošta odchází; vlastní odesílatel
  s cizím SMTP by odchozí poštu přesměroval.

Výjimky, které tabulky nečtou přes generické API:

| Cesta | Kdo | Proč |
|---|---|---|
| `GET /_mail/sender-addresses` | každý přihlášený | Nabídka adres pro dialog Odeslat — jen adresy (`AllowedSenders`) |
| Výsledek transportu v Odeslané poště (`SentMessageTransportInfo`) | kdo smí číst zprávu | Čte frontu službou; ukazuje stav a pokusy, ne tělo jiné zprávy |
| `POST /_mail/senders/{id}/password` | jen správce (session) | Jediný zápis hesla odesílatele |

Kód, který ne-správci něco z těchto tabulek ukazuje, je čte **službou**
a vrací jen to, co potřebuje — `adminOnly` se kvůli němu neodebírá.
Platí to i pro nové čtenáře: fronta je úložiště těl zpráv včetně
jednorázových odkazů, ne agenda pro uživatele.

## Konfigurace

### Relay (server default + DS override)

Klíč `mail.relay` — stejná struktura v `/etc/shipard/server.json`
(default pro všechny DS) i v DS `config/main.json` (override, vyhrává
celý objekt, ne per-pole):

```json
{
    "mail": {
        "relay": {
            "host": "relay.example.com",
            "port": 587,
            "security": "starttls",
            "username": "shipard",
            "password": "…"          // jen v server.json — u DS je heslo v secrets/mail-relay.password
        }
    }
}
```

- `security`: `starttls` (587, default) | `tls` (implicitní TLS, 465) |
  `none` (bez šifrování — lokální Postfix `localhost:25`).
- `port` default 587, `username`/`password` volitelné.
- Heslo v `server.json` je plaintext (soubor root `0600`, spravuje ho
  provozovatel). U zdroje dat `password` do `main.json` nepatří — žije
  v `secrets/mail-relay.password` (`shpd-ds ds-secret set
  mail-relay.password`, skrytý dotaz nebo stdin; #126 D2,
  [operations/secrets.md](../operations/secrets.md) §5); `ds-upgrade` staré
  heslo z `main.json` přesune. Ostatní klíče `mail.relay` zůstávají
  v `main.json`. `doctor` varuje u relay s `username` bez hesla.
- Lokální Postfix není vyžadován (frontu drží aplikace), ale zůstává
  podporovaný jako `{"host": "localhost", "port": 25, "security": "none"}`.

### Senders (per-from SMTP)

Tabulka `core_mail_senders` — Nastavení → Pošta → Odesílatelé pošty.
Zpráva s from adresou aktivního senderu odchází jeho SMTP serverem —
typicky účet zákazníka v Google Workspace: zpráva projde SPF/DKIM
domény a uvidí ji uživatel v Odeslané poště.

**Google Workspace app password:**

1. Účet musí mít zapnuté 2-Step Verification.
2. <https://myaccount.google.com/apppasswords> → vytvořit App password.
3. Sender: `email_from` = adresa účtu, `smtp_host` = `smtp.gmail.com`,
   port 587, security `starttls`, `smtp_username` = adresa účtu.
4. Heslo nastavit akcí **Nastavit heslo** v detailu senderu (nebo
   `POST /_mail/senders/{id}/password`, admin session).

`password_enc` je `encrypted_text` + `sensitive`: generické API ho nikdy
nevrací ani nepřijme (400 `SENSITIVE_COLUMN`), v DB je šifrované
per-DS klíčem (`DsSecretCipher`, viz `docs/operations/secrets.md`).
Jediná cesta zápisu je dedikovaný endpoint.

## Pojistka odchozí pošty (`mail.safety`)

Dev a testovací servery pracují s kopiemi ostrých dat — se skutečnými
adresami partnerů. Pojistka (#95) zajistí, že pošta z takového serveru
skutečným příjemcům nedojde. Nastavuje se na serveru
(`/etc/shipard/server.json`, vedle `mail.relay`) a **zdroj dat ji smí jen
zpřísnit** — vlastní sekcí `mail.safety` v `main.json` nebo režimem
převodu (§ Pojistka zdroje dat níže, #191 D32, D33). Povolit ji zdroj dat
nemůže: kopie ostrého zdroje si může přinést vlastní relay i odesílatele
s vlastním SMTP, pojistku serveru ne.

```json
{
    "mail": {
        "relay": { "host": "relay.example.com" },
        "safety": {
            "mode": "redirect",
            "redirectTo": "testy@example.com",
            "allow": ["@example.com", "jan@example.org"]
        }
    }
}
```

| Režim | Co se stane |
|-------|-------------|
| `off` | pošta odchází beze změny |
| `redirect` | všichni příjemci (Komu, Kopie, skrytá kopie) → jedna adresa `redirectTo` |
| `allowlist` | povolené adresy zůstanou na svých místech; ostatní nahradí jedna `redirectTo` v „Komu“, bez `redirectTo` vypadnou; nezbude-li nikdo, zpráva se zachytí jako u `drop` |
| `drop` | nic neodejde |

`redirectTo` je povinné pro `redirect` a volitelné pro `allowlist`.
`allow` (jen `allowlist`) je seznam celých adres a domén ve tvaru
`@doména`; porovnává se bez ohledu na velikost písmen a doména celá
(`@example.com` nepovolí `sub.example.com`).

### Výchozí stav

Bez pojistky posílá jen server, který je výslovně produkční. Všechno
ostatní je fail-closed:

| `server.json` | Režim | `source` |
|---------------|-------|----------|
| sekce chybí, `mode: production` | `off` | `default` |
| sekce chybí, jakýkoli jiný režim serveru | `drop` | `default` |
| neznámý `mode`, `redirect` bez `redirectTo`, `allowlist` bez `allow`, neplatná adresa nebo doména | `drop` | `invalid` |
| soubor nejde načíst | `drop` | `invalid` |

`MailSafetyConfig` (`ServerConfig::getMailSafety()`, pro volající bez
načteného configu `MailSafetyConfig::forServer()`) nikdy nevyhazuje
výjimku — chybná konfigurace je `drop` s textem problému v `problem`.
Chybu načtení relay `MailServiceFactory` polyká; pro pojistku to neplatí.

Důsledek pro vývoj: dev server bez `mail.safety` neposílá nic, ani
pozvánky a reset hesla. Kdo je potřebuje, nastaví `redirect`, nebo
`allowlist` s vlastní doménou.

### Pojistka zdroje dat (#191 D32, D33)

Na produkčním serveru má pojistka serveru být `off` — ostrým zdrojům dat
má pošta chodit. Zdroj dat, který na témže serveru nese převáděná nebo
zkušební data, si proto pojistku zapíná sám: stejná sekce `mail.safety`
(stejné režimy a pravidla jako na serveru) v jeho `config/main.json`.

**Výsledná pojistka zdroje dat** se počítá na jednom místě —
`MailSafetyConfig::forDataSource($server, $dsConfig)` — a první pravidlo,
které platí, rozhoduje:

| # | Podmínka | Výsledná pojistka | `scope` / `source` |
|---|----------|-------------------|--------------------|
| 1 | pojistka serveru není `off` (i výchozí nebo neplatná = `drop`) | pojistka serveru | `server` |
| 2 | zdroj dat má sekci `mail.safety` s režimem jiným než `off` | sekce zdroje dat; neplatná = `drop` s `source: invalid` | `dataSource` |
| 3 | zdroj dat je v režimu převodu (`conversion` v `main.json`) | `drop` | `dataSource` / `conversion` |
| 4 | jinak | `off` (pojistka serveru) | `server` |

Důsledky:

- **Zdroj dat nikdy nic nepovolí.** Je-li pojistka serveru zapnutá, sekce
  zdroje dat se nečte vůbec — kopie ostrého zdroje se sekcí `off` nebo
  s vlastním cílem přesměrování na vývojovém serveru dál nic neposílá.
- **Pojistka platí i pro pozvánky a obnovu hesla** (#220 D1) — systémová
  pošta výjimku nemá. Pod pojistkou administrátor pozvánku předá odkazem:
  akce Poslat pozvánku předem řekne, co pojistka se zprávou udělá, a akce
  Vytvořit odkaz pozvánky poštu neposílá vůbec (`docs/auth.md` → Pozvánka).
- **`mode: off` v sekci zdroje dat se bere jako chybějící sekce**: platí
  pravidlo 3 nebo 4. Zdroj dat v režimu převodu tak `off` nevypne —
  cesta, jak z převáděného zdroje dat poštu pustit, je `redirect` nebo
  `allowlist` (pozvánky uživatelům převodu), ne `off`.
- **Neplatná sekce zdroje dat je `drop`** (fail-closed jako na serveru),
  pokud na ni dojde řada (pravidlo 2).
- **Režim převodu bez sekce = `drop`** (D33): zdroj dat, do kterého se
  převádějí data cizího systému, nepošle ven nic, dokud to správce
  výslovně nenastaví. Výchozí zachycení končí s režimem převodu — tedy
  přechodem do ostrého provozu (`shpd-ds ds-mode live`); vlastní sekce
  zdroje dat platí dál a plán přechodu na ni upozorní.
- **Zkušební režim poštu nezadržuje** (#56 D11, U4,
  [ds-mode.md](../ds-mode.md)): zkušební zdroj dat se pro poštu chová jako
  ostrý — platí pravidla 1, 2 a 4. Kdo z něj nechce nic pustit ven,
  nastaví mu vlastní sekci (`shpd-ds ds-mail-safety set …`).

Sekci čte `DataSourceConfig::getMailSafetySection()` (`null` = sekce
chybí) a **zapisuje ji jen `shpd-ds ds-mail-safety`**
([cli.md](../cli.md#ds-mail-safety)): `show` vypíše pojistku serveru,
sekci zdroje dat, režim převodu a výslednou pojistku s jejím původem,
`set <režim>` sekci po ověření zapíše (`off` odmítne), `unset` ji odebere.
Ruční úprava `main.json` potřeba není.

Všichni, kdo pojistku čtou pro zdroj dat, berou výslednou:
`MailServiceFactory` (odesílání), `/_app/info`, položka stavového řádku
a `print-send`.

**Zkoušení na vývojovém serveru.** Vývojový server má pojistku serveru
zapnutou (bez sekce v `server.json` je to `drop`), takže platí pravidlo 1
a sekce zdroje dat ani režim převodu se tam neprojeví: `ds-mail-safety
set` sekci zapíše a hned varuje, že se nepoužije, `mail-send-test` skončí
zachycený pojistkou serveru. Pravidla 2 a 3 jde na takovém serveru ověřit
jen skriptem v procesu s vlastním souborem místo `server.json`
(`new ServerConfig($soubor)` s `mail.safety.mode: off`) — skutečný
`/etc/shipard/server.json` se kvůli zkoušce nemění. Takto bylo ověřeno
(2026-12-18): sekce `redirect` zdroje dat přepíše obálku na cílovou adresu
s prefixem `[TEST]`, zdroj dat v režimu převodu bez sekce skončí ve frontě
jako `sent` se `safety_action = dropped` a transportem `safety:drop`.

### Kde se uplatní

**Pojistka platí při odeslání, ne při zařazení.** Zpráva čeká ve frontě
bez rozhodnutí; co se s ní stane, říká až pojistka platná ve chvíli
pokusu. Zdroj dat v převodu má vypnutý cron, takže jeho zprávy čekají
jako `pending` — kdyby se režim jen odebral a cron zapnul, odešly by
skutečným příjemcům. Přechod do ostrého provozu (`ds-mode live`,
[ds-mode.md](../ds-mode.md) § 5) proto frontu **vyřídí ještě pod pojistkou
převodu**: `MailOutboxService::settleQueue()` vrátí do fronty každou
`sending` hned, selhané zprávy dá nový pokus a každou `pending` zkusí
jednou bez ohledu na `next_attempt` a limit dávky. Pod pojistkou `drop`
se zpráva při tom ani nesestavuje — zahodila by se, ať v ní je cokoli —,
takže se vyřídí i ta, kterou sestavit nejde. Běžný pokus (cron,
`sendNow`) sestavuje vždy, i pod `drop`: chyba sestavení má být vidět.
Co po vyřízení ve frontě zbude, přechod zastaví před změnou režimu.

V `MailOutboxService::attemptSend()`, mezi sestavením e-mailu a výběrem
transportu: `MailComposer::compose()` → `MailSafetyGuard::apply()` →
`TransportResolver::resolve()` → SMTP. Je to jediné místo, kudy pošta
odchází (auth e-maily, odeslání záznamu, `mail-send-test`), a leží před
výběrem transportu — platí tedy pro relay i pro odesílatele s vlastním
SMTP. `MailSafetyGuard` je čistá funkce nad Symfony `Email`: původní
e-mail nemění, upravený vrací v `MailSafetyResult` (`action`: `none` /
`redirected` / `dropped`, `target`).

Mění se jen obálka. Řádek fronty (`email_to`, `email_cc`), Odeslaná pošta
a historie si nechávají **původní** adresy, takže logiku příjemců jde na
testovacím serveru zkoušet. Když se žádná adresa nezmění (allowlist se
samými povolenými příjemci, redirect na adresu, která je jediným
příjemcem), zpráva odejde beze stopy.

### Stopa

**V e-mailu**, když se aspoň jedna adresa změnila: předmět s prefixem
`[TEST] ` (jen jednou) a hlavičky `X-Shipard-Original-To` /
`X-Shipard-Original-Cc` s původními příjemci (`Cc` jen když kopie byla;
skrytá kopie se do hlaviček nepropisuje). Tělo ani přílohy se nemění.

**V aplikaci:**

| Kde | Přesměrováno | Zachyceno |
|-----|--------------|-----------|
| `core_mail_outbox` | `state = sent`, `safety_action = redirected`, `safety_target` = adresa | `state = sent`, `safety_action = dropped` |
| `core_mail_outbox_log` | skutečný transport; `smtp_response` začíná `mail safety: redirected to …` | transport `safety:<režim>` (`safety:drop`, `safety:allowlist`), SMTP se nevolá |
| posluchač (`OutboxOriginListener`) | `sent` + `MailSafetyResult` | totéž |
| Odeslaná pošta ([sent.md](sent.md)) | štítek „Přesměrováno na …“ | štítek „Zachyceno — neodesláno“ |

Zachycená zpráva končí jako **odeslaná**, ne jako chyba — aplikace se
chová jako v produkci, jen se štítkem (D6). `safety_action = redirected`
s prázdným `safety_target` znamená allowlist bez `redirectTo`: část
příjemců vypadla a nikam se nepřesměrovala. Popisky hodnot jsou v cfgItemu
`core.mail.safetyActions`.

Stopa se na řádek fronty zapisuje zvlášť, až po stavu `sent`: zdroj dat
před `ds-upgrade` sloupce nemá a chyba zápisu stopy nesmí z odeslané
zprávy udělat selhanou (další pokus by ji poslal znovu).

### Viditelnost

- **`shpd-server doctor`** — v sekci Outbound mail řádek `Mail safety`:
  režim, cíl přesměrování a odkud se režim vzal (`configured` /
  `default`). Chybná sekce je chyba (`✗ … (invalid) — <problém>`), vypnutá
  pojistka na neprodukčním serveru varování. Pod ním řádky zdrojů dat
  s vlastní sekcí: neplatná sekce je chyba (i když ji pojistka serveru
  právě překrývá), sekce, která se nepoužije (pojistka serveru není
  `off`, nebo sekce říká `off`), varování, platná a použitá sekce řádek
  `·` s režimem. Na produkčním serveru navíc řádek za každý zdroj dat,
  kterému poštu drží režim převodu.
- **`shpd-ds ds-mail-safety`** — pojistka serveru, sekce zdroje dat,
  režim převodu, výsledná pojistka a její původ (`--json` pro skripty).
- **`GET /_app/info`** → `mailSafety: {mode}` = režim **výsledné**
  pojistky zdroje dat. Endpoint je veřejný, proto jen režim — žádné
  adresy ani domény a žádný původ.
- **UI** — stav je štítek **Pojistka pošty** ve stavovém řádku na každé
  obrazovce (#128 D4: položka `core.mailSafety` z `GET /_ui/status-items`,
  `DataSourceStatusProvider`); věta v jeho bublině říká i původ: „Pošta
  je na tomto serveru přesměrovaná / zachycená / omezená na povolené
  adresy“ u pojistky serveru, „Pošta tohoto zdroje dat je …“ u sekce
  zdroje dat a „Zdroj dat je v režimu převodu — pošta se zachytává, nic
  neodejde skutečným příjemcům.“ u režimu převodu. Důsledek se ukazuje
  tam, kde se projeví: v dialogu Odeslat hláška `MailSafetyNotice` (režim
  čte z `appInfoStore`; věty původ neříkají — „Pošta je přesměrovaná /
  zachycená / omezená na povolené adresy“). Pruh nad agendou Odeslaná
  pošta a nad stránkami Nastavení → Pošta zanikl.
- **CLI** — `mail-send-test` vypíše řádek `Safety:`, `print-send` řádek
  `Mail safety:` (výsledná pojistka zdroje dat).

## Stavový automat outboxu

```
enqueue → pending ──claim──▶ sending ──ok──▶ sent
             ▲                  │
             │           fail, pokus 1–5 (backoff 60 s, 5 min, 30 min, 2 h, 6 h)
             └──────────────────┘
                                │ fail, 6. pokus
                                ▼
   mail-outbox-retry ◀───────  failed
```

- Claim je atomický (`UPDATE … WHERE state='pending'`) — souběžné běhy
  workeru jsou bezpečné.
- `enqueueAndSend()` = priority high + synchronní první pokus v requestu
  (reset hesla nečeká na cron); selhání nepropaguje, zprávu převezme cron.
  Kdo zprávu zařazuje ve vlastní transakci a poslat ji smí až po ní
  (pozvánka, #220), volá půlky zvlášť: `enqueue()` s prioritou high
  v transakci a `sendNow(id)` po ní.
- Recovery: `sending` starší 10 minut (pád workeru) vrací `processQueue()`
  na `pending`, bez inkrementu počítadla.
- Každý pokus zapíše řádek do `core_mail_outbox_log` (transport, výsledek,
  SMTP odpověď, trvání).
- Zpráva zachycená [pojistkou](#pojistka-odchozí-pošty-mailsafety) jde
  rovnou do `sent` — transport se nevolá, takže projde i bez relay.

### Jednorázový obsah zprávy (#220 D5, D9)

Zpráva, jejíž tělo nese odkaz platný jednou (pozvánka, obnova hesla), se
zařazuje s příznakem `OutboundMessage::$transientBody` — fronta ho drží ve
sloupci `transient_body`. Při přechodu do `sent` — tedy i když zprávu
pojistka přesměrovala nebo zachytila — fronta **ve stejném `UPDATE` jako
stav** nahradí `body_text` textem `[one-time link removed after sending]`
a `body_html` smaže. Odeslaná zpráva s odkazem v těle tak v databázi ani
v jejích kopiích a zálohách neleží; token sám je uložený jen jako hash
a ztracený odkaz nahradí nová pozvánka.

Zpráva, která se neodeslala (`pending` po selhání, `failed`), tělo drží —
další pokus i `mail-outbox-retry` ho potřebují — a přijde o něj, až odejde.

Pravidlo je na jednom místě, `Core\Mail\TransientBody` (`removal()` = co
se zapíše, `isSet()` = má řádek příznak). Příznak nastavují
`Invitations::send()` a obnova hesla v `PasswordController`; kdo přidá
další zprávu s jednorázovým odkazem, nastaví ho také.

**Řádky z doby před příznakem** uklízí `ds-upgrade` — provisioner modulu
`TransientBodyProvisioner` → `TransientBody::purgeLegacy()`: odeslané
zprávy s `origin_ref` `auth:…` přijdou o tělo stejným pravidlem,
neodeslané dostanou příznak. Běží s každým `ds-upgrade` (i pod
`skipProvisioning` a v režimu převodu), druhý běh nic nemění a výpis
`[CREATE] one-time links removed from sent mail — created: N` se objeví,
jen když se něco změnilo.

## Cron

`mail-outbox-run` běží každou minutu na všech DS s modulem
`core.mailOutbound` přes systémový dispatcher — úlohu deklaruje modul
(`cronJobs`, `order` 100, takže běží před úlohami analýzy pošty)
— slot `minute` generovaného `/etc/cron.d/shipard` (`shpd-server cron
--slot=minute`; soubor spravuje `shpd-server upgrade`, živost hlídá
`shpd-server doctor`). Žádná ruční cron konfigurace není potřeba —
detaily viz [`../cli.md`](../cli.md) § `cron`. Slot `daily` navíc denně
pouští `mail-idempotency-prune` (úloha `core.mail`, příjem pošty).

Exit kód workeru je SUCCESS i při selhaných zprávách (selhání reportuje
alert check a doctor, cron nesmí spamovat MAILTO); FAILURE jen při infra
chybě.

## Viditelnost selhání

- **Alert check `core.mail.outbox_health`** (interval 15 min):
  - `failed_24h` — terminálně selhané zprávy s pokusem za posledních 24 h,
  - `stuck_pending` — zprávy due přes 30 minut (worker neběží nebo leží
    transport; měří se od `next_attempt`, backoff není false positive).
- **`shpd-server doctor`** — sekce Outbound mail: režim pojistky serveru,
  pojistky zdrojů dat a per DS relay/senders nakonfigurovány, failed za 24 h, hloubka fronty,
  overdue pending (> 30 min = error).

## Runbook

**Zaseklá fronta (alert `stuck_pending`):**

1. Běží cron? `crontab -l`, log workeru.
2. `shpd-ds mail-outbox-run` ručně z adresáře DS — výstup říká
   sent/retried/failed.
3. Transport: `shpd-ds mail-send-test --to <tvoje adresa>` — synchronní
   pokus, vypíše transport, trvání a SMTP odpověď. Řádek `Safety:` říká,
   že zprávu zachytila nebo přesměrovala pojistka — pak na zadanou adresu
   nedorazí.
4. Leží relay → oprav `mail.relay` / síť; zprávy se pošlou samy
   (backoff), nic ručně přesouvat nemusíš.

**Selhané zprávy (alert `failed_24h`):**

1. `SELECT id, email_to, subject, last_error FROM core_mail_outbox WHERE state='failed'`.
2. Detail pokusů: `SELECT * FROM core_mail_outbox_log WHERE outbox_id=<id>`.
3. Oprav příčinu (heslo senderu, relay, adresa) a vrať zprávu do fronty:
   `shpd-ds mail-outbox-retry --id <id>` (vynuluje počítadlo pokusů).

**Smoke test při zřizování:**

```bash
cd /opt/shipard/data-sources/<id>
vendor/bin/shpd-ds mail-send-test --to admin@example.com                     # přes relay/default from
vendor/bin/shpd-ds mail-send-test --to admin@example.com --from ucet@firma.cz  # přes custom sender
```

Zpráva se zapíše do outboxu; při selhání ji dál zkouší cron.

**Retence:** outbox a log se nemažou automaticky (a při `ds-reset` se
mažou celé — `keepOnReset` chrání jen senders). Úklid starých `sent`
záznamů je na provozovateli.

## Posluchač výsledku transportu

Kdo zprávu do fronty zařadil, říkají sloupce `origin_module` (modul)
a `origin_ref` (reference v modulu — `sentMessage:<id>`,
`auth:invitation:<id tokenu>` u pozvánky, `auth:password_reset:<id
uživatele>` u obnovy hesla, `send-test`); v kódu `OutboundMessage::$originModule`
/ `$originRef`. Není to původ záznamu: jména `source_*` patří jen kontraktu
původu (`docs/table-definitions.md` → Původ záznamu, #185 D70), proto se
sloupce fronty jmenují `origin_*`.

Kdo chce znát výsledek, **deklaruje posluchače ve svém modulu** — fronta
patří jádru a o původcích zpráv neví:

```jsonc
// module.jsonc modulu, který zprávy zařazuje
"mailOutboxListeners": [
    {"prefix": "sentMessage:", "class": "Shipard\\Module\\Core\\Mail\\Sent\\SentMessageOutboxListener"}
]
```

`prefix` je začátek `origin_ref`, `class` třída s rozhraním
`OutboxOriginListener` v namespace svého modulu. Vytváří se
`new $class($db)` — jediný povinný argument konstruktoru je
`DataSourceConnection`, další smí být jen nepovinné (pro testy).
`MailServiceFactory` zaregistruje posluchače **aktivních modulů zdroje
dat** (`Core\Mail\OutboxListeners::register()` →
`MailOutboxService::addOriginListener()`); zdroj dat bez modulu posluchače
nemá. Chyba deklarace — třída mimo kontrakt, stejný prefix ve dvou
aktivních modulech — je výjimka při skládání služby, posluchač se nikdy
tiše nevynechá. Pravidla nad stromem modulů hlídá `OutboxListenersTest`
(`OutboxListeners::violations()`).

Posluchač dostane `sent`, `failed` (vyčerpané
pokusy) a `requeued` (`mail-outbox-retry`); mezistavy ne. U `sent` dostane
i výsledek pojistky (`MailSafetyResult`) — „odesláno“ může znamenat
přesměrováno nebo zachyceno. Chyba posluchače stav fronty nemění. Používá
to Odeslaná pošta — viz [sent.md](sent.md) — a pozvánky uživatelů:
`InvitationDeliveryListener` (`core.system`, prefix `auth:invitation:`)
zapisuje doručení na řádek tokenu pozvánky (#220 D8, `docs/auth.md` →
Pozvánka). Má ho proto i zdroj dat hostingu.

## Non-goals (zatím)

Bounce/VERP handling, rate limiting. Evidence odeslaných zpráv
a odesílání dokladů: [sent.md](sent.md) a [`../prints.md`](../prints.md) §9.
